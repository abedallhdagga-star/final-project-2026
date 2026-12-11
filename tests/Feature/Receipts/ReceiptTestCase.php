<?php

namespace Tests\Feature\Receipts;

use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

abstract class ReceiptTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $cashier;

    protected Member $member;

    protected Plan $plan;

    protected Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.business_timezone' => 'Asia/Hebron', 'app.receipt_business_name' => 'الشركة العقارية', 'app.currency' => 'ILS']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير سامي']);
        $this->cashier = User::factory()->cashier()->create(['name' => 'الكاشير رامي']);
        $this->member = Member::factory()->create(['name' => 'ليلى حسن', 'phone' => '0597654321', 'email' => 'layla@example.test']);
        $this->plan = Plan::factory()->create(['name' => 'الباقة الشهرية', 'duration_days' => 30]);
        $this->subscription = Subscription::factory()->for($this->member)->for($this->plan)->create([
            'status' => 'active', 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-31',
        ]);
    }

    protected function paidPayment(array $attributes = []): Payment
    {
        return Payment::factory()->for($this->member)->for($this->subscription)->create($attributes + [
            'status' => 'paid', 'amount' => '150.00', 'payment_method' => 'cash', 'paid_at' => '2026-12-01 12:05:00',
            'notes' => 'رسوم اشتراك: الباقة الشهرية', 'duration_days' => 30,
            'created_by' => $this->cashier->id, 'paid_by' => $this->cashier->id,
        ]);
    }

    /**
     * A paid invoice issued with a discount: amount = net, and its snapshot
     * (consistent, as the database requires), with a staff note and actor
     * that receipts must never print.
     *
     * @param  array<string, mixed>  $snapshot
     */
    protected function discountedPayment(array $snapshot = [], array $attributes = []): Payment
    {
        $snapshot += [
            'name' => 'خصم الطلاب', 'type' => 'percent', 'percent_bp' => 1000, 'fixed_amount' => null,
            'list_amount' => '150.00', 'discount_amount' => '15.00', 'net_amount' => '135.00',
        ];
        $discount = Discount::factory()->create(['name' => $snapshot['name'], 'created_by' => $this->admin->id]);
        $payment = $this->paidPayment($attributes + ['amount' => $snapshot['net_amount']]);

        $row = new PaymentDiscount;
        $row->forceFill($snapshot + [
            'payment_id' => $payment->id, 'discount_id' => $discount->id, 'applied_by' => $this->cashier->id,
            'note' => 'ملاحظة داخلية سرية',
        ])->save();

        return $payment;
    }

    protected function refundOf(Payment $payment, array $attributes = []): Refund
    {
        return Refund::factory()->for($payment)->create($attributes + [
            'amount' => '50.00', 'reason' => 'خدمة لم تقدم', 'refunded_by' => $this->admin->id,
            'refunded_at' => '2026-12-05 16:20:00', 'refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cash',
        ]);
    }
}
