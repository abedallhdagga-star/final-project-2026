<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StaffService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Staff accounts (admins only, manage-staff on every route). Who acts is
 * always the logged-in admin; the rules (no self-deactivation, last active
 * admin, ...) are checked by StaffService on locked rows.
 */
class StaffController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService
    ) {}

    public function index(): View
    {
        $staff = User::query()
            ->with('deactivatedBy:id,name')
            ->orderByDesc('is_active')->orderBy('role')->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active', 'must_change_password', 'deactivated_at', 'deactivated_by', 'created_at']);

        return view('staff', ['staff' => $staff]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', Rule::in(User::ROLES)],
            ...self::passwordRules(),
        ], self::messages());

        $this->staffService->createStaff(
            by: $request->user(),
            name: $validated['name'],
            email: $validated['email'],
            role: $validated['role'],
            password: $validated['password'],
        );

        return redirect()->route('staff.index')
            ->with('success', __('staff.flash.created'));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
        ], self::messages());

        $this->staffService->updateStaff($request->user(), $user, $validated['name'], $validated['role']);

        return redirect()->route('staff.index')->with('success', __('staff.flash.updated'));
    }

    public function updateStatus(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'active' => ['required', 'boolean'],
        ], ['active.required' => __('staff.validation.invalid_request'), 'active.boolean' => __('staff.validation.invalid_request')]);

        $active = (bool) $validated['active'];
        $this->staffService->setActive($request->user(), $user, $active);

        return redirect()->route('staff.index')->with('success', $active
            ? __('staff.flash.reactivated')
            : __('staff.flash.deactivated'));
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate(self::passwordRules(), self::messages());

        $this->staffService->resetPassword($request->user(), $user, $validated['password']);

        return redirect()->route('staff.index')
            ->with('success', __('staff.flash.password_reset'));
    }

    /** @return array<string, list<string>> */
    public static function passwordRules(): array
    {
        return ['password' => ['required', 'string', 'min:'.StaffService::MIN_PASSWORD_LENGTH, 'max:255', 'confirmed']];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'name.required' => __('staff.validation.name_required'),
            'name.max' => __('staff.validation.name_max'),
            'email.required' => __('staff.validation.email_required'),
            'email.email' => __('staff.validation.email_email'),
            'email.max' => __('staff.validation.email_max'),
            'email.unique' => __('staff.validation.email_unique'),
            'role.required' => __('staff.validation.role_required'),
            'role.in' => __('staff.validation.role_in'),
            // Shared with the change-password page (phase E-4 translates these four).
            'password.required' => __('auth.password.required'),
            'password.min' => __('auth.password.min', ['min' => StaffService::MIN_PASSWORD_LENGTH]),
            'password.max' => __('auth.password.max'),
            'password.confirmed' => __('auth.password.confirmed'),
        ];
    }
}
