<?php

namespace Tests\Feature\Http;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\UnexpectedErrorHandling;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanService;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    private const VALID = [
        'name' => 'باقة ربع سنوية',
        'price' => '120.50',
        'duration_days' => 90,
        'max_freeze_days' => 10,
        'description' => 'ثلاثة أشهر مع عشرة أيام تجميد',
    ];

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function cashier(): User
    {
        return User::factory()->cashier()->create();
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        return collect(['plans', 'members', 'subscriptions', 'payments'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function requestFor(string $operation, Plan $plan): array
    {
        return match ($operation) {
            'add' => ['post', route('plans.store'), self::VALID],
            'edit' => ['put', route('plans.update', $plan), ['name' => 'معدّلة'] + self::VALID],
            'deactivate' => ['post', route('plans.status', $plan), ['is_active' => '0']],
            'delete' => ['delete', route('plans.destroy', $plan), []],
        };
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function operations(): array
    {
        return ['add' => ['add'], 'edit' => ['edit'], 'deactivate' => ['deactivate'], 'delete' => ['delete']];
    }

    // ---- Viewing (tests 1, 7) -----------------------------------------

    public function test_admin_sees_every_plan_with_its_details_and_status(): void
    {
        Plan::factory()->create(['name' => 'باقة نشطة', 'price' => 45, 'duration_days' => 30, 'description' => 'وصف الباقة النشطة']);
        Plan::factory()->inactive()->create(['name' => 'باقة قديمة']);

        $this->actingAs($this->admin())->get('/')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('الباقات')
            ->assertSee('باقة نشطة')
            ->assertSee('وصف الباقة النشطة')
            ->assertSee('45.00')
            ->assertSee('30 يوم')
            ->assertSee('نشطة')
            ->assertSee('باقة قديمة')
            ->assertSee('معطّلة')
            ->assertSee('إضافة باقة جديدة');
    }

    public function test_cashier_sees_only_active_plans_and_no_management_controls(): void
    {
        $active = Plan::factory()->create(['name' => 'باقة نشطة']);
        $inactive = Plan::factory()->inactive()->create(['name' => 'باقة قديمة']);

        $response = $this->actingAs($this->cashier())->get('/')->assertOk();

        $this->assertSame([$active->id], $response->viewData('visiblePlans')->pluck('id')->all());
        $this->assertSame([$active->id], $response->viewData('plans')->pluck('id')->all());
        $response->assertSee('باقة نشطة')
            ->assertDontSee('باقة قديمة')
            ->assertDontSee('إضافة باقة جديدة')
            ->assertDontSee(route('plans.store'), false)
            ->assertDontSee(route('plans.status', $active), false)
            ->assertDontSee(route('plans.status', $inactive), false);
    }

    // ---- Permissions (tests 8, 9) -------------------------------------

    #[DataProvider('operations')]
    public function test_cashier_cannot_manage_plans_even_by_direct_request(string $operation): void
    {
        $plan = Plan::factory()->create();
        [$method, $url, $data] = $this->requestFor($operation, $plan);
        $before = $this->snapshot();

        $this->actingAs($this->cashier())->{$method}($url, $data)
            ->assertForbidden()
            ->assertSee('ليست لديك صلاحية');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('operations')]
    public function test_guests_cannot_manage_plans(string $operation): void
    {
        $plan = Plan::factory()->create();
        [$method, $url, $data] = $this->requestFor($operation, $plan);
        $before = $this->snapshot();

        $this->{$method}($url, $data)->assertRedirect(route('login'));

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('operations')]
    public function test_plan_forms_need_a_csrf_token(string $operation): void
    {
        $plan = Plan::factory()->create();
        [$method, $url, $data] = $this->requestFor($operation, $plan);
        $before = $this->snapshot();

        // Laravel skips the CSRF check while running tests; turn it back on.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->actingAs($this->admin())->{$method}($url, $data)->assertStatus(419);

        $this->assertSame($before, $this->snapshot());
    }

    // ---- Add (tests 2, 3) ---------------------------------------------

    public function test_admin_can_add_a_plan(): void
    {
        $this->actingAs($this->admin())
            ->post(route('plans.store'), self::VALID)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تمت إضافة الباقة بنجاح.');

        $plan = Plan::sole();
        $this->assertSame('باقة ربع سنوية', $plan->name);
        $this->assertSame('120.50', $plan->price);
        $this->assertSame(90, $plan->duration_days);
        $this->assertSame(10, $plan->max_freeze_days);
        $this->assertSame('ثلاثة أشهر مع عشرة أيام تجميد', $plan->description);
        $this->assertTrue($plan->is_active);
    }

    public function test_a_new_plan_can_be_used_for_a_subscription_right_away(): void
    {
        $this->actingAs($this->admin())->post(route('plans.store'), self::VALID);
        $member = Member::factory()->create();

        $this->actingAs($this->cashier())
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => Plan::sole()->id])
            ->assertSessionHas('success');

        $this->assertSame('120.50', Payment::sole()->amount);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidPlans(): array
    {
        return [
            'missing name' => [['name' => ''], 'name', 'اسم الباقة مطلوب.'],
            'name too long' => [['name' => str_repeat('ب', 256)], 'name', 'اسم الباقة يجب ألا يزيد عن 255 حرفاً.'],
            'missing price' => [['price' => ''], 'price', 'السعر مطلوب.'],
            'price not a number' => [['price' => 'abc'], 'price', 'السعر يجب أن يكون رقماً.'],
            'zero price' => [['price' => '0'], 'price', 'السعر يجب أن يكون أكبر من صفر.'],
            'negative price' => [['price' => '-5'], 'price', 'السعر يجب أن يكون أكبر من صفر.'],
            'three decimals' => [['price' => '10.555'], 'price', 'السعر يجب أن يحتوي على منزلتين عشريتين على الأكثر.'],
            'price too large' => [['price' => '100000000'], 'price', 'السعر يجب ألا يزيد عن 99,999,999.99.'],
            'missing duration' => [['duration_days' => ''], 'duration_days', 'مدة الباقة مطلوبة.'],
            'zero duration' => [['duration_days' => 0], 'duration_days', 'مدة الباقة يجب أن تكون يوماً واحداً على الأقل.'],
            'fractional duration' => [['duration_days' => '1.5'], 'duration_days', 'مدة الباقة يجب أن تكون عدداً صحيحاً من الأيام.'],
            'duration too long' => [['duration_days' => 3651], 'duration_days', 'مدة الباقة يجب ألا تزيد عن 3650 يوماً.'],
            'negative freeze' => [['max_freeze_days' => -1], 'max_freeze_days', 'أيام التجميد لا يمكن أن تكون سالبة.'],
            'freeze longer than plan' => [['duration_days' => 7, 'max_freeze_days' => 8], 'max_freeze_days', 'أيام التجميد يجب ألا تزيد عن مدة الباقة.'],
            'description too long' => [['description' => str_repeat('و', 1001)], 'description', 'الوصف يجب ألا يزيد عن 1000 حرف.'],
            'array name' => [['name' => ['x']], 'name', 'القيمة المدخلة في هذا الحقل غير صالحة.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('invalidPlans')]
    public function test_invalid_plans_are_refused_with_arabic_messages(array $override, string $field, string $message): void
    {
        $plan = Plan::factory()->create();
        $admin = $this->admin();
        $before = $this->snapshot();

        $this->actingAs($admin)->from('/')
            ->post(route('plans.store'), $override + self::VALID)
            ->assertRedirect('/')
            ->assertSessionHasErrors([$field => $message]);

        $this->actingAs($admin)->from('/')
            ->put(route('plans.update', $plan), $override + self::VALID)
            ->assertRedirect('/')
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame($before, $this->snapshot());
    }

    // ---- Edit (test 4) --------------------------------------------------

    public function test_admin_can_edit_a_plan_without_changing_its_history(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $plan = Plan::factory()->create(['name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7]);
        $member = Member::factory()->create();
        $subscription = app(SubscriptionService::class)->createSubscription($member, $plan, User::factory()->cashier()->create(), payNow: true, paymentMethod: 'cash');
        $before = $this->snapshot();

        $this->actingAs($this->admin())
            ->put(route('plans.update', $plan), ['name' => 'شهري مميز', 'price' => '60.00', 'duration_days' => 31, 'max_freeze_days' => 5, 'description' => 'جديد'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم تحديث الباقة. الاشتراكات والمدفوعات السابقة لم تتغير.');

        $plan->refresh();
        $this->assertSame(['شهري مميز', '60.00', 31, 5, 'جديد', true], [$plan->name, $plan->price, $plan->duration_days, $plan->max_freeze_days, $plan->description, $plan->is_active]);

        $after = $this->snapshot();
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
        $this->assertSame('45.00', $subscription->payments()->sole()->amount);
        $this->assertSame('2027-01-09', $subscription->fresh()->ends_at->toDateString());
    }

    public function test_editing_keeps_the_status(): void
    {
        $plan = Plan::factory()->inactive()->create();

        $this->actingAs($this->admin())->put(route('plans.update', $plan), self::VALID + ['is_active' => '1']);

        $this->assertFalse($plan->fresh()->is_active);
    }

    public function test_a_missing_plan_gives_404(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put('/plans/999', self::VALID)->assertNotFound();
        $this->actingAs($admin)->post('/plans/999/status', ['is_active' => '0'])->assertNotFound();
        $this->actingAs($admin)->delete('/plans/999')->assertNotFound();
    }

    // ---- Activate / deactivate (tests 5, 6, 12) ------------------------

    public function test_admin_can_deactivate_and_reactivate_a_plan(): void
    {
        $plan = Plan::factory()->create();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('plans.status', $plan), ['is_active' => '0'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم تعطيل الباقة. لن تظهر في الاشتراكات الجديدة، والاشتراكات الحالية لم تتغير.');
        $this->assertFalse($plan->fresh()->is_active);

        $this->actingAs($admin)->post(route('plans.status', $plan), ['is_active' => '1'])
            ->assertSessionHas('success', 'تم تفعيل الباقة.');
        $this->assertTrue($plan->fresh()->is_active);

        $this->actingAs($admin)->from('/')->post(route('plans.status', $plan), ['is_active' => '1'])
            ->assertSessionHasErrors(['error' => 'هذه الباقة مفعّلة بالفعل.']);
        $this->actingAs($admin)->from('/')->post(route('plans.status', $plan), ['is_active' => 'maybe'])
            ->assertSessionHasErrors('is_active');
    }

    public function test_a_deactivated_plan_is_not_offered_and_is_refused_for_new_subscriptions(): void
    {
        $plan = Plan::factory()->inactive()->create(['name' => 'باقة موقوفة']);
        Plan::factory()->create(['name' => 'باقة متاحة']);
        $member = Member::factory()->create();
        $cashier = $this->cashier();

        $response = $this->actingAs($cashier)->get('/')->assertOk();
        $this->assertSame(['باقة متاحة'], $response->viewData('plans')->pluck('name')->all());
        $response->assertDontSee('باقة موقوفة');

        // A stale or forged form is refused by the server.
        $before = $this->snapshot();
        $this->actingAs($cashier)->from('/')
            ->post(route('subscriptions.store'), ['member_id' => $member->id, 'plan_id' => $plan->id])
            ->assertSessionHasErrors(['error' => 'هذه الباقة معطّلة ولا يمكن الاشتراك فيها.']);
        $this->assertSame($before, $this->snapshot());

        // The service re-reads the plan, so a stale model doesn't help.
        $stale = Plan::factory()->create();
        Plan::whereKey($stale->id)->update(['is_active' => false]);
        $this->expectException(BusinessRuleException::class);
        app(SubscriptionService::class)->createSubscription($member, $stale, User::factory()->cashier()->create());
    }

    public function test_deactivating_changes_no_subscription_or_payment(): void
    {
        $plan = Plan::factory()->create();
        $member = Member::factory()->create();
        Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']);
        Subscription::factory()->for(Member::factory())->for($plan)->frozen()->create();
        Subscription::factory()->for(Member::factory())->for($plan)->expired()->create();
        Payment::factory()->for($member)->create(['status' => 'unpaid', 'subscription_id' => Subscription::first()->id]);
        $before = $this->snapshot();

        $this->actingAs($this->admin())->post(route('plans.status', $plan), ['is_active' => '0']);

        $after = $this->snapshot();
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
    }

    public function test_existing_subscriptions_on_a_deactivated_plan_keep_working(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $service = app(SubscriptionService::class);
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 7]);
        $member = Member::factory()->create();
        $subscription = $service->createSubscription($member, $plan, User::factory()->cashier()->create());
        app(PlanService::class)->setActive($plan, false);

        // Paying, freezing, unfreezing, renewing and expiring still work.
        $service->recordPayment($subscription->payments()->sole(), User::factory()->cashier()->create(), 'cash');
        $service->freezeSubscription($subscription->fresh());
        $service->unfreezeSubscription($subscription->fresh());
        $renewal = $service->requestRenewal($subscription->fresh(), User::factory()->cashier()->create());
        $service->recordPayment($renewal, User::factory()->cashier()->create(), 'card');

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame('2027-02-08', $subscription->fresh()->ends_at->toDateString());

        Carbon::setTestNow('2027-02-09 10:00:00');
        $this->artisan('subscriptions:expire')->assertSuccessful();
        $this->assertSame('expired', $subscription->fresh()->status);
    }

    // ---- Delete (tests 10, 11) ------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function subscriptionStatuses(): array
    {
        return ['pending' => ['pending'], 'active' => ['active'], 'frozen' => ['frozen'], 'expired' => ['expired'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('subscriptionStatuses')]
    public function test_a_plan_with_any_subscription_cannot_be_deleted(string $status): void
    {
        $plan = Plan::factory()->create();
        Subscription::factory()->for($plan)->create(['status' => $status, 'frozen_at' => $status === 'frozen' ? now() : null]);
        $before = $this->snapshot();

        $this->actingAs($this->admin())->from('/')
            ->delete(route('plans.destroy', $plan))
            ->assertRedirect('/')
            ->assertSessionHasErrors(['error' => 'لا يمكن حذف هذه الباقة لأنها مرتبطة باشتراكات (حتى المنتهية أو الملغاة). يمكنك تعطيلها بدلاً من حذفها.']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_plan_with_history_is_also_protected_below_the_service(): void
    {
        $plan = Plan::factory()->create();
        Subscription::factory()->for($plan)->expired()->create();

        // Eloquent guard.
        try {
            $plan->delete();
            $this->fail('Plan with subscriptions was deleted.');
        } catch (LogicException) {
        }

        // Database foreign key (RESTRICT), inside a savepoint for PostgreSQL.
        try {
            DB::transaction(fn () => DB::table('plans')->where('id', $plan->id)->delete());
            $this->fail('The database allowed deleting a plan with subscriptions.');
        } catch (QueryException) {
        }

        $this->assertDatabaseHas('plans', ['id' => $plan->id]);
    }

    public function test_a_plan_that_was_never_used_can_be_deleted(): void
    {
        $unused = Plan::factory()->create(['name' => 'باقة تجريبية']);
        $used = Plan::factory()->create();
        Subscription::factory()->for($used)->create();
        $before = $this->snapshot();

        $this->actingAs($this->admin())
            ->delete(route('plans.destroy', $unused))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'تم حذف الباقة.');

        $this->assertDatabaseMissing('plans', ['id' => $unused->id]);
        $after = $this->snapshot();
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
        $this->assertSame($before['members'], $after['members']);
        $this->assertSame([$used->id], Plan::pluck('id')->all());
    }

    public function test_delete_rechecks_on_the_locked_row_not_the_stale_model(): void
    {
        $plan = Plan::factory()->create();
        $stale = Plan::find($plan->id);
        app(SubscriptionService::class)->createSubscription(Member::factory()->create(), $plan, User::factory()->cashier()->create());

        try {
            app(PlanService::class)->deletePlan($stale);
            $this->fail('Delete should have been refused.');
        } catch (BusinessRuleException) {
        }

        $this->assertDatabaseHas('plans', ['id' => $plan->id]);
    }

    // ---- Errors ----------------------------------------------------------

    public function test_unexpected_errors_show_only_the_safe_message(): void
    {
        $plan = Plan::factory()->create();
        $this->mock(PlanService::class, function ($mock) {
            $mock->shouldReceive('createPlan', 'updatePlan', 'setActive', 'deletePlan')
                ->andThrow(new RuntimeException('SQLSTATE[HY000]: secret_tbl'));
        });
        $admin = $this->admin();

        foreach (['add', 'edit', 'deactivate', 'delete'] as $operation) {
            [$method, $url, $data] = $this->requestFor($operation, $plan);
            $response = $this->actingAs($admin)->from('/')->{$method}($url, $data)->assertRedirect('/');

            $this->followRedirects($response)
                ->assertOk()
                ->assertSee(UnexpectedErrorHandling::message())
                ->assertDontSee('SQLSTATE')
                ->assertDontSee('secret_tbl');
        }
    }

    public function test_deactivate_and_delete_ask_for_confirmation(): void
    {
        Plan::factory()->create();

        $this->actingAs($this->admin())->get('/')
            ->assertOk()
            ->assertSee('هل تريد تعطيل هذه الباقة؟')
            ->assertSee('هل تريد حذف هذه الباقة نهائياً؟');
    }
}
