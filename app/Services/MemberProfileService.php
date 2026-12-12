<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Subscription;
use App\Support\BusinessDay;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * The member details page (read only: nothing here writes). Every list is
 * paginated in the database and its users are eager loaded, so the page
 * runs a fixed number of queries whatever the member's history.
 *
 * The timeline holds only events the database proves: subscription
 * created, invoice issued, invoice paid, invoice cancelled, subscription
 * cancelled, refund. An event's actor is the stored column (NULL on rows
 * from before actors were recorded) and is never guessed. Deactivation,
 * edits and freezes have no stored history, so they are not shown.
 */
class MemberProfileService
{
    public const SUBSCRIPTIONS_PER_PAGE = 10;

    public const PAYMENTS_PER_PAGE = 15;

    public const EVENTS_PER_PAGE = 20;

    /** Subscription statuses that count as the member's current one. */
    public const CURRENT_STATUSES = ['active', 'frozen', 'pending'];

    /** Timeline event types, in tie-break order for events at the same time. */
    public const EVENT_RANKS = [
        'subscription_created' => 1,
        'invoice_issued' => 2,
        'invoice_paid' => 3,
        'invoice_cancelled' => 4,
        'subscription_cancelled' => 5,
        'refund' => 6,
    ];

    /** The label of a timeline event type in the current language. */
    public static function eventLabel(string $event): string
    {
        $key = 'members.events.'.$event;

        return array_key_exists($event, self::EVENT_RANKS) && Lang::has($key) ? __($key) : $event;
    }

    /**
     * @return array{current: Subscription|null, remaining_days: int|null, unpaid_count: int, unpaid_cents: int, paid_count: int, paid_cents: int, refunded_cents: int|null}
     */
    public function summary(Member $member, bool $withRefunds): array
    {
        $current = Subscription::query()
            ->with('plan:id,name,max_freeze_days')
            ->where('member_id', $member->id)
            ->whereIn('status', self::CURRENT_STATUSES)
            ->orderByDesc('id')
            ->first();

        $byStatus = Payment::query()
            ->where('member_id', $member->id)
            ->selectRaw('status, COUNT(*) as count, '.Money::sumCentsSql('amount').' as cents')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        // Refund totals are admin-only data (like the dashboard's net
        // revenue card), so the query is not run for anyone else.
        $refundedCents = $withRefunds
            ? Money::cents(Refund::query()
                ->join('payments', 'payments.id', '=', 'refunds.payment_id')
                ->where('payments.member_id', $member->id)
                ->selectRaw(Money::sumCentsSql('refunds.amount').' as cents')
                ->value('cents'))
            : null;

        return [
            'current' => $current,
            'remaining_days' => self::remainingDays($current),
            'unpaid_count' => (int) ($byStatus['unpaid']->count ?? 0),
            'unpaid_cents' => Money::cents($byStatus['unpaid']->cents ?? 0),
            'paid_count' => (int) ($byStatus['paid']->count ?? 0),
            'paid_cents' => Money::cents($byStatus['paid']->cents ?? 0),
            'refunded_cents' => $refundedCents,
        ];
    }

    /**
     * Days of access left, counting today and the ends_at day (the member
     * keeps access for the whole ends_at day; see expireEndedSubscriptions),
     * in local business days (BusinessDay), like the expiry.
     * Only for an active subscription: a frozen one is paused and a
     * pending one has not started.
     */
    public static function remainingDays(?Subscription $subscription, ?Carbon $today = null): ?int
    {
        if ($subscription === null || $subscription->status !== 'active' || $subscription->ends_at === null) {
            return null;
        }

        $today = ($today ?? BusinessDay::today())->copy()->startOfDay();
        $end = $subscription->ends_at->copy()->startOfDay();

        return $end->lt($today) ? 0 : (int) $today->diffInDays($end) + 1;
    }

