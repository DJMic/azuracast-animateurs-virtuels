<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Sync;

use App\Entity\Station;
use App\Sync\Task\AbstractTask;
use DateTimeImmutable;
use Plugin\AzuracastAnimateursVirtuels\Service\BxInfo;
use Plugin\AzuracastAnimateursVirtuels\Service\ChronicleGenerator;
use Plugin\AzuracastAnimateursVirtuels\Service\ChronicleSettings;
use Plugin\AzuracastAnimateursVirtuels\Service\Database;
use Plugin\AzuracastAnimateursVirtuels\Service\Generator;
use Plugin\AzuracastAnimateursVirtuels\Service\Economy;
use Plugin\AzuracastAnimateursVirtuels\Service\Jobs;
use Plugin\AzuracastAnimateursVirtuels\Service\Launcher;
use Plugin\AzuracastAnimateursVirtuels\Service\MediaLibrary;
use Plugin\AzuracastAnimateursVirtuels\Service\Settings;
use Plugin\AzuracastAnimateursVirtuels\Service\Store;
use Throwable;

/**
 * Every minute (AzuraCast synchronization):
 *  - generates the queued interventions that were not generated right away;
 *  - takes out of their playlist the chronicles whose validity has passed;
 *  - asks BX Info for the validated text of each « BX Info » chronicle: a new text is produced at
 *    once, and without a valid text the chronicle is taken out of its playlist;
 *  - once an hour, deletes clips and history older than the retention period.
 */
final class GenerateTask extends AbstractTask
{
    public function __construct(
        private readonly Generator $generator,
        private readonly ChronicleGenerator $chronicles,
        private readonly BxInfo $bxInfo,
        private readonly MediaLibrary $mediaLibrary,
        private readonly Economy $economy,
        private readonly Launcher $launcher,
        private readonly Jobs $jobs,
        private readonly Store $store,
        private readonly Database $database
    ) {
    }

    public static function getSchedulePattern(): string
    {
        return self::SCHEDULE_EVERY_MINUTE;
    }

    public static function isLongTask(): bool
    {
        return true;
    }

    public function run(bool $force = false): void
    {
        if (!$this->jobs->isWritable()) {
            return;
        }
        $this->database->recover();
        $ids = $this->em->createQuery(
            <<<'DQL'
                SELECT s.id FROM App\Entity\Station s WHERE s.is_enabled = 1
            DQL
        )->getSingleColumnResult();

        foreach ($ids as $id) {
            try {
                $this->database->recover();
                $station = $this->em->find(Station::class, (int)$id);
                if ($station instanceof Station) {
                    $this->processStation($station);
                }
            } catch (Throwable $e) {
                $this->logger->error('Animateurs virtuels : ' . Database::describe($e), ['station' => $id, 'exception' => $e]);
            }
        }
        $this->database->recover();
    }

    private function checkBxInfo(Station $station, array $settings, array $chronicle, DateTimeImmutable $now): void
    {
        $stationId = (int)$station->id;
        $id = (string)$chronicle['id'];
        $state = $this->jobs->readState($stationId)['bxinfo'][$id] ?? [];
        try {
            $text = $this->bxInfo->current($settings, (string)$chronicle['bxinfo_chronicle']);
            $error = '';
        } catch (Throwable $e) {
            $text = false;
            $error = $e->getMessage();
        }
        if ($error !== ($state['error'] ?? '')) {
            if ($error !== '') { // logged once, not every minute
                $this->logger->warning('Animateurs virtuels : BX Info (chronique « ' . $chronicle['name'] . ' ») : ' . $error);
            }
            $this->jobs->updateState($stationId, static function (array $s) use ($id, $error): array {
                $s['bxinfo'][$id]['error'] = $error;

                return $s;
            });
        }

        $action = ChronicleSettings::bxInfoAction($text, $state, $now->getTimestamp());
        if ($action === 'produce' && is_array($text)) {
            $this->chronicles->rememberBxInfo($stationId, $id, $text);
            $job = $this->chronicles->queue($station, $chronicle, 'bxinfo', null, $text);
            $this->launcher->start($stationId, (string)$job['id'], 0);
        } elseif ($action === 'withdraw') {
            $withdrawn = $this->mediaLibrary->withdrawAll($station, $chronicle, $now->getTimestamp());
            $this->jobs->updateState($stationId, static function (array $s) use ($id): array {
                $s['bxinfo'][$id]['withdrawn'] = true;

                return $s;
            });
            foreach ($withdrawn as $version) {
                $this->jobs->create($stationId, $now, [
                    'kind' => 'chronicle',
                    'status' => 'withdrawn',
                    'chronicle_id' => $id,
                    'chronicle_name' => $chronicle['name'],
                    'host_name' => $chronicle['name'],
                    'prompt_name' => 'Plus de texte valable dans BX Info',
                    'library_note' => 'Version du ' . $now->setTimestamp($version['created_at'])->format('d/m/Y à H:i')
                        . ' (' . basename($version['path']) . ') retirée de sa playlist : '
                        . ($text === false ? 'BX Info est injoignable et le texte a expiré.' : 'le texte a expiré, a été modifié ou n\'est plus validé dans BX Info.')
                        . ' Le fichier reste dans les médias.',
                ]);
            }
        }
    }

