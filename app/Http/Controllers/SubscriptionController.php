<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'member_id'      => ['required', 'integer', 'exists:members,id'],
            'plan_id'        => ['required', 'integer', 'exists:plans,id'],
            'pay_now'        => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'in:cash,card,transfer'],
        ]);

        try {
            $member = Member::findOrFail($validated['member_id']);
            $plan = Plan::findOrFail($validated['plan_id']);
            $payNow = (bool) ($validated['pay_now'] ?? false);

            $this->subscriptionService->createSubscription(
                member: $member,
                plan: $plan,
                payNow: $payNow,
                paymentMethod: $validated['payment_method'] ?? null
            );

            return redirect()
                ->route('dashboard')
                ->with('success', 'تم إنشاء الاشتراك بنجاح.');
        } catch (Throwable $e) {
            return back()
                ->withInput()
                ->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function renew(Subscription $subscription): RedirectResponse
    {
        try {
            $this->subscriptionService->requestRenewal($subscription);

            return redirect()
                ->route('dashboard')
                ->with('success', 'تم إنشاء فاتورة التجديد. سيتجدد الاشتراك تلقائياً فور تسجيل السداد.');
        } catch (Throwable $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function freeze(Subscription $subscription): RedirectResponse
    {
        try {
            $this->subscriptionService->freezeSubscription($subscription);

            return redirect()
                ->route('dashboard')
                ->with('success', 'تم تجميد الاشتراك مؤقتاً.');
        } catch (Throwable $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function unfreeze(Subscription $subscription): RedirectResponse
    {
        try {
            $this->subscriptionService->unfreezeSubscription($subscription);

            return redirect()
                ->route('dashboard')
                ->with('success', 'تم فك التجميد وتعويض أيام التجميد في تاريخ الانتهاء.');
        } catch (Throwable $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }
}