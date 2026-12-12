<?php

namespace App\Http\Requests;

/**
 * Validation for the reason entered when cancelling an invoice or a
 * subscription. Use as $request->validate(...CancellationReason::rules()).
 */
final class CancellationReason
{
    /**
     * @return array{0: array<string, list<string>>, 1: array<string, string>}
     */
    public static function rules(): array
    {
        return [
            ['reason' => ['required', 'string', 'max:500']],
            [
                'reason.required' => __('payments.validation.cancel_reason_required'),
                'reason.string' => __('payments.validation.cancel_reason_string'),
                'reason.max' => __('payments.validation.cancel_reason_max'),
            ],
        ];
    }
}
