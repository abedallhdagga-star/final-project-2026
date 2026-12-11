<?php

namespace App\Http\Middleware;

use App\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the interface language for the request, in this order:
 *  1. the signed-in account's saved language (users.locale, phase E-3),
 *  2. the language kept in the session (session('locale')),
 *  3. the default (config('app.locale'), Arabic).
 * A value that is not a supported locale is ignored.
 *
 * It only reads: the user is the one the auth guard loads (and caches) for
 * the request anyway, so this adds no query, and it never writes to the
 * database or the session. It runs in the web group after StartSession and
 * before ValidateCsrfToken, so a 419 page is in the chosen language too.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        App::setLocale($this->locale($request));

        return $next($request);
    }

    private function locale(Request $request): string
    {
        // getAttributes(): users.locale does not exist before phase E-3, and
        // reading the raw attribute never triggers a lazy load or a query.
        $account = $request->user()?->getAttributes()['locale'] ?? null;
        if (Locale::isSupported($account)) {
            return $account;
        }

        $session = $request->hasSession() ? $request->session()->get('locale') : null;
        if (Locale::isSupported($session)) {
            return $session;
        }

        return Locale::default();
    }
}
