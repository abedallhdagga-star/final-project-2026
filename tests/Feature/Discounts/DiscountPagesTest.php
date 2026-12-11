<?php

namespace Tests\Feature\Discounts;

use App\Models\Discount;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The discount catalogue page and its routes (phase 11-1): admins only,
 * server-side validation with Arabic messages, nothing but the listed
 * fields read from the request, and a fixed number of queries.
 */
class DiscountPagesTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTES = ['discounts.index', 'discounts.store', 'discounts.update', 'discounts.status', 'discounts.destroy'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-11 08:00:00');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} method, url, data */
    private function request(string $route, Discount $discount): array
    {
        return match ($route) {
            'discounts.index' => ['get', route($route), []],
            'discounts.store' => ['post', route($route), ['name' => 'خصم', 'type' => 'percent', 'percent' => '10']],
            'discounts.update' => ['put', route($route, $discount), ['name' => 'معدّل', 'type' => 'percent', 'percent' => '15']],
            'discounts.status' => ['post', route($route, $discount), ['is_active' => '0']],
            'discounts.destroy' => ['delete', route($route, $discount), []],
        };
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        return ['discounts' => DB::table('discounts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()];
    }

    /** @return array<string, array{0: string}> */
    public static function routes(): array
    {
        return array_combine(self::ROUTES, array_map(fn ($r) => [$r], self::ROUTES));
    }

    #[DataProvider('routes')]
    public function test_cashiers_get_403_and_change_nothing(string $route): void
    {
        $discount = Discount::factory()->create();
        [$method, $url, $data] = $this->request($route, $discount);
        $before = $this->snapshot();

        $this->actingAs(User::factory()->cashier()->create())->{$method}($url, $data)
            ->assertForbidden()->assertSee('ليست لديك صلاحية');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('routes')]
    public function test_guests_are_sent_to_login_and_deactivated_admins_are_refused(string $route): void
    {
        $discount = Discount::factory()->create();
        [$method, $url, $data] = $this->request($route, $discount);
        $before = $this->snapshot();

        $this->{$method}($url, $data)->assertRedirect(route('login'));

        $response = $this->actingAs(User::factory()->admin()->inactive()->create())->{$method}($url, $data);
        $this->assertContains($response->status(), [302, 403]);
        $this->assertNotSame(200, $response->status());
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('routes')]
    public function test_admins_can_use_every_route(string $route): void
    {
        $discount = Discount::factory()->create();
        [$method, $url, $data] = $this->request($route, $discount);

        $response = $this->actingAs($this->admin())->{$method}($url, $data);

        $route === 'discounts.index'
            ? $response->assertOk()->assertSee('الخصومات')
            : $response->assertRedirect(route('discounts.index'))->assertSessionHas('success')->assertSessionHasNoErrors();
    }

    public function test_every_route_needs_manage_discounts_and_writes_are_rate_limited(): void
    {
        foreach (self::ROUTES as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('can:manage-discounts', $middleware, $name);
            $this->assertContains('active', $middleware, $name);
            $this->assertContains('password.changed', $middleware, $name);
            if ($name !== 'discounts.index') {
                $this->assertContains('throttle:staff-writes', $middleware, $name);
            }
        }
    }

    public function test_write_routes_require_a_csrf_token(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $admin = $this->admin();
        $discount = Discount::factory()->create();

        foreach (array_diff(self::ROUTES, ['discounts.index']) as $route) {
            [$method, $url, $data] = $this->request($route, $discount);
            $before = $this->snapshot();
            $this->actingAs($admin)->{$method}($url, $data)->assertStatus(419);
            $this->assertSame($before, $this->snapshot(), $route);
        }
    }

    public function test_creating_through_the_form_stores_the_admin_and_ignores_other_fields(): void
    {
        $admin = $this->admin();
        $other = $this->admin();
        $plan = Plan::factory()->create(['price' => '45.00']);

        $this->actingAs($admin)->post(route('discounts.store'), [
            'name' => 'خصم الصيف', 'type' => 'percent', 'percent' => '12.5', 'plan_id' => $plan->id,
            'valid_from' => '2026-12-11', 'valid_until' => '2027-01-31', 'notes' => 'للعائلات', 'fixed_amount' => '',
            // Forged fields: never read from the request.
            'is_active' => '0', 'created_by' => $other->id, 'updated_by' => $other->id, 'percent_bp' => '9999', 'id' => 777,
        ])->assertRedirect(route('discounts.index'))->assertSessionHasNoErrors();

        $discount = Discount::sole();
        $this->assertSame(['خصم الصيف', 1250, null, $plan->id, true, $admin->id, $admin->id, '2026-12-11', '2027-01-31', 'للعائلات'],
            [$discount->name, $discount->percent_bp, $discount->fixed_amount, $discount->plan_id, $discount->is_active, $discount->created_by, $discount->updated_by,
                $discount->valid_from->format('Y-m-d'), $discount->valid_until->format('Y-m-d'), $discount->notes]);
        $this->assertNotSame(777, $discount->id);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function invalidInput(): array
    {
        $p = ['name' => 'خصم', 'type' => 'percent', 'percent' => '10'];
        $f = ['name' => 'خصم', 'type' => 'fixed', 'fixed_amount' => '10'];

        return [
            'no name' => [['name' => ''] + $p, 'name', 'اسم الخصم مطلوب.'],
            'long name' => [['name' => str_repeat('خ', 101)] + $p, 'name', 'اسم الخصم يجب ألا يزيد عن 100 حرف.'],
            'unknown type' => [['type' => 'bogo'] + $p, 'type', 'نوع الخصم غير صالح.'],
            'no percent' => [['percent' => ''] + $p, 'percent', 'النسبة مطلوبة للخصم بالنسبة المئوية.'],
            'zero percent' => [['percent' => '0'] + $p, 'percent', 'النسبة يجب أن تكون أكبر من صفر.'],
            '100 percent' => [['percent' => '100'] + $p, 'percent', 'النسبة يجب أن تكون أقل من 100%.'],
            'over 100 percent' => [['percent' => '100.5'] + $p, 'percent', 'النسبة يجب أن تكون أقل من 100%.'],
            'three decimals' => [['percent' => '12.345'] + $p, 'percent', 'النسبة يجب أن تحتوي على منزلتين عشريتين على الأكثر.'],
            'negative percent' => [['percent' => '-5'] + $p, 'percent', 'النسبة يجب أن تُكتب بالأرقام فقط'],
            'signed percent' => [['percent' => '+5'] + $p, 'percent', 'النسبة يجب أن تُكتب بالأرقام فقط'],
            'text percent' => [['percent' => 'abc'] + $p, 'percent', 'النسبة يجب أن تكون رقماً.'],
            'both values on percent' => [['fixed_amount' => '5'] + $p, 'fixed_amount', 'لا تُدخل مبلغاً لخصم بالنسبة المئوية.'],
            'no amount' => [['fixed_amount' => ''] + $f, 'fixed_amount', 'المبلغ مطلوب للخصم بمبلغ ثابت.'],
            'zero amount' => [['fixed_amount' => '0'] + $f, 'fixed_amount', 'المبلغ يجب أن يكون أكبر من صفر.'],
            'sub-cent amount' => [['fixed_amount' => '0.001'] + $f, 'fixed_amount', 'المبلغ يجب أن يحتوي على منزلتين عشريتين على الأكثر.'],
            'huge amount' => [['fixed_amount' => '100000000'] + $f, 'fixed_amount', 'المبلغ يجب ألا يزيد عن 99,999,999.99.'],
            'both values on fixed' => [['percent' => '5'] + $f, 'percent', 'لا تُدخل نسبة لخصم بمبلغ ثابت.'],
            'missing plan' => [['plan_id' => 999] + $p, 'plan_id', 'الباقة المحددة غير موجودة.'],
            'bad date' => [['valid_from' => '11/12/2026'] + $p, 'valid_from', 'تاريخ البداية يجب أن يكون بالصيغة YYYY-MM-DD.'],
            'reversed dates' => [['valid_from' => '2027-01-10', 'valid_until' => '2027-01-09'] + $p, 'valid_until', 'تاريخ الانتهاء يجب أن يكون في يوم البداية أو بعده.'],
            'long notes' => [['notes' => str_repeat('م', 501)] + $p, 'notes', 'الملاحظات يجب ألا تزيد عن 500 حرف.'],
            'array name' => [['name' => ['x']] + $p, 'name', 'القيمة المدخلة في هذا الحقل غير صالحة.'],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_is_refused_with_an_arabic_message(array $data, string $field, string $message): void
    {
        $this->actingAs($this->admin())->from(route('discounts.index'))->post(route('discounts.store'), $data)
            ->assertRedirect(route('discounts.index'))
            ->assertSessionHasErrors($field);

        $this->assertStringContainsString($message, session('errors')->first($field));
        $this->assertSame(0, Discount::count());
    }

    public function test_business_rules_come_back_as_arabic_messages(): void
    {
        $plan = Plan::factory()->create(['price' => '45.00']);
        $admin = $this->admin();

        $this->actingAs($admin)->from(route('discounts.index'))
            ->post(route('discounts.store'), ['name' => 'x', 'type' => 'fixed', 'fixed_amount' => '45', 'plan_id' => $plan->id])
            ->assertRedirect(route('discounts.index'))->assertSessionHasErrors();
        $this->actingAs($admin)->from(route('discounts.index'))
            ->post(route('discounts.store'), ['name' => 'x', 'type' => 'percent', 'percent' => '5', 'valid_until' => '2026-12-10'])
            ->assertSessionHasErrors();
        $this->assertSame(0, Discount::count());

        $discount = Discount::factory()->forPlan($plan)->create();
        $this->actingAs($admin)->from('/')->delete(route('plans.destroy', $plan))
            ->assertRedirect('/')->assertSessionHasErrors();
        $this->assertStringContainsString('مرتبطة بخصومات', collect(session('errors')->all())->implode(' '));
        $this->assertNotNull($plan->fresh());
        $this->assertNotNull($discount->fresh());
    }

    public function test_the_page_lists_discounts_with_their_details_and_escapes_text(): void
    {
        config(['app.currency' => 'ILS']);
        $plan = Plan::factory()->inactive()->create(['name' => 'الباقة الذهبية']);
        Discount::factory()->percent(1250)->forPlan($plan)->create(['name' => '<script>alert(1)</script>', 'valid_until' => '2026-12-31']);
        Discount::factory()->fixed('20.00')->inactive()->create(['name' => 'خصم ثابت']);
        Discount::factory()->create(['name' => 'خصم قادم', 'valid_from' => '2027-01-01']);

        $this->actingAs($this->admin())->get(route('discounts.index'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('12.5%')
            ->assertSee('20.00 ₪ شيكل')
            ->assertSee('الباقة الذهبية')
            ->assertSee('كل الباقات')
            ->assertSee('متاح اليوم')
            ->assertSee('معطّل')
            ->assertSee('لم يبدأ')
            ->assertSee('حتى 2026-12-31');
    }

    public function test_the_page_runs_a_fixed_number_of_queries(): void
    {
        $admin = $this->admin();
        $count = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->get(route('discounts.index'))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        Discount::factory()->forPlan(Plan::factory()->create())->create(['created_by' => $admin->id]);
        $one = $count();

        foreach (range(1, 30) as $i) {
            Discount::factory()->forPlan(Plan::factory()->create())->create(['created_by' => User::factory()->admin()->create()->id]);
        }

        $this->assertSame($one, $count());
    }

    public function test_the_link_is_shown_to_admins_only(): void
    {
        $this->actingAs($this->admin())->get('/')->assertOk()->assertSee(route('discounts.index'), false);
        $this->actingAs($this->admin())->get(route('reports.index'))->assertOk()->assertSee(route('discounts.index'), false);
        $this->actingAs(User::factory()->cashier()->create())->get('/')->assertOk()->assertDontSee(route('discounts.index'), false);
    }
}
