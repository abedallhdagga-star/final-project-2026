<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService
    ) {}

    public function pay(Request $request, Payment $payment): RedirectResponse
    {
        $validated = $request->validate([
            'payment_method' => ['required', 'in:cash,card,transfer'],
        ]);

        // A second submit for the same invoice is refused by the service
        // (row lock + "already paid" check), so this stays idempotent.
        $this->subscriptionService->recordPayment(
            payment: $payment,
            paymentMethod: $validated['payment_method']
        );

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم تسجيل الدفع وتحديث حالة الاشتراك تلقائياً.');
    }
}
