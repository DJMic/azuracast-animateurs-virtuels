<?php

declare(strict_types=1);

namespace Plugin\AzuracastAnimateursVirtuels\Service;

/**
 * Belgian French: septante (70) and nonante (90) instead of soixante-dix and quatre-vingt-dix.
 *
 * DeepSeek gets an instruction to write that way; just before the voice reads the text, numbers
 * left in figures are written out the Belgian way and the French forms still there are replaced.
 * Pure functions, tested by tests/run.php.
 */
final class BelgianFrench
{
    public const string GUIDELINES = <<<'TXT'
        Français de Belgique : tu parles comme à la radio en Belgique francophone.
        - Écris toujours les nombres en toutes lettres avec les formes belges : septante (70), septante et un, septante-deux… nonante (90), nonante et un, nonante-neuf… Mais quatre-vingts (80) reste quatre-vingts.
        - Ne laisse aucun nombre en chiffres, y compris les scores, les prix, les températures et les années (par exemple « mille neuf cent nonante-cinq »).
        - Pour les repas : le déjeuner (le matin), le dîner (le midi), le souper (le soir).
        TXT;

    private const array UNITS = [
        'zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix',
        'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize',
    ];

    private const array TENS = [
        2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante',
        7 => 'septante', 8 => 'quatre-vingt', 9 => 'nonante',
    ];

    private const array MONTHS = [
        1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre',
        'octobre', 'novembre', 'décembre',
    ];

    /** French forms of 70-79 and 90-99 (and their ordinals) => Belgian forms. */
    private const array FRENCH_FORMS = [
        'soixante-dix' => 'septante', 'soixante et onze' => 'septante et un', 'soixante-douze' => 'septante-deux',
        'soixante-treize' => 'septante-trois', 'soixante-quatorze' => 'septante-quatre',
        'soixante-quinze' => 'septante-cinq', 'soixante-seize' => 'septante-six',
        'quatre-vingt-dix' => 'nonante', 'quatre-vingt-onze' => 'nonante et un', 'quatre-vingt-douze' => 'nonante-deux',
        'quatre-vingt-treize' => 'nonante-trois', 'quatre-vingt-quatorze' => 'nonante-quatre',
        'quatre-vingt-quinze' => 'nonante-cinq', 'quatre-vingt-seize' => 'nonante-six',
    ];

    /** The text as the voice should read it in Belgium (audio tags and break tags left alone). */
    public static function apply(string $text): string
    {
        $parts = preg_split('/(\[[^\]]*\]|<[^>]*>)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = self::frenchForms(self::figures($part));
            }
        }

