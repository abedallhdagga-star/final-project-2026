<?php

namespace Tests\Feature\Http;

use App\Exceptions\BusinessRuleException;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\CashClosingService;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Every new refund records who recorded it (the logged-in admin), whose
 * cash drawer the money left, and how it was given back. Old refunds keep
 * NULL in both new columns and are never changed.
 */
class RefundSourceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير']);
        $this->cashier = User::factory()->cashier()->create(['name' => 'الكاشير']);
        $this->payment = Payment::factory()->paid('card')->create(['amount' => '100.00', 'paid_at' => '2026-12-10 08:00:00', 'paid_by' => $this->cashier->id]);
    }

    private function refund(array $data, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->from(route('dashboard'))
            ->post(route('payments.refunds.store', $this->payment), $data + ['amount' => '30', 'reason' => 'سبب']);
    }

    public function test_the_refund_executor_can_differ_from_the_drawer_owner(): void
    {
        $this->refund(['refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cash', 'refunded_by' => $this->cashier->id])
            ->assertSessionHasNoErrors();

        $refund = Refund::sole();
        $this->assertSame([$this->admin->id, $this->cashier->id, 'cash'], [$refund->refunded_by, $refund->refunded_from_user_id, $refund->refund_method]);
    }

    public function test_the_refund_is_deducted_from_the_right_drawers_closing_under_its_actual_method(): void
    {
        // A card payment, refunded by the admin in cash from the cashier's drawer.
        $this->refund(['refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cash'])->assertSessionHasNoErrors();

        $closings = app(CashClosingService::class);
        $cashier = $closings->close($this->cashier, $this->cashier, '2026-12-10', '0');
        $admin = $closings->close($this->admin, $this->admin, '2026-12-10', '0');

        $this->assertSame(['100.00', '0.00', '30.00', '-30.00', 1], [$cashier->card_paid, $cashier->card_refunded, $cashier->cash_refunded, $cashier->expected_cash, $cashier->refunds_count]);
        $this->assertSame(['0.00', '0.00', 0], [$admin->cash_refunded, $admin->card_refunded, $admin->refunds_count]);
    }

    public function test_old_refunds_stay_unchanged_and_are_still_counted_by_the_agreed_rule(): void
    {
        $old = Refund::factory()->for($this->payment)->create([
            'amount' => '10.00', 'refunded_at' => '2026-12-10 09:00:00', 'refunded_by' => $this->admin->id,
            'refunded_from_user_id' => null, 'refund_method' => null,
        ]);
        $before = $old->fresh()->toArray();

        // A new refund on the same payment does not touch the old one.
        $this->refund(['refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'transfer'])->assertSessionHasNoErrors();
        $admin = app(CashClosingService::class)->close($this->admin, $this->admin, '2026-12-10', '0');

        $this->assertSame($before, $old->fresh()->toArray());
        // Old refund: the recorder's (admin's) drawer, the payment's method (card).
        $this->assertSame(['10.00', 1], [$admin->card_refunded, $admin->refunds_count]);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertSee('الصندوق والوسيلة: غير مسجّلين (استرداد قديم)');
    }

    public function test_the_drawer_and_the_method_are_required_and_checked(): void
    {
        $inactive = User::factory()->cashier()->inactive()->create();

        $this->refund(['refund_method' => 'cash'])->assertSessionHasErrors(['refunded_from_user_id' => 'يجب اختيار الموظف الذي خرج المبلغ من صندوقه.']);
        $this->refund(['refunded_from_user_id' => $this->cashier->id])->assertSessionHasErrors(['refund_method' => 'يجب اختيار وسيلة الاسترداد.']);
        $this->refund(['refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cheque'])->assertSessionHasErrors(['refund_method' => 'وسيلة الاسترداد غير صالحة.']);
        $this->refund(['refunded_from_user_id' => 999, 'refund_method' => 'cash'])->assertSessionHasErrors(['refunded_from_user_id' => 'الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل.']);
        $this->refund(['refunded_from_user_id' => $inactive->id, 'refund_method' => 'cash'])->assertSessionHasErrors(['refunded_from_user_id' => 'الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل.']);

        $this->assertSame(0, Refund::count());
    }

    public function test_the_service_rechecks_the_drawer_inside_the_transaction(): void
    {
        $service = app(RefundService::class);
        $deactivated = User::factory()->cashier()->create();
        $deactivated->forceFill(['is_active' => false])->save(); // e.g. deactivated after the form was sent

        foreach ([
            'الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل.' => fn () => $service->refund($this->payment, $this->admin, '10', 'سبب', $deactivated, 'cash'),
            'وسيلة الاسترداد غير صالحة.' => fn () => $service->refund($this->payment, $this->admin, '10', 'سبب', $this->cashier, 'cheque'),
        ] as $message => $call) {
            try {
                $call();
                $this->fail("Expected: {$message}");
            } catch (BusinessRuleException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame(0, Refund::count());
    }

    public function test_the_service_rechecks_the_refunding_admin_inside_the_transaction(): void
    {
        $service = app(RefundService::class);

        // The admin as the request loaded them, then deactivated or demoted
        // (by another admin) before the refund runs.
        foreach ([['is_active' => false], ['role' => 'cashier']] as $change) {
            $stale = User::findOrFail($this->admin->id);
            DB::table('users')->where('id', $this->admin->id)->update($change);

            try {
                $service->refund($this->payment, $stale, '10', 'سبب', $this->cashier, 'cash');
                $this->fail('A refund was recorded by an account that lost the right.');
            } catch (BusinessRuleException $e) {
                $this->assertSame('لم تعد تملك صلاحية استرداد الدفعات.', $e->getMessage());
            }

            DB::table('users')->where('id', $this->admin->id)->update(['is_active' => true, 'role' => 'admin']);
        }

        $this->assertSame(0, Refund::count());
    }

    public function test_a_cashier_still_cannot_refund_even_from_their_own_drawer(): void
    {
        $this->refund(['refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cash'], $this->cashier)->assertForbidden();

        $this->assertSame(0, Refund::count());
    }

    public function test_the_refund_form_offers_active_staff_and_shows_the_drawer_and_method(): void
    {
        User::factory()->cashier()->inactive()->create(['name' => 'موظف معطّل']);

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee('name="refunded_from_user_id"', false)
            ->assertSee('<option value="'.$this->cashier->id.'" selected>الكاشير</option>', false) // the payment's collector by default
            ->assertSee('<option value="card" selected>بطاقة</option>', false) // the payment's method by default
            ->assertDontSee('موظف معطّل');

        $this->refund(['refunded_from_user_id' => $this->cashier->id, 'refund_method' => 'cash']);

        $this->actingAs($this->cashier)->get(route('dashboard'))->assertSeeText('من صندوق: الكاشير · الوسيلة: نقداً');
    }
}
