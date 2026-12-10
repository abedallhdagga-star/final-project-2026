<?php

namespace App\Http\Controllers;

use App\Services\StaffService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * A staff member changes their own password (also the page they are sent
 * to when an admin has set their password).
 */
class AccountPasswordController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService
    ) {}

    public function edit(Request $request): View
    {
        return view('account.password', ['mustChange' => (bool) $request->user()->must_change_password]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            ...StaffController::passwordRules(),
        ], [
            'current_password.required' => 'يجب إدخال كلمة المرور الحالية.',
            'current_password.max' => 'كلمة المرور الحالية غير صحيحة.',
            ...StaffController::messages(),
        ]);

        $user = $this->staffService->changeOwnPassword(
            $request->user(),
            $validated['current_password'],
            $validated['password'],
        );

        // Every session and remember-me token of the account was ended;
        // sign this device in again with a fresh session id.
        $remember = $request->cookies->has(Auth::guard()->getRecallerName());
        Auth::guard()->login($user, $remember);
        $request->session()->regenerateToken();

        return redirect()->route('dashboard')
            ->with('success', 'تم تغيير كلمة المرور، وأُنهيت جلساتك على الأجهزة الأخرى.');
    }
}
