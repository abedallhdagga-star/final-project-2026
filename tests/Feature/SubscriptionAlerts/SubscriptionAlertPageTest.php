<?php

namespace Tests\Feature\SubscriptionAlerts;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The alerts page and the dashboard card (phase 9A): permissions, what is
 * shown and hidden, invalid filters, and a fixed number of queries.
 */
class SubscriptionAlertPageTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.business_timezone' => 'Asia/Hebron', 'app.subscription_alert_days' => 7]);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00')); // 12:00 in Palestine
        $this->plan = Plan::factory()->create(['name' => 'الباقة الشهرية', 'price' => '123.45', 'duration_days' => 30]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function cashier(): User
    {
        return User::factory()->cashier()->create();
    }

    private function sub(string $endsAt, string $status = 'active', ?Member $member = null): Subscription
    {
        return Subscription::factory()->for($member ?? Member::factory()->create())->for($this->plan)->create([
            'status' => $status, 'starts_at' => Carbon::parse($endsAt)->subDays(30), 'ends_at' => $endsAt,
        ]);
    }

    private function page(?User $user = null, array $query = [])
    {
        return $this->actingAs($user ?? $this->cashier())->get(route('subscription-alerts.index', $query));
    }

    // ---- Access ------------------------------------------------------------

    public function test_admins_and_cashiers_can_open_the_page(): void
    {
        $member = Member::factory()->create(['name' => 'سامر الخطيب', 'phone' => '0599123456']);
        $this->sub('2026-12-12', 'active', $member);

        foreach ([$this->admin(), $this->cashier()] as $user) {
            $this->page($user)
                ->assertOk()
                ->assertSee('<html lang="ar" dir="rtl">', false)
                ->assertSee('تنبيهات الاشتراكات')
                ->assertSee('اشتراكات تنتهي خلال 7 أيام')
                ->assertSee('اشتراكات انتهت خلال آخر 30 يوماً ولم تُجدَّد')
                ->assertSee('سامر الخطيب')
                ->assertSee('0599123456')
                ->assertSee($member->membershipNumber())
                ->assertSee('الباقة الشهرية')
                ->assertSee('2026-12-12')
                ->assertSee('3 أيام')
                ->assertSee('بتوقيت فلسطين (Asia/Hebron)')
                ->assertSee(route('members.show', $member), false);
        }
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('subscription-alerts.index'))->assertRedirect(route('login'));
    }

    public function test_deactivated_accounts_are_signed_out(): void
    {
        $this->actingAs(User::factory()->cashier()->inactive()->create())
            ->get(route('subscription-alerts.index'))
            ->assertRedirect(route('login'));
    }

    public function test_accounts_that_must_change_their_password_are_sent_to_do_it(): void
    {
        $user = $this->cashier();
        $user->forceFill(['must_change_password' => true])->save();

        $this->actingAs($user)->get(route('subscription-alerts.index'))
            ->assertRedirect(route('account.password.edit'));
    }

    public function test_the_server_refuses_users_without_the_ability(): void
    {
        // Every current role has it; the route still checks it on the server.
        $this->assertTrue(User::factory()->cashier()->create()->can('view-subscription-alerts'));
        $this->assertTrue($this->admin()->can('view-subscription-alerts'));
        $this->assertFalse(User::factory()->cashier()->inactive()->create()->can('view-subscription-alerts'));

        $route = app('router')->getRoutes()->getByName('subscription-alerts.index');
        $this->assertContains('can:view-subscription-alerts', $route->gatherMiddleware());
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertContains('password.changed', $route->gatherMiddleware());
    }

    public function test_the_page_is_read_only(): void
    {
        $user = $this->cashier();
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->actingAs($user)->{$method}('/subscription-alerts')->assertStatus(405);
        }
    }

    // ---- What is shown -------------------------------------------------------

    public function test_flags_are_shown(): void
    {
        $inactive = Member::factory()->inactive()->create(['name' => 'عضو معطل']);
        $this->sub('2026-12-11', 'active', $inactive);

        $withLater = Member::factory()->create(['name' => 'عضو لديه لاحق']);
        $this->sub('2026-12-12', 'active', $withLater);
        $this->sub('2027-01-12', 'active', $withLater);

        $withPending = Member::factory()->create(['name' => 'عضو لديه معلق']);
        $this->sub('2026-12-13', 'active', $withPending);
        Subscription::factory()->for($withPending)->for($this->plan)->pending()->create();

        $ended = $this->sub('2026-12-05', 'expired');
        Payment::factory()->for($ended->member)->for($ended)->create(['status' => 'unpaid', 'amount' => '77.70']);
        $this->sub('2026-12-08'); // active, past end date

        $response = $this->page()->assertOk();
        $response->assertSee('معطّل')
            ->assertSee('لديه اشتراك لاحق')
            ->assertSee('لديه اشتراك بانتظار الدفع')
            ->assertSee('تجديد بانتظار الدفع')
            ->assertSee('بانتظار التحديث التلقائي')
            ->assertSee('5 يوم')
            ->assertDontSee('77.70');
    }

    public function test_ends_today_is_labelled(): void
    {
        $this->sub('2026-12-10');

        $this->page()->assertOk()->assertSee('ينتهي اليوم');
    }

    public function test_no_email_and_no_amounts_even_for_admins(): void
    {
        $member = Member::factory()->create(['email' => 'secret.member@example.test']);
        $sub = $this->sub('2026-12-12', 'active', $member);
        Payment::factory()->for($member)->for($sub)->paid()->create(['amount' => '123.45']);
        $ended = $this->sub('2026-12-01', 'expired', Member::factory()->create(['email' => 'ended.member@example.test']));
        Payment::factory()->for($ended->member)->for($ended)->create(['status' => 'unpaid', 'amount' => '55.55']);

        $this->page($this->admin())
            ->assertOk()
            ->assertDontSee('secret.member@example.test')
            ->assertDontSee('ended.member@example.test')
            ->assertDontSee('123.45')
            ->assertDontSee('55.55')
            ->assertDontSee('المبلغ');
    }

    public function test_no_action_forms_and_no_renew_button(): void
    {
        $sub = $this->sub('2026-12-12');

        $html = $this->page($this->admin())->assertOk()->getContent();

        $this->assertStringNotContainsString(route('subscriptions.renew', $sub), $html);
        $this->assertStringNotContainsString('method="POST" action="'.url('/subscriptions'), $html);
        // Only the filter (GET), and the sign-out and language switch forms in the top bar.
        $this->assertSame(2, substr_count($html, 'method="POST"'));
        $this->assertSame(1, substr_count($html, 'method="POST" action="'.route('logout').'"'));
        $this->assertSame(1, substr_count($html, 'method="POST" action="'.route('locale.update').'"'));
        $this->assertSame(1, substr_count($html, 'method="GET"'));
    }

    public function test_names_are_escaped(): void
    {
        $member = Member::factory()->create(['name' => '<script>alert(1)</script>']);
        $this->sub('2026-12-12', 'active', $member);

        $this->page()->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_deleted_members_are_not_shown(): void
    {
        $member = Member::factory()->create(['name' => 'عضو محذوف']);
        $this->sub('2026-12-05', 'expired', $member);
        $member->delete();

        $this->page($this->admin())->assertOk()->assertDontSee('عضو محذوف');
    }

    // ---- Filters -----------------------------------------------------------

    public function test_the_period_filter(): void
    {
        $this->sub('2026-12-11', 'active', Member::factory()->create(['name' => 'خلال يومين']));
        $this->sub('2026-12-15', 'active', Member::factory()->create(['name' => 'خلال ستة']));
        $this->sub('2026-12-22', 'active', Member::factory()->create(['name' => 'خلال ثلاثة عشر']));

        $this->page(null, ['days' => 3])->assertOk()->assertSee('خلال يومين')->assertDontSee('خلال ستة')->assertSee('اشتراكات تنتهي خلال 3 أيام');
        $this->page(null, ['days' => 7])->assertOk()->assertSee('خلال ستة')->assertDontSee('خلال ثلاثة عشر');
        $this->page(null, ['days' => 14])->assertOk()->assertSee('خلال ثلاثة عشر');
    }

    public function test_the_default_period_comes_from_the_setting(): void
    {
        config(['app.subscription_alert_days' => '14']);
        $this->sub('2026-12-22', 'active', Member::factory()->create(['name' => 'خلال ثلاثة عشر']));

        $this->page()->assertOk()->assertSee('اشتراكات تنتهي خلال 14 أيام')->assertSee('خلال ثلاثة عشر');
        $this->actingAs($this->cashier())->get('/')->assertOk()->assertSee('اشتراكات تنتهي خلال 14 أيام');
    }

    public function test_invalid_filters_are_refused_without_running_a_subscription_query(): void
    {
        $user = $this->cashier();
        $this->sub('2026-12-12');

        foreach ([['days' => '5'], ['days' => 'abc'], ['days' => '-7'], ['days' => ['7']], ['days' => '0'], ['ending_page' => 'x'], ['ended_page' => '-1']] as $query) {
            $queries = [];
            DB::listen(function ($q) use (&$queries) {
                $queries[] = $q->sql;
            });

            $this->actingAs($user)->get(route('subscription-alerts.index', $query))
                ->assertStatus(422)
                ->assertSee('<html lang="ar" dir="rtl">', false);

            $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'subscriptions'))), json_encode($query));
            DB::flushQueryLog();
            app('events')->forget('Illuminate\Database\Events\QueryExecuted');
        }

        $this->actingAs($user)->get(route('subscription-alerts.index', ['days' => '5']))
            ->assertSee('مدة التنبيه غير صالحة');
    }

    // ---- Pagination and queries --------------------------------------------

    public function test_pages_never_repeat_or_skip_a_row(): void
    {
        $ending = collect(range(1, 32))->map(fn ($i) => $this->sub('2026-12-1'.($i % 7)))->pluck('id')->sort()->values()->all();
        $ended = collect(range(1, 20))->map(fn ($i) => $this->sub('2026-12-0'.(1 + $i % 9), 'expired'))->pluck('id')->sort()->values()->all();

        $seenEnding = [];
        $seenEnded = [];
        foreach (range(1, 3) as $page) {
            $response = $this->page(null, ['ending_page' => $page, 'ended_page' => min($page, 2)])->assertOk();
            $seenEnding = array_merge($seenEnding, collect($response->viewData('endingSoon')->items())->pluck('id')->map(fn ($id) => (int) $id)->all());
            if ($page <= 2) {
                $seenEnded = array_merge($seenEnded, collect($response->viewData('endedNotRenewed')->items())->pluck('id')->map(fn ($id) => (int) $id)->all());
            }
        }

        $this->assertSame($ending, collect($seenEnding)->sort()->values()->all());
        $this->assertSame($ended, collect($seenEnded)->sort()->values()->all());

        // Links keep the filter and the other section's page.
        $this->page(null, ['days' => 14, 'ended_page' => 2])->assertOk()
            ->assertSee('days=14', false)
            ->assertSee('ended_page=2', false);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        $user = $this->cashier();
        $seed = function (int $n) {
            foreach (range(1, $n) as $i) {
                $member = Member::factory()->create();
                $ending = $this->sub('2026-12-1'.($i % 7), 'active', $member);
                $this->sub('2027-02-01', 'active', $member);
                Subscription::factory()->for($member)->for($this->plan)->pending()->create();
                Payment::factory()->for($member)->for($ending)->create(['status' => 'unpaid']);
                $ended = $this->sub('2026-12-0'.(1 + $i % 9), 'expired');
                Payment::factory()->for($ended->member)->for($ended)->create(['status' => 'unpaid']);
            }
        };
        $count = function () use ($user): int {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->actingAs($user)->get(route('subscription-alerts.index'))->assertOk();

            return $queries;
        };

        $seed(3);
        $few = $count();
        $seed(40);
        $many = $this->withoutListeners($count);

        $this->assertSame($few, $many, "Page ran {$few} queries with 3 rows and {$many} with 43.");
        $this->assertLessThanOrEqual(8, $many);
    }

    private function withoutListeners(callable $callback): int
    {
        app('events')->forget('Illuminate\Database\Events\QueryExecuted');

        return $callback();
    }

    // ---- Dashboard card ----------------------------------------------------

    public function test_the_dashboard_card_shows_the_count_and_links_to_the_page(): void
    {
        $this->sub('2026-12-10');
        $this->sub('2026-12-16');
        $this->sub('2026-12-17'); // 8 days left: not counted
        $this->sub('2026-12-12', 'frozen');
        $deleted = Member::factory()->create();
        $this->sub('2026-12-05', 'expired', $deleted);
        $deleted->delete();

        foreach ([$this->admin(), $this->cashier()] as $user) {
            $response = $this->actingAs($user)->get('/')->assertOk();
            $response->assertSee('اشتراكات تنتهي خلال 7 أيام')
                ->assertSee(route('subscription-alerts.index'), false)
                ->assertViewHas('endingSoon', ['count' => 2, 'days' => 7]);

            $this->assertSame(2, app(SubscriptionAlertService::class)->endingSoon(7)->total());
        }
    }

    public function test_the_card_adds_no_query_to_the_dashboard(): void
    {
        // The dashboard's limits stay 24 for admins and 22 for cashiers.
        foreach (range(1, 5) as $i) {
            $this->sub('2026-12-1'.$i);
        }

        foreach ([[$this->admin(), 24], [$this->cashier(), 22]] as [$user, $limit]) {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->actingAs($user)->get('/')->assertOk();
            app('events')->forget('Illuminate\Database\Events\QueryExecuted');

            $this->assertLessThanOrEqual($limit, $queries, "{$user->role}: {$queries} queries");
        }
    }
}
