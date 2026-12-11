<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Concerns\LocksMembers;
use App\Services\Concerns\LocksPayments;
use App\Support\BusinessDay;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

class SubscriptionService
{
    use LocksMembers, LocksPayments;

    /**
     * $by is the logged-in staff member (from the authenticated session,
     * never from request input). It is recorded as the subscription's and
     * the invoice's created_by, and as paid_by when paid now.
     */
    public function createSubscription(
        Member $member,
        Plan $plan,
        User $by,
        bool $payNow = false,
        ?string $paymentMethod = null,
        ?string $idempotencyKey = null
    ): Subscription {
        return $this->idempotent($idempotencyKey, function () use ($member, $plan, $by, $payNow, $paymentMethod, $idempotencyKey) {
            return DB::transaction(function () use ($member, $plan, $by, $payNow, $paymentMethod, $idempotencyKey) {
                // Lock the member row so two concurrent requests for the same
                // member are serialized and the dues check below stays valid.
                $lockedMember = $this->lockMember($member->id);
                $this->ensureNoDuplicateRequest($idempotencyKey);
                $this->ensureMemberCanSubscribe($lockedMember);

                // Read the plan again inside the transaction (shared lock, so
                // it can't be deactivated or repriced until this commits) and
                // refuse inactive plans even if the form was stale or forged.
                $plan = Plan::whereKey($plan->id)->sharedLock()->firstOrFail();
                if (! $plan->is_active) {
                    throw new BusinessRuleException('هذه الباقة معطّلة ولا يمكن الاشتراك فيها.');
                }

                if ($lockedMember->hasUnpaidDues()) {
                    throw new BusinessRuleException(
                        'لا يمكن إنشاء اشتراك جديد لوجود مستحقات مالية سابقة بقيمة: '.$lockedMember->unpaidAmount()
                    );
                }

                if ($payNow && ! $paymentMethod) {
                    throw new BusinessRuleException('يجب تحديد وسيلة الدفع عند اختيار الدفع الفوري.');
                }

                // The local business day (Asia/Hebron), not the UTC date.
                $startsAt = BusinessDay::today();
                $endsAt = $startsAt->copy()->addDays($plan->duration_days);

                $subscription = new Subscription([
                    'member_id' => $lockedMember->id,
                    'plan_id' => $plan->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => $payNow ? 'active' : 'pending',
                ]);
                $subscription->created_by = $by->id;
                $subscription->save();

                $payment = new Payment([
                    'member_id' => $lockedMember->id,
                    'subscription_id' => $subscription->id,
                    'amount' => $plan->price,
                    'status' => $payNow ? 'paid' : 'unpaid',
                    'payment_method' => $payNow ? $paymentMethod : null,
                    'paid_at' => $payNow ? now() : null,
                    'notes' => 'رسوم اشتراك: '.$plan->name,
                    'idempotency_key' => $idempotencyKey,
                    'duration_days' => $plan->duration_days,
                ]);
                $payment->created_by = $by->id;
                $payment->paid_by = $payNow ? $by->id : null;
                $payment->save();

                return $subscription;
            });
        });
    }

