<?php

namespace Tests\Feature\Discounts;

use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * The discount selects on the dashboard, the apply-discount ability, the
 * success message and the «مستخدم» badge on the catalogue (phase 11-2).
 */
class DiscountApplicationPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-11 08:00:00');
        $this->admin = User::factory()->admin()->create();
        $this->plan = Plan::factory()->create(['name' => 'شهري', 'price' => '45.00']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function discount(array $attributes = []): Discount
    {
        return Discount::factory()->create($attributes + ['created_by' => $this->admin->id]);
    }

    public function test_admin_and_cashier_can_apply_a_discount(): void
    {
        foreach ([$this->admin, User::factory()->cashier()->create()] as $user) {
            $this->assertTrue($user->can('apply-discount'));
        }
        $this->assertFalse(User::factory()->cashier()->create(['is_active' => false])->can('apply-discount'));
    }

    public function test_the_dashboard_offers_only_the_discounts_available_today(): void
    {
        $this->discount(['name' => 'خصم الطلاب', 'plan_id' => $this->plan->id]);
        $this->discount(['name' => 'خصم عام', 'type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '5.00']);
        Discount::factory()->inactive()->create(['name' => 'خصم معطّل', 'created_by' => $this->admin->id]);
        $this->discount(['name' => 'خصم لاحق', 'valid_from' => '2026-12-12']);
        $this->discount(['name' => 'خصم منتهٍ', 'valid_until' => '2026-12-10']);

        foreach ([$this->admin, User::factory()->cashier()->create()] as $user) {
            $this->actingAs($user)->get('/')
                ->assertOk()
                ->assertSee('name="discount_id"', false)
                ->assertSee('name="discount_note"', false)
                ->assertSee('خصم الطلاب - 10%')
                ->assertSee('(شهري)')
                ->assertSee('خصم عام')
                ->assertSee('(كل الباقات)')
                ->assertDontSee('خصم معطّل')
                ->assertDontSee('خصم لاحق')
                ->assertDontSee('خصم منتهٍ');
        }
    }

    public function test_the_renew_select_offers_the_discounts_of_the_subscription_plan(): void
    {
        $yearly = Plan::factory()->create(['name' => 'سنوي', 'price' => '400.00']);
        $this->discount(['name' => 'خصم السنوي', 'plan_id' => $yearly->id]);
        Subscription::factory()->for(Member::factory())->for($this->plan)->expired()->create();

        // No discount fits the monthly subscription: no renew select.
        $html = $this->actingAs($this->admin)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('aria-label="خصم التجديد"', $html);

        Subscription::factory()->for(Member::factory())->for($yearly)->expired()->create();
        $html = $this->actingAs($this->admin)->get('/')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'aria-label="خصم التجديد"'));
        $renewSelect = substr($html, strpos($html, 'aria-label="خصم التجديد"'), 400);
        $this->assertStringContainsString('خصم السنوي', $renewSelect);
    }

    public function test_no_select_without_the_ability(): void
    {
        $this->discount(['name' => 'خصم الطلاب']);
        Gate::define('apply-discount', fn () => false);

        $this->actingAs($this->admin)->get('/')->assertOk()->assertDontSee('name="discount_id"', false)->assertDontSee('خصم الطلاب');
    }

    public function test_creating_with_a_discount_shows_the_price_the_discount_and_the_net(): void
    {
        $discount = $this->discount(['name' => 'خصم الطلاب']);
        $member = Member::factory()->create();

        $this->actingAs(User::factory()->cashier()->create())->post('/subscriptions', [
            'member_id' => $member->id, 'plan_id' => $this->plan->id, 'discount_id' => $discount->id,
            'discount_note' => 'بطاقة جامعية', 'idempotency_key' => 'k-1',
            // Amounts sent by the form are ignored.
            'amount' => '1.00', 'net_amount' => '1.00', 'discount_amount' => '44.00',
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم إنشاء الاشتراك بنجاح. طُبّق الخصم «خصم الطلاب» (10%): السعر 45.00، الخصم 4.50، الصافي 40.50.');

        $payment = Payment::sole();
        $this->assertSame(['40.50', '40.50', 'بطاقة جامعية'], [$payment->amount, $payment->discount->net_amount, $payment->discount->note]);
    }

    public function test_renewing_with_a_discount_shows_the_amounts(): void
    {
        $discount = $this->discount(['name' => 'ولاء', 'type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '5.00']);
        $subscription = Subscription::factory()->for(Member::factory())->for($this->plan)->expired()->create();

        $this->actingAs($this->admin)->post("/subscriptions/{$subscription->id}/renew", ['discount_id' => $discount->id, 'idempotency_key' => 'r-1'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم إنشاء فاتورة التجديد. سيتجدد الاشتراك تلقائياً فور تسجيل السداد. طُبّق الخصم «ولاء» (5.00): السعر 45.00، الخصم 5.00، الصافي 40.00.');

        $this->assertSame('40.00', Payment::sole()->amount);
    }

    public function test_without_a_discount_the_messages_are_unchanged(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($this->admin)->post('/subscriptions', ['member_id' => $member->id, 'plan_id' => $this->plan->id, 'discount_id' => ''])
            ->assertSessionHas('success', 'تم إنشاء الاشتراك بنجاح.');
        $this->assertSame(['45.00', 0], [Payment::sole()->amount, PaymentDiscount::count()]);
    }

    public function test_a_discount_without_the_ability_is_forbidden_and_changes_nothing(): void
    {
        $discount = $this->discount();
        $member = Member::factory()->create();
        $subscription = Subscription::factory()->for(Member::factory())->for($this->plan)->expired()->create();
        Gate::define('apply-discount', fn () => false);

        $this->actingAs($this->admin)->post('/subscriptions', ['member_id' => $member->id, 'plan_id' => $this->plan->id, 'discount_id' => $discount->id])->assertForbidden();
        $this->actingAs($this->admin)->post("/subscriptions/{$subscription->id}/renew", ['discount_id' => $discount->id])->assertForbidden();

        $this->assertSame([0, 0], [Payment::count(), PaymentDiscount::count()]);
    }

    public function test_invalid_input_and_service_refusals_show_an_error(): void
    {
        $member = Member::factory()->create();
        $inactive = Discount::factory()->inactive()->create(['created_by' => $this->admin->id]);

        foreach ([['discount_id' => 'abc'], ['discount_id' => 0], ['discount_id' => 1, 'discount_note' => str_repeat('ن', 501)]] as $input) {
            $this->actingAs($this->admin)->from('/')->post('/subscriptions', ['member_id' => $member->id, 'plan_id' => $this->plan->id] + $input)
                ->assertRedirect('/')->assertSessionHasErrors();
        }

        $this->actingAs($this->admin)->from('/')->post('/subscriptions', ['member_id' => $member->id, 'plan_id' => $this->plan->id, 'discount_id' => $inactive->id])
            ->assertRedirect('/')->assertSessionHasErrors(['error' => 'هذا الخصم معطّل.']);

        $this->assertSame([0, 0, 0], [Subscription::count(), Payment::count(), PaymentDiscount::count()]);
    }

    public function test_the_catalogue_marks_used_discounts_and_locks_their_value_fields(): void
    {
        $used = $this->discount(['name' => 'خصم مستخدم', 'plan_id' => $this->plan->id]);
        $this->discount(['name' => 'خصم جديد']);
        $this->actingAs($this->admin)->post('/subscriptions', ['member_id' => Member::factory()->create()->id, 'plan_id' => $this->plan->id, 'discount_id' => $used->id]);

        $html = $this->actingAs($this->admin)->get('/discounts')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<span class="badge">مستخدم</span>'));
        $this->assertSame(1, substr_count($html, 'لا يمكن تغيير نوعه أو قيمته أو باقته'));
        $this->assertSame(4, preg_match_all('/\sdisabled[\s>]/', $html), 'Type, percent, amount and plan are disabled for the used discount only.');
        // The update and delete forms share the URL; only the delete form has
        // the confirm button.
        $this->assertSame(1, substr_count($html, "confirm('حذف هذا الخصم نهائياً؟')"), 'Only the unused discount has a delete form.');

        // Saving the form of a used discount sends its stored values (hidden
        // fields), so renaming it works.
        $this->actingAs($this->admin)->put("/discounts/{$used->id}", [
            'name' => 'اسم جديد', 'type' => 'percent', 'percent' => '10', 'fixed_amount' => '', 'plan_id' => $this->plan->id,
        ])->assertSessionHas('success');
        $this->assertSame('اسم جديد', $used->fresh()->name);
    }
}
