<?php

namespace App\Services;

use App\Models\Plan;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only financial reports (owner's rules):
 *
 *  - Revenue counts on the day a payment was actually paid (`paid_at`).
 *  - Refunds count on the day they were made (`refunded_at`), and are
 *    attributed to the plan and payment method of the original payment.
 *  - Net = paid − refunded for the same period (may be negative).
 *  - Cancelled invoices are listed separately by `cancelled_at` and are
 *    never revenue or unpaid.
 *  - Unpaid: the balance due now, and the invoices issued in the period
 *    that are still unpaid.
 *  - Anomalous rows (legacy status `refunded`, `paid` without `paid_at`,
 *    refunds of such payments) are left out of every figure and counted.
 *
 * Periods are local days, months or years in the report time zone
 * (Africa/Cairo, with its daylight saving time); storage stays UTC. Each
 * period is the half-open UTC range [local start, next local start). Rows
 * are summed in SQL per UTC hour and the hours are added to local periods
 * in PHP with real time zone conversion, so a 23- or 25-hour local day is
 * handled correctly. (Every offset of the report time zone is a whole
 * number of hours, so each UTC hour falls inside one local day.)
 *
 * Money is summed in whole cents in SQL (see Money). Paid amounts come
 * from `payments` and refunds from `refunds` in separate queries, so a
 * payment with several refunds is never counted twice. The number of
 * queries is fixed (9), whatever the number of rows.
 */
class FinancialReportService
{
    public const GRANULARITIES = ['day', 'month', 'year'];

    public const NO_PLAN = 0;

    public const NO_METHOD = '';

    /**
     * @param  string  $from  first local date, Y-m-d (inclusive)
     * @param  string  $to  last local date, Y-m-d (inclusive)
     * @return array<string, mixed>
     */
    public function report(string $from, string $to, string $granularity): array
    {
        if (! in_array($granularity, self::GRANULARITIES, true)) {
            throw new InvalidArgumentException("Unknown granularity {$granularity}.");
        }

        $zone = self::timezone();
        // [start of the local day $from, start of the local day after $to)
        $start = self::utcString(self::localDayStart($from));
        $end = self::utcString(self::localDayStart(self::nextDate($to)));

        $periods = $this->emptyPeriods($from, $to, $granularity);
        $validPayment = fn (Builder $q) => $q->where('payments.status', 'paid')->whereNotNull('payments.paid_at');

        // 1. Paid payments per UTC hour of paid_at.
        $paid = DB::table('payments')
            ->tap($validPayment)
            ->where('payments.paid_at', '>=', $start)->where('payments.paid_at', '<', $end)
            ->selectRaw(self::hourSql('payments.paid_at').' as hour, COUNT(*) as n, '.Money::sumCentsSql('payments.amount').' as cents')
            ->groupByRaw(self::hourSql('payments.paid_at'))
            ->get();

        // 2. Refunds per UTC hour of refunded_at (each refund row once; the
        //    join to its one payment only checks that payment is valid).
        $refunds = DB::table('refunds')
            ->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->tap($validPayment)
            ->where('refunds.refunded_at', '>=', $start)->where('refunds.refunded_at', '<', $end)
            ->selectRaw(self::hourSql('refunds.refunded_at').' as hour, COUNT(*) as n, '.Money::sumCentsSql('refunds.amount').' as cents')
            ->groupByRaw(self::hourSql('refunds.refunded_at'))
            ->get();

        // 3. Cancelled invoices per UTC hour of cancelled_at.
        $cancelled = DB::table('payments')
            ->where('payments.status', 'cancelled')
            ->where('payments.cancelled_at', '>=', $start)->where('payments.cancelled_at', '<', $end)
            ->selectRaw(self::hourSql('payments.cancelled_at').' as hour, COUNT(*) as n, '.Money::sumCentsSql('payments.amount').' as cents')
            ->groupByRaw(self::hourSql('payments.cancelled_at'))
            ->get();

        foreach (['paid' => $paid, 'refund' => $refunds, 'cancelled' => $cancelled] as $kind => $rows) {
            foreach ($rows as $row) {
                $key = self::periodKey(CarbonImmutable::createFromFormat('!Y-m-d H', $row->hour, 'UTC')->setTimezone($zone), $granularity);
                $periods[$key][$kind.'_count'] += (int) $row->n;
                $periods[$key][$kind.'_cents'] += Money::cents($row->cents);
            }
        }

        foreach ($periods as &$period) {
            $period['net_cents'] = $period['paid_cents'] - $period['refund_cents'];
        }
        unset($period);

        // 4 + 5. Paid and refunded per plan and payment method of the payment.
        $paidByGroup = DB::table('payments')
            ->leftJoin('subscriptions', 'subscriptions.id', '=', 'payments.subscription_id')
            ->tap($validPayment)
            ->where('payments.paid_at', '>=', $start)->where('payments.paid_at', '<', $end)
            ->selectRaw('subscriptions.plan_id as plan_id, payments.payment_method as method, COUNT(*) as n, '.Money::sumCentsSql('payments.amount').' as cents')
            ->groupBy('subscriptions.plan_id', 'payments.payment_method')
            ->get();

        $refundsByGroup = DB::table('refunds')
            ->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->leftJoin('subscriptions', 'subscriptions.id', '=', 'payments.subscription_id')
            ->tap($validPayment)
            ->where('refunds.refunded_at', '>=', $start)->where('refunds.refunded_at', '<', $end)
            ->selectRaw('subscriptions.plan_id as plan_id, payments.payment_method as method, COUNT(*) as n, '.Money::sumCentsSql('refunds.amount').' as cents')
            ->groupBy('subscriptions.plan_id', 'payments.payment_method')
            ->get();

        // 6. Unpaid: due now, and issued in the period and still unpaid.
        $unpaid = DB::table('payments')
            ->where('status', 'unpaid')
            ->selectRaw('COUNT(*) as n, '.Money::sumCentsSql('amount').' as cents')
            ->selectRaw('SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) as issued_n', [$start, $end])
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN CAST(ROUND(amount * 100) AS '.self::integerType().') ELSE 0 END), 0) as issued_cents', [$start, $end])
            ->first();

        // 7. Anomalies, over all records (they belong to no valid period).
        $anomalies = DB::table('payments')
            ->selectRaw("SUM(CASE WHEN status = 'refunded' THEN 1 ELSE 0 END) as legacy_refunded")
            ->selectRaw("SUM(CASE WHEN status = 'paid' AND paid_at IS NULL THEN 1 ELSE 0 END) as paid_without_date")
            ->first();

        // 8. Refunds of excluded payments.
        $excludedRefunds = DB::table('refunds')
            ->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->where(fn (Builder $q) => $q->where('payments.status', '!=', 'paid')->orWhereNull('payments.paid_at'))
            ->count();

        $byPlan = $this->breakdown($paidByGroup, $refundsByGroup, 'plan_id');
        $byMethod = $this->breakdown($paidByGroup, $refundsByGroup, 'method');

        // 9. Current plan names (owner's decision: not historical names).
        $planNames = Plan::query()->whereIn('id', array_filter(array_keys($byPlan)))->pluck('name', 'id');
        foreach ($byPlan as $id => &$row) {
            $row['name'] = $id === self::NO_PLAN ? null : ($planNames[$id] ?? null);
        }
        unset($row);

        $totals = ['paid_count' => 0, 'paid_cents' => 0, 'refund_count' => 0, 'refund_cents' => 0, 'net_cents' => 0, 'cancelled_count' => 0, 'cancelled_cents' => 0];
        foreach ($periods as $period) {
            foreach ($totals as $field => $_) {
                $totals[$field] += $period[$field];
            }
        }

        return [
            'from' => $from,
            'to' => $to,
            'granularity' => $granularity,
            'timezone' => $zone,
            'utc_start' => $start,
            'utc_end' => $end,
            'periods' => $periods,
            'totals' => $totals,
            'unpaid_now' => ['count' => (int) $unpaid->n, 'cents' => Money::cents($unpaid->cents)],
            'unpaid_issued' => ['count' => (int) $unpaid->issued_n, 'cents' => Money::cents($unpaid->issued_cents)],
            'by_plan' => array_values($byPlan),
            'by_method' => array_values($byMethod),
            'anomalies' => [
                'legacy_refunded' => (int) $anomalies->legacy_refunded,
                'paid_without_date' => (int) $anomalies->paid_without_date,
                'refunds_of_excluded' => $excludedRefunds,
            ],
        ];
    }

    public static function timezone(): string
    {
        return config('app.report_timezone', 'Africa/Cairo');
    }

    /** Today's date in the report time zone (as a date at 00:00 UTC). */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', CarbonImmutable::now(self::timezone())->format('Y-m-d'), 'UTC');
    }

    /**
     * @param  Collection<int, object>  $paid
     * @param  Collection<int, object>  $refunds
     * @return array<int|string, array<string, mixed>>
     */
    private function breakdown($paid, $refunds, string $field): array
    {
        $result = [];
        $empty = ['paid_count' => 0, 'paid_cents' => 0, 'refund_count' => 0, 'refund_cents' => 0];

        foreach (['paid' => $paid, 'refund' => $refunds] as $kind => $rows) {
            foreach ($rows as $row) {
                $key = $field === 'plan_id' ? (int) ($row->plan_id ?? self::NO_PLAN) : (string) ($row->method ?? self::NO_METHOD);
                $result[$key] ??= ['key' => $key] + $empty;
                $result[$key][$kind.'_count'] += (int) $row->n;
                $result[$key][$kind.'_cents'] += Money::cents($row->cents);
            }
        }

        foreach ($result as &$row) {
            $row['net_cents'] = $row['paid_cents'] - $row['refund_cents'];
        }
        unset($row);

        uasort($result, fn ($a, $b) => [$b['paid_cents'], $a['key']] <=> [$a['paid_cents'], $b['key']]);

        return $result;
    }

    /**
     * Every period from $from to $to, in order, with zero totals. Calendar
     * dates only (no time of day), so DST cannot skip or repeat a period.
     *
     * @return array<string, array<string, mixed>>
     */
    private function emptyPeriods(string $from, string $to, string $granularity): array
    {
        $periods = [];
        $cursor = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'UTC');
        $cursor = match ($granularity) {
            'day' => $cursor,
            'month' => $cursor->startOfMonth(),
            'year' => $cursor->startOfYear(),
        };

        while ($cursor <= $last) {
            $key = self::periodKey($cursor, $granularity);
            $periods[$key] = [
                'key' => $key,
                'paid_count' => 0, 'paid_cents' => 0,
                'refund_count' => 0, 'refund_cents' => 0,
                'net_cents' => 0,
                'cancelled_count' => 0, 'cancelled_cents' => 0,
            ];
            $cursor = match ($granularity) {
                'day' => $cursor->addDay(),
                'month' => $cursor->addMonthNoOverflow(),
                'year' => $cursor->addYear(),
            };
        }

        return $periods;
    }

    /**
     * The first instant of a local calendar day. Usually 00:00, but when
     * the clocks jump forward at midnight (Cairo, last Friday of April)
     * 00:00 does not exist and the day starts at 01:00.
     */
    public static function localDayStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::timezone());
    }

    /** The calendar date after $date (Y-m-d), without any time of day. */
    public static function nextDate(string $date): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->addDay()->format('Y-m-d');
    }

    private static function periodKey(CarbonImmutable $local, string $granularity): string
    {
        return match ($granularity) {
            'day' => $local->format('Y-m-d'),
            'month' => $local->format('Y-m'),
            'year' => $local->format('Y'),
        };
    }

    /** A local moment as the UTC "Y-m-d H:i:s" text the database stores. */
    private static function utcString(CarbonImmutable $local): string
    {
        return $local->setTimezone('UTC')->format('Y-m-d H:i:s');
    }

    /** SQL for the UTC hour ("Y-m-d H") of a stored timestamp column. */
    private static function hourSql(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "to_char({$column}, 'YYYY-MM-DD HH24')",
            'mysql', 'mariadb' => "DATE_FORMAT({$column}, '%Y-%m-%d %H')",
            default => "strftime('%Y-%m-%d %H', {$column})",
        };
    }

    private static function integerType(): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => 'BIGINT',
            'mysql', 'mariadb' => 'SIGNED',
            default => 'INTEGER',
        };
    }
}
