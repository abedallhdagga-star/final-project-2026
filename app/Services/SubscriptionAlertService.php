<?php

namespace App\Services;

use App\Models\Subscription;
use App\Support\BusinessDay;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Alerts for subscriptions ending soon or recently ended (phase 9A). Read
 * only: nothing here writes, sends or schedules anything.
 *
 * Days are local business days (BusinessDay, Asia/Hebron), the same "today"
 * as subscriptions:expire and MemberProfileService::remainingDays, so a
 * subscription is never "ending soon" after the expiry has ended it.
 *
 * Date bounds are plain "Y-m-d" strings in half-open ranges
 * (ends_at >= from AND ends_at < to), with no function on the column, so
 * they work on PostgreSQL and MySQL `date` columns and on SQLite, where
 * Eloquent stores "Y-m-d 00:00:00" (a shorter "Y-m-d" string compares as
 * smaller, so both forms fall on the right side of every bound), and the
 * (status, ends_at) index can be used.
 *
 * Members that are soft deleted never appear. Flags come from correlated
 * subqueries (no join that could repeat a row, no query per row).
 */
class SubscriptionAlertService
{
    public const PER_PAGE = 15;

    /** The page's filters for "ending within N days". */
    public const DAY_OPTIONS = [3, 7, 14];

    public const FALLBACK_DAYS = 7;

    /** "Ended in the last 30 days": ends_at from today - 30 to yesterday. */
    public const ENDED_WINDOW_DAYS = 30;

    /** config('app.subscription_alert_days') if it is one of the filters, else 7. */
    public static function defaultDays(): int
    {
        $configured = config('app.subscription_alert_days');
        $days = is_int($configured) || (is_string($configured) && ctype_digit(trim($configured)))
            ? (int) $configured
            : null;

        return in_array($days, self::DAY_OPTIONS, true) ? $days : self::FALLBACK_DAYS;
    }

    /**
     * Ending within $days days: active subscriptions with 1 to $days days
     * left, counting today and the end date (like remainingDays), i.e.
     * ends_at from today to today + $days - 1.
     *
     * @return array{0: string, 1: string} [from, to) as Y-m-d
     */
    public static function endingRange(int $days): array
    {
        $today = BusinessDay::todayImmutable();

        return [$today->format('Y-m-d'), $today->addDays($days)->format('Y-m-d')];
    }

    /**
     * Ended in the last 30 days: ends_at from today - 30 to yesterday (it
     * expired on the day after ends_at).
     *
     * @return array{0: string, 1: string} [from, to) as Y-m-d
     */
    public static function endedRange(): array
    {
        $today = BusinessDay::todayImmutable();

        return [$today->subDays(self::ENDED_WINDOW_DAYS)->format('Y-m-d'), $today->format('Y-m-d')];
    }

    /** Section 1: one row per subscription, the soonest end first. */
    public function endingSoon(int $days): LengthAwarePaginator
    {
        [$from, $to] = self::endingRange($days);

        return $this->baseQuery()
            ->where('subscriptions.status', 'active')
            ->where('subscriptions.ends_at', '>=', $from)
            ->where('subscriptions.ends_at', '<', $to)
            ->selectSub($this->laterSubscriptionCount(), 'later_count')
            ->orderBy('subscriptions.ends_at')
            ->orderBy('subscriptions.id')
            ->paginate(self::PER_PAGE, ['*'], 'ending_page')
            ->withQueryString();
    }

