<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Pins the current behaviour of SubscriptionService so later phases
 * (auth, audit trail, bug fixes) can change it deliberately.
 */
class SubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    private SubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->service = $this->app->make(SubscriptionService::class);
    }

    public function test_create_subscription_without_payment_is_pending_with_unpaid_invoice(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['price' => 30, 'duration_days' => 7]);

        $subscription = $this->service->createSubscription($member, $plan, User::factory()->cashier()->create());

        $this->assertSame('pending', $subscription->status);
        $this->assertSame('2026-12-10', $subscription->starts_at->toDateString());
        $this->assertSame('2026-12-17', $subscription->ends_at->toDateString());

        $payment = $subscription->payments()->sole();
        $this->assertSame('unpaid', $payment->status);
        $this->assertSame('30.00', $payment->amount);
        $this->assertNull($payment->payment_method);
        $this->assertNull($payment->paid_at);
    }

    public function test_create_subscription_with_immediate_payment_is_active_and_paid(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['price' => 45, 'duration_days' => 30]);

        $subscription = $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash');

        $this->assertSame('active', $subscription->status);
        $this->assertSame('2027-01-09', $subscription->ends_at->toDateString());

        $payment = $subscription->payments()->sole();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('cash', $payment->payment_method);
        $this->assertNotNull($payment->paid_at);
    }

    public function test_create_subscription_with_immediate_payment_requires_a_method(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();

        $this->expectException(Exception::class);

        try {
            $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true);
        } finally {
            $this->assertSame(0, Subscription::count());
            $this->assertSame(0, Payment::count());
        }
    }

    public function test_create_subscription_is_blocked_by_unpaid_dues(): void
    {
        $member = Member::factory()->create();
        Payment::factory()->for($member)->create(['amount' => 30]);
        $plan = Plan::factory()->create();

        $this->expectException(Exception::class);

        try {
            $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash');
        } finally {
            $this->assertSame(0, Subscription::count());
        }
    }

    public function test_request_renewal_creates_an_unpaid_invoice_without_changing_the_subscription(): void
    {
        $plan = Plan::factory()->create(['price' => 45]);
        $subscription = Subscription::factory()->for($plan)->create();
        $endsAt = $subscription->ends_at->toDateString();

        $payment = $this->service->requestRenewal($subscription, User::factory()->cashier()->create());

        $this->assertSame('unpaid', $payment->status);
        $this->assertSame($subscription->id, $payment->subscription_id);
        $this->assertEquals(45, $payment->amount);
        $this->assertSame($endsAt, $subscription->fresh()->ends_at->toDateString());
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_request_renewal_is_blocked_by_unpaid_dues(): void
    {
        $subscription = Subscription::factory()->create();
        Payment::factory()->for($subscription->member)->create();

        $this->expectException(Exception::class);

        $this->service->requestRenewal($subscription, User::factory()->cashier()->create());
    }

    public function test_request_renewal_is_blocked_for_frozen_and_cancelled_subscriptions(): void
    {
        foreach (['frozen', 'cancelled'] as $state) {
            $subscription = Subscription::factory()->{$state}()->create();

            try {
                $this->service->requestRenewal($subscription, User::factory()->cashier()->create());
                $this->fail("Renewal of a {$state} subscription should be refused.");
            } catch (Exception $e) {
                $this->assertSame(0, $subscription->payments()->count());
            }
        }
    }

    public function test_paying_a_pending_subscription_activates_it_from_today(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->pending()->for($plan)->create([
            'starts_at' => '2026-12-01',
            'ends_at' => '2026-12-31',
        ]);
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create();

        $paid = $this->service->recordPayment($payment, User::factory()->cashier()->create(), 'transfer');

        $this->assertSame('paid', $paid->status);
        $this->assertSame('transfer', $paid->payment_method);
        $this->assertNotNull($paid->paid_at);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2026-12-10', $subscription->starts_at->toDateString());
        $this->assertSame('2027-01-09', $subscription->ends_at->toDateString());
    }

    public function test_paying_a_renewal_of_an_active_subscription_extends_from_its_current_end(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create(['ends_at' => '2026-12-20']);
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create();

        $this->service->recordPayment($payment, User::factory()->cashier()->create());

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2027-01-19', $subscription->ends_at->toDateString());
    }

    public function test_paying_a_renewal_of_an_expired_subscription_extends_from_today(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 7]);
        $subscription = Subscription::factory()->expired()->for($plan)->create();
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create();

        $this->service->recordPayment($payment, User::factory()->cashier()->create());

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2026-12-17', $subscription->ends_at->toDateString());
    }

    public function test_a_payment_cannot_be_recorded_twice(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create(['ends_at' => '2026-12-20']);
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create();

        $this->service->recordPayment($payment, User::factory()->cashier()->create());

        try {
            $this->service->recordPayment($payment, User::factory()->cashier()->create());
            $this->fail('A second payment on the same invoice should be refused.');
        } catch (Exception $e) {
            // The subscription must only be extended once.
            $this->assertSame('2027-01-19', $subscription->fresh()->ends_at->toDateString());
        }
    }

    public function test_paying_a_renewal_of_a_frozen_subscription_is_refused_without_any_change(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 7]);
        $subscription = Subscription::factory()
            ->for($plan)
            ->frozen(Carbon::parse('2026-12-08'))
            ->create(['ends_at' => '2026-12-20', 'frozen_days_used' => 1]);
        $invoice = Payment::factory()->for($subscription->member)->for($subscription)->create();
        $subscriptionBefore = $subscription->fresh()->getAttributes();
        $invoiceBefore = $invoice->fresh()->getAttributes();

        try {
            $this->service->recordPayment($invoice, User::factory()->cashier()->create(), 'card');
            $this->fail('Paying an invoice of a frozen subscription should be refused.');
        } catch (BusinessRuleException $e) {
            $this->assertSame(
                'لا يمكن تسديد هذه الفاتورة لأن الاشتراك مجمّد. يجب فك تجميد الاشتراك أولاً ثم تسجيل الدفع.',
                $e->getMessage()
            );
        }

        // Nothing was written: the invoice stays unpaid (no method, date or
        // actor) and the subscription keeps its status, dates and allowance.
        $this->assertSame($invoiceBefore, $invoice->fresh()->getAttributes());
        $this->assertSame($subscriptionBefore, $subscription->fresh()->getAttributes());
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->paid_by);
        $this->assertSame('frozen', $subscription->fresh()->status);
    }

    public function test_the_invoice_of_a_frozen_subscription_can_be_paid_once_unfrozen(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 7]);
        $subscription = Subscription::factory()
            ->for($plan)
            ->frozen(Carbon::parse('2026-12-07'))
            ->create(['ends_at' => '2026-12-20']);
        $invoice = Payment::factory()->for($subscription->member)->for($subscription)->create();

        try {
            $this->service->recordPayment($invoice, User::factory()->cashier()->create());
            $this->fail('Paying an invoice of a frozen subscription should be refused.');
        } catch (BusinessRuleException) {
            // Refused while frozen.
        }

        // Unfreezing adds the 3 frozen days (ends 2026-12-23), then the
        // invoice extends the active subscription from that end date.
        $this->service->unfreezeSubscription($subscription->fresh());
        $paid = $this->service->recordPayment($invoice, User::factory()->cashier()->create(), 'transfer');

        $this->assertSame(['paid', 'transfer'], [$paid->status, $paid->payment_method]);
        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2027-01-22', $subscription->ends_at->toDateString());
    }

    public function test_a_paid_or_cancelled_invoice_of_a_frozen_subscription_keeps_its_own_refusal(): void
    {
        $subscription = Subscription::factory()->frozen()->create();
        $paid = Payment::factory()->for($subscription->member)->for($subscription)->paid()->create();
        $cancelled = Payment::factory()->for($subscription->member)->for($subscription)->create(['status' => 'cancelled']);

        foreach ([[$paid, 'هذه الدفعة مسددة بالفعل.'], [$cancelled, 'هذه الفاتورة ملغاة ولا يمكن تسديدها.']] as [$invoice, $message]) {
            try {
                $this->service->recordPayment($invoice, User::factory()->cashier()->create());
                $this->fail('The invoice should be refused.');
            } catch (BusinessRuleException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_an_invoice_without_a_subscription_can_still_be_paid(): void
    {
        $invoice = Payment::factory()->create();

        $paid = $this->service->recordPayment($invoice, User::factory()->cashier()->create(), 'cash');

        $this->assertSame(['paid', 'cash'], [$paid->status, $paid->payment_method]);
        $this->assertNotNull($paid->paid_at);
    }

    public function test_freezing_an_active_subscription(): void
    {
        $subscription = Subscription::factory()->create();

        $frozen = $this->service->freezeSubscription($subscription);

        $this->assertSame('frozen', $frozen->status);
        $this->assertSame('2026-12-10', $frozen->frozen_at->toDateString());
    }

    public function test_only_active_subscriptions_can_be_frozen(): void
    {
        $subscription = Subscription::factory()->pending()->create();

        $this->expectException(Exception::class);

        $this->service->freezeSubscription($subscription);
    }

    public function test_freezing_is_refused_once_the_plan_allowance_is_used(): void
    {
        $plan = Plan::factory()->create(['max_freeze_days' => 2]);
        $subscription = Subscription::factory()->for($plan)->create(['frozen_days_used' => 2]);

        $this->expectException(Exception::class);

        $this->service->freezeSubscription($subscription);
    }

    public function test_unfreezing_adds_the_frozen_days_to_the_end_date(): void
    {
        $plan = Plan::factory()->create(['max_freeze_days' => 7]);
        $subscription = Subscription::factory()
            ->for($plan)
            ->frozen(Carbon::parse('2026-12-07'))
            ->create(['ends_at' => '2026-12-20']);

        $active = $this->service->unfreezeSubscription($subscription);

        $this->assertSame('active', $active->status);
        $this->assertNull($active->frozen_at);
        $this->assertSame(3, $active->frozen_days_used);
        $this->assertSame('2026-12-23', $active->ends_at->toDateString());
    }

    public function test_unfreezing_compensates_no_more_than_the_remaining_allowance(): void
    {
        $plan = Plan::factory()->create(['max_freeze_days' => 7]);
        $subscription = Subscription::factory()
            ->for($plan)
            ->frozen(Carbon::parse('2026-11-30'))
            ->create(['ends_at' => '2026-12-20', 'frozen_days_used' => 5]);

        $active = $this->service->unfreezeSubscription($subscription);

        $this->assertSame(7, $active->frozen_days_used);
        $this->assertSame('2026-12-22', $active->ends_at->toDateString());
    }

    public function test_only_frozen_subscriptions_can_be_unfrozen(): void
    {
        $subscription = Subscription::factory()->create();

        $this->expectException(Exception::class);

        $this->service->unfreezeSubscription($subscription);
    }

    public function test_renewal_rechecks_the_current_status_instead_of_a_stale_model(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);
        $stale = Subscription::find($subscription->id);

        // Someone froze it after the page was loaded.
        Subscription::whereKey($subscription->id)->update(['status' => 'frozen', 'frozen_at' => now()]);

        try {
            $this->service->requestRenewal($stale, User::factory()->cashier()->create());
            $this->fail('Renewal of a frozen subscription should be refused.');
        } catch (BusinessRuleException $e) {
            $this->assertSame('لا يمكن طلب تجديد لاشتراك مجمد أو ملغى.', $e->getMessage());
        }

        $this->assertSame(0, Payment::count());
    }

    public function test_second_renewal_is_blocked_by_the_first_unpaid_invoice(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);

        $this->service->requestRenewal($subscription, User::factory()->cashier()->create());

        $this->expectException(BusinessRuleException::class);
        $this->service->requestRenewal($subscription, User::factory()->cashier()->create());
    }

    public function test_same_idempotency_key_cannot_create_two_subscriptions(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();

        $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash', idempotencyKey: 'form-1');

        try {
            $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash', idempotencyKey: 'form-1');
            $this->fail('Duplicate submit should be refused.');
        } catch (BusinessRuleException $e) {
            $this->assertSame('تمت معالجة هذا الطلب مسبقاً.', $e->getMessage());
        }

        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, Payment::count());

        // A new form (new key) is a deliberate second subscription and is allowed.
        $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash', idempotencyKey: 'form-2');
        $this->assertSame(2, Subscription::count());
    }

    public function test_failed_create_rolls_back_and_leaves_no_partial_rows(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();

        try {
            $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: null, idempotencyKey: 'form-x');
        } catch (BusinessRuleException) {
        }

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, Payment::count());

        // The key was not used up by the failed attempt.
        $this->service->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash', idempotencyKey: 'form-x');
        $this->assertSame(1, Subscription::count());
    }

    public function test_database_rejects_duplicate_idempotency_keys(): void
    {
        Payment::factory()->create(['idempotency_key' => 'same-key']);

        $this->expectException(UniqueConstraintViolationException::class);
        Payment::factory()->create(['idempotency_key' => 'same-key']);
    }

    public function test_business_rule_errors_use_the_dedicated_exception(): void
    {
        $member = Member::factory()->create();
        Payment::factory()->for($member)->create(['status' => 'unpaid']);

        $this->expectException(BusinessRuleException::class);
        $this->service->createSubscription($member, Plan::factory()->create(), User::factory()->cashier()->create());
    }
}
