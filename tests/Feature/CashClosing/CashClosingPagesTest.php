<?php

namespace Tests\Feature\CashClosing;

use App\Models\CashClosing;
use App\Models\CashClosingAdjustment;
use App\Models\Payment;
use App\Models\User;
use App\Services\CashClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cash closing pages and their permissions, enforced on the server: staff
 * close only their own drawer, admins see and close every drawer, approve
 * and add corrections.
 */
class CashClosingPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير']);
        $this->cashier = User::factory()->cashier()->create(['name' => 'الكاشير']);
        Payment::factory()->create(['status' => 'paid', 'payment_method' => 'cash', 'amount' => '123.45', 'paid_at' => '2026-12-10 08:00:00', 'paid_by' => $this->cashier->id]);
        Payment::factory()->create(['status' => 'paid', 'payment_method' => 'card', 'amount' => '67.89', 'paid_at' => '2026-12-10 08:30:00', 'paid_by' => $this->cashier->id]);
    }

    private function closeForm(array $data = []): array
    {
        return $data + ['business_date' => '2026-12-10', 'counted_cash' => '120.00', 'notes' => 'نقص بسيط'];
    }

    private function closeOwn(User $user, array $data = []): TestResponse
    {
        return $this->actingAs($user)->from(route('cash-closing.own'))->post(route('cash-closing.store'), $this->closeForm($data));
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('cash-closing.own'))->assertRedirect(route('login'));
        $this->get(route('cash-closings.index'))->assertRedirect(route('login'));
        $this->post(route('cash-closing.store'), $this->closeForm())->assertRedirect(route('login'));
        $this->assertSame(0, CashClosing::count());
    }

    public function test_the_cashier_counts_blind_and_sees_the_result_only_after_closing(): void
    {
        $this->actingAs($this->cashier)->get(route('cash-closing.own'))
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('عمليات صندوقك غير المغلقة')
            ->assertSee('value="2026-12-10"', false)
            ->assertDontSee('123.45')
            ->assertDontSee('67.89');

        $response = $this->closeOwn($this->cashier);
        $closing = CashClosing::sole();
        $response->assertRedirect(route('cash-closings.show', $closing))->assertSessionHas('success');

        $this->assertSame([$this->cashier->id, $this->cashier->id, '123.45', '120.00', '-3.45', 'نقص بسيط'],
            [$closing->user_id, $closing->closed_by, $closing->expected_cash, $closing->counted_cash, $closing->cash_difference, $closing->notes]);

        $this->actingAs($this->cashier)->get(route('cash-closings.show', $closing))
            ->assertOk()
            ->assertSee('123.45')->assertSee('67.89')->assertSee('-3.45')
            ->assertSee('بانتظار الاعتماد')
            ->assertDontSee('اعتماد الإغلاق</button>', false)
            ->assertDontSee('إضافة القيد');
    }

    public function test_the_owner_comes_from_the_login_never_from_the_form(): void
    {
        $this->closeOwn($this->cashier, ['user_id' => $this->admin->id, 'closed_by' => $this->admin->id, 'expected_cash' => '0', 'status' => 'approved'])
            ->assertSessionHasNoErrors();

        $closing = CashClosing::sole();
        $this->assertSame([$this->cashier->id, $this->cashier->id, 'submitted', '123.45'], [$closing->user_id, $closing->closed_by, $closing->status, $closing->expected_cash]);
    }

    public function test_the_close_form_is_validated(): void
    {
        $this->closeOwn($this->cashier, ['counted_cash' => '-1'])->assertSessionHasErrors(['counted_cash' => 'لا يمكن أن يكون المبلغ المعدود سالباً.']);
        $this->closeOwn($this->cashier, ['counted_cash' => '1.234'])->assertSessionHasErrors(['counted_cash' => 'يجب ألا يزيد المبلغ المعدود عن منزلتين عشريتين.']);
        $this->closeOwn($this->cashier, ['business_date' => '10/12/2026'])->assertSessionHasErrors(['business_date' => 'تاريخ يوم العمل غير صالح.']);
        $this->closeOwn($this->cashier, ['business_date' => '2026-12-11'])->assertSessionHasErrors(['error' => 'لا يمكن إغلاق يوم لم يأتِ بعد.']);
        $this->assertSame(0, CashClosing::count());
    }

    public function test_a_cashier_cannot_see_or_act_on_other_drawers_even_by_direct_request(): void
    {
        $adminClosing = app(CashClosingService::class)->close($this->admin, $this->admin, '2026-12-10', '0');
        $before = CashClosing::count();

        $this->actingAs($this->cashier)->get(route('cash-closings.index'))->assertForbidden();
        $this->actingAs($this->cashier)->get(route('cash-closings.show', $adminClosing))->assertForbidden();
        $this->actingAs($this->cashier)->post(route('cash-closings.store-for', $this->admin), $this->closeForm())->assertForbidden();
        $this->actingAs($this->cashier)->post(route('cash-closings.approve', $adminClosing))->assertForbidden();
        $this->actingAs($this->cashier)->post(route('cash-closings.adjustments.store', $adminClosing), ['amount' => '5', 'reason' => 'سبب'])->assertForbidden();

        $this->assertSame($before, CashClosing::count());
        $this->assertSame('submitted', $adminClosing->fresh()->status);
        $this->assertSame(0, CashClosingAdjustment::count());
    }

    public function test_an_admin_sees_every_drawer_closes_on_behalf_approves_and_corrects(): void
    {
        $this->actingAs($this->admin)->get(route('cash-closings.index'))
            ->assertOk()
            ->assertSee('صناديق الموظفين')
            ->assertSee('الكاشير')
            ->assertSee('action="'.route('cash-closings.store-for', $this->cashier).'"', false);

        $this->actingAs($this->admin)->from(route('cash-closings.index'))
            ->post(route('cash-closings.store-for', $this->cashier), $this->closeForm(['counted_cash' => '123.45']))
            ->assertSessionHasNoErrors();
        $closing = CashClosing::sole();
        $this->assertSame([$this->cashier->id, $this->admin->id, '0.00'], [$closing->user_id, $closing->closed_by, $closing->cash_difference]);

        $this->actingAs($this->admin)->post(route('cash-closings.approve', $closing))->assertRedirect(route('cash-closings.show', $closing));
        $this->assertSame(['approved', $this->admin->id], [$closing->fresh()->status, $closing->fresh()->approved_by]);
        $this->actingAs($this->admin)->from(route('cash-closings.show', $closing))->post(route('cash-closings.approve', $closing))
            ->assertSessionHasErrors(['error' => 'هذا الإغلاق معتمد بالفعل.']);

        $this->actingAs($this->admin)->from(route('cash-closings.show', $closing))
            ->post(route('cash-closings.adjustments.store', $closing), ['amount' => '5'])
            ->assertSessionHasErrors(['reason' => 'يجب كتابة سبب التصحيح.']);
        $this->actingAs($this->admin)->from(route('cash-closings.show', $closing))
            ->post(route('cash-closings.adjustments.store', $closing), ['amount' => '0', 'reason' => 'سبب'])
            ->assertSessionHasErrors(['amount' => 'يجب ألا يكون مبلغ التصحيح صفراً.']);
        $this->actingAs($this->admin)->post(route('cash-closings.adjustments.store', $closing), ['amount' => '-2.50', 'reason' => 'ورقة مزيفة', 'created_by' => $this->cashier->id])
            ->assertSessionHasNoErrors();

        $adjustment = CashClosingAdjustment::sole();
        $this->assertSame(['-2.50', $this->admin->id], [$adjustment->amount, $adjustment->created_by]);
        $this->assertSame('0.00', $closing->fresh()->cash_difference);

        $this->actingAs($this->admin)->get(route('cash-closings.show', $closing))
            ->assertOk()
            ->assertSee('ورقة مزيفة')
            ->assertSee('الفرق بعد التصحيح')
            ->assertSee('-2.50')
            ->assertSee('معتمد');
    }

    public function test_an_admin_with_another_active_admin_cannot_approve_their_own_closing(): void
    {
        $this->closeOwn($this->admin, ['counted_cash' => '0'])->assertSessionHasNoErrors();
        $closing = CashClosing::sole();
        $approve = 'action="'.route('cash-closings.approve', $closing).'"';

        // The only active admin sees the approve button and may use it.
        $this->actingAs($this->admin)->get(route('cash-closings.show', $closing))->assertOk()->assertSee($approve, false);

        // With another active admin, the owner sees a note instead, and a
        // direct request is refused on the server.
        $other = User::factory()->admin()->create(['name' => 'مدير آخر']);
        $this->actingAs($this->admin)->get(route('cash-closings.show', $closing))
            ->assertOk()->assertDontSee($approve, false)->assertSee('يجب أن يعتمده مدير آخر');
        $this->actingAs($this->admin)->from(route('cash-closings.show', $closing))->post(route('cash-closings.approve', $closing))
            ->assertSessionHasErrors(['error' => CashClosingService::selfApprovalRefused()]);
        $this->assertSame('submitted', $closing->fresh()->status);

        // The other admin sees the button and approves it.
        $this->actingAs($other)->get(route('cash-closings.show', $closing))->assertSee($approve, false);
        $this->actingAs($other)->post(route('cash-closings.approve', $closing))->assertRedirect(route('cash-closings.show', $closing));
        $this->assertSame(['approved', $other->id], [$closing->fresh()->status, $closing->fresh()->approved_by]);
    }

    public function test_the_top_bar_links_follow_the_permissions(): void
    {
        $this->actingAs($this->cashier)->get(route('dashboard'))
            ->assertSee('href="'.route('cash-closing.own').'"', false)
            ->assertDontSee('href="'.route('cash-closings.index').'"', false);
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee('href="'.route('cash-closing.own').'"', false)
            ->assertSee('href="'.route('cash-closings.index').'"', false);
    }

    public function test_without_a_start_date_nobody_can_close(): void
    {
        config(['app.cash_closing_start_date' => null]);

        $this->actingAs($this->cashier)->get(route('cash-closing.own'))->assertOk()->assertSee('لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق');
        $this->closeOwn($this->cashier)->assertSessionHasErrors(['error']);
        $this->assertSame(0, CashClosing::count());
    }

    public function test_a_deactivated_account_cannot_close(): void
    {
        $this->cashier->forceFill(['is_active' => false])->save();

        $this->closeOwn($this->cashier);

        $this->assertSame(0, CashClosing::count());
    }
}
