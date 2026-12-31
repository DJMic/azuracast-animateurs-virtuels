<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Service;

use InvalidArgumentException;
use RuntimeException;

/**
 * BX Info (local news written and validated by the newsroom): read-only access to the validated text
 * of each chronicle. BX Info never sends anything: the plugin asks every minute, with the token
 * created in BX Info (Paramètres › Accès AzuraCast).
 */
final class BxInfo
{
    /** Chronicles offered by BX Info (id => name), the ones listed in the chronicle form. */
    public const array CHRONICLES = [
        'infotrafic' => 'Infotrafic',
        'flash' => 'Flash info',
        'journal' => 'Journal',
        'meteo' => 'Météo',
        'agenda' => 'Agenda',
    ];

    /** Address typed by the user: https (http only for a local address), without path. Pure, tested. */
    public static function url(mixed $value): string
    {
        $url = rtrim(trim((string)$value), '/');
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');
        if ($host === '' || !in_array($scheme, ['https', 'http'], true) || isset($parts['user']) || isset($parts['query'])
            || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true) || strlen($url) > 200) {
            throw new InvalidArgumentException('Adresse BX Info invalide (exemple : https://bxinfo.exemple.be).');
        }
        if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1'], true) && !str_ends_with($host, '.local')) {
            throw new InvalidArgumentException('L\'adresse BX Info doit commencer par https:// (le jeton ne doit pas circuler en clair).');
        }

        return $scheme . '://' . strtolower($host) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    }

    public static function isConfigured(array $settings): bool
    {
        return ($settings['bxinfo']['url'] ?? '') !== '' && ($settings['bxinfo']['api_key'] ?? '') !== '';
    }

    /**
     * Validated text still valid for a BX Info chronicle, or null if there is none right now.
     *
     * @return array{id: string, revision: int, titre: string, texte: string, valide_par: string, valide_le: int, expire_le: int}|null
     */
    public function current(array $settings, string $chronicle): ?array
    {
        if (!isset(self::CHRONICLES[$chronicle])) {
            throw new RuntimeException('Chronique BX Info inconnue : ' . $chronicle . '.');
        }

        return self::parseText($this->get($settings['bxinfo'] ?? [], '/api/diffusion/' . $chronicle));
    }

    /** Checks the address and the token; returns the chronicles BX Info knows. */
    public function check(string $url, string $token): array
    {
        $data = $this->get(['url' => $url, 'api_key' => $token], '/api/diffusion');
        if (($data['service'] ?? '') !== 'bxinfo' || !is_array($data['chroniques'] ?? null)) {
            throw new RuntimeException('Cette adresse ne répond pas comme BX Info.');
        }

        return [
            'version' => (string)($data['version'] ?? ''),
            'chronicles' => array_values(array_map(static fn(array $c): array => [
                'id' => (string)($c['id'] ?? ''),
                'name' => (string)($c['nom'] ?? ''),
                'enabled' => !empty($c['actif']),
            ], array_filter($data['chroniques'], 'is_array'))),
        ];
    }

    /**
     * Reads the answer of /api/diffusion/{chronicle}. Pure, tested.
     */
    public static function parseText(array $data): ?array
    {
        $t = $data['texte'] ?? null;
        if ($t === null) {
            return null;
        }
        if (!is_array($t)) {
            throw new RuntimeException('Réponse BX Info illisible.');
        }
        $id = (string)($t['id'] ?? '');
        $text = trim((string)($t['texte'] ?? ''));
        $validated = strtotime((string)($t['valideLe'] ?? ''));
        $expires = strtotime((string)($t['expireLe'] ?? ''));
        if (!preg_match('/^[0-9a-f-]{36}$/', $id) || !is_int($t['revision'] ?? null) || $text === ''
            || $validated === false || $expires === false) {
            throw new RuntimeException('Réponse BX Info illisible.');
        }

        return [
            'id' => $id,
            'revision' => $t['revision'],
            'titre' => mb_substr(trim((string)($t['titre'] ?? '')), 0, 200),
            'texte' => mb_substr($text, 0, 9000),
            'valide_par' => mb_substr(trim((string)($t['validePar'] ?? '')), 0, 80),
            'valide_le' => $validated,
            'expire_le' => $expires,
        ];
    }

    /** Key of a text version: a new key = a new audio to produce. */
    public static function key(array $text): string
    {
        return $text['id'] . ':' . $text['revision'];
    }

    private function get(array $config, string $path): array
    {
        $url = (string)($config['url'] ?? '');
        $token = (string)($config['api_key'] ?? '');
        if ($url === '' || $token === '') {
            throw new RuntimeException('Renseignez l\'adresse et le jeton BX Info (onglet « Services IA »).');
        }
        $response = Http::request('GET', $url . $path, [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ], null, 10, false, 1_000_000);
        $data = json_decode($response['body'], true);
        if ($response['status'] === 401) {
            throw new RuntimeException('BX Info refuse le jeton : '
                . (is_array($data) && is_string($data['erreur'] ?? null) ? $data['erreur'] : 'jeton invalide ou révoqué.'));
        }
        if ($response['status'] !== 200 || !is_array($data)) {
            throw new RuntimeException('BX Info ne répond pas correctement (HTTP ' . $response['status'] . ').');
        }

        return $data;
    }
}
