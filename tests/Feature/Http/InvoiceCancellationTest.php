<?php

namespace Tests\Feature\Http;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Cancelling an unpaid invoice (admin and cashier): nothing is deleted,
 * the invoice records who, when and why, and it no longer blocks the member.
 */
class InvoiceCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير']);
        $this->cashier = User::factory()->cashier()->create(['name' => 'الكاشير']);
    }

    /** An active subscription with an unpaid renewal invoice. */
    private function renewalInvoice(): Payment
    {
        $plan = Plan::factory()->create(['price' => 45, 'duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create([
            'starts_at' => '2026-11-20', 'ends_at' => '2026-12-20', 'status' => 'active',
        ]);
        Payment::factory()->for($subscription->member)->for($subscription)->paid()->create(['amount' => 45]);

        return Payment::factory()->for($subscription->member)->for($subscription)->create(['amount' => 45, 'status' => 'unpaid']);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        return collect(['members', 'plans', 'subscriptions', 'payments', 'refunds'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    private function cancel(User $user, Payment $payment, array $data = ['reason' => 'طلب العضو']): TestResponse
    {
        return $this->actingAs($user)->from(route('dashboard'))->post(route('payments.cancel', $payment), $data);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function staff(): array
    {
        return ['admin' => ['admin'], 'cashier' => ['cashier']];
    }

    #[DataProvider('staff')]
    public function test_staff_can_cancel_an_unpaid_invoice_and_the_audit_is_recorded(string $role): void
    {
        $user = $this->{$role};
        $invoice = $this->renewalInvoice();
        $subscriptionBefore = $invoice->subscription->fresh()->toArray();

        $this->cancel($user, $invoice, ['reason' => 'تراجع العضو عن التجديد'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم إلغاء الفاتورة. لم يُحذف أي سجل.');

        $invoice->refresh();
        $this->assertSame('cancelled', $invoice->status);
        $this->assertSame($user->id, $invoice->cancelled_by);
        $this->assertSame('تراجع العضو عن التجديد', $invoice->cancellation_reason);
        $this->assertSame('2026-12-10 10:00:00', $invoice->cancelled_at->toDateTimeString());
        // The amount, the fixed duration and the rest of the invoice stay.
        $this->assertSame(['45.00', 30, null, null], [$invoice->amount, $invoice->duration_days, $invoice->payment_method, $invoice->paid_at]);
        // An invoice for an active subscription leaves the subscription alone.
        $this->assertSame($subscriptionBefore, $invoice->subscription->fresh()->toArray());
    }

    public function test_nothing_is_deleted_and_only_the_invoice_row_changes(): void
    {
        $invoice = $this->renewalInvoice();
        $before = $this->snapshot();

        $this->cancel($this->cashier, $invoice)->assertSessionHasNoErrors();

        $after = $this->snapshot();
        foreach ($before as $table => $rows) {
            $this->assertCount(count($rows), $after[$table], $table);
        }
        $changed = collect($after['payments'])->reject(fn ($row, $i) => $row == $before['payments'][$i]);
        $this->assertSame([$invoice->id], $changed->pluck('id')->values()->all());
        $this->assertEquals(collect($before)->except('payments')->all(), collect($after)->except('payments')->all());
    }

    public function test_a_cancelled_invoice_no_longer_blocks_a_new_subscription_or_a_renewal(): void
    {
        $invoice = $this->renewalInvoice();
        $member = $invoice->member;
        $this->assertTrue($member->hasUnpaidDues());

        $this->cancel($this->cashier, $invoice)->assertSessionHasNoErrors();
        $this->assertFalse($member->fresh()->hasUnpaidDues());

        $this->actingAs($this->cashier)
            ->post(route('subscriptions.renew', $invoice->subscription), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $renewal = Payment::where('subscription_id', $invoice->subscription_id)->where('status', 'unpaid')->sole();
        $this->cancel($this->cashier, $renewal)->assertSessionHasNoErrors();

        $this->actingAs($this->cashier)
            ->post(route('subscriptions.store'), [
                'member_id' => $member->id,
                'plan_id' => $invoice->subscription->plan_id,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Subscription::where('member_id', $member->id)->count());
    }

    public function test_a_paid_invoice_cannot_be_cancelled(): void
    {
        $paid = Payment::factory()->paid()->create(['amount' => 45]);
        $before = $paid->fresh()->toArray();

        $this->cancel($this->admin, $paid)->assertSessionHasErrors(['error' => 'لا يمكن إلغاء فاتورة مدفوعة.']);

        $this->assertSame($before, $paid->fresh()->toArray());
    }

    public function test_an_invoice_cannot_be_cancelled_twice(): void
    {
        $invoice = $this->renewalInvoice();
        $this->cancel($this->cashier, $invoice, ['reason' => 'الأول'])->assertSessionHasNoErrors();
        $first = $invoice->fresh()->toArray();

        $this->travel(1)->hours();
        $this->cancel($this->admin, $invoice, ['reason' => 'الثاني'])
            ->assertSessionHasErrors(['error' => 'هذه الفاتورة ملغاة بالفعل.']);

        $this->assertSame($first, $invoice->fresh()->toArray());
    }

    public function test_a_cancelled_invoice_cannot_be_paid(): void
    {
        $invoice = $this->renewalInvoice();
        $this->cancel($this->cashier, $invoice)->assertSessionHasNoErrors();
        $endsAt = $invoice->subscription->fresh()->ends_at->toDateString();

        $this->actingAs($this->cashier)->from(route('dashboard'))
            ->post(route('payments.pay', $invoice), ['payment_method' => 'cash'])
            ->assertSessionHasErrors(['error' => 'هذه الفاتورة ملغاة ولا يمكن تسديدها.']);

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame($endsAt, $invoice->subscription->fresh()->ends_at->toDateString());
    }

    public function test_cancelling_the_invoice_of_a_pending_subscription_cancels_that_subscription(): void
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $this->actingAs($this->cashier)->post(route('subscriptions.store'), [
            'member_id' => $member->id, 'plan_id' => $plan->id, 'idempotency_key' => (string) Str::uuid(),
        ]);
        $subscription = Subscription::sole();
        $invoice = Payment::sole();
        $dates = [$subscription->starts_at->toDateString(), $subscription->ends_at->toDateString(), $subscription->created_at->toDateTimeString()];

        $this->travel(1)->hours();
        $this->cancel($this->cashier, $invoice, ['reason' => 'لم يحضر العضو'])->assertSessionHasNoErrors();

        $subscription->refresh();
        $this->assertSame('cancelled', $subscription->status);
        $this->assertSame($this->cashier->id, $subscription->cancelled_by);
        $this->assertSame('لم يحضر العضو', $subscription->cancellation_reason);
        $this->assertSame('2026-12-10 11:00:00', $subscription->cancelled_at->toDateTimeString());
        $this->assertSame($dates, [$subscription->starts_at->toDateString(), $subscription->ends_at->toDateString(), $subscription->created_at->toDateTimeString()]);
        $this->assertSame(['cancelled', 30], [$invoice->fresh()->status, $invoice->fresh()->duration_days]);
    }

    public function test_the_reason_is_required_and_limited(): void
    {
        $invoice = $this->renewalInvoice();

        $this->cancel($this->cashier, $invoice, [])->assertSessionHasErrors(['reason' => 'يجب كتابة سبب الإلغاء.']);
        $this->cancel($this->cashier, $invoice, ['reason' => ''])->assertSessionHasErrors(['reason' => 'يجب كتابة سبب الإلغاء.']);
        $this->cancel($this->cashier, $invoice, ['reason' => ['x']])->assertSessionHasErrors(['reason' => 'سبب الإلغاء غير صالح.']);
        $this->cancel($this->cashier, $invoice, ['reason' => str_repeat('ا', 501)])->assertSessionHasErrors(['reason' => 'يجب ألا يتجاوز سبب الإلغاء 500 حرف.']);

        $this->assertSame('unpaid', $invoice->fresh()->status);
    }

    public function test_forged_fields_cannot_change_who_cancelled_or_anything_else(): void
    {
        $invoice = $this->renewalInvoice();

        $this->cancel($this->cashier, $invoice, [
            'reason' => 'سبب',
            'cancelled_by' => $this->admin->id,
            'cancelled_at' => '2020-01-01 00:00:00',
            'status' => 'paid',
            'amount' => '1.00',
            'duration_days' => 999,
            'user_id' => $this->admin->id,
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame(['cancelled', $this->cashier->id, '2026-12-10 10:00:00', '45.00', 30], [
            $invoice->status, $invoice->cancelled_by, $invoice->cancelled_at->toDateTimeString(), $invoice->amount, $invoice->duration_days,
        ]);
    }

    public function test_guests_cannot_cancel_and_missing_invoices_return_404(): void
    {
        $invoice = $this->renewalInvoice();

        $this->post(route('payments.cancel', $invoice), ['reason' => 'x'])->assertRedirect(route('login'));
        $this->assertSame('unpaid', $invoice->fresh()->status);

        $this->actingAs($this->cashier)->post(route('payments.cancel', 99999), ['reason' => 'x'])->assertNotFound();
    }

    public function test_dashboard_shows_the_cancel_form_on_unpaid_invoices_and_the_reason_after(): void
    {
        $invoice = $this->renewalInvoice();
        $paid = Payment::where('status', 'paid')->sole();

        $this->actingAs($this->cashier)->get(route('dashboard'))
            ->assertSee('action="'.route('payments.cancel', $invoice).'"', false)
            ->assertDontSee('action="'.route('payments.cancel', $paid).'"', false)
            ->assertSee('هل تريد إلغاء هذه الفاتورة غير المسددة؟', false);

        $this->cancel($this->cashier, $invoice, ['reason' => 'تراجع العضو']);

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertDontSee('action="'.route('payments.cancel', $invoice).'"', false)
            ->assertDontSee('action="'.route('payments.pay', $invoice).'"', false)
            ->assertSeeText('ملغاة في 2026-12-10 10:00 بواسطة الكاشير')
            ->assertSeeText('السبب: تراجع العضو');
    }
}
