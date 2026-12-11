<?php

namespace Tests\Feature\Localization;

use App\Http\Middleware\SetLocale;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Staff\StaffTestCase;

/**
 * Phase E-1: SetLocale picks the account's language, then the session's,
 * then the default (Arabic), ignores unsupported values, and only reads.
 *
 * users.locale is added in phase E-3; here the account's value is set on the
 * signed-in model in memory only.
 */
class SetLocaleMiddlewareTest extends StaffTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // No random clean-up of expired session rows, so the query lists of
        // two identical requests can be compared.
        config(['session.lottery' => [0, 100]]);

        Route::middleware('web')->get('/_test/locale', fn () => app()->getLocale());
    }

    public function test_it_runs_in_the_web_group_after_start_session_and_before_the_csrf_check(): void
    {
        $web = $this->app->make(Kernel::class)->getMiddlewareGroups()['web'];

        $set = array_search(SetLocale::class, $web, true);
        $this->assertNotFalse($set);
        $this->assertSame($set - 1, array_search(StartSession::class, $web, true));
        $this->assertLessThan(array_search(PreventRequestForgery::class, $web, true), $set);
    }

    public function test_without_any_choice_the_language_is_arabic(): void
    {
        $this->get('/_test/locale')->assertOk()->assertSeeText('ar', false);
        $this->actingAs($this->user(null))->get('/_test/locale')->assertSeeText('ar', false);
    }

    public function test_the_session_language_is_used_when_the_account_has_none(): void
    {
        $this->withSession(['locale' => 'en'])->get('/_test/locale')->assertSeeText('en', false);

        $this->actingAs($this->user(null))->withSession(['locale' => 'en'])->get('/_test/locale')->assertSeeText('en', false);
    }

    public function test_the_account_language_comes_before_the_session_language(): void
    {
        $this->actingAs($this->user('en'))->withSession(['locale' => 'ar'])->get('/_test/locale')->assertSeeText('en', false);
        $this->actingAs($this->user('ar'))->withSession(['locale' => 'en'])->get('/_test/locale')->assertSeeText('ar', false);
    }

    public function test_an_unsupported_account_language_falls_back_to_the_session(): void
    {
        foreach (['fr', 'EN', '', ' en', '../en'] as $value) {
            $this->actingAs($this->user($value))->withSession(['locale' => 'en'])->get('/_test/locale')->assertSeeText('en', false);
        }
    }

    public function test_unsupported_values_never_change_the_language(): void
    {
        foreach (['fr', 'EN', '', 'en ', '../en', 'ar_PS'] as $value) {
            $this->withSession(['locale' => $value])->get('/_test/locale')->assertSeeText('ar', false);
            $this->actingAs($this->user($value))->withSession(['locale' => $value])->get('/_test/locale')->assertSeeText('ar', false);
        }
        $this->withSession(['locale' => ['en']])->get('/_test/locale')->assertSeeText('ar', false);
    }

    public function test_an_unsupported_default_falls_back_to_arabic(): void
    {
        config(['app.locale' => 'fr']);

        $this->get('/_test/locale')->assertSeeText('ar', false);
        $this->withSession(['locale' => 'en'])->get('/_test/locale')->assertSeeText('en', false);
    }

    public function test_the_query_string_or_a_header_cannot_choose_the_language(): void
    {
        $this->get('/_test/locale?locale=en&lang=en', ['Accept-Language' => 'en'])->assertSeeText('ar', false);
    }

    public function test_it_runs_no_query_and_writes_nothing(): void
    {
        config(['session.driver' => 'array']); // only this middleware's own queries
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->withSession(['locale' => 'en'])->get('/_test/locale')->assertSeeText('en', false);
        $this->actingAs($this->user('en'))->withSession(['locale' => 'ar'])->get('/_test/locale')->assertSeeText('en', false);

        $this->assertSame([], $queries);
    }

    /**
     * Signed in through the real login form, with sessions in the database:
     * the pages run exactly the same queries with and without SetLocale, so
     * it adds no read (the user is the one the auth guard loads anyway) and
     * no write.
     */
    public function test_pages_run_the_same_queries_with_and_without_it(): void
    {
        $admin = User::factory()->admin()->create();
        $jar = $this->signIn($admin);

        foreach (['/', route('reports.index'), route('members.index'), route('staff.index')] as $uri) {
            $with = $this->queries(fn () => $this->send($jar, 'GET', $uri)->assertOk());

            $this->withoutMiddleware(SetLocale::class);
            $without = $this->queries(fn () => $this->send($jar, 'GET', $uri)->assertOk());
            $this->withMiddleware(SetLocale::class);

            $this->assertSame($without, $with, $uri);
            // The only writes are the framework saving the session row.
            foreach ($with as $sql) {
                if (! preg_match('/[`"\[]?sessions[`"\]]?\s/', $sql)) { // any driver's identifier quoting
                    $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)\b/i', $sql, $uri);
                }
            }
        }
    }

    public function test_the_signed_in_page_and_the_login_page_use_the_chosen_language(): void
    {
        $this->withSession(['locale' => 'en'])->get(route('login'))
            ->assertOk()
            ->assertSee('<html lang="en" dir="ltr">', false);

        $this->actingAs($this->user('en', User::factory()->admin()->create()))
            ->get('/')
            ->assertOk()
            ->assertSee('<html lang="en" dir="ltr">', false);
    }

    /** A user whose (in-memory) account language is $locale. */
    private function user(?string $locale, ?User $user = null): User
    {
        $user ??= User::factory()->cashier()->make(['id' => 999]);
        $user->setRawAttributes(['locale' => $locale] + $user->getAttributes(), true);

        return $user;
    }

    /** @return list<string> the SQL run by $callback */
    private function queries(callable $callback): array
    {
        $this->app['events']->forget(QueryExecuted::class);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $callback();
        $this->app['events']->forget(QueryExecuted::class);

        return $queries;
    }
}
