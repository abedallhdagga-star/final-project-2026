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
 */
class RefundService
{
    use LocksPayments;

    public function refund(Payment $payment, User $user, string $amount, string $reason, ?string $idempotencyKey = null): Refund
    {
        try {
            return DB::transaction(function () use ($payment, $user, $amount, $reason, $idempotencyKey) {
                // Lock the payment first, then sum its refunds: a second
                // refund of the same payment waits here and sees this one.
                $locked = $this->lockPayment($payment->id);
                $this->ensureNewRequest($idempotencyKey);

                if ($locked->status !== 'paid') {
                    throw new BusinessRuleException('لا يمكن استرداد دفعة غير مسددة.');
                }

                $cents = self::toCents($amount);
                if ($cents <= 0) {
                    throw new BusinessRuleException('يجب أن يكون مبلغ الاسترداد أكبر من صفر.');
                }

                $refunded = self::toCents((string) Refund::where('payment_id', $locked->id)->sum('amount'));
                $remaining = self::toCents((string) $locked->amount) - $refunded;

                if ($cents > $remaining) {
                    throw new BusinessRuleException(
                        'مبلغ الاسترداد أكبر من المتبقي القابل للاسترداد من هذه الدفعة ('.self::fromCents(max(0, $remaining)).').'
                    );
                }

                return Refund::create([
                    'payment_id' => $locked->id,
                    'amount' => self::fromCents($cents),
                    'reason' => $reason,
                    'refunded_by' => $user->id,
                    'refunded_at' => Carbon::now(),
                    'idempotency_key' => $idempotencyKey,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null && Refund::where('idempotency_key', $idempotencyKey)->exists()) {
                throw new BusinessRuleException('تمت معالجة هذا الطلب مسبقاً.');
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
            throw new BusinessRuleException('تمت معالجة هذا الطلب مسبقاً.');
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
