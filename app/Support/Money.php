<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Exact money arithmetic in whole cents. Amounts are stored as
 * decimal(10,2); SQLite keeps such values as floating point numbers, so
 * sums are taken in SQL as integers of cents (each value rounded to its
 * own cent first, which is exact for values with 2 decimals) and never
 * added up as floats in PHP.
 */
final class Money
{
    /**
     * SQL for the sum of a decimal(…,2) column in whole cents, for the
     * current connection. $column must be a trusted column name.
     */
    public static function sumCentsSql(string $column): string
    {
        if (! preg_match('/^[a-z_]+(\.[a-z_]+)?$/', $column)) {
            throw new InvalidArgumentException("Unexpected column name {$column}.");
        }

        $integer = match (DB::connection()->getDriverName()) {
            'pgsql' => 'BIGINT',
            'mysql', 'mariadb' => 'SIGNED',
            default => 'INTEGER',
        };

        return "COALESCE(SUM(CAST(ROUND({$column} * 100) AS {$integer})), 0)";
    }

    /** Whole cents from a SUM result (int, or a numeric string on PostgreSQL/MySQL). */
    public static function cents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value)) {
            return $value;
        }

        $value = (string) $value;
        if (! preg_match('/^-?\d+(\.0+)?$/', $value)) {
            throw new InvalidArgumentException("Unexpected cents value {$value}.");
        }

        return (int) explode('.', $value)[0];
    }

    /**
     * Whole cents from a stored or validated decimal string with at most
     * two decimals ("45.00", "0.5", "12"), without a float.
     */
    public static function parseCents(string $amount): int
    {
        $amount = trim($amount);
        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $amount, $m)) {
            throw new InvalidArgumentException("Unexpected amount {$amount}.");
        }

        $cents = ((int) $m[2]) * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    /** Cents as a plain decimal string, e.g. -1250 => "-12.50". */
    public static function format(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Cents with thousands separators for display, e.g. 123456 => "1,234.56". */
    public static function display(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
