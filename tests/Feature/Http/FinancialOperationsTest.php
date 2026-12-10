<?php

namespace Tests\Feature\Http;

use App\Exceptions\BusinessRuleException;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * End-to-end checks of the money-related forms as a logged-in cashier.
 */
class FinancialOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->cashier = User::factory()->cashier()->create();
    }

    public function test_create_paid_subscription_through_the_form(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['price' => 45, 'duration_days' => 30]);

        $this->actingAs($this->cashier)
            ->post(route('subscriptions.store'), [
                'member_id' => $member->id,
                'plan_id' => $plan->id,
                'pay_now' => '1',
                'payment_method' => 'card',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم إنشاء الاشتراك بنجاح.');

        $subscription = Subscription::sole();
        $this->assertSame('active', $subscription->status);
        $payment = Payment::sole();
        $this->assertSame(['paid', 'card', '45.00'], [$payment->status, $payment->payment_method, $payment->amount]);
    }

    public function test_double_submitted_subscription_form_creates_one_subscription(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();
        $form = [
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'pay_now' => '1',
            'payment_method' => 'cash',
            'idempotency_key' => (string) Str::uuid(),
        ];

        $this->actingAs($this->cashier)->post(route('subscriptions.store'), $form)->assertSessionHas('success');
        $this->actingAs($this->cashier)->from('/')->post(route('subscriptions.store'), $form)
            ->assertRedirect('/')
            ->assertSessionHasErrors(['error' => 'تمت معالجة هذا الطلب مسبقاً.']);

        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, Payment::count());
    }

    public function test_double_submitted_renewal_creates_one_invoice(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);
        $form = ['idempotency_key' => (string) Str::uuid()];

        $this->actingAs($this->cashier)->post(route('subscriptions.renew', $subscription), $form)->assertSessionHas('success');
        $this->actingAs($this->cashier)->post(route('subscriptions.renew', $subscription), $form)->assertSessionHasErrors('error');

        $this->assertSame(1, Payment::where('subscription_id', $subscription->id)->count());
    }

    public function test_record_payment_through_the_form_activates_pending_subscription(): void
    {
        $subscription = Subscription::factory()->pending()->create();
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create(['status' => 'unpaid']);

        $this->actingAs($this->cashier)
            ->post(route('payments.pay', $payment), ['payment_method' => 'transfer'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('transfer', $payment->fresh()->payment_method);
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_paying_twice_is_refused_and_does_not_extend_twice(): void
    {
        $subscription = Subscription::factory()->pending()->create();
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create(['status' => 'unpaid']);

        $this->actingAs($this->cashier)->post(route('payments.pay', $payment), ['payment_method' => 'cash']);
        $endsAt = $subscription->fresh()->ends_at->toDateString();

        $this->actingAs($this->cashier)->post(route('payments.pay', $payment), ['payment_method' => 'cash'])
            ->assertSessionHasErrors(['error' => 'هذه الدفعة مسددة بالفعل.']);

        $this->assertSame($endsAt, $subscription->fresh()->ends_at->toDateString());
    }

    public function test_invalid_payment_method_is_rejected(): void
    {
        $payment = Payment::factory()->create(['status' => 'unpaid']);

        $this->actingAs($this->cashier)
            ->post(route('payments.pay', $payment), ['payment_method' => 'bitcoin'])
            ->assertSessionHasErrors('payment_method');

        $this->assertSame('unpaid', $payment->fresh()->status);
    }

    public function test_business_rule_message_is_shown_and_not_logged(): void
    {
        Exceptions::fake();
        $member = Member::factory()->create();
        Payment::factory()->for($member)->create(['status' => 'unpaid', 'amount' => 30]);
        $plan = Plan::factory()->create();

        $this->actingAs($this->cashier)->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id])
            ->assertRedirect('/')
            ->assertSessionHasErrors(['error' => 'لا يمكن إنشاء اشتراك جديد لوجود مستحقات مالية سابقة بقيمة: 30']);

        Exceptions::assertNotReported(BusinessRuleException::class);
    }

    public function test_internal_errors_are_logged_but_never_shown_to_the_user(): void
    {
        config(['app.debug' => false]);
        Exceptions::fake();

        $this->mock(SubscriptionService::class)
            ->shouldReceive('requestRenewal')
            ->andThrow(new RuntimeException('SQLSTATE[HY000]: secret table /var/www/app'));

        $subscription = Subscription::factory()->create(['status' => 'active']);

        $this->actingAs($this->cashier)
            ->post(route('subscriptions.renew', $subscription))
            ->assertStatus(500)
            ->assertSee('حدث خطأ غير متوقع')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('/var/www');

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_unknown_records_show_the_arabic_404_page(): void
    {
        $this->actingAs($this->cashier)
            ->post(route('payments.pay', 999), ['payment_method' => 'cash'])
            ->assertNotFound()
            ->assertSee('السجل أو الصفحة المطلوبة غير موجودة.');
    }
}
