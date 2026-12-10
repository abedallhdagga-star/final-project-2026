<?php

namespace Database\Factories;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Refund>
 */
class RefundFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory()->paid(),
            'amount' => 10.00,
            'reason' => 'استرداد',
            'refunded_by' => User::factory()->admin(),
            'refunded_at' => now(),
        ];
    }
}
