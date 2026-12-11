<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\BusinessDay;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    /**
     * Defaults to an active subscription that started today.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'plan_id' => Plan::factory(),
            'starts_at' => BusinessDay::today(),
            'ends_at' => BusinessDay::today()->addDays(30),
            'status' => 'active',
            'frozen_at' => null,
            'frozen_days_used' => 0,
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'pending',
        ]);
    }

    public function frozen(?Carbon $frozenAt = null): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'frozen',
            'frozen_at' => $frozenAt ?? BusinessDay::today(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'starts_at' => BusinessDay::today()->subDays(40),
            'ends_at' => BusinessDay::today()->subDays(10),
            'status' => 'expired',
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'cancelled',
        ]);
    }
}
