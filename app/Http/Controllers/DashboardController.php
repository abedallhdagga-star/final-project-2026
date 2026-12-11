<?php

namespace App\Http\Controllers;

use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionAlertService;
use App\Support\BusinessDay;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public const PER_PAGE = 15;

    public function index(): View
    {
        // Unpaid total per member in the same query (no N+1).
        $members = Member::query()
            ->withSum(['payments as unpaid_amount' => fn ($q) => $q->where('status', 'unpaid')], 'amount')
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'members_page')
            ->withQueryString();

        // Only the columns the "create subscription" select needs, only
        // active members, and only for users who can see that form.
        $memberOptions = Gate::allows('create-subscription')
            ? Member::query()->where('status', Member::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name', 'phone'])
            : collect();

        // One query for both uses: the plans table (admins see every plan,
        // cashiers only active ones) and the "create subscription" select
        // (active plans only).
        $allPlans = Plan::query()->orderByDesc('is_active')->orderBy('price')->orderBy('id')->get();
        $plans = $allPlans->where('is_active', true)->values();
        $visiblePlans = Gate::allows('manage-plans') ? $allPlans : $plans;

        $subscriptions = Subscription::with(['member:id,name,deleted_at', 'plan:id,name,max_freeze_days', 'cancelledBy:id,name', 'createdBy:id,name'])
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'subscriptions_page')
            ->withQueryString();

        $payments = Payment::with(['member:id,name,deleted_at', 'subscription:id,status', 'cancelledBy:id,name', 'createdBy:id,name', 'paidBy:id,name', 'refunds.refundedBy:id,name', 'refunds.refundedFrom:id,name'])
            ->latest()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'payments_page')
            ->withQueryString();

        // The refund form asks whose cash drawer the money leaves: active
        // staff accounts only, and only for users who can refund.
        $refundSources = Gate::allows('refund-payment')
            ? User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            : collect();

        $discountOptions = Gate::allows('apply-discount') ? $this->availableDiscounts() : collect();

        [$stats, $endingSoon] = $this->statistics(memberCount: $members->total());

        return view('dashboard', compact('stats', 'endingSoon', 'members', 'memberOptions', 'plans', 'visiblePlans', 'subscriptions', 'payments', 'refundSources', 'discountOptions'));
    }

    /**
     * The discounts offered in the create and renew forms (phase 11-2):
     * active and valid on today's local business date, with the plan name
     * in the same query. The service checks all of this again on the
     * locked row when the form is sent.
     */
    private function availableDiscounts()
    {
        $today = BusinessDay::todayString();

        return Discount::query()
            ->leftJoin('plans', 'plans.id', '=', 'discounts.plan_id')
            ->where('discounts.is_active', true)
            ->where(fn ($q) => $q->whereNull('discounts.valid_from')->orWhereDate('discounts.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('discounts.valid_until')->orWhereDate('discounts.valid_until', '>=', $today))
            ->orderBy('discounts.name')
            ->orderBy('discounts.id')
            ->get(['discounts.id', 'discounts.name', 'discounts.type', 'discounts.percent_bp', 'discounts.fixed_amount', 'discounts.plan_id', 'plans.name as plan_name']);
    }

    /**
     * Totals for the summary cards, computed in SQL (COUNT / SUM with
     * GROUP BY): two queries whatever the number of rows, plus one for the
     * refunds total when the user can see the reports (admins). The member
     * count reuses the members paginator's COUNT query. The "ending soon"
     * card (phase 9A) is returned apart: [count, days].
     *
     * @return array{0: array{members: int, subscriptions: int, subscriptions_by_status: array<string, int>, unpaid_count: int, unpaid_amount: float, paid_count: int, paid_amount: float, paid_cents: int, refunded_cents: int|null, net_cents: int|null}, 1: array{count: int, days: int}}
     */
    private function statistics(int $memberCount): array
    {
        // The "ending soon" card is a conditional SUM in this same query
        // (no query of its own; same rules as the alerts page).
        $alertDays = SubscriptionAlertService::defaultDays();
        [$endingSoonSql, $endingSoonBindings] = SubscriptionAlertService::endingSoonCountSql($alertDays);
        $subscriptionRows = Subscription::query()
            ->selectRaw('status, COUNT(*) as aggregate, '.$endingSoonSql.' as ending_soon', $endingSoonBindings)
            ->groupBy('status')
            ->get();
        $subscriptionsByStatus = $subscriptionRows
            ->pluck('aggregate', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();
        $endingSoon = (int) $subscriptionRows->sum(fn ($row) => (int) $row->ending_soon);

        $payments = Payment::query()
            ->selectRaw('status, COUNT(*) as count, SUM(amount) as total, '.Money::sumCentsSql('amount').' as cents')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        // Net revenue = paid total (same rows as the paid card) − every
        // refund, in whole cents. Refunds are admin-only data.
        $paidCents = Money::cents($payments['paid']->cents ?? 0);
        $refundedCents = Gate::allows('view-reports')
            ? Money::cents(Refund::query()->selectRaw(Money::sumCentsSql('amount').' as cents')->value('cents'))
            : null;

        $stats = [
            'members' => $memberCount, // the paginator already counted them
            'subscriptions' => array_sum($subscriptionsByStatus),
            'subscriptions_by_status' => $subscriptionsByStatus,
            'unpaid_count' => (int) ($payments['unpaid']->count ?? 0),
            'unpaid_amount' => round((float) ($payments['unpaid']->total ?? 0), 2),
            'paid_count' => (int) ($payments['paid']->count ?? 0),
            'paid_amount' => round((float) ($payments['paid']->total ?? 0), 2),
            'paid_cents' => $paidCents,
            'refunded_cents' => $refundedCents,
            'net_cents' => $refundedCents === null ? null : $paidCents - $refundedCents,
        ];

        return [$stats, ['count' => $endingSoon, 'days' => $alertDays]];
    }
}
