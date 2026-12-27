<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Service;

use App\Doctrine\ReloadableEntityManagerInterface;
use App\Entity\Station;
use DateTimeInterface;
use Throwable;

/**
 * Economy mode: no new intervention while nobody really listens (no DeepSeek or voice call).
 *
 * Real listeners are AzuraCast's connected listeners minus robots (flagged by AzuraCast or
 * recognised by their user agent), internal addresses, the addresses and agents listed in the
 * settings, and connections shorter than a few seconds. After the last real listener leaves,
 * interventions go on for a grace period. During the pause, songs are still counted: the first
 * intervention due comes as soon as someone listens again.
 *
 * Chronicles are not concerned (they are published in the media and may be aired later).
 */
final class Economy
{
    /** User agents of robots, monitoring tools and stream recorders. */
    public const array BOT_PATTERNS = [
        'bot', 'crawler', 'spider', 'curl', 'wget', 'python', 'ffmpeg', 'lavf', 'monitor', 'uptime',
        'probe', 'headless', 'scrapy', 'axios', 'node-fetch', 'go-http-client', 'java/', 'libwww',
        'okhttp', 'liquidsoap', 'icecast',
    ];

    public function __construct(
        private readonly ReloadableEntityManagerInterface $em,
        private readonly Jobs $jobs
    ) {
    }

    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'min_listeners' => 1,
            'min_seconds' => 15,
            'grace_minutes' => 5,
            'ignore_ips' => '',
            'ignore_agents' => '',
        ];
    }

    public static function validate(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $list = static function (mixed $value, int $max): string {
            $items = preg_split('/[\s,;]+/', trim((string)$value)) ?: [];
            $items = array_values(array_unique(array_filter(array_map('trim', $items), static fn(string $i): bool => $i !== '')));

            return mb_substr(implode(', ', $items), 0, $max);
        };
        $int = static fn(mixed $v, int $default, int $min, int $max): int => max($min, min($max, is_numeric($v) ? (int)$v : $default));

        return [
            'enabled' => filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'min_listeners' => $int($in['min_listeners'] ?? 1, 1, 1, 100),
            'min_seconds' => $int($in['min_seconds'] ?? 15, 15, 0, 600),
            'grace_minutes' => $int($in['grace_minutes'] ?? 5, 5, 0, 120),
            'ignore_ips' => $list($in['ignore_ips'] ?? '', 1000),
            'ignore_agents' => $list($in['ignore_agents'] ?? '', 1000),
        ];
    }

    /**
     * Whether a connected listener counts as a real listener. Pure function, tested.
     *
     * @param array{ip: string, agent: string, start: int, is_bot?: bool} $listener
     */
    public static function isHuman(array $listener, array $config, int $now): bool
    {
        $ip = trim($listener['ip']);
        $agent = mb_strtolower(trim($listener['agent']));
        if (!empty($listener['is_bot']) || $agent === '') {
            return false;
        }
        // Local network, loopback, Docker: the server itself, a relay, a monitoring tool.
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        foreach (self::items($config['ignore_ips'] ?? '') as $ignored) {
            if ($ip !== '' && ($ip === $ignored || (str_ends_with($ignored, '.') || str_ends_with($ignored, ':')) && str_starts_with($ip, $ignored))) {
                return false;
            }
        }
        foreach ([...self::BOT_PATTERNS, ...array_map('mb_strtolower', self::items($config['ignore_agents'] ?? ''))] as $pattern) {
            if ($pattern !== '' && str_contains($agent, $pattern)) {
                return false;
            }
        }

        return $now - $listener['start'] >= (int)($config['min_seconds'] ?? 15);
    }

    /**
     * Pause or not, from the number of real listeners and the previous state. Pure function, tested.
     *
     * @return array{0: bool, 1: array} paused, new state
     */
    public static function decide(int $humans, array $state, array $config, int $now): array
    {
        $lastHuman = (int)($state['last_human_at'] ?? 0);
        if ($humans >= (int)($config['min_listeners'] ?? 1)) {
            $lastHuman = $now;
            $paused = false;
        } else {
            $paused = $lastHuman === 0 || $now - $lastHuman >= (int)($config['grace_minutes'] ?? 5) * 60;
        }
        $wasPaused = !empty($state['paused']);

        return [$paused, [
            'paused' => $paused,
            'since' => $paused === $wasPaused ? (int)($state['since'] ?? $now) : $now,
            'humans' => $humans,
            'last_human_at' => $lastHuman,
            'checked_at' => $now,
        ]];
    }

    /**
     * Checks the station's listeners now and records the result. Whatever goes wrong, the answer is
     * "not paused": an error must never silence the hosts.
     *
     * @return bool whether interventions are paused
     */
    public function paused(Station $station, array $settings): bool
    {
        $config = $settings['economy'] ?? self::defaults();
        if (empty($config['enabled'])) {
            return false;
        }
        try {
            $now = time();
            $humans = 0;
            foreach ($this->listeners($station) as $listener) {
                if (self::isHuman($listener, $config, $now)) {
                    $humans++;
                }
            }
            $file = $this->stateFile((int)$station->id);
            [$paused, $state] = self::decide($humans, Store::load($file), $config, $now);
            Store::save($file, $state);

            return $paused;
        } catch (Throwable) {
            return false;
        }
    }

    /** Last state recorded, for the panel (null if the mode is off or never checked). */
    public function state(int $stationId, array $settings): ?array
    {
        if (empty($settings['economy']['enabled'])) {
            return null;
        }
        try {
            $state = Store::load($this->stateFile($stationId));
        } catch (Throwable) {
            return null;
        }

        return $state === [] ? null : $state;
    }

    /** @return array<int, array{ip: string, agent: string, start: int, is_bot: bool}> */
    private function listeners(Station $station): array
    {
        $rows = $this->em->createQuery(
            <<<'DQL'
                SELECT l.listener_ip, l.listener_user_agent, l.timestamp_start, l.device.is_bot AS is_bot
                FROM App\Entity\Listener l
                WHERE l.station = :station AND l.timestamp_end IS NULL
            DQL
        )->setParameter('station', $station)->getArrayResult();

        $listeners = [];
        foreach ($rows as $row) {
            $start = $row['timestamp_start'] ?? null;
            $listeners[] = [
                'ip' => (string)($row['listener_ip'] ?? ''),
                'agent' => (string)($row['listener_user_agent'] ?? ''),
                'start' => $start instanceof DateTimeInterface ? $start->getTimestamp() : (int)$start,
                'is_bot' => !empty($row['is_bot']),
            ];
        }

        return $listeners;
    }

    private function stateFile(int $stationId): string
    {
        return $this->jobs->dir($stationId) . '/economy.json';
    }

    /** @return string[] */
    private static function items(string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $list) ?: []), static fn(string $i): bool => $i !== ''));
    }
}
