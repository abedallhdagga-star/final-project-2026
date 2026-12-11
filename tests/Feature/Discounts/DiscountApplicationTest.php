<?php

namespace Tests\Feature\Discounts;

use App\Exceptions\BusinessRuleException;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\CashClosingService;
use App\Services\DiscountService;
use App\Services\FinancialReportService;
use App\Services\PlanService;
use App\Services\RefundService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Applying a catalogue discount when an invoice is issued (phase 11-2):
 * the net amount is the invoice amount from the start, the snapshot is
 * written in the same transaction, every refusal leaves nothing behind,
 * and paying, refunding, cancelling, the cash closing and the reports work
 * on the net amount without any change of their own.
 */
class DiscountApplicationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        // 11 December 2026, 10:00 in Hebron (UTC+2 in winter).
        $this->travelTo('2026-12-11 08:00:00');
        $this->admin = User::factory()->admin()->create();
        $this->cashier = User::factory()->cashier()->create();
        $this->plan = Plan::factory()->create(['name' => 'شهري', 'price' => '45.00', 'duration_days' => 30]);
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    /** @param  array<string, mixed>  $attributes */
    private function discount(array $attributes = []): Discount
    {
        return Discount::factory()->create($attributes + ['name' => 'خصم الطلاب', 'created_by' => $this->admin->id]);
    }

    private function create(Discount|int|null $discount, ?Member $member = null, ?Plan $plan = null, bool $payNow = false, ?string $key = null, ?string $note = null): Subscription
    {
        return $this->service()->createSubscription(
            $member ?? Member::factory()->create(),
            $plan ?? $this->plan,
            $this->cashier,
            payNow: $payNow,
            paymentMethod: $payNow ? 'cash' : null,
            idempotencyKey: $key,
            discountId: $discount instanceof Discount ? $discount->id : $discount,
            discountNote: $note,
        );
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return collect(['subscriptions', 'payments', 'payment_discounts'])
            ->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])
            ->all();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(['members', 'plans', 'discounts', 'subscriptions', 'payments', 'payment_discounts', 'refunds'])
            ->mapWithKeys(fn (string $t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])
            ->all();
    }

    private function assertRefusedWithoutChanges(callable $action, string $message): void
    {
        $before = $this->rows();
        try {
            $action();
            $this->fail('The action was not refused.');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame($before, $this->rows(), 'A refused request left a partial invoice, subscription or snapshot.');
    }

    public function test_a_percent_discount_issues_the_net_amount_with_its_snapshot(): void
    {
        $discount = $this->discount(['percent_bp' => 1000]);

        $subscription = $this->create($discount, note: 'بطاقة جامعية');

        $payment = $subscription->payments()->sole();
        $this->assertSame(['40.50', 'unpaid', 'رسوم اشتراك: شهري', 30, $this->cashier->id], [
            $payment->amount, $payment->status, $payment->notes, $payment->duration_days, $payment->created_by,
        ]);
        $this->assertSame('pending', $subscription->status);

        $snapshot = $payment->discount;
        $this->assertSame([
            'discount_id' => $discount->id, 'applied_by' => $this->cashier->id, 'name' => 'خصم الطلاب', 'type' => 'percent',
            'percent_bp' => 1000, 'fixed_amount' => null, 'list_amount' => '45.00', 'discount_amount' => '4.50',
            'net_amount' => '40.50', 'note' => 'بطاقة جامعية',
        ], collect($snapshot->toArray())->only(['discount_id', 'applied_by', 'name', 'type', 'percent_bp', 'fixed_amount', 'list_amount', 'discount_amount', 'net_amount', 'note'])->all());
        $this->assertSame('2026-12-11 08:00:00', $snapshot->created_at->format('Y-m-d H:i:s'), 'created_at is stored in UTC.');
        $this->assertArrayNotHasKey('updated_at', $snapshot->getAttributes());
        $this->assertTrue($discount->isUsed());
    }

    public function test_a_fixed_discount_rounding_and_an_immediate_payment(): void
    {
        $plan = Plan::factory()->create(['price' => '33.33']);
        $fixed = $this->discount(['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '3.33', 'name' => 'ثابت']);
        $percent = $this->discount(['percent_bp' => 1500, 'name' => 'نسبة']);

        $paid = $this->create($fixed, plan: $plan, payNow: true)->payments()->sole();
        $this->assertSame(['30.00', 'paid', $this->cashier->id], [$paid->amount, $paid->status, $paid->paid_by]);
        $this->assertSame(['33.33', '3.33', '30.00', '3.33'], [$paid->discount->list_amount, $paid->discount->discount_amount, $paid->discount->net_amount, $paid->discount->fixed_amount]);

        // 15% of 33.33 = 4.9995, rounded half up to 5.00.
        $unpaid = $this->create($percent, plan: $plan)->payments()->sole();
        $this->assertSame(['28.33', '5.00'], [$unpaid->amount, $unpaid->discount->discount_amount]);
    }

    public function test_without_a_discount_nothing_changes(): void
    {
        $this->discount();

        $payment = $this->create(null)->payments()->sole();
        $renewal = $this->service()->requestRenewal(Subscription::factory()->for(Member::factory())->for($this->plan)->expired()->create(), $this->cashier);

        $this->assertSame(['45.00', '45.00'], [$payment->amount, $renewal->amount]);
        $this->assertSame(0, PaymentDiscount::count());
        $this->assertNull($payment->discount);
    }

    public function test_a_renewal_with_a_discount_and_on_an_inactive_plan(): void
    {
        $inactive = Plan::factory()->inactive()->create(['price' => '100.00']);
        $own = $this->discount(['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '20.00', 'plan_id' => $inactive->id]);
        $subscription = Subscription::factory()->for(Member::factory())->for($inactive)->expired()->create();

        $invoice = $this->service()->requestRenewal($subscription, $this->cashier, 'renew-1', $own->id, 'ولاء');

        $this->assertSame(['80.00', 'unpaid', 'تجديد اشتراك: '.$inactive->name, $subscription->id], [$invoice->amount, $invoice->status, $invoice->notes, $invoice->subscription_id]);
        $this->assertSame(['100.00', '20.00', '80.00', 'ولاء', $this->cashier->id], [
            $invoice->discount->list_amount, $invoice->discount->discount_amount, $invoice->discount->net_amount, $invoice->discount->note, $invoice->discount->applied_by,
        ]);
    }

    public function test_refusals_leave_no_invoice_subscription_or_snapshot(): void
    {
        $other = Plan::factory()->create(['price' => '10.00']);
        $cases = [
            'الخصم المحدد غير موجود.' => 999999,
            'هذا الخصم معطّل.' => Discount::factory()->inactive()->create(['created_by' => $this->admin->id]),
            'هذا الخصم غير ساري اليوم.' => $this->discount(['name' => 'لاحق', 'valid_from' => '2026-12-12']),
            'هذا الخصم لا ينطبق على هذه الباقة.' => $this->discount(['name' => 'باقة أخرى', 'plan_id' => $other->id]),
            'أقل من قرش' => $this->discount(['name' => 'صغير', 'percent_bp' => 1]),
            'يجب أن تكون أقل من سعر الباقة (10.00)' => $this->discount(['name' => 'كبير', 'type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '10.00']),
        ];
        $expired = $this->discount(['name' => 'منتهٍ', 'valid_until' => '2026-12-10']);
        $subscription = Subscription::factory()->for(Member::factory())->for($other)->expired()->create();

        $member = Member::factory()->create();
        $monthly = $this->discount(['name' => 'للشهري', 'plan_id' => $this->plan->id]);
        $valid = $this->discount(['name' => 'صالح']);

        foreach ($cases as $message => $discount) {
            $plan = in_array($message, ['أقل من قرش', 'يجب أن تكون أقل من سعر الباقة (10.00)'], true) ? $other : $this->plan;
            $this->assertRefusedWithoutChanges(fn () => $this->create($discount, member: $member, plan: $plan, payNow: true, key: 'k-'.md5($message)), $message);
        }
        $this->assertRefusedWithoutChanges(fn () => $this->create($expired, member: $member), 'هذا الخصم غير ساري اليوم.');
        $this->assertRefusedWithoutChanges(fn () => $this->service()->requestRenewal($subscription, $this->cashier, 'r-1', $cases['هذا الخصم معطّل.']->id), 'هذا الخصم معطّل.');
        $this->assertRefusedWithoutChanges(fn () => $this->service()->requestRenewal($subscription, $this->cashier, 'r-2', $monthly->id), 'لا ينطبق على هذه الباقة');

        // The usual rules still come first, and leave nothing either.
        Payment::factory()->for($member)->create(['status' => 'unpaid', 'amount' => '5.00']);
        $this->assertRefusedWithoutChanges(fn () => $this->create($valid, member: $member), 'مستحقات مالية سابقة');

        $this->assertSame(0, PaymentDiscount::count());
    }

    public function test_validity_dates_are_local_business_dates_and_inclusive(): void
    {
        // 23:30 UTC on 11 December is already 12 December in Hebron.
        $this->travelTo('2026-12-11 23:30:00');
        $endsYesterday = $this->discount(['name' => 'ينتهي 11', 'valid_until' => '2026-12-11']);
        $startsToday = $this->discount(['name' => 'يبدأ 12', 'valid_from' => '2026-12-12', 'valid_until' => '2026-12-12']);

        $member = Member::factory()->create();
        $this->assertRefusedWithoutChanges(fn () => $this->create($endsYesterday, member: $member), 'غير ساري اليوم');
        $this->assertSame('40.50', $this->create($startsToday)->payments()->sole()->amount);
    }

    public function test_a_double_submit_issues_one_invoice_and_one_snapshot(): void
    {
        $discount = $this->discount();
        $member = Member::factory()->create();

        $this->create($discount, member: $member, payNow: true, key: 'same-key');
        $this->assertRefusedWithoutChanges(fn () => $this->create($discount, member: $member, payNow: true, key: 'same-key'), 'تمت معالجة هذا الطلب مسبقاً.');
        $this->assertRefusedWithoutChanges(fn () => $this->service()->requestRenewal($member->subscriptions()->sole(), $this->cashier, 'same-key', $discount->id), 'تمت معالجة هذا الطلب مسبقاً.');

        $this->assertSame(['subscriptions' => 1, 'payments' => 1, 'payment_discounts' => 1], $this->counts());
    }

    public function test_later_changes_to_the_discount_or_the_plan_never_change_the_invoice(): void
    {
        $discount = $this->discount(['plan_id' => $this->plan->id]);
        $payment = $this->create($discount)->payments()->sole();
        $snapshot = $payment->discount->getAttributes();

        app(DiscountService::class)->updateDiscount($discount, ['name' => 'اسم جديد', 'type' => 'percent', 'percent' => '10', 'plan_id' => $this->plan->id, 'valid_until' => '2027-01-31'], $this->admin);
        app(DiscountService::class)->setActive($discount, false, $this->admin);
        app(PlanService::class)->updatePlan($this->plan, ['name' => 'شهري معدل', 'price' => '60.00', 'duration_days' => 31, 'max_freeze_days' => 7]);

        $this->assertSame($snapshot, $payment->discount()->sole()->getAttributes());
        $this->assertSame(['40.50', 30, 'رسوم اشتراك: شهري'], [$payment->fresh()->amount, $payment->fresh()->duration_days, $payment->fresh()->notes]);
    }

    public function test_a_snapshot_is_never_changed_or_deleted_through_the_model(): void
    {
        $snapshot = $this->create($this->discount())->payments()->sole()->discount;

        foreach ([fn () => $snapshot->forceFill(['note' => 'تغيير'])->save(), fn () => $snapshot->delete()] as $action) {
            try {
                $action();
                $this->fail('A snapshot was changed or deleted.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($snapshot->fresh()->note);
        $this->assertSame([], (new PaymentDiscount)->getFillable());
    }

    public function test_paying_refunding_and_cancelling_work_on_the_net_amount(): void
    {
        $discount = $this->discount();
        $member = Member::factory()->create();
        $subscription = $this->create($discount, member: $member);
        $invoice = $subscription->payments()->sole();
        $snapshot = $invoice->discount->getAttributes();

        $paid = $this->service()->recordPayment($invoice, $this->cashier, 'cash');
        $this->assertSame(['paid', '40.50'], [$paid->status, $paid->amount]);
        $this->assertSame('active', $subscription->fresh()->status);

        $refunds = app(RefundService::class);
        $refunds->refund($paid, $this->admin, '40.00', 'سبب', $this->cashier, 'cash');
        $this->expectRefusal(fn () => $refunds->refund($paid->fresh(), $this->admin, '0.51', 'سبب', $this->cashier, 'cash'));
        $refunds->refund($paid->fresh(), $this->admin, '0.50', 'سبب', $this->cashier, 'cash');
        $this->assertSame('40.50', $paid->fresh()->amount);

        // Cancelling a discounted unpaid renewal keeps its amount and snapshot.
        $renewal = $this->service()->requestRenewal($subscription->fresh(), $this->cashier, null, $discount->id);
        $cancelled = app(CancellationService::class)->cancelInvoice($renewal, $this->admin, 'سبب الإلغاء');
        $this->assertSame(['cancelled', '40.50'], [$cancelled->status, $cancelled->amount]);
        $this->assertSame('40.50', $cancelled->discount->net_amount);

        $this->assertSame($snapshot, $invoice->discount()->sole()->getAttributes());
        $this->assertSame(2, PaymentDiscount::count());
    }

    public function test_the_cash_closing_and_the_reports_count_the_net_amount(): void
    {
        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->create($this->discount(['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '5.00']), payNow: true);
        $this->create(null, payNow: true);

        $closing = app(CashClosingService::class)->close($this->cashier, $this->cashier, '2026-12-11', '85.00');
        $this->assertSame(['85.00', '0.00'], [$closing->expected_cash, $closing->cash_difference]);

        $report = app(FinancialReportService::class)->report('2026-12-11', '2026-12-11', 'day');
        $this->assertSame([2, 8500, 8500], [$report['totals']['paid_count'], $report['totals']['paid_cents'], $report['totals']['net_cents']]);
    }

    private function expectRefusal(callable $action): void
    {
        try {
            $action();
            $this->fail('The action was not refused.');
        } catch (BusinessRuleException) {
            $this->addToAssertionCount(1);
        }
    }
}
