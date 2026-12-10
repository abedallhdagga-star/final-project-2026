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
                'reason.required' => 'يجب كتابة سبب الإلغاء.',
                'reason.string' => 'سبب الإلغاء غير صالح.',
                'reason.max' => 'يجب ألا يتجاوز سبب الإلغاء 500 حرف.',
            ],
        ];
    }
}
