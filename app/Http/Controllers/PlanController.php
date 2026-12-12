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
            ->with('success', __('plans.flash.created'));
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $this->planService->updatePlan($plan, $this->validatePlan($request));

        return redirect()
            ->route('dashboard')
            ->with('success', __('plans.flash.updated'));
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
                ? __('plans.flash.activated')
                : __('plans.flash.deactivated'));
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        $this->planService->deletePlan($plan);

        return redirect()
            ->route('dashboard')
            ->with('success', __('plans.flash.deleted'));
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
            'name.required' => __('plans.validation.name_required'),
            'name.max' => __('plans.validation.name_max'),
            'description.max' => __('plans.validation.description_max'),
            'price.required' => __('plans.validation.price_required'),
            'price.numeric' => __('plans.validation.price_numeric'),
            'price.decimal' => __('plans.validation.price_decimal'),
            'price.gt' => __('plans.validation.price_gt'),
            'price.max' => __('plans.validation.price_max'),
            'duration_days.required' => __('plans.validation.duration_required'),
            'duration_days.integer' => __('plans.validation.duration_integer'),
            'duration_days.min' => __('plans.validation.duration_min'),
            'duration_days.max' => __('plans.validation.duration_max'),
            'max_freeze_days.required' => __('plans.validation.freeze_required'),
            'max_freeze_days.integer' => __('plans.validation.freeze_integer'),
            'max_freeze_days.min' => __('plans.validation.freeze_min'),
            'max_freeze_days.max' => __('plans.validation.freeze_max'),
            'max_freeze_days.lte' => __('plans.validation.freeze_lte'),
            'string' => __('plans.validation.string'),
        ]);
    }
}
