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
            'amount.required' => __('payments.validation.refund_amount_required'),
            'amount.numeric' => __('payments.validation.refund_amount_numeric'),
            'amount.decimal' => __('payments.validation.refund_amount_decimal'),
            'amount.gt' => __('payments.validation.refund_amount_gt'),
            'amount.max' => __('payments.validation.refund_amount_max'),
            'reason.required' => __('payments.validation.refund_reason_required'),
            'reason.string' => __('payments.validation.refund_reason_string'),
            'reason.max' => __('payments.validation.refund_reason_max'),
            'refunded_from_user_id.required' => __('payments.validation.refund_source_required'),
            'refunded_from_user_id.integer' => __('payments.validation.refund_source_integer'),
            'refunded_from_user_id.exists' => __('payments.validation.refund_source_exists'),
            'refund_method.required' => __('payments.validation.refund_method_required'),
            'refund_method.in' => __('payments.validation.refund_method_in'),
            'idempotency_key.string' => __('payments.validation.invalid_request'),
            'idempotency_key.max' => __('payments.validation.invalid_request'),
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
            ->with('success', __('payments.flash.refunded'));
    }
}
