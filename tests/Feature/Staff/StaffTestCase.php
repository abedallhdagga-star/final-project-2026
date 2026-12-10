<?php

namespace Tests\Feature\Staff;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Staff tests sign in through the real login form and keep each "device"
 * in its own cookie jar (session and remember-me cookies). Before each
 * request the auth guard is reset, so the user is read again from the
 * session or the remember-me cookie and the database, as in production.
 * Sessions are stored in the database (the production default).
 */
abstract class StaffTestCase extends TestCase
{
    use RefreshDatabase;

    public const PASSWORD = 'password';

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
    }

    /** @param  array<string, string>  $jar */
    protected function send(array &$jar, string $method, string $uri, array $data = [], ?string $from = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver'); // cached guard (used by the database session handler)
        $this->app['cookie']->flushQueuedCookies(); // a new request starts with no queued cookie
        // ...and with a new session store and handler, as in production
        // (the test app would otherwise carry the previous request's session
        // data into this one). Sessions are read from the database by the
        // cookie's session id.
        $this->app['session']->forgetDrivers();
        $store = $this->app['session']->driver();
        $this->app->instance('session.store', $store);
        $this->app['redirect']->setSession($store);
        $this->defaultCookies = [];
        foreach ($jar as $name => $value) {
            $this->withCookie($name, $value);
        }

        $response = $this->call($method, $uri, $data, $this->prepareCookiesForRequest(), [], $from ? ['HTTP_REFERER' => $from] : []);

        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();
            if ($name !== config('session.cookie') && ! str_starts_with($name, 'remember_')) {
                continue;
            }
            if ($cookie->isCleared() || $cookie->getValue() === null || $cookie->getValue() === '') {
                unset($jar[$name]);
            } else {
                $jar[$name] = $response->getCookie($name)->getValue();
            }
        }

        return $response;
    }

    /**
     * Follow a redirect on the same device and return the page, where the
     * flashed success or error message is shown.
     *
     * @param  array<string, string>  $jar
     */
    protected function follow(array &$jar, TestResponse $redirect): TestResponse
    {
        $redirect->assertRedirect();

        return $this->send($jar, 'GET', $redirect->headers->get('Location'));
    }

    /** @return array<string, string> a signed-in device's cookies */
    protected function signIn(User $user, bool $remember = false, string $password = self::PASSWORD): array
    {
        $jar = [];
        $this->send($jar, 'POST', route('login.store'), ['email' => $user->email, 'password' => $password, 'remember' => $remember ? '1' : null])
            ->assertRedirect(route('dashboard'));

        return $jar;
    }

    /** @param  array<string, string>  $jar */
    protected function assertSignedOut(array &$jar): void
    {
        $this->send($jar, 'GET', '/')->assertRedirect(route('login'));
    }

    /** @param  array<string, string>  $jar */
    protected function assertSignedIn(array &$jar): void
    {
        $this->send($jar, 'GET', '/')->assertOk();
    }
}
