<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Concerns\LocksMembers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling unpaid invoices and subscriptions. Nothing is deleted: the
 * row gets status `cancelled` plus who cancelled it, when and why. Paid
 * payments, refunds, dates and the duration fixed on an invoice are never
 * changed.
 *
 * Lock order: member, then the subscription's unpaid payments, then the
 * subscription. recordPayment locks payment then subscription, so the two
 * can't deadlock, and whichever runs second sees the other's result.
 */
class CancellationService
{
    use LocksMembers;

    /**
     * Cancel one unpaid invoice (admin or cashier). If it belongs to a
     * pending subscription, that subscription can no longer start, so it
     * is cancelled with it, with the same reason (owner's decision).
     */
    public function cancelInvoice(Payment $payment, User $user, string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $user, $reason) {
            $this->lockMember($payment->member_id);
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            match ($locked->status) {
                'unpaid' => null,
                'paid' => throw new BusinessRuleException(__('payments.errors.cancel_paid')),
                'cancelled' => throw new BusinessRuleException(__('payments.errors.already_cancelled')),
                default => throw new BusinessRuleException(__('payments.errors.cannot_cancel')),
            };

            $now = Carbon::now();
            $this->markCancelled(collect([$locked]), $user, $reason, $now);

            if ($locked->subscription_id !== null) {
                $subscription = Subscription::whereKey($locked->subscription_id)->lockForUpdate()->firstOrFail();

                if ($subscription->status === 'pending') {
                    // Its other unpaid invoices (none in normal use) go too.
                    $this->markCancelled($this->lockUnpaidInvoices($subscription->id), $user, $reason, $now);
                    $this->markSubscriptionCancelled($subscription, $user, $reason, $now);
                }
            }

            return $locked->fresh();
        });
    }

    /**
     * Cancel an active, frozen or pending subscription (admin only). It
     * stops at once: the status becomes `cancelled`, so it no longer counts
     * as active and can't be renewed, frozen or expired. Its dates stay as
     * they were, as the record of the period that was sold. Every unpaid
     * invoice of the subscription is cancelled with it (owner's decision);
     * paid payments are not touched and no refund is created.
     */
    public function cancelSubscription(Subscription $subscription, User $user, string $reason): Subscription
    {
        return DB::transaction(function () use ($subscription, $user, $reason) {
            $this->lockMember($subscription->member_id);
            $invoices = $this->lockUnpaidInvoices($subscription->id);
            $locked = Subscription::whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            match ($locked->status) {
                'active', 'frozen', 'pending' => null,
                'cancelled' => throw new BusinessRuleException(__('subscriptions.errors.already_cancelled')),
                'expired' => throw new BusinessRuleException(__('subscriptions.errors.cancel_expired')),
                default => throw new BusinessRuleException(__('subscriptions.errors.cancel_not_allowed')),
            };

            $now = Carbon::now();
            $this->markCancelled($invoices, $user, $reason, $now);
            $this->markSubscriptionCancelled($locked, $user, $reason, $now);

            return $locked->fresh();
        });
    }

    /**
     * @return Collection<int, Payment>
     */
    private function lockUnpaidInvoices(int $subscriptionId): Collection
    {
        return Payment::where('subscription_id', $subscriptionId)
            ->where('status', 'unpaid')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            // A payment paid while we waited for its lock is left alone.
            ->filter(fn (Payment $payment) => $payment->status === 'unpaid');
    }

    /**
     * @param  Collection<int, Payment>  $payments
     */
    private function markCancelled(Collection $payments, User $user, string $reason, Carbon $now): void
    {
        foreach ($payments as $payment) {
            $payment->update([
                'status' => 'cancelled',
                'cancelled_at' => $now,
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
            ]);
        }
    }

    private function markSubscriptionCancelled(Subscription $subscription, User $user, string $reason, Carbon $now): void
    {
        $subscription->update([
            'status' => 'cancelled',
            'cancelled_at' => $now,
            'cancelled_by' => $user->id,
            'cancellation_reason' => $reason,
        ]);
    }
}
