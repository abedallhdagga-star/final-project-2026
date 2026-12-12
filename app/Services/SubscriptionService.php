<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Concerns\LocksMembers;
use App\Services\Concerns\LocksPayments;
use App\Support\BusinessDay;
use App\Support\DiscountCalculator;
use App\Support\Money;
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
     *
     * With $discountId (phase 11-2) the invoice is issued at the discounted
     * net amount, and its permanent snapshot (PaymentDiscount) is written in
     * the same transaction. Without it nothing changes.
     */
    public function createSubscription(
        Member $member,
        Plan $plan,
        User $by,
        bool $payNow = false,
        ?string $paymentMethod = null,
        ?string $idempotencyKey = null,
        ?int $discountId = null,
        ?string $discountNote = null,
    ): Subscription {
        return $this->idempotent($idempotencyKey, function () use ($member, $plan, $by, $payNow, $paymentMethod, $idempotencyKey, $discountId, $discountNote) {
            return DB::transaction(function () use ($member, $plan, $by, $payNow, $paymentMethod, $idempotencyKey, $discountId, $discountNote) {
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
                    throw new BusinessRuleException(__('subscriptions.errors.plan_inactive'));
                }

                if ($lockedMember->hasUnpaidDues()) {
                    throw new BusinessRuleException(
                        __('subscriptions.errors.create_has_dues', ['amount' => $lockedMember->unpaidAmount()])
                    );
                }

                if ($payNow && ! $paymentMethod) {
                    throw new BusinessRuleException(__('subscriptions.errors.method_required'));
                }

                $discount = $this->discountFor($discountId, $plan);
                $amounts = $discount ? $this->discountAmounts($discount, $plan) : null;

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
                    'amount' => $amounts ? Money::format($amounts['net']) : $plan->price,
                    'status' => $payNow ? 'paid' : 'unpaid',
                    'payment_method' => $payNow ? $paymentMethod : null,
                    'paid_at' => $payNow ? now() : null,
                    // Stored data (printed as is on receipts), so it is not
                    // translated: it stays the same whatever the staff's language.
                    'notes' => 'رسوم اشتراك: '.$plan->name,
                    'idempotency_key' => $idempotencyKey,
                    'duration_days' => $plan->duration_days,
                ]);
                $payment->created_by = $by->id;
                $payment->paid_by = $payNow ? $by->id : null;
                $payment->save();

                if ($discount) {
                    $this->recordDiscount($payment, $discount, $amounts, $by, $discountNote);
                }

                return $subscription;
            });
        });
    }

    /**
     * A renewal adds an unpaid invoice to the same subscription (it does not
     * create a new subscription); $by is recorded as that invoice's
     * created_by. Paying it later records paid_by (recordPayment).
     *
     * With $discountId the invoice is issued at the discounted net amount
     * with its snapshot, like createSubscription. The discount must fit the
     * subscription's plan, which may be inactive by now.
     */
    public function requestRenewal(
        Subscription $subscription,
        User $by,
        ?string $idempotencyKey = null,
        ?int $discountId = null,
        ?string $discountNote = null,
    ): Payment {
        return $this->idempotent($idempotencyKey, function () use ($subscription, $by, $idempotencyKey, $discountId, $discountNote) {
            return DB::transaction(function () use ($subscription, $by, $idempotencyKey, $discountId, $discountNote) {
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
                        __('subscriptions.errors.renew_has_dues', ['amount' => $member->unpaidAmount()])
                    );
                }

                if (in_array($lockedSub->status, ['frozen', 'cancelled'])) {
                    throw new BusinessRuleException(__('subscriptions.errors.renew_not_allowed'));
                }

                $discount = $this->discountFor($discountId, $lockedSub->plan);
                $amounts = $discount ? $this->discountAmounts($discount, $lockedSub->plan) : null;

                $invoice = new Payment([
                    'member_id' => $member->id,
                    'subscription_id' => $lockedSub->id,
                    'amount' => $amounts ? Money::format($amounts['net']) : $lockedSub->plan->price,
                    'status' => 'unpaid',
                    'notes' => 'تجديد اشتراك: '.$lockedSub->plan->name,
                    'idempotency_key' => $idempotencyKey,
                    'duration_days' => $lockedSub->plan->duration_days,
                ]);
                $invoice->created_by = $by->id;
                $invoice->save();

                if ($discount) {
                    $this->recordDiscount($invoice, $discount, $amounts, $by, $discountNote);
                }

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
                'paid' => throw new BusinessRuleException(__('payments.errors.already_paid')),
                'cancelled' => throw new BusinessRuleException(__('payments.errors.cancelled_cannot_pay')),
                default => throw new BusinessRuleException(__('payments.errors.cannot_pay')),
            };

            // Lock the subscription (still after the member and the payment)
            // before writing anything: an invoice of a frozen subscription is
            // refused, so it stays unpaid and the subscription unchanged.
            // Paying it would grant no days (only pending, active and expired
            // subscriptions are extended); it can be paid once unfrozen.
            $subscription = $lockedPayment->subscription_id
                ? Subscription::whereKey($lockedPayment->subscription_id)->lockForUpdate()->first()
                : null;

            if ($subscription?->status === 'frozen') {
                throw new BusinessRuleException(__('payments.errors.subscription_frozen'));
            }

            $lockedPayment->fill([
                'status' => 'paid',
                'payment_method' => $paymentMethod,
                'paid_at' => now(),
            ]);
            $lockedPayment->paid_by = $by->id;
            $lockedPayment->save();

            if ($lockedPayment->subscription_id) {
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
                throw new BusinessRuleException(__('subscriptions.errors.freeze_active_only'));
            }

            if ($lockedSub->frozen_days_used >= $lockedSub->plan->max_freeze_days) {
                throw new BusinessRuleException(__('subscriptions.errors.freeze_limit'));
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
                throw new BusinessRuleException(__('subscriptions.errors.not_frozen'));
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
     * The discount to apply to an invoice for $plan (the plan read under a
     * shared lock), read with a shared lock after the plan: it can't be
     * disabled, re-dated, changed or deleted until this invoice commits,
     * and DiscountService (FOR UPDATE on the same row) sees the snapshot
     * once it gets the row. On SQLite the transaction already holds the
     * database write lock (lockMember).
     */
    private function discountFor(?int $discountId, Plan $plan): ?Discount
    {
        if ($discountId === null) {
            return null;
        }

        $discount = Discount::whereKey($discountId)->sharedLock()->first();
        if ($discount === null) {
            throw new BusinessRuleException(__('subscriptions.errors.discount_missing'));
        }

        if (! $discount->is_active) {
            throw new BusinessRuleException(__('subscriptions.errors.discount_disabled'));
        }

        // Validity dates are local business dates, both inclusive.
        if ($discount->availability(BusinessDay::todayString()) !== 'available') {
            throw new BusinessRuleException(__('subscriptions.errors.discount_not_valid_today'));
        }

        if ($discount->plan_id !== null && (int) $discount->plan_id !== (int) $plan->id) {
            throw new BusinessRuleException(__('subscriptions.errors.discount_other_plan'));
        }

        return $discount;
    }

    /**
     * @return array{list: int, discount: int, net: int} cents
     */
    private function discountAmounts(Discount $discount, Plan $plan): array
    {
        return DiscountCalculator::calculate(
            Money::parseCents((string) $plan->price),
            $discount->type,
            $discount->percent_bp,
            $discount->fixed_amount === null ? null : (string) $discount->fixed_amount,
        );
    }

    /**
     * The invoice's permanent snapshot of the discount as it is now (the
     * locked row), in the invoice's transaction. Its net_amount is the
     * invoice amount (the trigger check_payment_discounts_net checks it).
     *
     * @param  array{list: int, discount: int, net: int}  $amounts
     */
    private function recordDiscount(Payment $payment, Discount $discount, array $amounts, User $by, ?string $note): PaymentDiscount
    {
        $snapshot = new PaymentDiscount;
        $snapshot->payment_id = $payment->id;
        $snapshot->discount_id = $discount->id;
        $snapshot->applied_by = $by->id;
        $snapshot->name = $discount->name;
        $snapshot->type = $discount->type;
        $snapshot->percent_bp = $discount->percent_bp;
        $snapshot->fixed_amount = $discount->fixed_amount;
        $snapshot->list_amount = Money::format($amounts['list']);
        $snapshot->discount_amount = Money::format($amounts['discount']);
        $snapshot->net_amount = Money::format($amounts['net']);
        $snapshot->note = filled($note) ? $note : null;
        $snapshot->save();

        $payment->setRelation('discount', $snapshot);

        return $snapshot;
    }

    /**
     * Deleted and deactivated members cannot get new subscriptions or
     * renewals. Their existing invoices can still be paid.
     */
    private function ensureMemberCanSubscribe(Member $member): void
    {
        if ($member->trashed()) {
            throw new BusinessRuleException(__('members.errors.deleted'));
        }

        if (! $member->isActive()) {
            throw new BusinessRuleException(__('members.errors.inactive'));
        }
    }

    /**
     * Refuse a form that was already processed (double click, browser
     * resubmit). The key is generated per form render in the dashboard.
     */
    private function ensureNoDuplicateRequest(?string $idempotencyKey): void
    {
        if ($idempotencyKey !== null && Payment::where('idempotency_key', $idempotencyKey)->exists()) {
            throw new BusinessRuleException(__('payments.errors.already_processed'));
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
                throw new BusinessRuleException(__('payments.errors.already_processed'));
            }

            throw $e;
        }
    }
}
