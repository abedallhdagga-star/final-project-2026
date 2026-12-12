<?php

namespace App\Http\Controllers;

use App\Services\SubscriptionAlertService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SubscriptionAlertController extends Controller
{
    /**
     * Subscriptions ending soon and recently ended without renewal (read
     * only). An invalid filter renders the page with a 422 and the error,
     * and runs no subscription query.
     */
    public function index(Request $request, SubscriptionAlertService $alerts): Response
    {
        $validator = Validator::make($request->query(), [
            'days' => ['nullable', Rule::in(array_map('strval', SubscriptionAlertService::DAY_OPTIONS))],
            'ending_page' => ['nullable', 'integer', 'min:1'],
            'ended_page' => ['nullable', 'integer', 'min:1'],
        ], [
            'days.in' => __('alerts.validation.days_in'),
            'ending_page.*' => __('alerts.validation.page'),
            'ended_page.*' => __('alerts.validation.page'),
        ]);

        $errors = $validator->fails() ? $validator->errors()->all() : [];
        $days = $errors === [] && $request->query('days') !== null
            ? (int) $request->query('days')
            : SubscriptionAlertService::defaultDays();

        return response()->view('subscription-alerts.index', [
            'days' => $days,
            'dayOptions' => SubscriptionAlertService::DAY_OPTIONS,
            'endingSoon' => $errors === [] ? $alerts->endingSoon($days) : null,
            'endedNotRenewed' => $errors === [] ? $alerts->endedNotRenewed() : null,
            'filterErrors' => $errors,
        ], $errors === [] ? 200 : 422);
    }
}