    /**
     * Section 2: ended in the last 30 days and not renewed, one row per
     * member (their latest ended subscription), the latest end first.
     *
     * Ended = `expired`, or still `active` with a past end date (the hourly
     * subscriptions:expire has not reached it yet; shown, never changed).
     * Renewed = the same subscription was renewed and paid (it is `active`
     * again with a new end date, so it is no longer ended), or the member
     * has another `active` subscription ending today or later, or a
     * `frozen` one. A `pending` subscription or an `unpaid` invoice is not
     * a renewal: the row stays, with a flag.
     */
    public function endedNotRenewed(): LengthAwarePaginator
    {
        [$from, $today] = self::endedRange();

        return $this->baseQuery()
            ->whereIn('subscriptions.status', ['expired', 'active'])
            ->where('subscriptions.ends_at', '>=', $from)
            ->where('subscriptions.ends_at', '<', $today)
            // Covered by another paid, running subscription.
            ->whereNotExists(fn (QueryBuilder $q) => $this->otherOfSameMember($q)
                ->where(fn (QueryBuilder $w) => $w->where('o.status', 'frozen')
                    ->orWhere(fn (QueryBuilder $a) => $a->where('o.status', 'active')->where('o.ends_at', '>=', $today))))
            // One row per member: no other ended subscription of theirs ends later.
            ->whereNotExists(fn (QueryBuilder $q) => $this->otherOfSameMember($q)
                ->whereIn('o.status', ['expired', 'active'])
                ->where('o.ends_at', '<', $today)
                ->where(fn (QueryBuilder $w) => $w->whereColumn('o.ends_at', '>', 'subscriptions.ends_at')
                    ->orWhere(fn (QueryBuilder $t) => $t->whereColumn('o.ends_at', '=', 'subscriptions.ends_at')
                        ->whereColumn('o.id', '>', 'subscriptions.id'))))
            ->orderByDesc('subscriptions.ends_at')
            ->orderByDesc('subscriptions.id')
            ->paginate(self::PER_PAGE, ['*'], 'ended_page')
            ->withQueryString();
    }

    /**
     * The dashboard card's count as one SQL expression, added to the
     * dashboard's existing subscriptions aggregate query (no query of its
     * own). Same rules as endingSoon(): active, not deleted, in range.
     *
     * @return array{0: string, 1: list<string>} [sql, bindings]
     */
    public static function endingSoonCountSql(int $days): array
    {
        [$from, $to] = self::endingRange($days);

        return [
            'SUM(CASE WHEN subscriptions.status = ? AND subscriptions.ends_at >= ? AND subscriptions.ends_at < ?'
            .' AND EXISTS (SELECT 1 FROM members WHERE members.id = subscriptions.member_id AND members.deleted_at IS NULL)'
            .' THEN 1 ELSE 0 END)',
            ['active', $from, $to],
        ];
    }

    /**
     * Subscriptions of members that are not deleted, with the member's
     * name, phone and status (no email, no amounts), the plan's name, and
     * the flags both sections show.
     */
    private function baseQuery(): Builder
    {
        return Subscription::query()
            ->join('members', 'members.id', '=', 'subscriptions.member_id')
            ->whereNull('members.deleted_at')
            ->select([
                'subscriptions.id', 'subscriptions.member_id', 'subscriptions.plan_id',
                'subscriptions.starts_at', 'subscriptions.ends_at', 'subscriptions.status',
                'members.name as member_name', 'members.phone as member_phone', 'members.status as member_status',
            ])
            ->selectSub($this->pendingSubscriptionCount(), 'pending_count')
            ->selectSub($this->unpaidInvoiceCount(), 'unpaid_invoice_count')
            ->with('plan:id,name');
    }

    /** Another subscription of the same member, aliased `o`. */
    private function otherOfSameMember(QueryBuilder $q): QueryBuilder
    {
        return $q->from('subscriptions as o')
            ->whereColumn('o.member_id', 'subscriptions.member_id')
            ->whereColumn('o.id', '<>', 'subscriptions.id');
    }

    /** Another active or frozen subscription of the member ending later. */
    private function laterSubscriptionCount(): QueryBuilder
    {
        return $this->otherOfSameMember(DB::query())
            ->selectRaw('COUNT(*)')
            ->whereIn('o.status', ['active', 'frozen'])
            ->whereColumn('o.ends_at', '>', 'subscriptions.ends_at');
    }

    /** Another subscription of the member waiting for payment (not a renewal). */
    private function pendingSubscriptionCount(): QueryBuilder
    {
        return $this->otherOfSameMember(DB::query())
            ->selectRaw('COUNT(*)')
            ->where('o.status', 'pending');
    }

    /** An unpaid invoice on this subscription (a renewal not paid yet). */
    private function unpaidInvoiceCount(): QueryBuilder
    {
        return DB::query()
            ->from('payments')
            ->selectRaw('COUNT(*)')
            ->whereColumn('payments.subscription_id', 'subscriptions.id')
            ->where('payments.status', 'unpaid');
    }
}
