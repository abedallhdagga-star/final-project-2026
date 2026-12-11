<?php

namespace Tests\Feature\Discounts;

use App\Exceptions\BusinessRuleException;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\DiscountService;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * The discount catalogue (phase 11-1): rules on the locked rows, the
 * actors, local business dates (Asia/Hebron), the protection of used
 * discounts (used by an invoice, phase 11-2), and plans that discounts
 * point at.
 */
class DiscountServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // 11 December 2026, 10:00 in Hebron (UTC+2 in winter).
        $this->travelTo('2026-12-11 08:00:00');
        $this->admin = User::factory()->admin()->create();
    }

    private function service(): DiscountService
    {
        return app(DiscountService::class);
    }

    /** @param  array<string, mixed>  $data */
    private function create(array $data = []): Discount
    {
        return $this->service()->createDiscount($data + ['name' => 'خصم الطلاب', 'type' => 'percent', 'percent' => '10'], $this->admin);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('The action was not refused.');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function financialRows(): array
    {
        return collect(['plans', 'subscriptions', 'payments', 'refunds'])
            ->mapWithKeys(fn (string $t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])
            ->all();
    }

    public function test_a_percent_discount_is_stored_in_basis_points_with_its_actors(): void
    {
        $discount = $this->create(['percent' => '12.5', 'notes' => 'للطلاب الجامعيين']);

        $row = DB::table('discounts')->where('id', $discount->id)->first();
        $this->assertSame(['percent', 1250, null, 1, $this->admin->id, $this->admin->id, null, null, null],
            [$row->type, (int) $row->percent_bp, $row->fixed_amount, (int) $row->is_active, (int) $row->created_by, (int) $row->updated_by, $row->plan_id, $row->valid_from, $row->valid_until]);
        $this->assertSame('12.5%', $discount->fresh()->valueLabel());
        $this->assertSame('للطلاب الجامعيين', $discount->fresh()->notes);
    }

    public function test_a_fixed_discount_keeps_two_decimals_and_no_percentage(): void
    {
        config(['app.currency' => 'ILS']);
        $discount = $this->create(['type' => 'fixed', 'percent' => null, 'fixed_amount' => '20.5']);

        $fresh = $discount->fresh();
        $this->assertSame(['fixed', null, '20.50'], [$fresh->type, $fresh->percent_bp, $fresh->fixed_amount]);
        $this->assertSame('20.50 ₪ شيكل', $fresh->valueLabel());
    }

    public function test_only_the_column_of_the_type_is_stored(): void
    {
        $percent = $this->create(['type' => 'percent', 'percent' => '5', 'fixed_amount' => '9.00']);
        $fixed = $this->create(['type' => 'fixed', 'percent' => '5', 'fixed_amount' => '9.00']);

        $this->assertNull($percent->fresh()->fixed_amount);
        $this->assertNull($fixed->fresh()->percent_bp);
    }

    public function test_a_fixed_discount_on_one_plan_must_be_below_its_price(): void
    {
        $plan = Plan::factory()->create(['price' => '45.00']);

        $this->assertRefused(fn () => $this->create(['type' => 'fixed', 'fixed_amount' => '45.00', 'plan_id' => $plan->id]), 'أقل من سعر الباقة');
        $this->assertRefused(fn () => $this->create(['type' => 'fixed', 'fixed_amount' => '45.01', 'plan_id' => $plan->id]), 'أقل من سعر الباقة');
        $this->assertSame(0, Discount::count());

        $ok = $this->create(['type' => 'fixed', 'fixed_amount' => '44.99', 'plan_id' => $plan->id]);
        $this->assertSame($plan->id, $ok->plan_id);

        // On every plan the price is checked when it is applied (phase 11-2), and a percentage always fits.
        $this->create(['type' => 'fixed', 'fixed_amount' => '1000.00']);
        $this->create(['type' => 'percent', 'percent' => '99.99', 'plan_id' => $plan->id]);
        $this->assertSame(3, Discount::count());
    }

    public function test_a_discount_can_point_at_an_inactive_plan(): void
    {
        $plan = Plan::factory()->inactive()->create();

        $this->assertSame($plan->id, $this->create(['plan_id' => $plan->id])->plan_id);
    }

    public function test_a_missing_plan_is_refused(): void
    {
        $this->assertRefused(fn () => $this->create(['plan_id' => 999]), 'الباقة المحددة غير موجودة');
    }

    public function test_an_end_date_before_the_local_business_day_is_refused(): void
    {
        $this->assertRefused(fn () => $this->create(['valid_until' => '2026-12-10']), 'تاريخ انتهاء الخصم مضى');

        $today = $this->create(['valid_until' => '2026-12-11']);
        $this->assertSame('2026-12-11', $today->fresh()->valid_until->format('Y-m-d'));
    }

    public function test_the_business_day_is_local_not_utc(): void
    {
        // 21:59 UTC on 10 December is 23:59 in Hebron: still the 10th.
        $this->travelTo('2026-12-10 21:59:00');
        $this->create(['valid_until' => '2026-12-10']);

        // 22:00 UTC is midnight in Hebron: the 10th has ended, while UTC is still on the 10th.
        $this->travelTo('2026-12-10 22:00:00');
        $this->assertRefused(fn () => $this->create(['valid_until' => '2026-12-10']), 'تاريخ انتهاء الخصم مضى');

        // Summer time (UTC+3): 21:00 UTC on 1 July is already 2 July in Hebron.
        $this->travelTo('2026-07-01 21:00:00');
        $this->assertRefused(fn () => $this->create(['valid_until' => '2026-07-01']), 'تاريخ انتهاء الخصم مضى');
    }

    public function test_availability_follows_the_local_day_with_inclusive_dates(): void
    {
        $discount = Discount::factory()->create(['valid_from' => '2026-12-11', 'valid_until' => '2026-12-31']);

        $this->assertSame('upcoming', $discount->availability('2026-12-10'));
        $this->assertSame('available', $discount->availability('2026-12-11'));
        $this->assertSame('available', $discount->availability('2026-12-31'));
        $this->assertSame('expired', $discount->availability('2027-01-01'));
        $this->assertSame('available', Discount::factory()->create()->availability('2026-12-11'));
        $this->assertSame('inactive', Discount::factory()->inactive()->create()->availability('2026-12-11'));
    }

    public function test_update_records_the_editor_and_keeps_the_creator(): void
    {
        $discount = $this->create();
        $other = User::factory()->admin()->create();

        $updated = $this->service()->updateDiscount($discount, ['name' => 'خصم معدّل', 'type' => 'fixed', 'fixed_amount' => '15', 'valid_from' => '2026-12-20', 'valid_until' => '2027-01-10'], $other);

        $this->assertSame(['خصم معدّل', 'fixed', null, '15.00', $this->admin->id, $other->id, '2026-12-20', '2027-01-10'],
            [$updated->name, $updated->type, $updated->percent_bp, $updated->fixed_amount, $updated->created_by, $updated->updated_by, $updated->valid_from->format('Y-m-d'), $updated->valid_until->format('Y-m-d')]);
    }

    public function test_an_ended_discount_can_be_edited_without_moving_its_end_date(): void
    {
        $discount = $this->create(['valid_until' => '2026-12-12']);
        $this->travelTo('2026-12-20 08:00:00');

        $updated = $this->service()->updateDiscount($discount, ['name' => 'اسم جديد', 'type' => 'percent', 'percent' => '10', 'valid_until' => '2026-12-12'], $this->admin);
        $this->assertSame(['اسم جديد', '2026-12-12'], [$updated->name, $updated->valid_until->format('Y-m-d')]);

        $this->assertRefused(fn () => $this->service()->updateDiscount($discount, ['name' => 'x', 'type' => 'percent', 'percent' => '10', 'valid_until' => '2026-12-13'], $this->admin), 'تاريخ انتهاء الخصم مضى');
        $this->assertSame('2026-12-20', $this->service()->updateDiscount($discount, ['name' => 'x', 'type' => 'percent', 'percent' => '10', 'valid_until' => '2026-12-20'], $this->admin)->valid_until->format('Y-m-d'));
    }

    public function test_update_checks_the_plan_price_too(): void
    {
        $plan = Plan::factory()->create(['price' => '30.00']);
        $discount = $this->create(['type' => 'fixed', 'fixed_amount' => '10.00']);

        $this->assertRefused(fn () => $this->service()->updateDiscount($discount, ['name' => 'x', 'type' => 'fixed', 'fixed_amount' => '30.00', 'plan_id' => $plan->id], $this->admin), 'أقل من سعر الباقة');
        $this->assertNull($discount->fresh()->plan_id);
    }

    public function test_activation_toggles_and_refuses_the_same_state(): void
    {
        $discount = $this->create();
        $other = User::factory()->admin()->create();

        $this->assertRefused(fn () => $this->service()->setActive($discount, true, $this->admin), 'مفعّل بالفعل');
        $off = $this->service()->setActive($discount, false, $other);
        $this->assertSame([false, $other->id], [$off->is_active, $off->updated_by]);
        $this->assertRefused(fn () => $this->service()->setActive($discount, false, $this->admin), 'معطّل بالفعل');
        $this->assertTrue($this->service()->setActive($discount, true, $this->admin)->is_active);
    }

    public function test_an_unused_discount_can_be_deleted(): void
    {
        $discount = $this->create();

        $this->service()->deleteDiscount($discount);

        $this->assertSame(0, Discount::count());
    }

    /** Issue an invoice with the discount (phase 11-2), which makes it used. */
    private function use(Discount $discount, Plan $plan): void
    {
        app(SubscriptionService::class)->createSubscription(Member::factory()->create(), $plan, $this->admin, discountId: $discount->id);
        $this->assertTrue($discount->fresh()->isUsed());
    }

    public function test_the_service_protects_a_used_discount(): void
    {
        $plan = Plan::factory()->create(['price' => '50.00']);
        $discount = $this->create(['plan_id' => $plan->id, 'percent' => '10']);
        $this->assertFalse($discount->isUsed());
        $this->use($discount, $plan);
        $service = $this->service();
        $base = ['name' => 'خصم الطلاب', 'type' => 'percent', 'percent' => '10', 'plan_id' => $plan->id];

        foreach ([
            ['type' => 'fixed', 'percent' => null, 'fixed_amount' => '5'],
            ['percent' => '10.01'],
            ['plan_id' => null],
            ['plan_id' => Plan::factory()->create()->id],
        ] as $change) {
            $this->assertRefused(fn () => $service->updateDiscount($discount, $change + $base, $this->admin), 'لا يمكن تغيير نوع الخصم أو قيمته أو باقته بعد استخدامه');
        }
        $this->assertRefused(fn () => $service->deleteDiscount($discount), 'لا يمكن حذف خصم استُخدم');

        // Name, dates, notes and the status can still change.
        $renamed = $service->updateDiscount($discount, ['name' => 'خصم الطلاب 2027', 'percent' => '10.00', 'valid_until' => '2027-06-30', 'notes' => 'ملاحظة'] + $base, $this->admin);
        $this->assertSame(['خصم الطلاب 2027', 1000, $plan->id, '2027-06-30'], [$renamed->name, $renamed->percent_bp, $renamed->plan_id, $renamed->valid_until->format('Y-m-d')]);
        $this->assertFalse($service->setActive($discount, false, $this->admin)->is_active);
        $this->assertSame(1, Discount::count());
    }

    public function test_the_model_refuses_to_delete_a_used_discount_or_change_its_value_or_creator(): void
    {
        $plan = Plan::factory()->create(['price' => '50.00']);
        $discount = $this->create(['plan_id' => $plan->id]);
        $this->use($discount, $plan);

        try {
            $discount->fresh()->delete();
            $this->fail('A used discount was deleted.');
        } catch (LogicException $e) {
            $this->assertSame('Discounts that were used on invoices cannot be deleted.', $e->getMessage());
        }
        $this->assertSame(1, Discount::count());

        foreach ([
            ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '5.00'],
            ['percent_bp' => 1001],
            ['plan_id' => null],
        ] as $change) {
            try {
                $discount->fresh()->forceFill($change)->save();
                $this->fail('A used discount changed its value: '.json_encode($change));
            } catch (LogicException $e) {
                $this->assertSame('The type, value and plan of a discount used on invoices cannot be changed.', $e->getMessage());
            }
        }
        $this->assertSame([1000, $plan->id], [$discount->fresh()->percent_bp, $discount->fresh()->plan_id]);

        // The name and the status still change through the model.
        $discount->fresh()->forceFill(['name' => 'اسم جديد', 'is_active' => false])->save();
        $this->assertSame('اسم جديد', $discount->fresh()->name);

        $this->expectException(LogicException::class);
        $discount->fresh()->forceFill(['created_by' => User::factory()->admin()->create()->id])->save();
    }

    public function test_status_and_actors_are_not_mass_assignable(): void
    {
        $discount = new Discount(['name' => 'x', 'type' => 'percent', 'percent_bp' => 1000]);

        foreach (['is_active', 'created_by', 'updated_by'] as $column) {
            $this->assertFalse($discount->isFillable($column), $column);
        }
    }

    public function test_a_plan_that_a_discount_points_at_is_not_deleted(): void
    {
        $plan = Plan::factory()->create();
        $discount = $this->create(['plan_id' => $plan->id]);

        $this->assertRefused(fn () => app(PlanService::class)->deletePlan($plan), 'مرتبطة بخصومات');
        $this->assertNotNull($plan->fresh());

        try {
            $plan->delete();
            $this->fail('The plan was deleted.');
        } catch (LogicException $e) {
            $this->assertSame('Plans that discounts point at cannot be deleted.', $e->getMessage());
        }

        // Once the discount points elsewhere (or is deleted), the unused plan can go.
        $this->service()->updateDiscount($discount, ['name' => 'x', 'type' => 'percent', 'percent' => '10', 'plan_id' => null], $this->admin);
        app(PlanService::class)->deletePlan($plan);
        $this->assertNull(Plan::find($plan->id));
    }

    public function test_a_plan_with_neither_subscriptions_nor_discounts_is_still_deleted_and_a_used_plan_still_refused(): void
    {
        $unused = Plan::factory()->create();
        $this->create(); // on every plan: does not tie the plan
        app(PlanService::class)->deletePlan($unused);
        $this->assertNull(Plan::find($unused->id));

        $used = Plan::factory()->create();
        Subscription::factory()->for($used)->create();
        $this->assertRefused(fn () => app(PlanService::class)->deletePlan($used), 'مرتبطة باشتراكات');
    }

    public function test_managing_discounts_changes_no_financial_record(): void
    {
        $plan = Plan::factory()->create(['price' => '45.00']);
        $member = Member::factory()->create();
        $subscription = Subscription::factory()->for($member)->for($plan)->pending()->create();
        Payment::factory()->for($member)->for($subscription)->create(['amount' => '45.00']);
        $before = $this->financialRows();

        $discount = $this->create(['plan_id' => $plan->id, 'percent' => '50']);
        $this->service()->updateDiscount($discount, ['name' => 'x', 'type' => 'fixed', 'fixed_amount' => '40', 'plan_id' => $plan->id], $this->admin);
        $this->service()->setActive($discount, false, $this->admin);
        $this->service()->deleteDiscount($discount);

        $this->assertSame($before, $this->financialRows());
    }
}