    private function processStation(Station $station): void
    {
        $stationId = (int)$station->id;
        $settings = $this->store->read($station);
        if (!is_dir($this->jobs->root() . '/' . $stationId) && $settings['chronicles'] === []) {
            return; // the plugin was never used on this station
        }

        // Chronicles due now: queued and started in the background.
        $now = new DateTimeImmutable('now', $station->getTimezoneObject());
        foreach ($settings['chronicles'] as $chronicle) {
            $slot = null;
            $this->jobs->updateState($stationId, function (array $state) use ($chronicle, $now, &$slot): array {
                $done = $state['chronicles_done'][$chronicle['id']] ?? [];
                $slot = ChronicleSettings::dueSlot($chronicle, $now, $done);
                if ($slot !== null) {
                    $done[] = $slot;
                    $state['chronicles_done'][$chronicle['id']] = array_slice($done, -50);
                }

                return $state;
            });
            if ($slot !== null) {
                $job = $this->chronicles->queue($station, $chronicle, 'schedule', $slot);
                $this->launcher->start($stationId, (string)$job['id'], 0);
            }
        }

        // BX Info chronicles: produced as soon as their text is validated, withdrawn without a valid text.
        if (BxInfo::isConfigured($settings)) {
            foreach ($settings['chronicles'] as $chronicle) {
                if (!empty($chronicle['enabled']) && ChronicleSettings::isBxInfo($chronicle) && $chronicle['bxinfo_chronicle'] !== '') {
                    $this->checkBxInfo($station, $settings, $chronicle, $now);
                }
            }
        }

        // Economy mode: listeners checked every minute, so that the panel shows an up-to-date state.
        if (!empty($settings['economy']['enabled']) && Settings::isReady($settings)) {
            $this->economy->paused($station, $settings);
        }

        // Chronicles past their validity without a newer version: out of their playlist.
        foreach ($settings['chronicles'] as $chronicle) {
            try {
                $withdrawn = $this->mediaLibrary->withdrawExpired($station, $chronicle, $now->getTimestamp());
            } catch (Throwable $e) {
                $this->logger->error('Animateurs virtuels : retrait de la chronique « ' . $chronicle['name'] . ' » impossible : '
                    . $e->getMessage());
                continue;
            }
            foreach ($withdrawn as $version) {
                $this->jobs->create($stationId, $now, [
                    'kind' => 'chronicle',
                    'status' => 'withdrawn',
                    'chronicle_id' => $chronicle['id'],
                    'chronicle_name' => $chronicle['name'],
                    'host_name' => $chronicle['name'],
                    'prompt_name' => 'Validité dépassée',
                    'library_note' => 'Version du ' . $now->setTimestamp($version['created_at'])->format('d/m/Y à H:i')
                        . ' (' . basename($version['path']) . ') retirée de sa playlist : aucune nouvelle version depuis '
                        . $chronicle['valid_hours'] . ' h. Le fichier reste dans les médias.',
                ]);
            }
        }

        // Interventions and chronicles not generated yet (immediate start failed or still waiting).
        foreach ($this->jobs->pending($stationId) as $job) {
            if (($job['kind'] ?? '') === 'chronicle') {
                $created = strtotime((string)$job['created_at']) ?: 0;
                if (time() - $created >= 45) { // leaves time for the background start
                    $this->chronicles->run($station, (string)$job['id']);
                }
                continue;
            }
            $this->generator->generate($station, (string)$job['id']);
        }

        // Interventions interrupted while running (container restart…) for more than 10 minutes.
        foreach ($this->jobs->list($stationId, 100) as $job) {
            $started = strtotime((string)($job['started_at'] ?? ''));
            if (($job['status'] ?? '') === 'running' && $started !== false && time() - $started > 600) {
                $this->jobs->withLock($stationId, (string)$job['id'], function () use ($stationId, $job): void {
                    $job['status'] = 'failed';
                    $job['error'] = 'Génération interrompue.';
                    $this->jobs->save($stationId, $job);
                });
            }
        }

        $this->jobs->updateState($stationId, function (array $state) use ($stationId, $settings): array {
            if (time() - (int)($state['cleanup_at'] ?? 0) >= 3600) {
                $this->jobs->cleanup($stationId, (int)$settings['retention_days']);
                $state['cleanup_at'] = time();
            }

            return $state;
        });
    }
}
