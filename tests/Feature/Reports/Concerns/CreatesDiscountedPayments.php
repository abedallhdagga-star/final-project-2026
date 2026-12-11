<?php

namespace Tests\Feature\Reports\Concerns;

use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;

/**
 * Invoices for the report discount tests (phase 11-4). Snapshots are
 * written like the service writes them (the database checks and the
 * net-amount trigger still apply). All times are the stored UTC values.
 */
trait CreatesDiscountedPayments
{
    private ?User $reportAdmin = null;

    private function reportAdmin(): User
    {
        return $this->reportAdmin ??= User::factory()->admin()->create();
    }

    /** @param  array<string, mixed>  $attributes */
    private function invoice(string $amount, ?Plan $plan = null, string $method = 'cash', array $attributes = []): Payment
    {
        $member = Member::factory()->create();
        $subscription = $plan ? Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']) : null;

        return Payment::factory()->for($member)->create($attributes + [
            'subscription_id' => $subscription?->id, 'status' => 'paid', 'payment_method' => $method, 'amount' => $amount,
        ]);
    }

    private function paidInvoice(string $paidAtUtc, string $amount, ?Plan $plan = null, string $method = 'cash'): Payment
    {
        return $this->invoice($amount, $plan, $method, ['paid_at' => $paidAtUtc]);
    }

    /**
     * A paid invoice whose amount is the net of its snapshot.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function discountedInvoice(string $paidAtUtc, string $list, string $discount, string $net, ?Plan $plan = null, string $method = 'cash', array $attributes = [], ?string $type = null): Payment
    {
        $payment = $this->invoice($net, $plan, $method, $attributes + ['paid_at' => $paidAtUtc]);
        $this->snapshot($payment, $list, $discount, $net, $type);

        return $payment;
    }

    private function snapshot(Payment $payment, string $list, string $discount, string $net, ?string $type = null, ?string $createdAtUtc = null): PaymentDiscount
    {
        $type ??= 'fixed';
        $catalogue = Discount::factory()->create(['created_by' => $this->reportAdmin()->id]);
        $row = new PaymentDiscount;
        $row->forceFill([
            'payment_id' => $payment->id, 'discount_id' => $catalogue->id, 'applied_by' => $this->reportAdmin()->id,
            'name' => $catalogue->name, 'type' => $type,
            'percent_bp' => $type === 'percent' ? 1000 : null, 'fixed_amount' => $type === 'fixed' ? $discount : null,
            'list_amount' => $list, 'discount_amount' => $discount, 'net_amount' => $net,
            'created_at' => $createdAtUtc ?? $payment->created_at,
        ])->save();

        return $row;
    }

    private function refundOf(Payment $payment, string $refundedAtUtc, string $amount): Refund
    {
        return Refund::factory()->for($payment)->create([
            'amount' => $amount, 'refunded_at' => $refundedAtUtc, 'refunded_by' => $this->reportAdmin()->id,
        ]);
    }

    /** list − discount = paid on a period, totals, plan or method row. */
    private function assertListMinusDiscountIsPaid(array $row): void
    {
        $this->assertSame($row['paid_cents'], $row['list_cents'] - $row['discount_cents']);
    }

    /** @param  array<string, mixed>  $row */
    private function discountFigures(array $row): array
    {
        return [$row['paid_count'], $row['discounted_count'], $row['list_cents'], $row['discount_cents'], $row['paid_cents']];
    }
}
