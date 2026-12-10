<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RefundController extends Controller
{
    public function __construct(
        private readonly RefundService $refundService
    ) {}

    /**
     * Record a full or partial refund of a paid payment (admin only). The
     * user who refunds is the logged-in user, never request input; the
     * admin chooses whose cash drawer the money left and the method it was
     * given back with. The payment is not changed.
     */
    public function store(Request $request, Payment $payment): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'reason' => ['required', 'string', 'max:500'],
            'refunded_from_user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'refund_method' => ['required', Rule::in(RefundService::METHODS)],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ], [
            'amount.required' => 'يجب إدخال مبلغ الاسترداد.',
            'amount.numeric' => 'يجب أن يكون مبلغ الاسترداد رقماً.',
            'amount.decimal' => 'يجب ألا يزيد مبلغ الاسترداد عن منزلتين عشريتين.',
            'amount.gt' => 'يجب أن يكون مبلغ الاسترداد أكبر من صفر.',
            'amount.max' => 'مبلغ الاسترداد كبير جداً.',
            'reason.required' => 'يجب كتابة سبب الاسترداد.',
            'reason.string' => 'سبب الاسترداد غير صالح.',
            'reason.max' => 'يجب ألا يتجاوز سبب الاسترداد 500 حرف.',
            'refunded_from_user_id.required' => 'يجب اختيار الموظف الذي خرج المبلغ من صندوقه.',
            'refunded_from_user_id.integer' => 'الموظف المحدد غير صالح.',
            'refunded_from_user_id.exists' => 'الموظف المحدد كمصدر للمبلغ غير موجود أو حسابه معطّل.',
            'refund_method.required' => 'يجب اختيار وسيلة الاسترداد.',
            'refund_method.in' => 'وسيلة الاسترداد غير صالحة.',
            'idempotency_key.string' => 'الطلب غير صالح.',
            'idempotency_key.max' => 'الطلب غير صالح.',
        ]);

        $this->refundService->refund(
            payment: $payment,
            user: $request->user(),
            amount: (string) $validated['amount'],
            reason: $validated['reason'],
            refundedFrom: User::findOrFail($validated['refunded_from_user_id']),
            method: $validated['refund_method'],
            idempotencyKey: $validated['idempotency_key'] ?? null,
        );

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم تسجيل الاسترداد. لم تتغير بيانات الدفعة الأصلية.');
    }
}
