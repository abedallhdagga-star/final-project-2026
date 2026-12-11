<?php

use App\Exceptions\BusinessRuleException;
use App\Exceptions\UnexpectedErrorHandling;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
        // The interface language: right after StartSession (it reads the
        // session) and before the CSRF check, so a 419 page is in the
        // chosen language too.
        $middleware->web(replace: [
            StartSession::class => [StartSession::class, SetLocale::class],
        ]);

        $middleware->alias([
            'active' => EnsureAccountIsActive::class,
            'password.changed' => EnsurePasswordIsChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Business-rule messages are written for staff and are safe to show.
        // They are expected outcomes, so they are not logged as errors.
        $exceptions->dontReport(BusinessRuleException::class);
        $exceptions->render(function (BusinessRuleException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->withErrors(['error' => $e->getMessage()]);
        });

        // Anything else is unexpected: log it with the failing operation,
        // user and record ids (never request bodies), and show staff only a
        // fixed Arabic message. Form submits go back to the page with that
        // message; GET/JSON requests get the generic Arabic error page
        // (resources/views/errors, requires APP_DEBUG=false in production).
        $exceptions->context(fn (Throwable $e) => UnexpectedErrorHandling::logContext($e));
        $exceptions->render(fn (Throwable $e, Request $request) => UnexpectedErrorHandling::render($e, $request));
    })->create();
