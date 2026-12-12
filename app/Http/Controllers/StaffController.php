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
            ->with('success', 'تم إنشاء الحساب. سيُطلب من الموظف تغيير كلمة المرور عند أول تسجيل دخول.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
        ], self::messages());

        $this->staffService->updateStaff($request->user(), $user, $validated['name'], $validated['role']);

        return redirect()->route('staff.index')->with('success', 'تم حفظ بيانات الموظف.');
    }

    public function updateStatus(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'active' => ['required', 'boolean'],
        ], ['active.required' => 'الطلب غير صالح.', 'active.boolean' => 'الطلب غير صالح.']);

        $active = (bool) $validated['active'];
        $this->staffService->setActive($request->user(), $user, $active);

        return redirect()->route('staff.index')->with('success', $active
            ? 'تمت إعادة تفعيل الحساب.'
            : 'تم تعطيل الحساب وإنهاء جلساته.');
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate(self::passwordRules(), self::messages());

        $this->staffService->resetPassword($request->user(), $user, $validated['password']);

        return redirect()->route('staff.index')
            ->with('success', 'تم تعيين كلمة مرور جديدة وإنهاء جلسات الحساب. سيُطلب من الموظف تغييرها عند الدخول التالي.');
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
            'name.required' => 'يجب إدخال اسم الموظف.',
            'name.max' => 'الاسم طويل جداً.',
            'email.required' => 'يجب إدخال البريد الإلكتروني.',
            'email.email' => 'البريد الإلكتروني غير صالح.',
            'email.max' => 'البريد الإلكتروني طويل جداً.',
            'email.unique' => 'هذا البريد الإلكتروني مستخدم لحساب آخر.',
            'role.required' => 'يجب اختيار الدور.',
            'role.in' => 'الدور غير صالح.',
            // Shared with the change-password page (phase E-4 translates these four).
            'password.required' => __('auth.password.required'),
            'password.min' => __('auth.password.min', ['min' => StaffService::MIN_PASSWORD_LENGTH]),
            'password.max' => __('auth.password.max'),
            'password.confirmed' => __('auth.password.confirmed'),
        ];
    }
}
