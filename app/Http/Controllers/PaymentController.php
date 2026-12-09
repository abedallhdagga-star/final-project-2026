<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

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

        try {
            $this->subscriptionService->recordPayment(
                payment: $payment,
                paymentMethod: $validated['payment_method']
            );

            return redirect()
                ->route('dashboard')
                ->with('success', 'تم تسجيل الدفع وتحديث حالة الاشتراك تلقائياً.');
        } catch (Throwable $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }
}