        return implode('', $parts);
    }

    /** A whole number in letters, the Belgian way (up to 999 999 999 999). */
    public static function integer(int $n, bool $feminine = false): string
    {
        if ($n < 0) {
            return 'moins ' . self::integer(-$n, $feminine);
        }
        if ($n === 0) {
            return 'zéro';
        }
        $words = [];
        foreach ([[1_000_000_000, 'milliard'], [1_000_000, 'million']] as [$size, $name]) {
            $count = intdiv($n, $size);
            $n %= $size;
            if ($count > 0) {
                $words[] = self::below1000($count, true) . ' ' . $name . ($count > 1 ? 's' : '');
            }
        }
        $thousands = intdiv($n, 1000);
        $rest = $n % 1000;
        if ($thousands > 0) {
            $words[] = $thousands === 1 ? 'mille' : self::below1000($thousands, false) . ' mille';
        }
        if ($rest > 0) {
            $word = self::below1000($rest, true);
            if ($feminine) {
                $word = (string)preg_replace('/\bun$/u', 'une', $word);
            }
            $words[] = $word;
        }

        return implode(' ', $words);
    }

    /** Ordinal in letters: 1 premier/première, 2 deuxième, 21 vingt et unième, 90 nonantième… */
    public static function ordinal(int $n, bool $feminine = false): string
    {
        if ($n === 1) {
            return $feminine ? 'première' : 'premier';
        }
        $word = self::integer($n);
        $replacements = [
            '/cinq$/u' => 'cinquième', '/neuf$/u' => 'neuvième', '/(cent|vingt)s$/u' => '$1ième',
            '/e$/u' => 'ième', '/([^e])$/u' => '$1ième',
        ];
        foreach ($replacements as $pattern => $replacement) {
            if (preg_match($pattern, $word)) {
                return (string)preg_replace($pattern, $replacement, $word);
            }
        }

        return $word;
    }

    private static function below100(int $n, bool $final): string
    {
        if ($n < 17) {
            return self::UNITS[$n];
        }
        if ($n < 20) {
            return 'dix-' . self::UNITS[$n - 10];
        }
        $tens = intdiv($n, 10);
        $unit = $n % 10;
        if ($unit === 0) {
            return $tens === 8 && $final ? 'quatre-vingts' : self::TENS[$tens];
        }
        if ($unit === 1 && $tens !== 8) {
            return self::TENS[$tens] . ' et un';
        }

        return self::TENS[$tens] . '-' . self::UNITS[$unit];
    }

    private static function below1000(int $n, bool $final): string
    {
        if ($n < 100) {
            return self::below100($n, $final);
        }
        $hundreds = intdiv($n, 100);
        $rest = $n % 100;
        $head = $hundreds === 1 ? 'cent' : self::UNITS[$hundreds] . ' cent';
        if ($rest === 0) {
            return $head . ($hundreds > 1 && $final ? 's' : '');
        }

        return $head . ' ' . self::below100($rest, $final);
    }

    /** Numbers in figures written out: dates, hours, prices, percentages, degrees, ordinals, numbers. */
    private static function figures(string $text): string
    {
        $text = str_replace(["\u{202F}", "\u{00A0}"], ' ', $text);
        $int = static fn(string $digits): int => (int)preg_replace('/\D/', '', $digits);
        $number = '\d{1,3}(?:[ .]\d{3})+(?!\d)|\d+';
        $before = '(?<![\p{L}\d,.])';
        $after = '(?![\p{L}\d])';

        // Dates: 30/12/2026, 1/5.
        $text = (string)preg_replace_callback('~' . $before . '(\d{1,2})/(\d{1,2})(?:/(\d{4}|\d{2}))?' . $after . '~u', static function (array $m): string {
            $day = (int)$m[1];
            $month = (int)$m[2];
            if ($day < 1 || $day > 31 || $month < 1 || $month > 12) {
                return $m[0];
            }
            $year = isset($m[3]) ? ' ' . self::integer(strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3]) : '';

            return ($day === 1 ? 'premier' : self::integer($day)) . ' ' . self::MONTHS[$month] . $year;
        }, $text);

        // Hours: 14h30, 14 h, 8:05.
        $text = (string)preg_replace_callback('~' . $before . '(\d{1,2}) ?(?:h|:) ?(\d{2})?' . $after . '~u', static function (array $m): string {
            $hour = (int)$m[1];
            $minutes = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
            if ($hour > 24 || ($minutes !== null && $minutes > 59)) {
                return $m[0];
            }
            $words = self::integer($hour, true) . ($hour > 1 ? ' heures' : ' heure');

            return $minutes === null || $minutes === 0 ? $words : $words . ' ' . self::integer($minutes, true);
        }, $text);

        // Prices: 3,90 €, 12 €, 1.500 €.
        $text = (string)preg_replace_callback('~' . $before . '(-?)(' . $number . ')(?:,(\d{1,2}))? ?€~u', static function (array $m) use ($int): string {
            $euros = $int($m[2]);
            $words = ($m[1] === '-' ? 'moins ' : '') . self::integer($euros) . ($euros > 1 ? ' euros' : ' euro');
            if (isset($m[3]) && $m[3] !== '') {
                $cents = (int)str_pad($m[3], 2, '0');
                $words .= $cents > 0 ? ' ' . self::integer($cents) : '';
            }

            return $words;
        }, $text);

        // Percentages and degrees: 12,5 %, -3 °C.
        $text = (string)preg_replace_callback('~' . $before . '(-?)(' . $number . ')(?:,(\d+))? ?(%|° ?C?)~u', static function (array $m) use ($int): string {
            $value = $int($m[2]);
            $words = ($m[1] === '-' ? 'moins ' : '') . self::integer($value)
                . (isset($m[3]) && $m[3] !== '' ? ' virgule ' . self::decimals($m[3]) : '');
            if ($m[4] === '%') {
                return $words . ' pour cent';
            }

            return $words . ($value > 1 || (isset($m[3]) && $m[3] !== '') ? ' degrés' : ' degré');
        }, $text);

        // Ordinals: 1er, 1re, 2e, 21ème.
        $text = (string)preg_replace_callback('~' . $before . '(\d+)(er|re|ère|e|ème|è)' . $after . '~u', static function (array $m): string {
            return self::ordinal((int)$m[1], in_array($m[2], ['re', 'ère'], true));
        }, $text);

        // Decimal numbers: 3,5 (and 3.5).
        $text = (string)preg_replace_callback('~' . $before . '(-?)(\d+)[,.](\d+)' . $after . '~u', static function (array $m): string {
            if (strlen($m[3]) === 3 && !str_contains($m[0], ',')) {
                return $m[0]; // 1.500: thousands, handled below
            }

            return ($m[1] === '-' ? 'moins ' : '') . self::integer((int)$m[2]) . ' virgule ' . self::decimals($m[3]);
        }, $text);

        // Whole numbers: 90, 1995, 70 000, 1.500 (not inside a word such as MP3 or 4G, not phone numbers).
        return (string)preg_replace_callback('~' . $before . '(?:(?<=^|[\s(])(-))?(' . $number . ')' . $after . '~u', static function (array $m) use ($int): string {
            $digits = (string)preg_replace('/\D/', '', $m[2]);
            if (strlen($digits) > 12 || (strlen($digits) > 1 && $digits[0] === '0')) {
                return $m[0];
            }

            return ($m[1] === '-' ? 'moins ' : '') . self::integer($int($m[2]));
        }, $text);
    }

    /** Digits after the decimal comma: "05" → "zéro cinq", "5" → "cinq", "25" → "vingt-cinq". */
    private static function decimals(string $digits): string
    {
        $zeros = strlen($digits) - strlen(ltrim($digits, '0'));
        $rest = ltrim($digits, '0');

        return trim(str_repeat('zéro ', $zeros) . ($rest !== '' ? self::integer((int)$rest) : ''));
    }

    /** soixante-dix → septante, quatre-vingt-dix-sept → nonante-sept, soixante-dixième → septantième… */
    private static function frenchForms(string $text): string
    {
        $forms = self::frenchFormsTable();

        return (string)preg_replace_callback(
            '/(?<![\p{L}])(' . implode('|', array_map(static fn(string $f): string => preg_quote($f, '/'), array_keys($forms))) . ')(?![\p{L}])/iu',
            static function (array $m) use ($forms): string {
                $belgian = $forms[mb_strtolower($m[1])];
                if (mb_strtoupper(mb_substr($m[1], 0, 1)) === mb_substr($m[1], 0, 1)) {
                    $belgian = mb_strtoupper(mb_substr($belgian, 0, 1)) . mb_substr($belgian, 1);
                }

                return $belgian;
            },
            $text
        );
    }

    /**
     * French form => Belgian form, longest first: the cardinals of 70-76 and 90-96 (77-79 and 97-99
     * follow from them: quatre-vingt-dix|-sept) and the ordinals of 70-79 and 90-99.
     *
     * @return array<string, string>
     */
    private static function frenchFormsTable(): array
    {
        static $table = null;
        if ($table !== null) {
            return $table;
        }
        $table = self::FRENCH_FORMS;
        foreach ([...range(70, 79), ...range(90, 99)] as $n) {
            $base = $n < 80 ? 'soixante' : 'quatre-vingt';
            $rest = $n - ($n < 80 ? 60 : 80);
            $cardinal = $rest === 11 && $n < 80 ? 'soixante et onze' : $base . '-' . self::below100($rest, true);
            $table[self::frenchOrdinal($cardinal)] = self::ordinal($n);
        }
        uksort($table, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $table;
    }

    private static function frenchOrdinal(string $cardinal): string
    {
        if (str_ends_with($cardinal, 'neuf')) {
            return mb_substr($cardinal, 0, -1) . 'vième';
        }
        if (str_ends_with($cardinal, 'e')) {
            return mb_substr($cardinal, 0, -1) . 'ième';
        }

        return $cardinal . 'ième';
    }
}
