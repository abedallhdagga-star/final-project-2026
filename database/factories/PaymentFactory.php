<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Defaults to an unpaid invoice with no subscription attached.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'subscription_id' => null,
            'amount' => 45.00,
            'status' => 'unpaid',
            'payment_method' => null,
            'paid_at' => null,
            'notes' => null,
        ];
    }

    /**
     * Like SubscriptionService, an invoice for a subscription carries the
     * plan duration in force when it is created.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Payment $payment) {
            if ($payment->subscription_id !== null && $payment->duration_days === null) {
                $payment->duration_days = Subscription::find($payment->subscription_id)?->plan?->duration_days;
            }
        });
    }

    public function paid(string $method = 'cash'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'paid',
            'payment_method' => $method,
            'paid_at' => now(),
        ]);
    }
}
