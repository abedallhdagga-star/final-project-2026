<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The club's business day: one local calendar (config('app.business_timezone'),
 * Asia/Hebron by default, with Palestine's daylight saving time) used by
 * subscriptions, their expiry, the financial reports and the cash closing.
 *
 * Storage is unchanged: timestamps stay UTC (config('app.timezone')), and
 * the date columns (starts_at, ends_at, frozen_at, business_date) hold the
 * local calendar date as a plain date. Dates are handed around as a date
 * at 00:00 in the application time zone (UTC), which is how Eloquent's
 * `date` casts read and write them, so comparisons and `whereDate` keep
 * working on the stored values.
 */
final class BusinessDay
{
    public static function timezone(): string
    {
        $timezone = (string) config('app.business_timezone');

        // Only named zones (no fixed offsets like "+02:00" or abbreviations,
        // which have no daylight saving rules). Checked once per value.
        static $valid = [];
        $valid[$timezone] ??= in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true);

        if (! $valid[$timezone]) {
            // A wrong setting would silently shift every business day, so
            // refuse to run instead (logged as an unexpected error).
            throw new RuntimeException('app.business_timezone is not a valid time zone identifier.');
        }

        return $timezone;
    }

    /** Arabic name of the business time zone for the pages ("فلسطين"). */
    public static function label(): string
    {
        return match (self::timezone()) {
            'Asia/Hebron', 'Asia/Gaza' => 'فلسطين',
            'Africa/Cairo' => 'القاهرة',
            default => self::timezone(),
        };
    }

    /** Today's local date (Y-m-d). */
    public static function todayString(): string
    {
        return CarbonImmutable::now(self::timezone())->format('Y-m-d');
    }

    /** Today's local date as a date at 00:00 UTC (mutable, like the `date` casts). */
    public static function today(): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', self::todayString(), 'UTC');
    }

    /** Today's local date as an immutable date at 00:00 UTC. */
    public static function todayImmutable(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', self::todayString(), 'UTC');
    }

    /**
     * The first instant of a local calendar day, in the business time zone.
     * Usually 00:00, but when the clocks jump forward at midnight 00:00
     * does not exist and the day starts at 01:00.
     */
    public static function dayStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::timezone());
    }

    /** The calendar date after $date (Y-m-d), without any time of day. */
    public static function nextDate(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->addDay()->format('Y-m-d');
    }

    /** The local business date (Y-m-d) of a stored UTC timestamp. */
    public static function dateOf(mixed $utc): string
    {
        return self::local($utc)->format('Y-m-d');
    }

    /** A stored UTC timestamp (or Carbon instance) in the business time zone. */
    public static function local(mixed $utc): CarbonImmutable
    {
        $moment = $utc instanceof \DateTimeInterface
            ? CarbonImmutable::instance($utc)
            : CarbonImmutable::parse((string) $utc, 'UTC');

        return $moment->setTimezone(self::timezone());
    }
}
