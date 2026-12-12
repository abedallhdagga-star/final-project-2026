<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * How unexpected errors are logged and shown (wired up in bootstrap/app.php).
 *
 * Staff only ever see a fixed Arabic message. The details go to the Laravel
 * log, with enough context to find the failing operation and record, and
 * nothing from the request body (no passwords, tokens or personal data).
 */
class UnexpectedErrorHandling
{
    /** The fixed message the user sees, in the current language (errors.unexpected). */
    public static function message(): string
    {
        return __('errors.unexpected');
    }

    /**
     * Request fields that are safe to copy into the log: ids only.
     */
    private const LOGGABLE_INPUT = ['member_id', 'plan_id', 'payment_method', 'pay_now'];

    /**
     * Expected outcomes that Laravel already turns into a proper response
     * (validation errors, login redirect, 403/404/419/429 pages) or that
     * carry a message written for staff.
     *
     * @var list<class-string<Throwable>>
     */
    private const EXPECTED = [
        BusinessRuleException::class,
        ValidationException::class,
        AuthenticationException::class,
        AuthorizationException::class,
        ModelNotFoundException::class,
        TokenMismatchException::class,
        HttpExceptionInterface::class,
    ];

    /**
     * Extra log context for every reported exception. Laravel adds the
     * exception itself (class, message, file, line, stack trace) and the
     * logged-in user's id (userId).
     *
     * @return array<string, mixed>
     */
    public static function logContext(Throwable $e): array
    {
        $request = app()->bound('request') ? app('request') : null;

        if (! $request instanceof Request || app()->runningInConsole() && ! app()->runningUnitTests()) {
            return ['exception_class' => $e::class];
        }

        $route = $request->route();

        return array_filter([
            'operation' => $route?->getName() ?? $request->method().' '.$request->path(),
            'exception_class' => $e::class,
            'user_id' => $request->user()?->getAuthIdentifier(),
            'records' => self::routeRecords($route?->parameters() ?? []),
            'input' => array_filter(
                $request->only(self::LOGGABLE_INPUT),
                fn ($value) => $value !== null && $value !== ''
            ),
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
        ], fn ($value) => $value !== null && $value !== []);
    }

    /**
     * Unexpected error on a form submit: go back to the page with a safe
     * message instead of an error page. GET requests and JSON requests keep
     * Laravel's normal rendering (generic Arabic 500 page when APP_DEBUG=false).
     */
    public static function render(Throwable $e, Request $request): ?RedirectResponse
    {
        if ($request->isMethodSafe() || $request->expectsJson() || self::isExpected($e)) {
            return null;
        }

        return back()
            ->withInput($request->except(['password', 'password_confirmation', '_token', 'idempotency_key']))
            ->withErrors(['error' => self::message()]);
    }

    private static function isExpected(Throwable $e): bool
    {
        foreach (self::EXPECTED as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, int|string>
     */
    private static function routeRecords(array $parameters): array
    {
        $records = [];

        foreach ($parameters as $name => $value) {
            $records[$name] = $value instanceof Model ? $value->getKey() : (is_scalar($value) ? $value : null);
        }

        return array_filter($records, fn ($value) => $value !== null);
    }
}