    /** Current subscriptions first, then the rest, newest first. */
    public function subscriptions(Member $member): LengthAwarePaginator
    {
        return Subscription::query()
            ->with(['plan:id,name,max_freeze_days', 'createdBy:id,name', 'cancelledBy:id,name'])
            ->where('member_id', $member->id)
            ->orderByRaw("CASE WHEN status IN ('active', 'frozen', 'pending') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(self::SUBSCRIPTIONS_PER_PAGE, ['*'], 'subscriptions_page')
            ->withQueryString();
    }

    /** Invoices, newest first, with their refunds and every actor. */
    public function payments(Member $member): LengthAwarePaginator
    {
        return Payment::query()
            ->with([
                'subscription:id,plan_id',
                'subscription.plan:id,name',
                'createdBy:id,name',
                'paidBy:id,name',
                'cancelledBy:id,name',
                'refunds.refundedBy:id,name',
                'refunds.refundedFrom:id,name',
            ])
            ->where('member_id', $member->id)
            ->orderByDesc('id')
            ->paginate(self::PAYMENTS_PER_PAGE, ['*'], 'payments_page')
            ->withQueryString();
    }

    /**
     * The timeline, newest first: one UNION ALL of the six event kinds,
     * paginated in SQL, with the actor (and, for refunds, the drawer
     * owner) joined in. Ties are broken by event kind and record id, so
     * the order is total.
     */
    public function timeline(Member $member): LengthAwarePaginator
    {
        // Missing columns are typed NULLs: PostgreSQL refuses to UNION an
        // untyped NULL (read as text) with a number. The cast names differ
        // per driver (MySQL has no CAST AS BIGINT/TEXT).
        [$int, $text] = match (DB::connection()->getDriverName()) {
            'pgsql' => ['BIGINT', 'TEXT'],
            'mysql', 'mariadb' => ['SIGNED', 'CHAR'],
            default => ['INTEGER', 'TEXT'],
        };
        $nullInt = "CAST(NULL AS {$int})";
        $nullText = "CAST(NULL AS {$text})";
        $nullAmount = 'CAST(NULL AS DECIMAL(10,2))';

        $columns = fn (string $event, string $recordId, string $at, string $actor, ?string $source = null, ?string $subscription = null, ?string $payment = null, ?string $amount = null, ?string $method = null, ?string $plan = null, ?string $reason = null) => sprintf(
            "'%s' as event, %d as event_rank, %s as record_id, %s as occurred_at, %s as actor_id, %s as source_id, %s as subscription_id, %s as payment_id, %s as amount, %s as method, %s as plan_name, %s as reason",
            $event, self::EVENT_RANKS[$event], $recordId, $at, $actor,
            $source ?? $nullInt, $subscription ?? $nullInt, $payment ?? $nullInt, $amount ?? $nullAmount,
            $method ?? $nullText, $plan ?? $nullText, $reason ?? $nullText
        );

        $subscriptions = fn (): QueryBuilder => DB::table('subscriptions')
            ->leftJoin('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->where('subscriptions.member_id', $member->id);
        $payments = fn (): QueryBuilder => DB::table('payments')->where('payments.member_id', $member->id);

        $events = $subscriptions()
            ->whereNotNull('subscriptions.created_at')
            ->selectRaw($columns('subscription_created', 'subscriptions.id', 'subscriptions.created_at', 'subscriptions.created_by', subscription: 'subscriptions.id', plan: 'plans.name'))
            ->unionAll($payments()
                ->whereNotNull('payments.created_at')
                ->selectRaw($columns('invoice_issued', 'payments.id', 'payments.created_at', 'payments.created_by', subscription: 'payments.subscription_id', payment: 'payments.id', amount: 'payments.amount')))
            ->unionAll($payments()
                ->whereNotNull('payments.paid_at')
                ->selectRaw($columns('invoice_paid', 'payments.id', 'payments.paid_at', 'payments.paid_by', subscription: 'payments.subscription_id', payment: 'payments.id', amount: 'payments.amount', method: 'payments.payment_method')))
            ->unionAll($payments()
                ->whereNotNull('payments.cancelled_at')
                ->selectRaw($columns('invoice_cancelled', 'payments.id', 'payments.cancelled_at', 'payments.cancelled_by', subscription: 'payments.subscription_id', payment: 'payments.id', amount: 'payments.amount', reason: 'payments.cancellation_reason')))
            ->unionAll($subscriptions()
                ->whereNotNull('subscriptions.cancelled_at')
                ->selectRaw($columns('subscription_cancelled', 'subscriptions.id', 'subscriptions.cancelled_at', 'subscriptions.cancelled_by', subscription: 'subscriptions.id', plan: 'plans.name', reason: 'subscriptions.cancellation_reason')))
            ->unionAll(DB::table('refunds')
                ->join('payments', 'payments.id', '=', 'refunds.payment_id')
                ->where('payments.member_id', $member->id)
                ->selectRaw($columns('refund', 'refunds.id', 'refunds.refunded_at', 'refunds.refunded_by', 'refunds.refunded_from_user_id', 'payments.subscription_id', 'payments.id', 'refunds.amount', 'refunds.refund_method', reason: 'refunds.reason')));

        return DB::query()
            ->fromSub($events, 'events')
            ->leftJoin('users as actors', 'actors.id', '=', 'events.actor_id')
            ->leftJoin('users as sources', 'sources.id', '=', 'events.source_id')
            ->select('events.*', 'actors.name as actor_name', 'sources.name as source_name')
            ->orderByDesc('events.occurred_at')
            ->orderByDesc('events.event_rank')
            ->orderByDesc('events.record_id')
            ->paginate(self::EVENTS_PER_PAGE, ['*'], 'events_page')
            ->withQueryString();
    }
}
