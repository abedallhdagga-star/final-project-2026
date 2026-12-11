<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Refund;
use App\Support\Money;

/**
 * Data for the printable payment and refund receipts. Read only: nothing
 * here locks, inserts, updates or deletes a row, and nothing missing is
 * filled in (a NULL actor, method or time is passed on as NULL and shown
 * as "غير مسجّل"). Every amount is whole cents.
 */
class ReceiptService
{
    /**
     * A paid invoice with its member (deleted ones too), the staff member
     * who recorded the payment, and its refunds (ids, amounts, times).
     *
     * @return array{payment: Payment, amount_cents: int, refund_numbers: list<int>, refunded_cents: int, remaining_cents: int}
     */
    public function payment(Payment $payment): array
    {
        $payment->loadMissing([
            'member' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
            'paidBy:id,name',
            'refunds:id,payment_id,amount,refunded_at',
        ]);

        $amount = self::cents($payment->amount);
        $refunded = $payment->refunds->sum(fn (Refund $refund) => self::cents($refund->amount));

        return [
            'payment' => $payment,
            'amount_cents' => $amount,
            'refund_numbers' => $payment->refunds->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'refunded_cents' => $refunded,
            'remaining_cents' => $amount - $refunded,
        ];
    }

    /**
     * A refund with its original payment, member and actors, plus the total
     * refunded from that payment up to and including this refund (by time,
     * then id), so a reprint shows the same figures after later refunds.
     *
     * @return array{refund: Refund, payment: Payment, amount_cents: int, payment_cents: int, refunded_until_cents: int, remaining_after_cents: int, is_full: bool}
     */
    public function refund(Refund $refund): array
    {
        $refund->loadMissing([
            'payment:id,member_id,amount,status,payment_method,paid_at,paid_by,notes',
            'payment.member' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
            'payment.paidBy:id,name',
            'refundedBy:id,name',
            'refundedFrom:id,name',
        ]);

        // The stored value itself, so the comparison matches the column's
        // own format on every driver.
        $at = $refund->getRawOriginal('refunded_at');

        $until = Money::cents(Refund::query()
            ->where('payment_id', $refund->payment_id)
            ->where(fn ($q) => $q->where('refunded_at', '<', $at)
                ->orWhere(fn ($q) => $q->where('refunded_at', '=', $at)->where('id', '<=', $refund->id)))
            ->selectRaw(Money::sumCentsSql('amount').' as cents')
            ->value('cents'));

        $paymentCents = self::cents($refund->payment->amount);

        return [
            'refund' => $refund,
            'payment' => $refund->payment,
            'amount_cents' => self::cents($refund->amount),
            'payment_cents' => $paymentCents,
            'refunded_until_cents' => $until,
            'remaining_after_cents' => $paymentCents - $until,
            'is_full' => $until >= $paymentCents,
        ];
    }

    /** One stored decimal(…,2) amount in whole cents. */
    public static function cents(mixed $amount): int
    {
        return CashClosingService::toCents((string) $amount);
    }
}
