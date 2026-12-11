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
            ->with('success', 'تمت إضافة الخصم. يظهر عند إصدار الفواتير ما دام مفعّلاً وضمن تاريخه.');
    }

    public function update(Request $request, Discount $discount): RedirectResponse
    {
        $this->discountService->updateDiscount($discount, $this->validateDiscount($request), $request->user());

        return redirect()->route('discounts.index')
            ->with('success', 'تم تحديث الخصم.');
    }

    public function updateStatus(Request $request, Discount $discount): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ], [
            'is_active.required' => 'حالة الخصم مطلوبة.',
            'is_active.boolean' => 'حالة الخصم غير صالحة.',
        ]);

        $active = (bool) $validated['is_active'];
        $this->discountService->setActive($discount, $active, $request->user());

        return redirect()->route('discounts.index')
            ->with('success', $active ? 'تم تفعيل الخصم.' : 'تم تعطيل الخصم.');
    }

    public function destroy(Discount $discount): RedirectResponse
    {
        $this->discountService->deleteDiscount($discount);

        return redirect()->route('discounts.index')
            ->with('success', 'تم حذف الخصم.');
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
            'name.required' => 'اسم الخصم مطلوب.',
            'name.max' => 'اسم الخصم يجب ألا يزيد عن 100 حرف.',
            'type.required' => 'نوع الخصم مطلوب.',
            'type.in' => 'نوع الخصم غير صالح.',
            'percent.required_if' => 'النسبة مطلوبة للخصم بالنسبة المئوية.',
            'percent.prohibited_unless' => 'لا تُدخل نسبة لخصم بمبلغ ثابت.',
            'percent.numeric' => 'النسبة يجب أن تكون رقماً.',
            'percent.decimal' => 'النسبة يجب أن تحتوي على منزلتين عشريتين على الأكثر.',
            'percent.regex' => 'النسبة يجب أن تُكتب بالأرقام فقط، مثل 10 أو 12.5.',
            'percent.gt' => 'النسبة يجب أن تكون أكبر من صفر.',
            'percent.lt' => 'النسبة يجب أن تكون أقل من 100%.',
            'fixed_amount.required_if' => 'المبلغ مطلوب للخصم بمبلغ ثابت.',
            'fixed_amount.prohibited_unless' => 'لا تُدخل مبلغاً لخصم بالنسبة المئوية.',
            'fixed_amount.numeric' => 'المبلغ يجب أن يكون رقماً.',
            'fixed_amount.decimal' => 'المبلغ يجب أن يحتوي على منزلتين عشريتين على الأكثر.',
            'fixed_amount.regex' => 'المبلغ يجب أن يُكتب بالأرقام فقط، مثل 20 أو 20.50.',
            'fixed_amount.gt' => 'المبلغ يجب أن يكون أكبر من صفر.',
            'fixed_amount.max' => 'المبلغ يجب ألا يزيد عن 99,999,999.99.',
            'plan_id.integer' => 'الباقة المحددة غير صالحة.',
            'plan_id.exists' => 'الباقة المحددة غير موجودة.',
            'valid_from.date_format' => 'تاريخ البداية يجب أن يكون بالصيغة YYYY-MM-DD.',
            'valid_until.date_format' => 'تاريخ الانتهاء يجب أن يكون بالصيغة YYYY-MM-DD.',
            'valid_until.after_or_equal' => 'تاريخ الانتهاء يجب أن يكون في يوم البداية أو بعده.',
            'notes.max' => 'الملاحظات يجب ألا تزيد عن 500 حرف.',
            'string' => 'القيمة المدخلة في هذا الحقل غير صالحة.',
        ]);
    }
}
