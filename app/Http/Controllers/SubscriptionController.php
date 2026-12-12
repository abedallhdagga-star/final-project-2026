<?php

namespace App\Http\Controllers;

use App\Http\Requests\CancellationReason;
use App\Models\Member;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\CancellationService;
use App\Services\SubscriptionService;
use App\Support\Money;
use App\Support\Percent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Business-rule violations thrown by the service (BusinessRuleException)
 * are turned into a redirect with the Arabic message in bootstrap/app.php.
 * Other exceptions are not caught here, so their details never reach the UI.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService,
        private readonly CancellationService $cancellationService,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer', Rule::exists('members', 'id')->whereNull('deleted_at')],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'pay_now' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'in:cash,card,transfer'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            ...$this->discountRules(),
        ]);
        $this->authorizeDiscount($request, $validated);

        $subscription = $this->subscriptionService->createSubscription(
            member: Member::findOrFail($validated['member_id']),
            plan: Plan::findOrFail($validated['plan_id']),
            by: $request->user(),
            payNow: (bool) ($validated['pay_now'] ?? false),
            paymentMethod: $validated['payment_method'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
            discountId: isset($validated['discount_id']) ? (int) $validated['discount_id'] : null,
            discountNote: $validated['discount_note'] ?? null,
        );

        $snapshot = $subscription->payments()->with('discount')->first()?->discount;

        return redirect()
            ->route('dashboard')
            ->with('success', $this->withDiscount('subscriptions.flash.created', $snapshot));
    }

    public function renew(Request $request, Subscription $subscription): RedirectResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            ...$this->discountRules(),
        ]);
        $this->authorizeDiscount($request, $validated);

        $invoice = $this->subscriptionService->requestRenewal(
            subscription: $subscription,
            by: $request->user(),
            idempotencyKey: $validated['idempotency_key'] ?? null,
            discountId: isset($validated['discount_id']) ? (int) $validated['discount_id'] : null,
            discountNote: $validated['discount_note'] ?? null,
        );

        return redirect()
            ->route('dashboard')
            ->with('success', $this->withDiscount('subscriptions.flash.renewal_issued', $invoice->discount));
    }

    /**
     * A discount from the catalogue (phase 11-2). The service checks that
     * it exists, is active, valid today and fits the plan, on the locked
     * row, so there is no exists rule here. Any amount sent by the form is
     * ignored: the amounts are computed on the server.
     *
     * @return array<string, array<int, string>>
     */
    private function discountRules(): array
    {
        return [
            'discount_id' => ['nullable', 'integer', 'min:1'],
            'discount_note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** Only staff with apply-discount may send a discount (403 otherwise). */
    private function authorizeDiscount(Request $request, array $validated): void
    {
        if (isset($validated['discount_id'])) {
            abort_unless($request->user()->can('apply-discount'), 403);
        }
    }

    /**
     * The success message, with what was applied when there is a discount
     * snapshot: the price, the discount and the net ("{$key}_with_discount").
     */
    private function withDiscount(string $key, ?PaymentDiscount $snapshot): string
    {
        if ($snapshot === null) {
            return __($key);
        }

        $value = $snapshot->type === 'percent'
            ? Percent::format((int) $snapshot->percent_bp).'%'
            : Money::display(Money::parseCents((string) $snapshot->fixed_amount));

        return __($key.'_with_discount', [
            'name' => $snapshot->name,
            'value' => $value,
            'price' => Money::display(Money::parseCents((string) $snapshot->list_amount)),
            'discount' => Money::display(Money::parseCents((string) $snapshot->discount_amount)),
            'net' => Money::display(Money::parseCents((string) $snapshot->net_amount)),
        ]);
    }

    public function freeze(Subscription $subscription): RedirectResponse
    {
        $this->subscriptionService->freezeSubscription($subscription);

        return redirect()
            ->route('dashboard')
            ->with('success', __('subscriptions.flash.frozen'));
    }

    public function unfreeze(Subscription $subscription): RedirectResponse
    {
        $this->subscriptionService->unfreezeSubscription($subscription);

        return redirect()
            ->route('dashboard')
            ->with('success', __('subscriptions.flash.unfrozen'));
    }

    /**
     * Cancel a subscription (admin only), effective at once. Its unpaid
     * invoices are cancelled with it; paid payments are not touched.
     */
    public function cancel(Request $request, Subscription $subscription): RedirectResponse
    {
        $validated = $request->validate(...CancellationReason::rules());

        $this->cancellationService->cancelSubscription($subscription, $request->user(), $validated['reason']);

        return redirect()
            ->route('dashboard')
            ->with('success', __('subscriptions.flash.cancelled'));
    }
}
