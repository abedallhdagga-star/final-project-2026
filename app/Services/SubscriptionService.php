<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{

    public function createSubscription(
        Member $member,
        Plan $plan,
        bool $payNow = false,
        ?string $paymentMethod = null
    ): Subscription {
        if ($member->hasUnpaidDues()) {
            throw new Exception(
                'لا يمكن إنشاء اشتراك جديد لوجود مستحقات مالية سابقة بقيمة: ' . $member->unpaidAmount()
            );
        }

        if ($payNow && !$paymentMethod) {
            throw new Exception('يجب تحديد وسيلة الدفع عند اختيار الدفع الفوري.');
        }

        return DB::transaction(function () use ($member, $plan, $payNow, $paymentMethod) {
            $startsAt = Carbon::today();
            $endsAt = $startsAt->copy()->addDays($plan->duration_days);

            $subscription = Subscription::create([
                'member_id' => $member->id,
                'plan_id'   => $plan->id,
                'starts_at' => $startsAt,
                'ends_at'   => $endsAt,
                'status'    => $payNow ? 'active' : 'pending',
            ]);

            Payment::create([
                'member_id'       => $member->id,
                'subscription_id' => $subscription->id,
                'amount'          => $plan->price,
                'status'          => $payNow ? 'paid' : 'unpaid',
                'payment_method'  => $payNow ? $paymentMethod : null,
                'paid_at'         => $payNow ? now() : null,
                'notes'           => 'رسوم اشتراك: ' . $plan->name,
            ]);

            return $subscription;
        });
    }

    public function requestRenewal(Subscription $subscription): Payment
    {
        $member = $subscription->member;

        if ($member->hasUnpaidDues()) {
            throw new Exception(
                'لا يمكن تجديد الاشتراك لوجود مستحقات سابقة غير مسددة بقيمة: ' . $member->unpaidAmount()
            );
        }

        if (in_array($subscription->status, ['frozen', 'cancelled'])) {
            throw new Exception('لا يمكن طلب تجديد لاشتراك مجمد أو ملغى.');
        }

        $subscription->loadMissing('plan');

        return Payment::create([
            'member_id'       => $member->id,
            'subscription_id' => $subscription->id,
            'amount'          => $subscription->plan->price,
            'status'          => 'unpaid',
            'notes'           => 'تجديد اشتراك: ' . $subscription->plan->name,
        ]);
    }


    public function recordPayment(Payment $payment, string $paymentMethod = 'cash'): Payment
    {
        return DB::transaction(function () use ($payment, $paymentMethod) {
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status === 'paid') {
                throw new Exception('هذه الدفعة مسددة بالفعل.');
            }

            $lockedPayment->update([
                'status'         => 'paid',
                'payment_method' => $paymentMethod,
                'paid_at'        => now(),
            ]);

            if ($lockedPayment->subscription_id) {
                $subscription = Subscription::with('plan')
                    ->whereKey($lockedPayment->subscription_id)
                    ->lockForUpdate()
                    ->first();

                if ($subscription) {
                    $durationDays = $subscription->plan->duration_days;

                    if ($subscription->status === 'pending') {
                        $startsAt = Carbon::today();
                        $subscription->update([
                            'starts_at' => $startsAt,
                            'ends_at'   => $startsAt->copy()->addDays($durationDays),
                            'status'    => 'active',
                        ]);
                    } elseif (in_array($subscription->status, ['active', 'expired'])) {
                        $baseDate = ($subscription->status === 'active' && $subscription->ends_at->isFuture())
                            ? $subscription->ends_at->copy()
                            : Carbon::today();

                        $subscription->update([
                            'ends_at' => $baseDate->addDays($durationDays),
                            'status'  => 'active',
                        ]);
                    }
                }
            }

            return $lockedPayment->fresh();
        });
    }

    public function freezeSubscription(Subscription $subscription): Subscription
    {
        return DB::transaction(function () use ($subscription) {
            $lockedSub = Subscription::with('plan')
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSub->status !== 'active') {
                throw new Exception('يمكن تجميد الاشتراكات النشطة فقط.');
            }

            if ($lockedSub->frozen_days_used >= $lockedSub->plan->max_freeze_days) {
                throw new Exception('تم استنفاذ الحد الأقصى لأيام التجميد المسموحة في هذه الباقة.');
            }

            $lockedSub->update([
                'status'    => 'frozen',
                'frozen_at' => Carbon::today(),
            ]);

            return $lockedSub->fresh();
        });
    }

    public function unfreezeSubscription(Subscription $subscription): Subscription
    {
        return DB::transaction(function () use ($subscription) {
            $lockedSub = Subscription::with('plan')
                ->whereKey($subscription->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSub->status !== 'frozen' || !$lockedSub->frozen_at) {
                throw new Exception('هذا الاشتراك ليس في حالة تجميد حالياً.');
            }

            $frozenDays = max(0, $lockedSub->frozen_at->diffInDays(Carbon::today()));
            $remainingAllowed = max(0, $lockedSub->plan->max_freeze_days - $lockedSub->frozen_days_used);
            $compensatedDays = min($frozenDays, $remainingAllowed);

            $lockedSub->update([
                'status'           => 'active',
                'ends_at'          => $lockedSub->ends_at->copy()->addDays($compensatedDays),
                'frozen_days_used' => $lockedSub->frozen_days_used + $compensatedDays,
                'frozen_at'        => null,
            ]);

            return $lockedSub->fresh();
        });
    }
}