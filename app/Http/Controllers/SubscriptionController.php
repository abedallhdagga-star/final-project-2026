<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\SubscriptionService;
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
        private readonly SubscriptionService $subscriptionService
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer', Rule::exists('members', 'id')->whereNull('deleted_at')],
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'pay_now' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'in:cash,card,transfer'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);

        $this->subscriptionService->createSubscription(
            member: Member::findOrFail($validated['member_id']),
            plan: Plan::findOrFail($validated['plan_id']),
            payNow: (bool) ($validated['pay_now'] ?? false),
            paymentMethod: $validated['payment_method'] ?? null,
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم إنشاء الاشتراك بنجاح.');
    }

    public function renew(Request $request, Subscription $subscription): RedirectResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);

        $this->subscriptionService->requestRenewal(
            $subscription,
            $validated['idempotency_key'] ?? null,
        );

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم إنشاء فاتورة التجديد. سيتجدد الاشتراك تلقائياً فور تسجيل السداد.');
    }

    public function freeze(Subscription $subscription): RedirectResponse
    {
        $this->subscriptionService->freezeSubscription($subscription);

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم تجميد الاشتراك مؤقتاً.');
    }

    public function unfreeze(Subscription $subscription): RedirectResponse
    {
        $this->subscriptionService->unfreezeSubscription($subscription);

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم فك التجميد وتعويض أيام التجميد في تاريخ الانتهاء.');
    }
}
