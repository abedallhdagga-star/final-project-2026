<?php

namespace Tests\Feature\Http;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every write route with a valid payload.
     *
     * @return array<string, array{0: string}>
     */
    public static function writeRoutes(): array
    {
        return [
            'add member' => ['members.store'],
            'create subscription' => ['subscriptions.store'],
            'renew' => ['subscriptions.renew'],
            'freeze' => ['subscriptions.freeze'],
            'unfreeze' => ['subscriptions.unfreeze'],
            'record payment' => ['payments.pay'],
            'cancel invoice' => ['payments.cancel'],
            'cancel subscription' => ['subscriptions.cancel'],
            'refund' => ['payments.refunds.store'],
        ];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function request(string $route): array
    {
        $member = Member::factory()->create();
        $plan = Plan::factory()->create();
        $active = Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']);
        $frozen = Subscription::factory()->for($member)->for($plan)->frozen()->create();
        $unpaid = Payment::factory()->create(['status' => 'unpaid']);

        return match ($route) {
            'members.store' => [route($route), ['name' => 'جديد', 'phone' => '0590000001']],
            'subscriptions.store' => [route($route), ['member_id' => Member::factory()->create()->id, 'plan_id' => $plan->id]],
            'subscriptions.renew' => [route($route, $active), []],
            'subscriptions.freeze' => [route($route, $active), []],
            'subscriptions.unfreeze' => [route($route, $frozen), []],
            'payments.pay' => [route($route, $unpaid), ['payment_method' => 'cash']],
            'payments.cancel' => [route($route, $unpaid), ['reason' => 'سبب']],
            'subscriptions.cancel' => [route($route, $active), ['reason' => 'سبب']],
            'payments.refunds.store' => [route($route, Payment::factory()->paid()->create(['amount' => 50])), ['amount' => '10', 'reason' => 'سبب', 'refunded_from_user_id' => User::factory()->cashier()->create()->id, 'refund_method' => 'cash']],
        };
    }

    #[DataProvider('writeRoutes')]
    public function test_guests_cannot_use_any_write_route(string $route): void
    {
        [$url, $data] = $this->request($route);
        $before = $this->snapshot();

        $this->post($url, $data)->assertRedirect(route('login'));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_guests_cannot_view_the_dashboard(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/members')->assertRedirect(route('login'));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function cashierPermissions(): array
    {
        return [
            'add member' => ['members.store', false],
            'create subscription' => ['subscriptions.store', true],
            'renew' => ['subscriptions.renew', true],
            'record payment' => ['payments.pay', true],
            'freeze' => ['subscriptions.freeze', false],
            'unfreeze' => ['subscriptions.unfreeze', false],
            'cancel invoice' => ['payments.cancel', true],
            'cancel subscription' => ['subscriptions.cancel', false],
            'refund' => ['payments.refunds.store', false],
        ];
    }

    #[DataProvider('cashierPermissions')]
    public function test_cashier_permissions(string $route, bool $allowed): void
    {
        [$url, $data] = $this->request($route);
        $before = $this->snapshot();

        $response = $this->actingAs(User::factory()->cashier()->create())->post($url, $data);

        if ($allowed) {
            $response->assertRedirect(route('dashboard'))->assertSessionHas('success');
            $this->assertNotSame($before, $this->snapshot());
        } else {
            $response->assertForbidden()->assertSee('ليست لديك صلاحية');
            $this->assertSame($before, $this->snapshot());
        }
    }

    #[DataProvider('writeRoutes')]
    public function test_admin_can_use_every_write_route(string $route): void
    {
        [$url, $data] = $this->request($route);

        $this->actingAs(User::factory()->admin()->create())
            ->post($url, $data)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');
    }

    public function test_add_member_form_is_hidden_from_cashiers(): void
    {
        $this->actingAs(User::factory()->cashier()->create())->get('/')
            ->assertOk()
            ->assertDontSee('إضافة مشترك جديد')
            // The add-member form posts to /members; the dashboard now also
            // links to the member search on the same URL (GET), so check
            // for the form itself.
            ->assertDontSee('method="POST" action="'.route('members.store').'"', false)
            ->assertSee('إنشاء اشتراك جديد');

        $this->actingAs(User::factory()->admin()->create())->get('/')
            ->assertOk()
            ->assertSee('إضافة مشترك جديد')
            ->assertSee('method="POST" action="'.route('members.store').'"', false);
    }

    public function test_freeze_buttons_are_hidden_from_cashiers(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);
        $freezeUrl = route('subscriptions.freeze', $subscription);

        $this->actingAs(User::factory()->cashier()->create())->get('/')
            ->assertOk()
            ->assertSee('طلب تجديد')
            ->assertDontSee($freezeUrl, false);

        $this->actingAs(User::factory()->admin()->create())->get('/')
            ->assertOk()
            ->assertSee($freezeUrl, false);
    }

    public function test_write_routes_require_a_csrf_token(): void
    {
        // Laravel skips the CSRF check while running tests; turn it back on.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $admin = User::factory()->admin()->create();
        foreach (array_column(self::writeRoutes(), 0) as $route) {
            [$url, $data] = $this->request($route);
            $before = $this->snapshot();

            $this->actingAs($admin)
                ->post($url, $data)
                ->assertStatus(419)
                ->assertSee('انتهت صلاحية الصفحة');

            $this->assertSame($before, $this->snapshot(), $route);
        }
    }

    public function test_write_routes_are_rate_limited(): void
    {
        $user = User::factory()->admin()->create();

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($user)->post(route('members.store'), []);
        }

        $this->actingAs($user)->post(route('members.store'), [])->assertStatus(429);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'members' => Member::count(),
            'subscriptions' => Subscription::orderBy('id')->get(['id', 'status', 'ends_at', 'frozen_at'])->toArray(),
            'payments' => Payment::orderBy('id')->get(['id', 'status', 'paid_at'])->toArray(),
            'refunds' => Refund::count(),
        ];
    }
}
