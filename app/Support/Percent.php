<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Percentages as whole basis points (1 = 0.01%, 1000 = 10%), so a
 * discount percentage is stored and compared exactly and never passes
 * through a float. Input has at most two decimals ("12.5", "0.01").
 */
final class Percent
{
    /** "12.5" => 1250. $value must be digits with at most two decimals. */
    public static function toBasisPoints(string $value): int
    {
        $value = trim($value);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m)) {
            throw new InvalidArgumentException("Unexpected percentage {$value}.");
        }

        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /** 1250 => "12.5", 1000 => "10", 1 => "0.01". */
    public static function format(int $basisPoints): string
    {
        $sign = $basisPoints < 0 ? '-' : '';
        $abs = abs($basisPoints);
        $fraction = rtrim(str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT), '0');

        return $sign.intdiv($abs, 100).($fraction === '' ? '' : '.'.$fraction);
    }
}
