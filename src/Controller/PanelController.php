<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Controller;

use App\Doctrine\ReloadableEntityManagerInterface;
use App\Entity\Enums\PlaylistSources;
use App\Entity\Enums\PlaylistTypes;
use App\Entity\Station;
use App\Entity\StationPlaylist;
use App\Flysystem\StationFilesystems;
use App\Http\Response;
use App\Http\ServerRequest;
use App\Radio\Adapters;
use App\Radio\Backend\Liquidsoap\ConfigWriter;
use App\Radio\Enums\LiquidsoapQueues;
use DateTimeImmutable;
use InvalidArgumentException;
use Plugin\AzuracastAnimateursVirtuels\Service\BxInfo;
use Plugin\AzuracastAnimateursVirtuels\Service\ChronicleGenerator;
use Plugin\AzuracastAnimateursVirtuels\Service\ChronicleSettings;
use Plugin\AzuracastAnimateursVirtuels\Service\ClipAnnotations;
use Plugin\AzuracastAnimateursVirtuels\Service\Credits;
use Plugin\AzuracastAnimateursVirtuels\Service\DeepSeek;
use Plugin\AzuracastAnimateursVirtuels\Service\Backup;
use Plugin\AzuracastAnimateursVirtuels\Service\Economy;
use Plugin\AzuracastAnimateursVirtuels\Service\ElevenLabs;
use Plugin\AzuracastAnimateursVirtuels\Service\Speech;
use Plugin\AzuracastAnimateursVirtuels\Service\Voxtral;
use Plugin\AzuracastAnimateursVirtuels\Service\VoxtralVoice;
use Plugin\AzuracastAnimateursVirtuels\Service\Generator;
use Plugin\AzuracastAnimateursVirtuels\Service\Jobs;
use Plugin\AzuracastAnimateursVirtuels\Service\Launcher;
use Plugin\AzuracastAnimateursVirtuels\Service\Library;
use Plugin\AzuracastAnimateursVirtuels\Service\MediaLibrary;
use Plugin\AzuracastAnimateursVirtuels\Service\Planner;
use Plugin\AzuracastAnimateursVirtuels\Service\Plugin;
use Plugin\AzuracastAnimateursVirtuels\Service\PromptBuilder;
use Plugin\AzuracastAnimateursVirtuels\Service\Settings;
use Plugin\AzuracastAnimateursVirtuels\Service\Shell;
use Plugin\AzuracastAnimateursVirtuels\Service\Sources;
use Plugin\AzuracastAnimateursVirtuels\Service\Store;
use Plugin\AzuracastAnimateursVirtuels\Service\Weather;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class PanelController
{
    public const string CSRF_NAMESPACE = 'animateurs_virtuels';

    public function __construct(
        private readonly Store $store,
        private readonly Jobs $jobs,
        private readonly Library $library,
        private readonly Generator $generator,
        private readonly ChronicleGenerator $chronicles,
        private readonly MediaLibrary $mediaLibrary,
        private readonly Sources $sources,
        private readonly BxInfo $bxInfo,
        private readonly Weather $weather,
        private readonly Launcher $launcher,
        private readonly DeepSeek $deepSeek,
        private readonly ElevenLabs $elevenLabs,
        private readonly Voxtral $voxtral,
        private readonly Economy $economy,
        private readonly Speech $speech,
        private readonly Credits $credits,
        private readonly Adapters $adapters,
        private readonly ReloadableEntityManagerInterface $em,
        private readonly StationFilesystems $filesystems
    ) {
    }

    public function assetAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        $name = (string)($params['name'] ?? '');
        $path = match ($name) {
            'navigation.js' => Plugin::dir() . '/frontend/navigation.js',
            'app.js', 'app.css' => Plugin::dir() . '/dist/' . $name,
            default => null,
        };
        if ($path === null) {
            return $response->withStatus(404);
        }
        if (!is_file($path)) {
            $response->getBody()->write(
                'Interface du plugin non compilée. Exécutez bin/setup.sh dans le dossier du plugin.'
            );

            return $response->withStatus(503)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }

        $response->getBody()->write((string)file_get_contents($path));

        return $response
            ->withHeader('Content-Type', str_ends_with($name, '.css') ? 'text/css' : 'text/javascript; charset=utf-8')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function stateAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $station = $request->getStation();

            return $this->json($response, [
                'version' => Plugin::version(),
                'csrf' => $request->getCsrf()->generate(self::CSRF_NAMESPACE),
                'station' => [
                    'id' => $station->id,
                    'name' => $station->name,
                    'timezone' => $station->timezone,
                ],
                'settings' => Settings::forDisplay($this->store->read($station)),
                'playlists' => $this->playlists($station),
                'variables' => PromptBuilder::VARIABLES,
                'default_system_prompt' => Settings::DEFAULT_SYSTEM_PROMPT,
                'default_host' => Settings::defaultHost(),
                'default_chronicle' => ChronicleSettings::defaults(),
                'default_source' => ChronicleSettings::defaultSource(),
                'chronicle_files' => $this->chronicleFiles($station),
                'status' => $this->status($station),
            ]);
        });
    }

    public function saveAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $settings = $this->persist($station, Settings::fromInput($this->body($request), $this->store->read($station)));

            return $this->json($response, [
                'success' => true,
                'message' => 'Réglages enregistrés.',
                'settings' => Settings::forDisplay($settings),
                'status' => $this->status($station),
            ]);
        });
    }

    /**
     * Saves checked settings (as returned by Settings::fromInput()): playlists checked, weather places
     * located, library of deleted hosts removed. Used by the settings form and the backup import.
     */
    private function persist(Station $station, array $settings): array
    {
        $this->checkPlaylist($station, $settings['bed']['playlist_id']);
        foreach ($settings['hosts'] as $host) {
            $this->checkPlaylist($station, $host['bed_playlist_id']);
        }
        foreach ($settings['chronicles'] as &$chronicle) {
            $this->checkPlaylist($station, $chronicle['playlist_id']);
            // Weather sources: the place is located once, when saving.
            foreach ($chronicle['sources'] as &$source) {
                if ($source['type'] === 'weather' && $source['latitude'] === null) {
                    try {
                        $place = $this->weather->geocode($source['location']);
                    } catch (Throwable $e) {
                        throw new InvalidArgumentException('Chronique « ' . $chronicle['name'] . ' » : ' . $e->getMessage());
                    }
                    $source['latitude'] = $place['latitude'];
                    $source['longitude'] = $place['longitude'];
                    $source['location_label'] = $place['label'];
                }
            }
            unset($source);
        }
        unset($chronicle);
        if (($settings['enabled'] || $settings['chronicles'] !== []) && !$this->jobs->isWritable()) {
            throw new InvalidArgumentException(
                'Le dossier de données du plugin n\'est pas accessible en écriture. Relancez bin/setup.sh.'
            );
        }

        $this->store->write($station, $settings);

        // Library of a deleted host.
        if ($this->jobs->isWritable()) {
            $ids = array_column($settings['hosts'], 'id');
            foreach ($this->library->hosts((int)$station->id) as $hostId) {
                if (!in_array($hostId, $ids, true)) {
                    $this->library->deleteHost((int)$station->id, $hostId);
                }
            }
        }

        return $settings;
    }

    // --- backup ------------------------------------------------------------------------------------

    /** The configuration to save in a file (no API keys, no music bed, no library). */
    public function backupExportAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $station = $request->getStation();

            return $this->json($response, [
                'success' => true,
                'filename' => Backup::fileName((string)$station->name, time()),
                'backup' => Backup::export($this->store->read($station), (string)$station->name, Plugin::version(), time()),
            ]);
        });
    }

    /** What importing a backup would do (nothing is changed). */
    public function backupPreviewAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $backup = Backup::parse($this->body($request)['backup'] ?? null);
            $fs = $this->filesystems->getMediaFilesystem($station);
            $exists = static function (string $path) use ($fs): bool {
                try {
                    return $fs->fileExists($path);
                } catch (Throwable) {
                    return false;
                }
            };

            return $this->json($response, [
                'success' => true,
                'preview' => Backup::preview($backup, Settings::forDisplay($this->store->read($station)), $exists),
            ]);
        });
    }

    /** Imports the chosen items of a backup; the configuration before the import is kept for "undo". */
    public function backupImportAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $body = $this->body($request);
            $backup = Backup::parse($body['backup'] ?? null);
            $current = $this->store->read($station);
            $result = Backup::apply($backup, Settings::forDisplay($current), is_array($body['selection'] ?? null) ? $body['selection'] : []);
            $settings = Settings::fromInput($result['input'], $current);

            if (!$this->jobs->isWritable()) {
                throw new InvalidArgumentException('Le dossier de données du plugin n\'est pas accessible en écriture. Relancez bin/setup.sh.');
            }
            Store::save($this->undoFile($station), ['saved_at' => time(), 'settings' => $current], 0600);
            $settings = $this->persist($station, $settings);

            return $this->json($response, [
                'success' => true,
                'message' => 'Sauvegarde importée : ' . count($result['report']) . ' élément(s).',
                'report' => $result['report'],
                'settings' => Settings::forDisplay($settings),
                'status' => $this->status($station),
                'undo_at' => $this->undoAt($station),
            ]);
        });
    }

    /** Puts back the configuration as it was before the last import. */
    public function backupUndoAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $file = $this->undoFile($station);
            $saved = is_file($file) ? Store::load($file) : [];
            if (!is_array($saved['settings'] ?? null)) {
                throw new InvalidArgumentException('Aucun import à annuler.');
            }
            $settings = $this->persist($station, Settings::withDefaults($saved['settings']));
            @unlink($file);

            return $this->json($response, [
                'success' => true,
                'message' => 'Import annulé : la configuration d\'avant l\'import est rétablie.',
                'settings' => Settings::forDisplay($settings),
                'status' => $this->status($station),
                'undo_at' => null,
            ]);
        });
    }

    /** Date of the configuration kept before the last import (null: nothing to undo). */
    public function backupInfoAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            return $this->json($response, ['success' => true, 'undo_at' => $this->undoAt($request->getStation())]);
        });
    }

    private function undoFile(Station $station): string
    {
        return $this->jobs->dir((int)$station->id, 'backups') . '/avant-import.json';
    }

    private function undoAt(Station $station): ?string
    {
        if (!$this->jobs->isWritable()) {
            return null;
        }
        $file = $this->undoFile($station);
        if (!is_file($file)) {
            return null;
        }
        try {
            $at = (int)(Store::load($file)['saved_at'] ?? 0);
        } catch (Throwable) {
            return null;
        }

        return $at > 0 ? date(DATE_ATOM, $at) : null;
    }

    public function historyAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $station = $request->getStation();
            $query = $request->getQueryParams();
            $perPage = max(10, min(100, (int)($query['per_page'] ?? 25)));
            $filter = in_array($query['filter'] ?? '', ['interventions', 'chronicles'], true) ? $query['filter'] : 'all';
            $page = ['rows' => [], 'total' => 0, 'page' => 1];
            if ($this->jobs->isWritable()) {
                $page = $this->jobs->page((int)$station->id, max(1, (int)($query['page'] ?? 1)), $perPage, $filter);
            }

            return $this->json($response, [
                'rows' => array_map(fn(array $job): array => $this->jobForDisplay($job), $page['rows']),
                'total' => $page['total'],
                'page' => $page['page'],
                'per_page' => $perPage,
                'status' => $this->status($station),
            ]);
        });
    }

    public function clearHistoryAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $count = $this->jobs->clear((int)$request->getStation()->id);

            return $this->json($response, [
                'success' => true,
                'message' => $count . ' intervention(s) supprimée(s). Celles qui attendent leur diffusion sont conservées.',
            ]);
        });
    }

    public function clipAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        $station = $request->getStation();
        $id = (string)($params['job_id'] ?? '');
        if (!Jobs::isValidId($id)) {
            return $response->withStatus(404);
        }
        $path = $this->jobs->clipPath((int)$station->id, $id);
        if (!is_file($path)) {
            return $response->withStatus(404);
        }
        $response->getBody()->write((string)file_get_contents($path));

        return $response
            ->withHeader('Content-Type', 'audio/mpeg')
            ->withHeader('Content-Length', (string)filesize($path))
            ->withHeader('Content-Disposition', 'inline; filename="intervention-' . $id . '.mp3"')
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

    /**
     * Generates an intervention now with the saved settings, without queueing it.
     */
    public function testAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $body = $this->body($request);
            $settings = $this->store->read($station);
            $host = Settings::findHost($settings, (string)($body['host_id'] ?? ''))
                ?? throw new InvalidArgumentException('Animateur introuvable : enregistrez d\'abord vos réglages.');
            if (!Settings::hasVoice($host)) {
                throw new InvalidArgumentException('Choisissez la voix de « ' . $host['name'] . ' ».');
            }
            if ($settings['deepseek']['api_key'] === '' || Settings::speech($settings, $host) === null) {
                throw new InvalidArgumentException($host['provider'] === 'voxtral'
                    ? 'Renseignez et enregistrez d\'abord la clé DeepSeek et la clé Mistral (Voxtral).'
                    : 'Renseignez et enregistrez d\'abord la clé DeepSeek et un compte ElevenLabs.');
            }

            $now = new DateTimeImmutable('now', $station->getTimezoneObject());
            if (!empty($settings['limits']['daily_enabled'])
                && $this->jobs->countToday((int)$station->id, $now) >= (int)$settings['limits']['daily_max']) {
                throw new InvalidArgumentException('La limite quotidienne d\'interventions est atteinte.');
            }

            $promptId = (string)($body['prompt_id'] ?? '');
            $prompt = Planner::pickPrompt($host, 'test', $promptId !== '' ? $promptId : null)
                ?? throw new InvalidArgumentException('Aucun prompt actif pour « ' . $host['name'] . ' ».');
            [$previous, $next] = $this->currentSongs($station);
            $variables = PromptBuilder::variables($host, $station->name, $settings['language'], $now, $previous, $next);

            $job = $this->jobs->create((int)$station->id, $now, [
                'kind' => 'test',
                'play_at' => null,
                'host_id' => $host['id'],
                'host_name' => $host['name'],
                'prompt_id' => $prompt['id'],
                'prompt_name' => $prompt['name'],
                'variables' => $variables,
            ]);

            @set_time_limit(300);
            $job = $this->generator->generate($station, $job['id'], true) ?? $job;

            return $this->json($response, [
                'success' => $job['status'] === 'done',
                'message' => $job['status'] === 'done' ? 'Intervention générée.' : ($job['error'] ?: 'Échec.'),
                'job' => $this->jobForDisplay($job),
            ], $job['status'] === 'done' ? 200 : 502);
        });
    }

    /**
     * Airs an existing clip right after the current song (Liquidsoap request queue).
     */
    public function broadcastAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response, $params): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $id = (string)($params['job_id'] ?? '');
            $job = $this->jobs->load((int)$station->id, $id) ?? throw new InvalidArgumentException('Intervention introuvable.');
            $path = $this->jobs->clipPath((int)$station->id, $id);
            if (!is_file($path)) {
                throw new InvalidArgumentException('Le fichier de cette intervention n\'existe plus.');
            }
            $backend = $this->adapters->getBackendAdapter($station)
                ?? throw new InvalidArgumentException('Cette station n\'utilise pas Liquidsoap.');

            $settings = $this->store->read($station);
            $variables = is_array($job['variables'] ?? null) ? $job['variables'] : [];
            $annotations = ClipAnnotations::build(
                str_replace(PromptBuilder::MISSING, '', PromptBuilder::fill($settings['output']['meta_title'], $variables))
                    ?: (string)$job['host_name'],
                str_replace(PromptBuilder::MISSING, '', PromptBuilder::fill($settings['output']['meta_artist'], $variables)),
                (float)($job['duration'] ?? 0),
                !empty($settings['output']['hide_metadata']),
                !empty($job['bed']) ? (float)$settings['bed']['fade_out'] : 0.0
            );

            $backend->enqueue(
                $station,
                LiquidsoapQueues::Requests,
                'annotate:' . ConfigWriter::annotateArray($annotations) . ':' . $path
            );

            return $this->json($response, [
                'success' => true,
                'message' => 'Intervention envoyée : elle passera à l\'antenne à la fin du morceau en cours.',
            ]);
        });
    }

    public function checkDeepSeekAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $key = $this->key($request, 'deepseek');
            $result = $this->deepSeek->check($key);

            return $this->json($response, [
                'success' => true,
                'message' => 'Clé DeepSeek valide.'
                    . ($result['balance'] !== '' ? ' Solde : ' . $result['balance'] . '.' : '')
                    . ($result['models'] !== [] ? ' Modèles disponibles : ' . implode(', ', $result['models']) . '.' : ''),
                'models' => $result['models'],
            ]);
        });
    }

    /** Checks the BX Info address and token (typed in the form, or saved). */
    public function checkBxInfoAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $url = BxInfo::url($this->body($request)['url'] ?? '');
            if ($url === '') {
                throw new InvalidArgumentException('Saisissez d\'abord l\'adresse de BX Info.');
            }
            $result = $this->bxInfo->check($url, $this->key($request, 'bxinfo'));
            $names = array_map(static fn(array $c): string => $c['name'] . ($c['enabled'] ? '' : ' (désactivée)'), $result['chronicles']);

            return $this->json($response, [
                'success' => true,
                'message' => 'BX Info répond' . ($result['version'] !== '' ? ' (version ' . $result['version'] . ')' : '')
                    . ' et accepte le jeton. Chroniques : ' . implode(', ', $names) . '.',
            ]);
        });
    }

    /**
     * Checks an ElevenLabs account: its credits and, if a Voice ID is given, that the voice exists.
     */
    public function checkElevenLabsAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $body = $this->body($request);
            $settings = $this->store->read($request->getStation());
            $key = $this->accountKey($settings, $body);
            $voiceId = trim((string)($body['voice_id'] ?? ''));

            $parts = [];
            $voice = null;
            if ($voiceId !== '') {
                $voice = $this->elevenLabs->voice($key, $voiceId);
                $parts[] = 'Voix trouvée : « ' . $voice['name'] . ' ».';
            }
            try {
                $sub = $this->elevenLabs->subscription($key);
                $parts[] = ($voiceId === '' ? 'Clé valide. ' : '') . 'Crédits : '
                    . number_format($sub['used'], 0, ',', ' ') . ' utilisés sur ' . number_format($sub['limit'], 0, ',', ' ')
                    . ', reste ' . number_format(max(0, $sub['limit'] - $sub['used']), 0, ',', ' ') . '.';
            } catch (Throwable $e) {
                if ($voiceId === '') {
                    throw new InvalidArgumentException('ElevenLabs : ' . $e->getMessage());
                }
                $parts[] = 'Crédits illisibles : ' . $e->getMessage() . '.';
            }

            return $this->json($response, ['success' => true, 'message' => implode(' ', $parts), 'voice' => $voice]);
        });
    }

    /**
     * Checks the Mistral key and lists the voices it can use: the French presets and the voices
     * saved in the workspace.
     */
    public function checkVoxtralAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $key = $this->key($request, 'voxtral');
            $all = $this->voxtral->voices($key);

            $voices = [];
            foreach (VoxtralVoice::FRENCH_PRESETS as $preset) {
                $voices[$preset['id']] = $preset + ['type' => 'preset', 'languages' => ['fr']];
            }
            foreach ($all as $voice) {
                $french = $voice['languages'] === [] || array_filter(
                    $voice['languages'],
                    static fn(string $l): bool => str_starts_with($l, 'fr')
                );
                if ($voice['type'] === 'custom' || ($french && !isset($voices[$voice['id']]))) {
                    $voices[$voice['id']] = [
                        'id' => $voice['id'],
                        'name' => $voice['name'] . ($voice['type'] === 'custom' ? ' (voix enregistrée)' : ''),
                        'type' => $voice['type'],
                        'languages' => $voice['languages'],
                    ];
                }
            }
            $custom = count(array_filter($all, static fn(array $v): bool => $v['type'] === 'custom'));

            return $this->json($response, [
                'success' => true,
                'message' => 'Clé Mistral valide. ' . count($voices) . ' voix utilisables en français'
                    . ($custom > 0 ? ', dont ' . $custom . ' enregistrée(s) dans votre espace Mistral' : '') . '.',
                'voices' => array_values($voices),
            ]);
        });
    }

    /**
     * Says a short sentence with a Voxtral voice of the form (not saved yet), to choose a voice.
     * Costs about a hundred characters.
     */
    public function tryVoxtralAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $body = $this->body($request);
            $settings = $this->store->read($station);
            $settings['voxtral']['api_key'] = $this->key($request, 'voxtral');
            $voice = VoxtralVoice::validate($body['voxtral'] ?? [], 'Essai');
            $speech = Settings::voxtralSpeech($settings, $voice, 'Essai', '')
                ?? throw new InvalidArgumentException($voice['mode'] === 'sample'
                    ? 'Choisissez d\'abord le fichier de voix de référence.'
                    : 'Choisissez d\'abord une voix.');
            $text = trim((string)($body['text'] ?? ''));
            $text = $text !== '' ? mb_substr($text, 0, 300)
                : 'Bonjour à toutes et à tous, et bienvenue sur ' . $station->name . ' ! On reste ensemble, '
                    . 'avec toujours plus de bonne musique.';

            $path = $this->jobs->dir((int)$station->id, 'tmp') . '/try-' . bin2hex(random_bytes(6)) . '.mp3';
            try {
                $this->speech->speak($station, $speech, $text, $path);
                $audio = 'data:audio/mpeg;base64,' . base64_encode((string)file_get_contents($path));
            } finally {
                @unlink($path);
            }

            return $this->json($response, [
                'success' => true,
                'message' => 'Essai de la ' . VoxtralVoice::describe($voice) . ' (' . mb_strlen($text) . ' caractères).',
                'audio' => $audio,
            ]);
        });
    }

    /**
     * Says a pronunciation of the dictionary (not saved yet) with a host's voice, in a short sentence.
     * Costs a few dozen characters.
     */
    public function tryPronunciationAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $body = $this->body($request);
            $say = trim((string)preg_replace('/\s+/u', ' ', (string)($body['say'] ?? '')));
            if ($say === '' || mb_strlen($say) > 200 || preg_match('/[\[\]<>]/u', $say)) {
                throw new InvalidArgumentException('Écrivez d\'abord la prononciation à écouter.');
            }
            $settings = $this->store->read($station);
            $host = Settings::findHost($settings, (string)($body['host_id'] ?? ''))
                ?? throw new InvalidArgumentException('Choisissez l\'animateur dont la voix doit lire la prononciation.');
            $speech = Settings::speech($settings, $host)
                ?? throw new InvalidArgumentException('La voix de « ' . $host['name'] . ' » n\'est pas utilisable (voix, compte ou clé manquants).');
            $speech['pronunciations'] = [];
            $this->speech->assertCredits((int)$station->id, $speech);

            $text = 'Écoutez bien : ' . $say . '. Je répète : ' . $say . '.';
            $path = $this->jobs->dir((int)$station->id, 'tmp') . '/say-' . bin2hex(random_bytes(6)) . '.mp3';
            try {
                $this->speech->speak($station, $speech, $text, $path);
                $audio = 'data:audio/mpeg;base64,' . base64_encode((string)file_get_contents($path));
            } finally {
                @unlink($path);
            }

            return $this->json($response, ['success' => true, 'audio' => $audio]);
        });
    }

    /** Credits of the ElevenLabs accounts of the station (?refresh=1 to read them again now). */
    public function creditsAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $station = $request->getStation();
            $force = ($request->getQueryParams()['refresh'] ?? '') === '1';

            return $this->json($response, [
                'credits' => $this->jobs->isWritable()
                    ? $this->credits->all((int)$station->id, $this->store->read($station), $force)
                    : [],
            ]);
        });
    }

    /**
     * Shows the messages that would be sent to DeepSeek for a host and prompt of the form
     * (not saved yet), with example values.
     */
    public function previewAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $body = $this->body($request);
            $settings = Settings::withDefaults($this->store->read($station));
            $settings['system_prompt'] = trim((string)($body['system_prompt'] ?? '')) ?: Settings::DEFAULT_SYSTEM_PROMPT;
            $settings['language'] = trim((string)($body['language'] ?? '')) ?: $settings['language'];

            $hostInput = is_array($body['host'] ?? null) ? $body['host'] : [];
            $hostInput['enabled'] = false; // no completeness check for a preview
            $host = Settings::host($hostInput);
            $index = (int)($body['prompt_index'] ?? 0);
            $prompt = $host['prompts'][$index] ?? $host['prompts'][0]
                ?? throw new InvalidArgumentException('Ce prompt est vide.');

            $now = new DateTimeImmutable('now', $station->getTimezoneObject());
            [$previous, $next] = $this->currentSongs($station);
            $previous = array_filter($previous) ?: ['title' => 'Titre précédent', 'artist' => 'Artiste précédent'];
            $next = array_filter($next) ?: ['title' => 'Titre suivant', 'artist' => 'Artiste suivant'];
            $variables = PromptBuilder::variables($host, $station->name, $settings['language'], $now, $previous, $next);
            $recent = $this->jobs->isWritable() && ($hostInput['id'] ?? '') !== ''
                ? $this->jobs->recentTexts((int)$station->id, (string)$hostInput['id'], (int)$settings['avoid_repeat'])
                : [];

            return $this->json($response, [
                'messages' => PromptBuilder::messages($settings, $host, $prompt, $variables, $recent),
            ]);
        });
    }

    public function libraryAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $station = $request->getStation();
            $settings = $this->store->read($station);
            $hosts = [];
            foreach ($settings['hosts'] as $host) {
                $signature = Library::voiceSignature($settings, $host);
                $config = Library::config($host);
                $entries = $this->jobs->isWritable() ? $this->library->entries((int)$station->id, $host['id']) : [];
                $valid = 0;
                foreach ($entries as &$entry) {
                    $entry['obsolete'] = ($entry['signature'] ?? '') !== $signature;
                    $valid += $entry['obsolete'] ? 0 : 1;
                    unset($entry['signature']);
                }
                unset($entry);
                $hosts[] = [
                    'host_id' => $host['id'],
                    'name' => $host['name'],
                    'config' => $config,
                    'valid' => $valid,
                    'share' => Library::reuseShare($config, $valid),
                    'timeless_prompts' => count(array_filter(
                        $host['prompts'],
                        static fn(array $p): bool => !empty($p['timeless']) && !empty($p['enabled'])
                    )),
                    'entries' => $entries,
                ];
            }

            return $this->json($response, ['hosts' => $hosts]);
        });
    }

    public function libraryAudioAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        $hostId = (string)($params['host_id'] ?? '');
        $id = (string)($params['entry_id'] ?? '');
        if (!Library::isValidId($hostId) || !Library::isValidId($id)) {
            return $response->withStatus(404);
        }
        $path = $this->library->audioPath((int)$request->getStation()->id, $hostId, $id);
        if (!is_file($path)) {
            return $response->withStatus(404);
        }
        $response->getBody()->write((string)file_get_contents($path));

        return $response
            ->withHeader('Content-Type', 'audio/mpeg')
            ->withHeader('Content-Length', (string)filesize($path))
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

    public function libraryDeleteAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response, $params): ResponseInterface {
            $this->verifyCsrf($request);
            $hostId = (string)($params['host_id'] ?? '');
            if (!Library::isValidId($hostId)) {
                throw new InvalidArgumentException('Animateur invalide.');
            }
            $deleted = $this->library->delete((int)$request->getStation()->id, $hostId, (string)($params['entry_id'] ?? ''));

            return $this->json($response, [
                'success' => $deleted,
                'message' => $deleted ? 'Clip supprimé de la bibliothèque.' : 'Ce clip n\'existe plus.',
            ]);
        });
    }

    public function libraryObsoleteAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response, $params): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $settings = $this->store->read($station);
            $host = Settings::findHost($settings, (string)($params['host_id'] ?? ''))
                ?? throw new InvalidArgumentException('Animateur introuvable.');
            $count = $this->library->deleteObsolete((int)$station->id, $host['id'], Library::voiceSignature($settings, $host));

            return $this->json($response, [
                'success' => true,
                'message' => $count . ' clip(s) enregistré(s) avec une ancienne voix supprimé(s).',
            ]);
        });
    }

    /** Generates a chronicle now, in the background (follow it in the history). */
    public function chronicleRunAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response, $params): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $chronicle = $this->findChronicle($this->store->read($station), (string)($params['chronicle_id'] ?? ''));
            foreach ($this->jobs->list((int)$station->id, 50) as $job) {
                if (($job['chronicle_id'] ?? '') === $chronicle['id'] && in_array($job['status'] ?? '', ['pending', 'running'], true)) {
                    throw new InvalidArgumentException('Cette chronique est déjà en cours de génération.');
                }
            }
            $job = $this->chronicles->queue($station, $chronicle, 'manual');
            $this->launcher->start((int)$station->id, (string)$job['id'], 0);

            return $this->json($response, [
                'success' => true,
                'message' => 'Génération de « ' . $chronicle['name'] . ' » lancée. Suivez-la dans l\'onglet Historique '
                    . '(une à deux minutes selon la longueur).',
                'job' => $this->jobForDisplay($job),
            ]);
        });
    }

    /** Reads the sources of a chronicle of the form (not saved yet) and shows what was found. */
    public function chronicleSourcesAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $station = $request->getStation();
            $input = $this->body($request)['chronicle'] ?? [];
            $input = is_array($input) ? $input : [];
            $input['enabled'] = false; // no completeness check for a test
            $input['name'] = trim((string)($input['name'] ?? '')) ?: 'Test';
            $chronicle = ChronicleSettings::validate($input, [], []);
            if ($chronicle['sources'] === []) {
                throw new InvalidArgumentException('Ajoutez d\'abord une source.');
            }
            @set_time_limit(180);
            $now = new DateTimeImmutable('now', $station->getTimezoneObject());
            $results = array_map(static fn(array $s): array => [
                'label' => $s['label'],
                'url' => $s['url'],
                'ok' => $s['ok'],
                'kind' => $s['kind'],
                'items' => $s['items'],
                'chars' => mb_strlen($s['text']),
                'excerpt' => mb_substr($s['text'], 0, 1500),
                'error' => $s['error'],
            ], $this->sources->readAll($chronicle, $now));

            return $this->json($response, ['results' => $results]);
        });
    }

    /** Locates a place for a weather source. */
    public function geocodeAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $this->verifyCsrf($request);
            $place = trim((string)($this->body($request)['location'] ?? ''));
            if ($place === '') {
                throw new InvalidArgumentException('Indiquez une ville.');
            }
            try {
                $found = $this->weather->geocode($place);
            } catch (Throwable $e) {
                throw new InvalidArgumentException($e->getMessage());
            }

            return $this->json($response, ['place' => $found]);
        });
    }

    /** Media files of the station matching a search (opening/closing jingles). */
    public function mediaSearchAction(ServerRequest $request, Response $response, array $params): ResponseInterface
    {
        return $this->guard($response, function () use ($request, $response): ResponseInterface {
            $station = $request->getStation();
            $query = trim((string)($request->getQueryParams()['q'] ?? ''));
            $rows = $this->em->createQuery(
                <<<'DQL'
                    SELECT sm.path, sm.title, sm.artist, sm.length FROM App\Entity\StationMedia sm
                    WHERE sm.storage_location = :storage AND (sm.path LIKE :q OR sm.title LIKE :q OR sm.artist LIKE :q)
                    ORDER BY sm.path ASC
                DQL
            )->setParameter('storage', $station->media_storage_location)
                ->setParameter('q', '%' . addcslashes($query, '%_') . '%')
                ->setMaxResults(40)
                ->getArrayResult();

            return $this->json($response, ['files' => array_map(static fn(array $r): array => [
                'path' => $r['path'],
                'label' => trim(($r['artist'] ? $r['artist'] . ' – ' : '') . ($r['title'] ?? '')) ?: basename((string)$r['path']),
                'length' => round((float)$r['length'], 1),
            ], $rows)]);
        });
    }

    // --- helpers --------------------------------------------------------------------------------

    private function status(Station $station): array
    {
        $settings = $this->store->read($station);
        $now = new DateTimeImmutable('now', $station->getTimezoneObject());
        $writable = $this->jobs->isWritable();
        $onAir = Planner::onAir($settings, $now);

        return [
            'now' => $now->format(DATE_ATOM),
            'data_writable' => $writable,
            'data_dir' => $this->jobs->root(),
            'ffmpeg' => Shell::which('ffmpeg') !== null,
            'autodj' => $station->supportsAutoDjQueue(),
            'queue_length' => max(2, (int)$station->backend_config->autodj_queue_length),
            'ready' => Settings::isReady($settings),
            'today' => $writable ? $this->jobs->countToday((int)$station->id, $now) : 0,
            'today_reused' => $writable ? $this->jobs->todayStats((int)$station->id, $now)['reused'] : 0,
            'credits' => $writable ? $this->credits->all((int)$station->id, $settings) : [],
            'economy' => $writable ? $this->economy->state((int)$station->id, $settings) : null,
            'voxtral_usage' => $writable && ($settings['voxtral']['api_key'] ?? '') !== ''
                ? $this->speech->voxtralUsage((int)$station->id)
                : null,
            'on_air' => $onAir !== null ? [
                'host' => $onAir['host']['name'],
                'start' => $onAir['slot']['start'],
                'end' => $onAir['slot']['end'],
            ] : null,
        ];
    }

    private function findChronicle(array $settings, string $id): array
    {
        foreach ($settings['chronicles'] as $chronicle) {
            if ($chronicle['id'] === $id) {
                return $chronicle;
            }
        }
        throw new InvalidArgumentException('Chronique introuvable : enregistrez d\'abord vos réglages.');
    }

    /** Last file in the media library for each chronicle. */
    private function chronicleFiles(Station $station): array
    {
        $out = [];
        if (!$this->jobs->isWritable()) {
            return $out;
        }
        foreach ($this->store->read($station)['chronicles'] as $chronicle) {
            try {
                $files = $this->mediaLibrary->registry($station, $chronicle['id']);
            } catch (Throwable) {
                $files = [];
            }
            usort($files, static fn(array $a, array $b): int => (int)$b['created_at'] <=> (int)$a['created_at']);
            $out[$chronicle['id']] = ['count' => count($files), 'latest' => $files[0] ?? null];
        }

        return $out;
    }

    private function jobForDisplay(array $job): array
    {
        $path = (string)($job['path'] ?? '');
        unset($job['path']);
        $job['has_clip'] = $path !== '' && is_file($path);
        if (is_array($job['bed'] ?? null)) {
            unset($job['bed']['path']);
        }

        return $job;
    }

    /**
     * Song on air now and next song of the queue (for tests and previews).
     *
     * @return array{0: array, 1: array}
     */
    private function currentSongs(Station $station): array
    {
        $previous = [];
        $current = $station->current_song;
        if ($current !== null) {
            $previous = ['title' => $current->title, 'artist' => $current->artist];
        }
        $next = $this->em->createQuery(
            <<<'DQL'
                SELECT sq.title, sq.artist FROM App\Entity\StationQueue sq
                WHERE sq.station = :station AND sq.is_played = 0 AND sq.autodj_custom_uri IS NULL
                ORDER BY sq.timestamp_cued ASC
            DQL
        )->setParameter('station', $station)->setMaxResults(1)->getOneOrNullResult();

        return [$previous, is_array($next) ? ['title' => $next['title'], 'artist' => $next['artist']] : []];
    }

    private function playlists(Station $station): array
    {
        $playlists = $this->em->getRepository(StationPlaylist::class)->findBy(['station' => $station], ['name' => 'ASC']);
        $rows = [];
        foreach ($playlists as $playlist) {
            /** @var StationPlaylist $playlist */
            if ($playlist->source !== PlaylistSources::Songs) {
                continue;
            }
            $rows[] = [
                'id' => $playlist->id,
                'name' => $playlist->name,
                'enabled' => $playlist->is_enabled,
                'advanced' => $playlist->type === PlaylistTypes::Advanced,
            ];
        }

        return $rows;
    }

    private function checkPlaylist(Station $station, ?int $playlistId): void
    {
        if ($playlistId === null) {
            return;
        }
        $playlist = $this->em->find(StationPlaylist::class, $playlistId);
        if (!$playlist instanceof StationPlaylist || $playlist->station->id !== $station->id) {
            throw new InvalidArgumentException('Playlist du fond musical introuvable pour cette station.');
        }
        if ($playlist->source !== PlaylistSources::Songs) {
            throw new InvalidArgumentException('La playlist « ' . $playlist->name . ' » ne contient pas de fichiers.');
        }
    }

    /** ElevenLabs key typed in the form, or the saved key of the account if the field shows the mask. */
    private function accountKey(array $settings, array $body): string
    {
        $typed = trim((string)($body['api_key'] ?? ''));
        if ($typed !== '' && $typed !== Settings::MASK) {
            return $typed;
        }
        $account = Settings::findAccount($settings, (string)($body['account_id'] ?? ''))
            ?? ($settings['elevenlabs']['accounts'][0] ?? null);
        if ($account === null || $account['api_key'] === '') {
            throw new InvalidArgumentException('Saisissez d\'abord la clé API du compte ElevenLabs (et enregistrez).');
        }

        return (string)$account['api_key'];
    }

    /** API key typed in the form, or the saved one if the field still shows the mask. */
    private function key(ServerRequest $request, string $service): string
    {
        $typed = trim((string)($this->body($request)['api_key'] ?? ''));
        if ($typed !== '' && $typed !== Settings::MASK) {
            return $typed;
        }
        $saved = $this->store->read($request->getStation())[$service]['api_key'];
        if ($saved === '') {
            throw new InvalidArgumentException(match ($service) {
                'voxtral' => 'Saisissez d\'abord la clé API Mistral (onglet « Services IA »).',
                'bxinfo' => 'Saisissez d\'abord le jeton BX Info (créé dans BX Info, Paramètres › Accès AzuraCast).',
                default => 'Saisissez d\'abord la clé API.',
            });
        }

        return $saved;
    }

    private function verifyCsrf(ServerRequest $request): void
    {
        try {
            $request->getCsrf()->verify($request->getHeaderLine('X-CSRF-Token'), self::CSRF_NAMESPACE);
        } catch (Throwable) {
            throw new InvalidArgumentException('Session expirée : rechargez la page puis recommencez.');
        }
    }

    private function body(ServerRequest $request): array
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = json_decode((string)$request->getBody(), true);
        }

        return is_array($body) ? $body : [];
    }

    private function json(Response $response, array $data, int $status = 200): ResponseInterface
    {
        return $response->withHeader('Cache-Control', 'no-store')->withJson($data, $status);
    }

    /**
     * @param callable(): ResponseInterface $action
     */
    private function guard(Response $response, callable $action): ResponseInterface
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            return $this->json($response, ['success' => false, 'message' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            return $this->json($response, ['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
