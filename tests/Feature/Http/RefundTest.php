<?php

namespace Tests\Feature\Http;

use App\Exceptions\BusinessRuleException;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Refunds (admin only) are separate permanent rows; the payment itself is
 * never changed, and refunds can never add up to more than was paid.
 */
class RefundTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    private Subscription $subscription;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير']);
        $this->cashier = User::factory()->cashier()->create();
        $this->subscription = Subscription::factory()->create(['status' => 'active']);
        $this->payment = Payment::factory()->for($this->subscription->member)->for($this->subscription)->paid('card')
            ->create(['amount' => '100.00', 'paid_at' => '2026-12-01 09:00:00', 'notes' => 'رسوم اشتراك']);
    }

    /** Posts the refund form; the drawer and method default to the admin's cash. */
    private function refund(array $data, ?User $user = null, ?Payment $payment = null): TestResponse
    {
        $data += ['refunded_from_user_id' => $this->admin->id, 'refund_method' => 'cash'];

        return $this->actingAs($user ?? $this->admin)->from(route('dashboard'))
            ->post(route('payments.refunds.store', $payment ?? $this->payment), $data);
    }

    private function refunded(): string
    {
        return number_format((float) Refund::where('payment_id', $this->payment->id)->sum('amount'), 2, '.', '');
    }

    public function test_admin_can_refund_the_full_amount_and_the_payment_is_unchanged(): void
    {
        $before = $this->payment->fresh()->toArray();
        $subscriptionBefore = $this->subscription->fresh()->toArray();

        $this->refund(['amount' => '100', 'reason' => 'إلغاء خلال فترة السماح'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم تسجيل الاسترداد. لم تتغير بيانات الدفعة الأصلية.');

        $refund = Refund::sole();
        $this->assertSame([$this->payment->id, '100.00', 'إلغاء خلال فترة السماح', $this->admin->id, '2026-12-10 10:00:00'], [
            $refund->payment_id, $refund->amount, $refund->reason, $refund->refunded_by, $refund->refunded_at->toDateTimeString(),
        ]);
        $this->assertSame($before, $this->payment->fresh()->toArray());
        // A refund doesn't cancel the subscription.
        $this->assertSame($subscriptionBefore, $this->subscription->fresh()->toArray());
    }

    public function test_partial_refunds_add_up_to_at_most_the_amount_paid(): void
    {
        $this->refund(['amount' => '30.50', 'reason' => 'أول'])->assertSessionHasNoErrors();
        $this->refund(['amount' => '19.50', 'reason' => 'ثانٍ'])->assertSessionHasNoErrors();
        $this->refund(['amount' => '50', 'reason' => 'الباقي'])->assertSessionHasNoErrors();
        $this->assertSame('100.00', $this->refunded());
        $this->assertSame(3, Refund::count());

        $this->refund(['amount' => '0.01', 'reason' => 'زيادة'])
            ->assertSessionHasErrors(['error' => 'مبلغ الاسترداد أكبر من المتبقي القابل للاسترداد من هذه الدفعة (0.00).']);
        $this->assertSame('100.00', $this->refunded());
    }

    public function test_a_refund_above_what_is_left_is_refused(): void
    {
        $this->refund(['amount' => '100.01', 'reason' => 'زيادة'])
            ->assertSessionHasErrors(['error' => 'مبلغ الاسترداد أكبر من المتبقي القابل للاسترداد من هذه الدفعة (100.00).']);

        $this->refund(['amount' => '60', 'reason' => 'جزء'])->assertSessionHasNoErrors();
        $this->refund(['amount' => '40.01', 'reason' => 'زيادة'])
            ->assertSessionHasErrors(['error' => 'مبلغ الاسترداد أكبر من المتبقي القابل للاسترداد من هذه الدفعة (40.00).']);

        $this->assertSame('60.00', $this->refunded());
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidAmounts(): array
    {
        return [
            'zero' => ['0', 'يجب أن يكون مبلغ الاسترداد أكبر من صفر.'],
            'zero decimal' => ['0.00', 'يجب أن يكون مبلغ الاسترداد أكبر من صفر.'],
            'negative' => ['-5', 'يجب أن يكون مبلغ الاسترداد أكبر من صفر.'],
            'missing' => [null, 'يجب إدخال مبلغ الاسترداد.'],
            'text' => ['abc', 'يجب أن يكون مبلغ الاسترداد رقماً.'],
            'three decimals' => ['10.005', 'يجب ألا يزيد مبلغ الاسترداد عن منزلتين عشريتين.'],
            'too large' => ['100000000', 'مبلغ الاسترداد كبير جداً.'],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amounts_are_refused(mixed $amount, string $message): void
    {
        $this->refund(array_filter(['amount' => $amount, 'reason' => 'سبب'], fn ($v) => $v !== null))
            ->assertSessionHasErrors(['amount' => $message]);

        $this->assertSame(0, Refund::count());
    }

    public function test_the_service_also_refuses_zero_and_negative_amounts(): void
    {
        foreach (['0', '-1', '0.001'] as $amount) {
            try {
                app(RefundService::class)->refund($this->payment, $this->admin, $amount, 'سبب', $this->admin, 'cash');
                $this->fail("Refund of {$amount} was accepted.");
            } catch (BusinessRuleException $e) {
                $this->assertSame('يجب أن يكون مبلغ الاسترداد أكبر من صفر.', $e->getMessage());
            }
        }

        $this->assertSame(0, Refund::count());
    }

    public function test_the_reason_is_required(): void
    {
        $this->refund(['amount' => '10'])->assertSessionHasErrors(['reason' => 'يجب كتابة سبب الاسترداد.']);
        $this->refund(['amount' => '10', 'reason' => str_repeat('ا', 501)])->assertSessionHasErrors(['reason' => 'يجب ألا يتجاوز سبب الاسترداد 500 حرف.']);

        $this->assertSame(0, Refund::count());
    }

    public function test_unpaid_and_cancelled_invoices_cannot_be_refunded(): void
    {
        $unpaid = Payment::factory()->for($this->subscription->member)->for($this->subscription)->create(['status' => 'unpaid']);
        $this->refund(['amount' => '10', 'reason' => 'سبب'], payment: $unpaid)
            ->assertSessionHasErrors(['error' => 'لا يمكن استرداد دفعة غير مسددة.']);

        $this->actingAs($this->admin)->post(route('payments.cancel', $unpaid), ['reason' => 'إلغاء']);
        $this->refund(['amount' => '10', 'reason' => 'سبب'], payment: $unpaid->fresh())
            ->assertSessionHasErrors(['error' => 'لا يمكن استرداد دفعة غير مسددة.']);

        $this->assertSame(0, Refund::count());
    }

    public function test_cashier_and_guest_cannot_refund_even_by_direct_request(): void
    {
        $this->refund(['amount' => '10', 'reason' => 'سبب'], $this->cashier)->assertForbidden();
        $this->post('/logout');
        $this->post(route('payments.refunds.store', $this->payment), ['amount' => '10', 'reason' => 'سبب'])->assertRedirect(route('login'));

        $this->assertSame(0, Refund::count());
    }

    public function test_forged_fields_cannot_change_who_refunded_or_the_payment(): void
    {
        $before = $this->payment->fresh()->toArray();

        $this->refund([
            'amount' => '10', 'reason' => 'سبب',
            'refunded_by' => $this->cashier->id, 'refunded_at' => '2020-01-01', 'payment_id' => 999,
            'status' => 'refunded',
        ])->assertSessionHasNoErrors();

        $refund = Refund::sole();
        $this->assertSame([$this->admin->id, '2026-12-10 10:00:00', $this->payment->id], [$refund->refunded_by, $refund->refunded_at->toDateTimeString(), $refund->payment_id]);
        $this->assertSame($before, $this->payment->fresh()->toArray());
    }

    public function test_a_double_submitted_refund_form_is_recorded_once(): void
    {
        $form = ['amount' => '10', 'reason' => 'سبب', 'idempotency_key' => 'refund-form-1'];

        $this->refund($form)->assertSessionHasNoErrors();
        $this->refund($form)->assertSessionHasErrors(['error' => 'تمت معالجة هذا الطلب مسبقاً.']);

        $this->assertSame(1, Refund::count());
    }

    public function test_refunds_cannot_be_changed_or_deleted(): void
    {
        $this->refund(['amount' => '10', 'reason' => 'سبب']);
        $refund = Refund::sole();
        $before = $refund->fresh()->toArray();

        try {
            $refund->update(['amount' => '1.00']);
            $this->fail('A refund was changed.');
        } catch (LogicException) {
        }

        try {
            $refund->delete();
            $this->fail('A refund was deleted through the model.');
        } catch (LogicException) {
        }

        // The database trigger refuses a direct DELETE too (inside a
        // transaction, so PostgreSQL keeps the test transaction usable).
        try {
            DB::transaction(fn () => DB::table('refunds')->where('id', $refund->id)->delete());
            $this->fail('The database deleted a refund.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Rows in refunds are kept permanently', $e->getMessage());
        }

        $this->assertSame($before, $refund->fresh()->toArray());
    }

    public function test_a_payment_with_refunds_cannot_be_deleted(): void
    {
        $this->refund(['amount' => '10', 'reason' => 'سبب']);

        try {
            DB::transaction(fn () => DB::table('payments')->where('id', $this->payment->id)->delete());
            $this->fail('The payment was deleted.');
        } catch (QueryException) {
        }

        $this->assertSame(1, Refund::count());
        $this->assertNotNull($this->payment->fresh());
    }

    public function test_the_refund_form_is_shown_to_admins_on_paid_payments_only_and_refunds_are_listed(): void
    {
        $unpaid = Payment::factory()->create(['status' => 'unpaid']);
        $action = 'action="'.route('payments.refunds.store', $this->payment).'"';

        $this->actingAs($this->cashier)->get(route('dashboard'))->assertDontSee($action, false);
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee($action, false)
            ->assertDontSee('action="'.route('payments.refunds.store', $unpaid).'"', false)
            ->assertSee('هل تريد تسجيل هذا الاسترداد؟', false)
            ->assertSee('الحد الأقصى 100.00');

        $this->refund(['amount' => '25.50', 'reason' => 'خصم ترضية']);

        $this->actingAs($this->cashier)->get(route('dashboard'))
            ->assertSee('المسترد: 25.50')
            ->assertSeeText('استرداد 25.50 في 2026-12-10 10:00 بواسطة المدير')
            ->assertSeeText('السبب: خصم ترضية');
        $this->actingAs($this->admin)->get(route('dashboard'))->assertSee('الحد الأقصى 74.50');
    }
}
