<?php

namespace Tests\Feature\Localization;

use App\Models\Member;
use App\Models\User;
use App\Services\CashClosingService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase E-3: POST /locale switches the interface language. Guests keep it in
 * the session; an active signed-in account also saves it in users.locale.
 * The account's saved language wins after sign-in, signing out leaves
 * nothing for the next person, and Arabic stays the default.
 */
class LocaleSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery';

    private function staff(string $role = 'admin', ?string $locale = null): User
    {
        $user = User::factory()->{$role}()->create(['password' => self::PASSWORD]);
        if ($locale !== null) {
            $user->forceFill(['locale' => $locale])->save();
        }

        return $user;
    }

    private function logIn(User $user): void
    {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertRedirect(route('dashboard'));
    }

    public function test_arabic_is_the_default_without_a_saved_choice(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('<html lang="ar" dir="rtl">', false);

        $this->actingAs($this->staff())->get(route('dashboard'))->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false);
    }

    public function test_a_guest_switches_and_the_choice_is_kept_in_the_session(): void
    {
        $this->from(route('login'))->post(route('locale.update'), ['locale' => 'en'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('locale', 'en');

        $this->get(route('login'))->assertOk()->assertSee('<html lang="en" dir="ltr">', false);

        $this->from(route('login'))->post(route('locale.update'), ['locale' => 'ar'])->assertSessionHas('locale', 'ar');
        $this->get(route('login'))->assertSee('<html lang="ar" dir="rtl">', false);
        $this->assertSame(0, User::whereNotNull('locale')->count());
    }

    public function test_only_ar_and_en_are_accepted(): void
    {
        $user = $this->staff();

        foreach (['fr', 'AR', 'En', '', 'ar-SA', '../en'] as $value) {
            $this->actingAs($user)->from(route('dashboard'))->post(route('locale.update'), ['locale' => $value])
                ->assertRedirect(route('dashboard'))
                ->assertSessionHasErrors('locale')
                ->assertSessionMissing('locale');
        }
        $this->actingAs($user)->post(route('locale.update'), ['locale' => ['en']])->assertSessionHasErrors('locale');
        $this->actingAs($user)->post(route('locale.update'))->assertSessionHasErrors('locale');

        $this->assertNull($user->fresh()->locale);
    }

    public function test_the_database_refuses_an_unsupported_value(): void
    {
        $user = $this->staff();
        $accepted = false;

        try {
            DB::transaction(function () use ($user, &$accepted) {
                DB::table('users')->where('id', $user->id)->update(['locale' => 'fr']);
                $accepted = true;
            });
        } catch (\Throwable) {
        }

        $this->assertFalse($accepted);
        $this->assertNull($user->fresh()->locale);
    }

    public function test_a_signed_in_account_saves_its_choice_and_keeps_it_across_pages(): void
    {
        $user = $this->staff();
        $other = $this->staff('cashier');

        $this->actingAs($user)->from(route('members.index'))->post(route('locale.update'), ['locale' => 'en'])
            ->assertRedirect(route('members.index'));

        $this->assertSame('en', $user->fresh()->locale);
        $this->assertNull($other->fresh()->locale);

        foreach (['dashboard', 'members.index', 'reports.index', 'staff.index', 'discounts.index', 'account.password.edit'] as $route) {
            $this->actingAs($user->fresh())->get(route($route))->assertOk()
                ->assertSee('<html lang="en" dir="ltr">', false);
        }
    }

    public function test_the_account_language_is_restored_after_signing_in_and_wins_over_the_session(): void
    {
        $user = $this->staff('cashier', 'en');

        // The guest picked Arabic on the login page; the saved account language wins.
        $this->from(route('login'))->post(route('locale.update'), ['locale' => 'ar']);
        $this->logIn($user);

        $this->get(route('dashboard'))->assertOk()->assertSee('<html lang="en" dir="ltr">', false);
        $this->assertSame('en', $user->fresh()->locale);
    }

    public function test_without_a_saved_language_the_login_page_choice_stays_and_is_not_written(): void
    {
        $user = $this->staff('cashier');

        $this->from(route('login'))->post(route('locale.update'), ['locale' => 'en']);
        $this->logIn($user);

        $this->get(route('dashboard'))->assertSee('<html lang="en" dir="ltr">', false);
        $this->assertNull($user->fresh()->locale, 'Signing in never writes the account language.');
    }

    public function test_the_choice_does_not_pass_between_two_accounts_on_one_browser(): void
    {
        $first = $this->staff('admin');
        $second = $this->staff('cashier');

        $this->logIn($first);
        $this->from(route('dashboard'))->post(route('locale.update'), ['locale' => 'en']);
        $this->get(route('dashboard'))->assertSee('<html lang="en" dir="ltr">', false);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        // Every real request boots a fresh config (PHP-FPM; Octane restores
        // it per request), but this test app keeps the config.app.locale that
        // App::setLocale() set on the previous request. Put the boot value back.
        config(['app.locale' => 'ar']);
        $this->get(route('login'))->assertSee('<html lang="ar" dir="rtl">', false);

        $this->logIn($second);
        $this->get(route('dashboard'))->assertSee('<html lang="ar" dir="rtl">', false);

        $this->assertSame('en', $first->fresh()->locale);
        $this->assertNull($second->fresh()->locale);
    }

    public function test_the_route_needs_a_csrf_token_and_post(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $user = $this->staff();

        $this->actingAs($user)->post(route('locale.update'), ['locale' => 'en'])->assertStatus(419);
        $this->post(route('locale.update'), ['locale' => 'en'])->assertStatus(419);
        $this->assertNull($user->fresh()->locale);

        $this->get('/locale?locale=en')->assertStatus(405);
        $this->assertNull(session('locale'));
    }

    public function test_the_account_written_is_always_the_signed_in_one(): void
    {
        $user = $this->staff('cashier');
        $other = $this->staff('admin');

        $this->actingAs($user)->post(route('locale.update'), ['locale' => 'en', 'user_id' => $other->id, 'id' => $other->id]);

        $this->assertSame('en', $user->fresh()->locale);
        $this->assertNull($other->fresh()->locale);
    }

    public function test_a_deactivated_account_is_not_written(): void
    {
        $user = $this->staff('cashier');
        $user->forceFill(['is_active' => false])->save();

        $this->actingAs($user)->post(route('locale.update'), ['locale' => 'en'])->assertSessionHas('locale', 'en');

        $this->assertNull($user->fresh()->locale);
    }

    public function test_an_account_that_must_change_its_password_can_switch(): void
    {
        $user = $this->staff('cashier');
        $user->forceFill(['must_change_password' => true])->save();

        $this->actingAs($user)->from(route('account.password.edit'))->post(route('locale.update'), ['locale' => 'en'])
            ->assertRedirect(route('account.password.edit'));

        $this->assertSame('en', $user->fresh()->locale);
        $this->actingAs($user->fresh())->get(route('account.password.edit'))->assertOk()
            ->assertSee('<html lang="en" dir="ltr">', false);
    }

    public function test_it_redirects_back_only_within_the_site(): void
    {
        $this->post(route('locale.update'), ['locale' => 'en'], ['Referer' => 'https://evil.example/phish'])
            ->assertRedirect(route('login'));
        $this->post(route('locale.update'), ['locale' => 'fr'], ['Referer' => 'https://evil.example/phish'])
            ->assertRedirect(route('login'));

        $this->actingAs($this->staff())
            ->post(route('locale.update'), ['locale' => 'en'], ['Referer' => 'https://evil.example/phish'])
            ->assertRedirect(route('dashboard'));
    }

    public function test_the_route_is_rate_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->post(route('locale.update'), ['locale' => 'en'])->assertRedirect();
        }

        $this->post(route('locale.update'), ['locale' => 'en'])->assertStatus(429);
    }

    public static function languages(): array
    {
        return [
            'Arabic page offers English' => ['ar', 'en', 'ltr', 'English'],
            'English page offers Arabic' => ['en', 'ar', 'rtl', 'العربية'],
        ];
    }

    #[DataProvider('languages')]
    public function test_the_switch_is_on_the_login_page_and_every_topbar(string $current, string $other, string $dir, string $name): void
    {
        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $admin = $this->staff('admin', $current);
        $cashier = $this->staff('cashier', $current);
        $closing = app(CashClosingService::class)->close($cashier, $cashier, '2026-12-09', '0.00');
        $member = Member::factory()->create();

        $button = '<input type="hidden" name="locale" value="'.$other.'">';
        $label = '<button class="btn-plain" type="submit" lang="'.$other.'" dir="'.$dir.'">'.$name.'</button>';
        $action = 'action="'.route('locale.update').'"';

        $this->withSession(['locale' => $current])->get(route('login'))->assertOk()
            ->assertSee($action, false)->assertSee($button, false)->assertSee($label, false);

        $pages = [
            [$admin, route('dashboard')],
            [$admin, route('account.password.edit')],
            [$admin, route('staff.index')],
            [$admin, route('reports.index')],
            [$admin, route('discounts.index')],
            [$admin, route('members.index')],
            [$admin, route('members.show', $member)],
            [$admin, route('subscription-alerts.index')],
            [$cashier, route('cash-closing.own')],
            [$admin, route('cash-closings.index')],
            [$admin, route('cash-closings.show', $closing)],
        ];

        foreach ($pages as [$user, $url]) {
            $this->flushSession(); // auth.session: a new account needs its own session
            $response = $this->actingAs($user)->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url.' -> '.$response->headers->get('Location'));
            $html = $response->getContent();

            $this->assertSame(1, substr_count($html, $action), $url);
            $this->assertStringContainsString($button, $html, $url);
            $this->assertStringContainsString($label, $html, $url);
        }
    }
}
