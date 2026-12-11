<?php

namespace App\Support;

/**
 * The currency every amount is in (config('app.currency'), env
 * APP_CURRENCY, default ILS). Amounts are stored without a currency, so
 * this is one setting for the whole system, shown on printed receipts.
 */
final class Currency
{
    /** Known currencies: symbol and Arabic name. */
    private const KNOWN = [
        'ILS' => ['symbol' => '₪', 'name' => 'شيكل'],
    ];

    public static function code(): string
    {
        return strtoupper(trim((string) config('app.currency')));
    }

    /** The symbol ("₪"), or '' for a currency this class does not know. */
    public static function symbol(): string
    {
        return self::KNOWN[self::code()]['symbol'] ?? '';
    }

    /** The Arabic name ("شيكل"), or the code itself for an unknown currency. */
    public static function name(): string
    {
        return self::KNOWN[self::code()]['name'] ?? self::code();
    }

    /** What follows an amount: "₪ شيكل" (or just the code when unknown). */
    public static function label(): string
    {
        return trim(self::symbol().' '.self::name());
    }
}
