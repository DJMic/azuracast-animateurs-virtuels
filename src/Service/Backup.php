<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Service;

use InvalidArgumentException;

/**
 * Export and import of a station's configuration (pure functions, tested by tests/run.php).
 *
 * Saved: hosts (voice, prompts, slots), chronicles (sources, text, voice, schedule), writing
 * settings and service settings. Never saved: API keys, music bed and sound settings, playlists,
 * library, history.
 *
 * Import adds or replaces the chosen hosts and chronicles; what belongs to the station (music bed,
 * playlists, library settings, ElevenLabs account) is kept when an item is replaced.
 */
final class Backup
{
    public const string FORMAT = 'azuracast-animateurs-virtuels';
    public const int VERSION = 1;

    /** Host fields specific to the station: not exported, kept when a host is replaced. */
    private const array HOST_STATION_FIELDS = ['bed_playlist_id', 'library', 'account_id'];

    /** Chronicle fields specific to the station (music bed, jingles, publication playlist, account). */
    private const array CHRONICLE_STATION_FIELDS = [
        'bed_media', 'bed_media_length', 'sound', 'intro_media', 'outro_media', 'playlist_id', 'account_id',
    ];

    private const array WRITING_FIELDS = ['language', 'system_prompt', 'radio_style', 'avoid_repeat', 'limits', 'economy', 'pronunciations', 'belgian_french'];

    public static function export(array $settings, string $stationName, string $pluginVersion, int $now): array
    {
        $accounts = array_column($settings['elevenlabs']['accounts'] ?? [], 'name', 'id');
        $strip = static function (array $item, array $fields) use ($accounts): array {
            $item['account_name'] = (string)($accounts[$item['account_id'] ?? ''] ?? '');
            foreach ($fields as $field) {
                unset($item[$field]);
            }

            return $item;
        };

        $writing = [];
        foreach (self::WRITING_FIELDS as $field) {
            $writing[$field] = $settings[$field];
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'plugin_version' => $pluginVersion,
            'exported_at' => date(DATE_ATOM, $now),
            'station' => $stationName,
            'writing' => $writing,
            'services' => [
                'deepseek' => [
                    'model' => $settings['deepseek']['model'],
                    'temperature' => $settings['deepseek']['temperature'],
                    'max_tokens' => $settings['deepseek']['max_tokens'],
                    'thinking' => $settings['deepseek']['thinking'],
                ],
                'elevenlabs' => [
                    'model_id' => $settings['elevenlabs']['model_id'],
                    'language_code' => $settings['elevenlabs']['language_code'],
                    'low_credits' => $settings['elevenlabs']['low_credits'],
                ],
                'voxtral' => ['model' => $settings['voxtral']['model']],
            ],
            'hosts' => array_map(static fn(array $h): array => $strip($h, self::HOST_STATION_FIELDS), $settings['hosts']),
            'chronicles' => array_map(
                static fn(array $c): array => $strip($c, self::CHRONICLE_STATION_FIELDS),
                $settings['chronicles']
            ),
        ];
    }

    /** File name proposed for the export, e.g. animateurs-virtuels-Ma-Radio-2026-12-19.json. */
    public static function fileName(string $stationName, int $now): string
    {
        $slug = trim((string)preg_replace('/-+/', '-', ChronicleSettings::slug($stationName, '-')), '-');

        return 'animateurs-virtuels-' . ($slug !== '' ? $slug . '-' : '') . date('Y-m-d', $now) . '.json';
    }

    /** Checks that $data is a backup of this plugin and returns it with its lists normalized. */
    public static function parse(mixed $data): array
    {
        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT) {
            throw new InvalidArgumentException('Ce fichier n\'est pas une sauvegarde des animateurs virtuels.');
        }
        if (!is_int($data['version'] ?? null) || $data['version'] < 1 || $data['version'] > self::VERSION) {
            throw new InvalidArgumentException(
                'Cette sauvegarde vient d\'une version plus récente du plugin : mettez d\'abord le plugin à jour.'
            );
        }
        foreach (['hosts', 'chronicles'] as $list) {
            $items = $data[$list] ?? [];
            if (!is_array($items) || !array_is_list($items)) {
                throw new InvalidArgumentException('Sauvegarde endommagée (« ' . $list . ' »).');
            }
            foreach ($items as $item) {
                if (!is_array($item) || trim((string)($item['name'] ?? '')) === '') {
                    throw new InvalidArgumentException('Sauvegarde endommagée : élément sans nom dans « ' . $list . ' ».');
                }
            }
            $data[$list] = $items;
        }
        $data['writing'] = is_array($data['writing'] ?? null) ? $data['writing'] : [];
        $data['services'] = is_array($data['services'] ?? null) ? $data['services'] : [];

