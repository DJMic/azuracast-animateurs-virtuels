<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Service;

use InvalidArgumentException;

/**
 * Pronunciation dictionary of a station: words replaced by the way they are said, just before the
 * text goes to the voice service (ElevenLabs or Voxtral). The written text (history, library) keeps
 * the real word. Pure functions, tested by tests/run.php.
 */
final class Pronunciation
{
    public const int MAX_ENTRIES = 500;

    /**
     * @return array<int, array{id: string, word: string, say: string, case_sensitive: bool}>
     */
    public static function validate(mixed $in): array
    {
        $entries = [];
        $seen = [];
        foreach (is_array($in) ? $in : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $word = self::clean($entry['word'] ?? '', 100);
            $say = self::clean($entry['say'] ?? '', 200);
            if ($word === '' && $say === '') {
                continue; // empty row of the form
            }
            if ($word === '' || $say === '') {
                throw new InvalidArgumentException(
                    'Prononciation : chaque ligne doit avoir un mot et sa prononciation'
                    . ($word !== '' ? ' (« ' . $word . ' »).' : '.')
                );
            }
            if (preg_match('/[\[\]<>]/u', $word . $say)) {
                throw new InvalidArgumentException('Prononciation de « ' . $word . ' » : les signes [ ] < > ne sont pas acceptés.');
            }
            $caseSensitive = filter_var($entry['case_sensitive'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $key = $caseSensitive ? $word : mb_strtolower($word);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Prononciation : « ' . $word . ' » figure deux fois dans le dictionnaire.');
            }
            $seen[$key] = true;
            $entries[] = [
                'id' => Settings::uid($entry['id'] ?? ''),
                'word' => $word,
                'say' => $say,
                'case_sensitive' => $caseSensitive,
            ];
        }
        if (count($entries) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('Prononciation : ' . self::MAX_ENTRIES . ' mots au maximum.');
        }

        return $entries;
    }

    /**
     * The text with the dictionary's words replaced by their pronunciation: whole words only, the
     * longest expressions first, each part of the text replaced once. Audio tags ([…]) and break
     * tags (<…>) are left alone.
     */
    public static function apply(string $text, array $entries): string
    {
        if ($entries === [] || trim($text) === '') {
            return $text;
        }
        // Longest first; for the same length, an entry that respects capitals comes first ("SPA" before "Spa").
        usort($entries, static fn(array $a, array $b): int => [mb_strlen($b['word']), !empty($b['case_sensitive'])]
            <=> [mb_strlen($a['word']), !empty($a['case_sensitive'])]);
        $alternatives = array_map(
            static fn(array $e): string => (empty($e['case_sensitive']) ? '(?i:' : '(?:') . preg_quote($e['word'], '/') . ')',
            $entries
        );
        $pattern = '/(?<![\p{L}\p{N}])(?:' . implode('|', $alternatives) . ')(?![\p{L}\p{N}])/u';

        $parts = preg_split('/(\[[^\]]*\]|<[^>]*>)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue; // a tag
            }
            $parts[$i] = (string)preg_replace_callback($pattern, static function (array $m) use ($entries): string {
                foreach ($entries as $entry) {
                    $same = empty($entry['case_sensitive'])
                        ? mb_strtolower($m[0]) === mb_strtolower($entry['word'])
                        : $m[0] === $entry['word'];
                    if ($same) {
                        return $entry['say'];
                    }
                }

                return $m[0];
            }, $part);
        }

        return implode('', $parts);
    }

    private static function clean(mixed $value, int $max): string
    {
        $value = trim((string)preg_replace('/\s+/u', ' ', (string)$value));

        return mb_substr($value, 0, $max);
    }
}
