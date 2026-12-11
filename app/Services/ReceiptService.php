<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Refund;
use App\Support\Money;

/**
 * Data for the printable payment and refund receipts. Read only: nothing
 * here locks, inserts, updates or deletes a row, and nothing missing is
 * filled in (a NULL actor, method or time is passed on as NULL and shown
 * as "غير مسجّل"). Every amount is whole cents.
 *
 * A discounted invoice (phase 11-3) shows its discount from its own
 * snapshot (payment_discounts), never from the discount catalogue, which
 * may have been renamed or changed since. Only the columns a receipt
 * prints are loaded: the staff note, who applied it and the catalogue id
 * never reach the view.
 */
class ReceiptService
{
    /** The snapshot columns a receipt prints (no note, applied_by or discount_id). */
    private const DISCOUNT_RELATION = 'discount:id,payment_id,name,type,percent_bp,fixed_amount,list_amount,discount_amount,net_amount';

    /**
     * A paid invoice with its member (deleted ones too), the staff member
     * who recorded the payment, its refunds (ids, amounts, times) and its
     * discount snapshot, if any.
     *
     * @return array{payment: Payment, amount_cents: int, refund_numbers: list<int>, refunded_cents: int, remaining_cents: int, discount: ?array{name: string, value_label: string, list_cents: int, discount_cents: int, net_cents: int}, discount_mismatch: bool}
     */
    public function payment(Payment $payment): array
    {
        $payment->loadMissing([
            'member' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
            'paidBy:id,name',
            'refunds:id,payment_id,amount,refunded_at',
            self::DISCOUNT_RELATION,
        ]);

        $amount = self::cents($payment->amount);
        $refunded = $payment->refunds->sum(fn (Refund $refund) => self::cents($refund->amount));

        return [
            'payment' => $payment,
            'amount_cents' => $amount,
            'refund_numbers' => $payment->refunds->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'refunded_cents' => $refunded,
            'remaining_cents' => $amount - $refunded,
        ] + $this->discount($payment, $amount);
    }

    /**
     * A refund with its original payment, member and actors, plus the total
     * refunded from that payment up to and including this refund (by time,
     * then id), so a reprint shows the same figures after later refunds,
     * and the payment's discount snapshot, if any.
     *
     * @return array{refund: Refund, payment: Payment, amount_cents: int, payment_cents: int, refunded_until_cents: int, remaining_after_cents: int, is_full: bool, discount: ?array{name: string, value_label: string, list_cents: int, discount_cents: int, net_cents: int}, discount_mismatch: bool}
     */
    public function refund(Refund $refund): array
    {
        $refund->loadMissing([
            'payment:id,member_id,amount,status,payment_method,paid_at,paid_by,notes',
            'payment.member' => fn ($q) => $q->withTrashed()->select('id', 'name', 'deleted_at'),
            'payment.paidBy:id,name',
            'refundedBy:id,name',
            'refundedFrom:id,name',
            'payment.'.self::DISCOUNT_RELATION,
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
        ] + $this->discount($refund->payment, $paymentCents);
    }

    /**
     * The invoice's discount as printed: the snapshot's name and value,
     * and its amounts in cents. Shown only when the snapshot agrees with
     * the invoice (net = invoice amount, list = discount + net), which the
     * database guarantees; otherwise the receipt shows the invoice amount
     * alone with a neutral notice (discount_mismatch), never conflicting
     * figures. No snapshot (an invoice without a discount, or from before
     * phase 11-2): null, and the receipt is printed as before.
     *
     * @return array{discount: ?array{name: string, value_label: string, list_cents: int, discount_cents: int, net_cents: int}, discount_mismatch: bool}
     */
    private function discount(Payment $payment, int $amountCents): array
    {
        $snapshot = $payment->discount;
        if (! $snapshot instanceof PaymentDiscount) {
            return ['discount' => null, 'discount_mismatch' => false];
        }

        $list = self::cents($snapshot->list_amount);
        $discount = self::cents($snapshot->discount_amount);
        $net = self::cents($snapshot->net_amount);

        if ($net !== $amountCents || $list !== $discount + $net || $discount <= 0) {
            return ['discount' => null, 'discount_mismatch' => true];
        }

        return [
            'discount' => [
                'name' => $snapshot->name,
                'value_label' => $snapshot->valueLabel(),
                'list_cents' => $list,
                'discount_cents' => $discount,
                'net_cents' => $net,
            ],
            'discount_mismatch' => false,
        ];
    }

    /** One stored decimal(…,2) amount in whole cents. */
    public static function cents(mixed $amount): int
    {
        return CashClosingService::toCents((string) $amount);
    }
}