        return $data;
    }

    /**
     * What an import would do, for the confirmation screen: each host and chronicle with the item of
     * the station it matches (same id, otherwise same name) and the warnings for this station.
     *
     * @param callable(string): bool $mediaExists whether a file exists in the station's media
     */
    public static function preview(array $backup, array $current, callable $mediaExists): array
    {
        $hosts = [];
        foreach ($backup['hosts'] as $index => $host) {
            $match = self::match($current['hosts'], $host);
            $hosts[] = [
                'index' => $index,
                'name' => (string)$host['name'],
                'enabled' => !empty($host['enabled']),
                'provider' => ($host['provider'] ?? 'elevenlabs') === 'voxtral' ? 'voxtral' : 'elevenlabs',
                'prompts' => count(is_array($host['prompts'] ?? null) ? $host['prompts'] : []),
                'slots' => count(is_array($host['slots'] ?? null) ? $host['slots'] : []),
                'match' => $match === null ? null : ['id' => $match['id'], 'name' => $match['name']],
                'warnings' => self::voiceWarnings($host, $current, $mediaExists),
            ];
        }

        $backupHosts = array_column($backup['hosts'], 'name', 'id');
        $chronicles = [];
        foreach ($backup['chronicles'] as $index => $chronicle) {
            $match = self::match($current['chronicles'], $chronicle);
            $own = ($chronicle['voice_mode'] ?? 'host') !== 'host';
            $chronicles[] = [
                'index' => $index,
                'name' => (string)$chronicle['name'],
                'enabled' => !empty($chronicle['enabled']),
                'voice' => $own
                    ? 'voix propre (' . (($chronicle['provider'] ?? '') === 'voxtral' ? 'Voxtral' : 'ElevenLabs') . ')'
                    : 'voix de « ' . ($backupHosts[$chronicle['host_id'] ?? ''] ?? '?') . ' »',
                'host_index' => $own ? null : array_search($chronicle['host_id'] ?? null, array_column($backup['hosts'], 'id'), true),
                'sources' => count(is_array($chronicle['sources'] ?? null) ? $chronicle['sources'] : []),
                'match' => $match === null ? null : ['id' => $match['id'], 'name' => $match['name']],
                'warnings' => $own ? self::voiceWarnings($chronicle, $current, $mediaExists) : [],
            ];
        }

        return [
            'station' => (string)($backup['station'] ?? ''),
            'exported_at' => (string)($backup['exported_at'] ?? ''),
            'plugin_version' => (string)($backup['plugin_version'] ?? ''),
            'has_writing' => $backup['writing'] !== [],
            'has_services' => $backup['services'] !== [],
            'hosts' => $hosts,
            'chronicles' => $chronicles,
        ];
    }

    /**
     * Settings to save after the import (to pass to Settings::fromInput(), which checks them) and
     * what was done.
     *
     * @param array $current   current settings, as Settings::forDisplay() returns them (keys masked)
     * @param array $selection ['hosts' => [['index' => 0, 'action' => 'add'|'replace']],
     *                         'chronicles' => [...], 'writing' => bool, 'services' => bool]
     *
     * @return array{input: array, report: string[]}
     */
    public static function apply(array $backup, array $current, array $selection): array
    {
        $input = $current;
        $report = [];
        $accountIds = array_column($input['elevenlabs']['accounts'], 'id', 'name');
        $hasAccounts = $input['elevenlabs']['accounts'] !== [];
        $hasVoxtral = ($input['voxtral']['api_key'] ?? '') !== '';

        if (!empty($selection['writing']) && $backup['writing'] !== []) {
            foreach (self::WRITING_FIELDS as $field) {
                if (array_key_exists($field, $backup['writing'])) {
                    $input[$field] = $backup['writing'][$field];
                }
            }
            $report[] = 'Consignes générales et réglages d\'écriture importés.';
        }
        if (!empty($selection['services']) && $backup['services'] !== []) {
            foreach (['deepseek', 'elevenlabs', 'voxtral'] as $service) {
                foreach (is_array($backup['services'][$service] ?? null) ? $backup['services'][$service] : [] as $key => $value) {
                    if ($key !== 'api_key' && $key !== 'accounts' && array_key_exists($key, $input[$service])) {
                        $input[$service][$key] = $value;
                    }
                }
            }
            $report[] = 'Réglages des services importés (modèles ; les clés API ne changent pas).';
        }

        // Hosts. $hostIds: id in the backup => id on the station after the import.
        $hostIds = [];
        foreach (self::chosen($selection['hosts'] ?? [], $backup['hosts']) as [$index, $action]) {
            $host = $backup['hosts'][$index];
            $account = $accountIds[$host['account_name'] ?? ''] ?? null;
            $target = $action === 'replace' ? self::match($input['hosts'], $host) : null;
            unset($host['account_name']);

            if ($target !== null) {
                foreach (self::HOST_STATION_FIELDS as $field) {
                    $host[$field] = $target[$field] ?? null;
                }
                $host['id'] = $target['id'];
                $host['account_id'] = $account ?? $target['account_id'];
                $position = array_search($target['id'], array_column($input['hosts'], 'id'), true);
                $verb = 'remplacé';
            } else {
                $host['id'] = Settings::uid('');
                $host['name'] = self::uniqueName((string)$host['name'], array_column($input['hosts'], 'name'));
                $host['bed_playlist_id'] = null;
                $host['library'] = Library::DEFAULTS;
                $host['account_id'] = $account ?? '';
                $position = null;
                $verb = 'ajouté';
            }
            $disabled = self::disableIfNoService($host, $hasAccounts, $hasVoxtral);
            if ($position === null || $position === false) {
                $input['hosts'][] = $host;
            } else {
                $input['hosts'][$position] = $host;
            }
            $hostIds[(string)($backup['hosts'][$index]['id'] ?? '')] = $host['id'];
            $report[] = 'Animateur « ' . $host['name'] . ' » ' . $verb . ($disabled !== '' ? ' (désactivé : ' . $disabled . ')' : '') . '.';
        }

        // Chronicles.
        $backupHostNames = array_column($backup['hosts'], 'name', 'id');
        foreach (self::chosen($selection['chronicles'] ?? [], $backup['chronicles']) as [$index, $action]) {
            $chronicle = $backup['chronicles'][$index];
            $account = $accountIds[$chronicle['account_name'] ?? ''] ?? null;
            $target = $action === 'replace' ? self::match($input['chronicles'], $chronicle) : null;
            unset($chronicle['account_name']);

            if ($target !== null) {
                foreach (self::CHRONICLE_STATION_FIELDS as $field) {
                    $chronicle[$field] = $target[$field] ?? ChronicleSettings::defaults()[$field];
                }
                $chronicle['id'] = $target['id'];
                $chronicle['account_id'] = $account ?? $target['account_id'];
                $position = array_search($target['id'], array_column($input['chronicles'], 'id'), true);
                $verb = 'remplacée';
            } else {
                foreach (self::CHRONICLE_STATION_FIELDS as $field) {
                    $chronicle[$field] = ChronicleSettings::defaults()[$field];
                }
                $chronicle['id'] = Settings::uid('');
                $chronicle['name'] = self::uniqueName((string)$chronicle['name'], array_column($input['chronicles'], 'name'));
                $chronicle['account_id'] = $account ?? '';
                $position = null;
                $verb = 'ajoutée';
            }

            $disabled = '';
            if (($chronicle['voice_mode'] ?? 'host') === 'host') {
                // The host it uses: imported with it, already on the station (same id or same name), or none.
                $backupHostId = (string)($chronicle['host_id'] ?? '');
                $hostId = $hostIds[$backupHostId] ?? null;
                if ($hostId === null && in_array($backupHostId, array_column($input['hosts'], 'id'), true)) {
                    $hostId = $backupHostId;
                }
                if ($hostId === null) {
                    $sameName = self::match($input['hosts'], ['id' => '', 'name' => (string)($backupHostNames[$backupHostId] ?? '')]);
                    $hostId = $sameName['id'] ?? null;
                }
                $chronicle['host_id'] = $hostId ?? '';
                if ($hostId === null && !empty($chronicle['enabled'])) {
                    $chronicle['enabled'] = false;
                    $disabled = 'animateur « ' . ($backupHostNames[$backupHostId] ?? '?') . ' » absent, choisissez sa voix';
                }
            } else {
                $disabled = self::disableIfNoService($chronicle, $hasAccounts, $hasVoxtral);
            }
            if (ChronicleSettings::isBxInfo($chronicle) && !BxInfo::isConfigured($input) && !empty($chronicle['enabled'])) {
                $chronicle['enabled'] = false;
                $disabled .= ($disabled !== '' ? ', ' : '') . 'adresse et jeton BX Info absents sur cette station';
            }
            if ($position === null || $position === false) {
                $input['chronicles'][] = $chronicle;
            } else {
                $input['chronicles'][$position] = $chronicle;
            }
            $report[] = 'Chronique « ' . $chronicle['name'] . ' » ' . $verb
                . ($disabled !== '' ? ' (désactivée : ' . $disabled . ')' : '')
                . ($target === null ? ' : choisissez sa playlist et son fond musical.' : '.');
        }

        if ($report === []) {
            throw new InvalidArgumentException('Rien n\'est sélectionné : cochez au moins un élément à importer.');
        }

        return ['input' => $input, 'report' => $report];
    }

    /** Item of $items with the same id as $item, otherwise the same name (case and spaces ignored). */
    private static function match(array $items, array $item): ?array
    {
        $id = (string)($item['id'] ?? '');
        foreach ($items as $candidate) {
            if ($id !== '' && ($candidate['id'] ?? '') === $id) {
                return $candidate;
            }
        }
        $name = mb_strtolower(trim((string)($item['name'] ?? '')));
        foreach ($items as $candidate) {
            if ($name !== '' && mb_strtolower(trim((string)($candidate['name'] ?? ''))) === $name) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return array<int, array{0: int, 1: string}> valid choices, each item once */
    private static function chosen(mixed $choices, array $items): array
    {
        $out = [];
        foreach (is_array($choices) ? $choices : [] as $choice) {
            $index = is_array($choice) && is_int($choice['index'] ?? null) ? $choice['index'] : -1;
            if (isset($items[$index]) && !isset($out[$index])) {
                $out[$index] = [$index, ($choice['action'] ?? '') === 'replace' ? 'replace' : 'add'];
            }
        }

        return array_values($out);
    }

    /** "Name", or "Name (importé)", "Name (importé 2)"… if taken. */
    private static function uniqueName(string $name, array $taken): string
    {
        $taken = array_map(static fn(string $n): string => mb_strtolower(trim($n)), $taken);
        $candidate = $name;
        for ($i = 1; in_array(mb_strtolower(trim($candidate)), $taken, true); $i++) {
            $candidate = $name . ' (importé' . ($i > 1 ? ' ' . $i : '') . ')';
        }

        return $candidate;
    }

    /** Disables a host or chronicle whose voice service is not set up here; returns why ('' if not). */
    private static function disableIfNoService(array &$item, bool $hasAccounts, bool $hasVoxtral): string
    {
        $voxtral = ($item['provider'] ?? 'elevenlabs') === 'voxtral';
        if ($voxtral ? $hasVoxtral : $hasAccounts) {
            return '';
        }
        $wasEnabled = !empty($item['enabled']);
        $item['enabled'] = false;
        if (!$wasEnabled) {
            return '';
        }

        return $voxtral ? 'pas de clé Mistral sur cette station' : 'pas de compte ElevenLabs sur cette station';
    }

    /** Warnings about the voice of a host or a chronicle with its own voice, on this station. */
    private static function voiceWarnings(array $item, array $current, callable $mediaExists): array
    {
        $warnings = [];
        if (($item['provider'] ?? 'elevenlabs') === 'voxtral') {
            if (($current['voxtral']['api_key'] ?? '') === '') {
                $warnings[] = 'Pas de clé Mistral sur cette station : importé désactivé.';
            }
            $voice = is_array($item['voxtral'] ?? null) ? $item['voxtral'] : [];
            $media = (string)($voice['sample_media'] ?? '');
            if (($voice['mode'] ?? 'id') === 'sample' && $media !== '' && !$mediaExists($media)) {
                $warnings[] = 'Voix de référence introuvable dans les médias de cette station : ' . $media . '.';
            }

            return $warnings;
        }

        $accounts = $current['elevenlabs']['accounts'] ?? [];
        $name = (string)($item['account_name'] ?? '');
        if ($accounts === []) {
            $warnings[] = 'Pas de compte ElevenLabs sur cette station : importé désactivé.';
        } elseif ($name !== '' && !in_array($name, array_column($accounts, 'name'), true)) {
            $warnings[] = 'Compte ElevenLabs « ' . $name . ' » absent : le premier compte de la station sera utilisé.';
        }

        return $warnings;
    }
}
