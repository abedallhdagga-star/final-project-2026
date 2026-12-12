<?php

namespace App\Http\Controllers;

use App\Models\Discount;
use App\Models\Plan;
use App\Services\DiscountService;
use App\Support\BusinessDay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The discount catalogue (admins only, manage-discounts on every route;
 * phase 11-1). Only the fields below are read from the request: the
 * status changes through its own route, and the actors are the signed-in
 * admin. The rules on the locked rows are in DiscountService.
 */
class DiscountController extends Controller
{
    public function __construct(
        private readonly DiscountService $discountService
    ) {}

    public function index(): View
    {
        $discounts = Discount::query()
            ->with(['plan:id,name,is_active', 'createdBy:id,name', 'updatedBy:id,name'])
            // «مستخدم»: a subquery in the same query (no extra query).
            ->withExists('paymentDiscounts as is_used')
            ->orderByDesc('is_active')->orderByDesc('id')
            ->get();

        // Every plan, active first: renewals still run on inactive plans.
        $plans = Plan::query()->orderByDesc('is_active')->orderBy('name')->orderBy('id')->get(['id', 'name', 'price', 'is_active']);

        return view('discounts.index', [
            'discounts' => $discounts,
            'plans' => $plans,
            'today' => BusinessDay::todayString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->discountService->createDiscount($this->validateDiscount($request), $request->user());

        return redirect()->route('discounts.index')
            ->with('success', __('discounts.flash.created'));
    }

    public function update(Request $request, Discount $discount): RedirectResponse
    {
        $this->discountService->updateDiscount($discount, $this->validateDiscount($request), $request->user());

        return redirect()->route('discounts.index')
            ->with('success', __('discounts.flash.updated'));
    }

    public function updateStatus(Request $request, Discount $discount): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ], [
            'is_active.required' => __('discounts.validation.status_required'),
            'is_active.boolean' => __('discounts.validation.status_boolean'),
        ]);

        $active = (bool) $validated['is_active'];
        $this->discountService->setActive($discount, $active, $request->user());

        return redirect()->route('discounts.index')
            ->with('success', __($active ? 'discounts.flash.activated' : 'discounts.flash.deactivated'));
    }

    public function destroy(Discount $discount): RedirectResponse
    {
        $this->discountService->deleteDiscount($discount);

        return redirect()->route('discounts.index')
            ->with('success', __('discounts.flash.deleted'));
    }

    /**
     * @return array{name: string, type: string, percent?: string|null, fixed_amount?: string|null, plan_id?: int|string|null, valid_from?: string|null, valid_until?: string|null, notes?: string|null}
     */
    private function validateDiscount(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', Rule::in(Discount::TYPES)],
            // At most two decimals, stored as basis points; always below 100%.
            'percent' => ['nullable', 'required_if:type,percent', 'prohibited_unless:type,percent', 'numeric', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/', 'gt:0', 'lt:100'],
            // decimal(10,2): up to 99,999,999.99, like plan prices.
            'fixed_amount' => ['nullable', 'required_if:type,fixed', 'prohibited_unless:type,fixed', 'numeric', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/', 'gt:0', 'max:99999999.99'],
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => __('discounts.validation.name_required'),
            'name.max' => __('discounts.validation.name_max'),
            'type.required' => __('discounts.validation.type_required'),
            'type.in' => __('discounts.validation.type_in'),
            'percent.required_if' => __('discounts.validation.percent_required'),
            'percent.prohibited_unless' => __('discounts.validation.percent_prohibited'),
            'percent.numeric' => __('discounts.validation.percent_numeric'),
            'percent.decimal' => __('discounts.validation.percent_decimal'),
            'percent.regex' => __('discounts.validation.percent_regex'),
            'percent.gt' => __('discounts.validation.percent_gt'),
            'percent.lt' => __('discounts.validation.percent_lt'),
            'fixed_amount.required_if' => __('discounts.validation.fixed_required'),
            'fixed_amount.prohibited_unless' => __('discounts.validation.fixed_prohibited'),
            'fixed_amount.numeric' => __('discounts.validation.fixed_numeric'),
            'fixed_amount.decimal' => __('discounts.validation.fixed_decimal'),
            'fixed_amount.regex' => __('discounts.validation.fixed_regex'),
            'fixed_amount.gt' => __('discounts.validation.fixed_gt'),
            'fixed_amount.max' => __('discounts.validation.fixed_max'),
            'plan_id.integer' => __('discounts.validation.plan_integer'),
            'plan_id.exists' => __('discounts.validation.plan_exists'),
            'valid_from.date_format' => __('discounts.validation.from_format'),
            'valid_until.date_format' => __('discounts.validation.until_format'),
            'valid_until.after_or_equal' => __('discounts.validation.until_after'),
            'notes.max' => __('discounts.validation.notes_max'),
            'string' => __('discounts.validation.string'),
        ]);
    }
}
