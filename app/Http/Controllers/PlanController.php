<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Services\PlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PlanController extends Controller
{
    public function __construct(
        private readonly PlanService $planService
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $this->planService->createPlan($this->validatePlan($request));

        return redirect()
            ->route('dashboard')
            ->with('success', 'تمت إضافة الباقة بنجاح.');
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $this->planService->updatePlan($plan, $this->validatePlan($request));

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم تحديث الباقة. الاشتراكات والمدفوعات السابقة لم تتغير.');
    }

    public function updateStatus(Request $request, Plan $plan): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $active = (bool) $validated['is_active'];
        $this->planService->setActive($plan, $active);

        return redirect()
            ->route('dashboard')
            ->with('success', $active
                ? 'تم تفعيل الباقة.'
                : 'تم تعطيل الباقة. لن تظهر في الاشتراكات الجديدة، والاشتراكات الحالية لم تتغير.');
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        $this->planService->deletePlan($plan);

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم حذف الباقة.');
    }

    /**
     * @return array{name: string, description: string|null, price: string, duration_days: int, max_freeze_days: int}
     */
    private function validatePlan(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            // decimal(10,2): up to 99,999,999.99, at most two decimals.
            'price' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'max_freeze_days' => ['required', 'integer', 'min:0', 'max:365', 'lte:duration_days'],
        ], [
            'name.required' => 'اسم الباقة مطلوب.',
            'name.max' => 'اسم الباقة يجب ألا يزيد عن 255 حرفاً.',
            'description.max' => 'الوصف يجب ألا يزيد عن 1000 حرف.',
            'price.required' => 'السعر مطلوب.',
            'price.numeric' => 'السعر يجب أن يكون رقماً.',
            'price.decimal' => 'السعر يجب أن يحتوي على منزلتين عشريتين على الأكثر.',
            'price.gt' => 'السعر يجب أن يكون أكبر من صفر.',
            'price.max' => 'السعر يجب ألا يزيد عن 99,999,999.99.',
            'duration_days.required' => 'مدة الباقة مطلوبة.',
            'duration_days.integer' => 'مدة الباقة يجب أن تكون عدداً صحيحاً من الأيام.',
            'duration_days.min' => 'مدة الباقة يجب أن تكون يوماً واحداً على الأقل.',
            'duration_days.max' => 'مدة الباقة يجب ألا تزيد عن 3650 يوماً.',
            'max_freeze_days.required' => 'عدد أيام التجميد المسموحة مطلوب.',
            'max_freeze_days.integer' => 'أيام التجميد يجب أن تكون عدداً صحيحاً.',
            'max_freeze_days.min' => 'أيام التجميد لا يمكن أن تكون سالبة.',
            'max_freeze_days.max' => 'أيام التجميد يجب ألا تزيد عن 365 يوماً.',
            'max_freeze_days.lte' => 'أيام التجميد يجب ألا تزيد عن مدة الباقة.',
            'string' => 'القيمة المدخلة في هذا الحقل غير صالحة.',
        ]);
    }
}
