<?php

namespace App\Http\Controllers;

use App\Http\Requests\CancellationReason;
use App\Models\Payment;
use App\Services\CancellationService;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService,
        private readonly CancellationService $cancellationService,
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
            by: $request->user(),
            paymentMethod: $validated['payment_method']
        );

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم تسجيل الدفع وتحديث حالة الاشتراك تلقائياً.');
    }

    /**
     * Cancel an unpaid invoice. The user who cancels is the logged-in
     * user; nothing else in the request is used besides the reason.
     */
    public function cancel(Request $request, Payment $payment): RedirectResponse
    {
        $validated = $request->validate(...CancellationReason::rules());

        $this->cancellationService->cancelInvoice($payment, $request->user(), $validated['reason']);

        return redirect()
            ->route('dashboard')
            ->with('success', 'تم إلغاء الفاتورة. لم يُحذف أي سجل.');
    }
}
