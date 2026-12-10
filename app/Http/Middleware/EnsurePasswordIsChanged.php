<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After an admin sets a staff member's password, the staff member can only
 * change it (or sign out) until they have chosen their own.
 */
class EnsurePasswordIsChanged
{
    private const ALLOWED_ROUTES = ['account.password.edit', 'account.password.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->must_change_password && ! $request->routeIs(...self::ALLOWED_ROUTES)) {
            return redirect()->route('account.password.edit');
        }

        return $next($request);
    }
}
