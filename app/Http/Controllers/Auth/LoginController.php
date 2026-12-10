<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $throttleKey = Str::transliterate(Str::lower($credentials['email'])).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => "محاولات دخول كثيرة. حاول مرة أخرى بعد {$seconds} ثانية.",
            ]);
        }

        // Only active accounts can sign in. The password is checked first,
        // so the "deactivated" message is only shown to someone who knows it.
        $inactive = false;
        $signedIn = Auth::attemptWhen($credentials, function (User $user) use (&$inactive) {
            $inactive = ! $user->isActive();

            return ! $inactive;
        }, $request->boolean('remember'));

        if (! $signedIn) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            // Same message whether the email exists or not.
            throw ValidationException::withMessages([
                'email' => $inactive
                    ? 'تم تعطيل هذا الحساب. تواصل مع المدير.'
                    : 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