    /**
     * A renewal adds an unpaid invoice to the same subscription (it does not
     * create a new subscription); $by is recorded as that invoice's
     * created_by. Paying it later records paid_by (recordPayment).
     */
    public function requestRenewal(Subscription $subscription, User $by, ?string $idempotencyKey = null): Payment
    {
        return $this->idempotent($idempotencyKey, function () use ($subscription, $by, $idempotencyKey) {
            return DB::transaction(function () use ($subscription, $by, $idempotencyKey) {
                // Same lock order as createSubscription (member first), then the
                // subscription, so the checks below use the current state.
                $member = $this->lockMember($subscription->member_id);
                $lockedSub = Subscription::whereKey($subscription->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Read the plan inside the transaction with a shared lock, so
                // the price and duration copied onto the invoice are the ones
                // in force now and can't change until this commits.
                $lockedSub->setRelation(
                    'plan',
                    Plan::whereKey($lockedSub->plan_id)->sharedLock()->firstOrFail()
                );

                $this->ensureNoDuplicateRequest($idempotencyKey);
                $this->ensureMemberCanSubscribe($member);

                if ($member->hasUnpaidDues()) {
                    throw new BusinessRuleException(
                        'لا يمكن تجديد الاشتراك لوجود مستحقات سابقة غير مسددة بقيمة: '.$member->unpaidAmount()
                    );
                }

                if (in_array($lockedSub->status, ['frozen', 'cancelled'])) {
                    throw new BusinessRuleException('لا يمكن طلب تجديد لاشتراك مجمد أو ملغى.');
                }

                $invoice = new Payment([
                    'member_id' => $member->id,
                    'subscription_id' => $lockedSub->id,
                    'amount' => $lockedSub->plan->price,
                    'status' => 'unpaid',
                    'notes' => 'تجديد اشتراك: '.$lockedSub->plan->name,
                    'idempotency_key' => $idempotencyKey,
                    'duration_days' => $lockedSub->plan->duration_days,
                ]);
                $invoice->created_by = $by->id;
                $invoice->save();

                return $invoice;
            });
        });
    }

    /** $by (the logged-in staff member) is recorded as the invoice's paid_by. */
    public function recordPayment(Payment $payment, User $by, string $paymentMethod = 'cash'): Payment
    {
        return DB::transaction(function () use ($payment, $by, $paymentMethod) {
            // Same lock order as cancellations: member, then payment, then
            // subscription. On MySQL, changing payments.status updates the
            // (member_id, status) index that backs the member foreign key,
            // so InnoDB takes a shared lock on the member row; a cancel that
            // already holds the member and waits for this payment would
            // otherwise deadlock with us.
            $this->lockMember($payment->member_id);
            $lockedPayment = $this->lockPayment($payment->id);

            match ($lockedPayment->status) {
                'unpaid' => null,
                'paid' => throw new BusinessRuleException('هذه الدفعة مسددة بالفعل.'),
                'cancelled' => throw new BusinessRuleException('هذه الفاتورة ملغاة ولا يمكن تسديدها.'),
                default => throw new BusinessRuleException('لا يمكن تسديد هذه الفاتورة.'),
            };

            $lockedPayment->fill([
                'status' => 'paid',
                'payment_method' => $paymentMethod,
                'paid_at' => now(),
            ]);
            $lockedPayment->paid_by = $by->id;
            $lockedPayment->save();

            if ($lockedPayment->subscription_id) {
                $subscription = Subscription::whereKey($lockedPayment->subscription_id)
                    ->lockForUpdate()
                    ->first();

                if ($subscription) {
                    // Grant the duration fixed on the invoice when it was
                    // created, not the plan's current duration.
                    $durationDays = $this->invoiceDurationDays($lockedPayment, $subscription);

                    $today = BusinessDay::today();

                    if ($subscription->status === 'pending') {
                        $startsAt = $today;
                        $subscription->update([
                            'starts_at' => $startsAt,
                            'ends_at' => $startsAt->copy()->addDays($durationDays),
                            'status' => 'active',
                        ]);
                    } elseif (in_array($subscription->status, ['active', 'expired'])) {
                        // An active subscription still running after today
                        // is extended from its end date; otherwise (expired,
                        // or ending today or earlier) from today. Compared as
                        // local business dates, like the expiry.
                        $baseDate = ($subscription->status === 'active' && $subscription->ends_at->gt($today))
                            ? $subscription->ends_at->copy()
                            : $today->copy();

                        $subscription->update([
                            'ends_at' => $baseDate->addDays($durationDays),
                            'status' => 'active',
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
                throw new BusinessRuleException('يمكن تجميد الاشتراكات النشطة فقط.');
            }

            if ($lockedSub->frozen_days_used >= $lockedSub->plan->max_freeze_days) {
                throw new BusinessRuleException('تم استنفاذ الحد الأقصى لأيام التجميد المسموحة في هذه الباقة.');
            }

            $lockedSub->update([
                'status' => 'frozen',
                'frozen_at' => BusinessDay::today(),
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

            if ($lockedSub->status !== 'frozen' || ! $lockedSub->frozen_at) {
                throw new BusinessRuleException('هذا الاشتراك ليس في حالة تجميد حالياً.');
            }

            $frozenDays = max(0, $lockedSub->frozen_at->diffInDays(BusinessDay::today()));
            $remainingAllowed = max(0, $lockedSub->plan->max_freeze_days - $lockedSub->frozen_days_used);
            $compensatedDays = min($frozenDays, $remainingAllowed);

            $lockedSub->update([
                'status' => 'active',
                'ends_at' => $lockedSub->ends_at->copy()->addDays($compensatedDays),
                'frozen_days_used' => $lockedSub->frozen_days_used + $compensatedDays,
                'frozen_at' => null,
            ]);

            return $lockedSub->fresh();
        });
    }

    /**
     * Move every `active` subscription whose end date has passed to
     * `expired`. The member keeps access for the whole `ends_at` day (the
     * owner's decision), so a subscription expires on the day after
     * `ends_at`, never on or before it. Days are local business days
     * (BusinessDay, Asia/Hebron): it expires from local midnight.
     *
     * Frozen subscriptions are skipped (unfreezing moves their end date),
     * and so are pending, cancelled and already expired ones.
     *
     * This is one conditional UPDATE, so it is atomic and idempotent: a
     * second run (or two overlapping runs) changes nothing more. The status
     * condition is evaluated again when each row is written, so a
     * subscription that `recordPayment` has just extended (it holds the
     * row lock and sets a future `ends_at`) is not expired by mistake.
     *
     * @return int Number of subscriptions moved to `expired`.
     */
    public function expireEndedSubscriptions(?Carbon $today = null): int
    {
        $today = ($today ?? BusinessDay::today())->copy()->startOfDay();

        return Subscription::query()
            ->where('status', 'active')
            ->whereDate('ends_at', '<', $today)
            ->update(['status' => 'expired']);
    }

    /**
     * The number of days an invoice grants when it is paid: the plan
     * duration copied onto the invoice when it was created.
     */
    private function invoiceDurationDays(Payment $payment, Subscription $subscription): int
    {
        if ($payment->duration_days === null) {
            // Every invoice for a subscription gets its duration when it is
            // created, and the migration filled older unpaid ones. Never fall
            // back to the plan's current duration: it may have changed.
            throw new LogicException("Invoice {$payment->id} has no fixed duration.");
        }

        return $payment->duration_days;
    }

    /**
     * Deleted and deactivated members cannot get new subscriptions or
     * renewals. Their existing invoices can still be paid.
     */
    private function ensureMemberCanSubscribe(Member $member): void
    {
        if ($member->trashed()) {
            throw new BusinessRuleException('هذا المشترك محذوف.');
        }

        if (! $member->isActive()) {
            throw new BusinessRuleException('هذا المشترك معطّل. يجب تفعيله قبل إنشاء اشتراك أو تجديده.');
        }
    }

    /**
     * Refuse a form that was already processed (double click, browser
     * resubmit). The key is generated per form render in the dashboard.
     */
    private function ensureNoDuplicateRequest(?string $idempotencyKey): void
    {
        if ($idempotencyKey !== null && Payment::where('idempotency_key', $idempotencyKey)->exists()) {
            throw new BusinessRuleException('تمت معالجة هذا الطلب مسبقاً.');
        }
    }

    /**
     * If two submissions with the same key race past the check above, the
     * unique index on payments.idempotency_key rejects the second insert and
     * its transaction is rolled back.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function idempotent(?string $idempotencyKey, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null && Payment::where('idempotency_key', $idempotencyKey)->exists()) {
                throw new BusinessRuleException('تمت معالجة هذا الطلب مسبقاً.');
            }

            throw $e;
        }
    }
}
