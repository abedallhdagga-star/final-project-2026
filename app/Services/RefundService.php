<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Concerns\LocksPayments;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Refunds (admin only). A refund is a new row in `refunds`; the payment it
 * belongs to keeps its status, amount and every other value. Several
 * partial refunds are allowed while their total stays within the amount
 * paid. A refund never cancels the subscription.
 *
 * Each refund records who recorded it ($user, the logged-in admin), whose
 * cash drawer the money left ($refundedFrom, an active staff account) and
 * how it was given back ($method). The daily cash closing deducts it from
 * that drawer, under that method.
 */
class RefundService
{
    use LocksPayments;

    public const METHODS = ['cash', 'card', 'transfer'];

    public function refund(
        Payment $payment,
        User $user,
        string $amount,
        string $reason,
        User $refundedFrom,
        string $method,
        ?string $idempotencyKey = null,
    ): Refund {
        if (! in_array($method, self::METHODS, true)) {
            throw new BusinessRuleException(__('payments.errors.refund_invalid_method'));
        }

        try {
            return DB::transaction(function () use ($payment, $user, $amount, $reason, $refundedFrom, $method, $idempotencyKey) {
                // Lock the payment first, then sum its refunds: a second
                // refund of the same payment waits here and sees this one.
                $locked = $this->lockPayment($payment->id);
                $this->ensureNewRequest($idempotencyKey);

                if ($locked->status !== 'paid') {
                    throw new BusinessRuleException(__('payments.errors.refund_unpaid'));
                }

                $cents = self::toCents($amount);
                if ($cents <= 0) {
                    throw new BusinessRuleException(__('payments.errors.refund_amount_positive'));
                }

                $refunded = self::toCents((string) Refund::where('payment_id', $locked->id)->sum('amount'));
                $remaining = self::toCents((string) $locked->amount) - $refunded;

                if ($cents > $remaining) {
                    throw new BusinessRuleException(
                        __('payments.errors.refund_exceeds', ['remaining' => self::fromCents(max(0, $remaining))])
                    );
                }

                // Re-read the drawer owner inside the transaction, after the
                // payment lock. The shared locks keep the account from being
                // deactivated until this refund is committed. They cover the
                // refunding admin too, in id order like StaffService's locks:
                // inserting the refund takes shared locks on both users rows
                // for its foreign keys anyway, and taking them in a different
                // order than a concurrent deactivation could deadlock.
                $users = User::whereIn('id', array_values(array_unique([$user->id, $refundedFrom->id])))
                    ->orderBy('id')->sharedLock()->get();

                // The refunding admin is re-read on the locked row too: an
                // account deactivated or demoted since the request started
                // can no longer refund.
                $actor = $users->firstWhere('id', $user->id);
                if ($actor === null || ! $actor->isActive() || ! $actor->isAdmin()) {
                    throw new BusinessRuleException(__('payments.errors.refund_no_permission'));
                }

                $drawer = $users->firstWhere('id', $refundedFrom->id);
                if ($drawer === null || ! $drawer->isActive() || ! in_array($drawer->role, User::ROLES, true)) {
                    throw new BusinessRuleException(__('payments.errors.refund_source_invalid'));
                }

                return Refund::create([
                    'payment_id' => $locked->id,
                    'amount' => self::fromCents($cents),
                    'reason' => $reason,
                    'refunded_by' => $user->id,
                    'refunded_at' => Carbon::now(),
                    'refunded_from_user_id' => $drawer->id,
                    'refund_method' => $method,
                    'idempotency_key' => $idempotencyKey,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null && Refund::where('idempotency_key', $idempotencyKey)->exists()) {
                throw new BusinessRuleException(__('payments.errors.already_processed'));
            }

            throw $e;
        }
    }

    /** Total refunded so far for a payment, e.g. "12.50". */
    public static function refundedAmount(Payment $payment): string
    {
        return self::fromCents(self::toCents((string) $payment->refunds->sum('amount')));
    }

    private function ensureNewRequest(?string $idempotencyKey): void
    {
        if ($idempotencyKey !== null && Refund::where('idempotency_key', $idempotencyKey)->exists()) {
            throw new BusinessRuleException(__('payments.errors.already_processed'));
        }
    }

    /** Money as whole cents, so totals are compared exactly. */
    private static function toCents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
