<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Text normalisation for the member search, done the same way on the
 * search text (in PHP) and on the stored column (in SQL), so both sides
 * are compared after the same rules on SQLite, PostgreSQL and MySQL:
 *
 * - Arabic: أ إ آ ٱ → ا, ة → ه, ى → ي, ؤ → و, ئ → ي, harakat
 *   (U+064B–U+0652, U+0670) and tatweel (U+0640) removed.
 * - Latin letters lower-cased. In SQL this is LOWER(): SQLite lowers only
 *   ASCII letters, so on SQLite a non-ASCII Latin letter (É) matches only
 *   with the same case. Arabic has no letter case.
 * - Digits: Arabic-Indic (٠–٩) and Persian (۰–۹) become 0–9.
 *
 * Every SQL built here uses only REPLACE and LOWER (standard on all three
 * databases) and a LIKE … ESCAPE '!' pattern. '!' is the escape character
 * rather than '\' because a backslash means different things inside SQL
 * string literals on MySQL and PostgreSQL. Stored data is never changed.
 */
final class SearchText
{
    /** The LIKE escape character used by every pattern built here. */
    public const LIKE_ESCAPE = '!';

    /** Letter variants folded to one letter. */
    public const LETTER_MAP = [
        'أ' => 'ا',
        'إ' => 'ا',
        'آ' => 'ا',
        'ٱ' => 'ا',
        'ة' => 'ه',
        'ى' => 'ي',
        'ؤ' => 'و',
        'ئ' => 'ي',
    ];

    /** Harakat, superscript alef and tatweel: removed. */
    public const REMOVED = [
        "\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}",
        "\u{0650}", "\u{0651}", "\u{0652}", "\u{0670}", "\u{0640}",
    ];

    /** Characters removed from phone numbers before comparing. */
    public const PHONE_SEPARATORS = [' ', '-'];

    /** Arabic-Indic and Persian digits mapped to 0–9. */
    public static function digitMap(): array
    {
        $map = [];
        for ($i = 0; $i <= 9; $i++) {
            $map[mb_chr(0x0660 + $i, 'UTF-8')] = (string) $i;
            $map[mb_chr(0x06F0 + $i, 'UTF-8')] = (string) $i;
        }

        return $map;
    }

    /** Arabic-Indic and Persian digits as 0–9. */
    public static function normalizeDigits(string $text): string
    {
        return strtr($text, self::digitMap());
    }

    /** A name (or search text) after the Arabic and letter-case rules. */
    public static function normalizeName(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace(self::REMOVED, '', $text);
        $text = strtr($text, self::LETTER_MAP);

        // Runs of white space count as one space.
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** A phone number with its digits normalised and separators removed. */
    public static function normalizePhone(string $text): string
    {
        return str_replace(self::PHONE_SEPARATORS, '', self::normalizeDigits(trim($text)));
    }

    /** $text made literal inside a LIKE pattern (escape character '!'). */
    public static function escapeLike(string $text): string
    {
        return str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'],
            $text
        );
    }

    /** A "contains" LIKE pattern for $text. */
    public static function containsPattern(string $text): string
    {
        return '%'.self::escapeLike($text).'%';
    }

    /**
     * SQL applying normalizeName() to a column: LOWER, then nested
     * REPLACE calls. $column must be a trusted column name; the
     * replaced characters are constants above, never user input.
     */
    public static function nameSql(string $column): string
    {
        self::assertColumn($column);

        $sql = "LOWER({$column})";
        foreach (self::REMOVED as $char) {
            $sql = "REPLACE({$sql}, '{$char}', '')";
        }
        foreach (self::LETTER_MAP as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }

    /** SQL applying normalizePhone() to a column (digits and separators). */
    public static function phoneSql(string $column): string
    {
        self::assertColumn($column);

        $sql = $column;
        foreach (self::PHONE_SEPARATORS as $char) {
            $sql = "REPLACE({$sql}, '{$char}', '')";
        }
        foreach (self::digitMap() as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }

    /** The LIKE operator with its escape clause, for whereRaw. */
    public static function likeSql(string $expression): string
    {
        return "{$expression} LIKE ? ESCAPE '".self::LIKE_ESCAPE."'";
    }

    private static function assertColumn(string $column): void
    {
        if (! preg_match('/^[a-z_]+(\.[a-z_]+)?$/', $column)) {
            throw new InvalidArgumentException("Unexpected column name {$column}.");
        }
    }
}
