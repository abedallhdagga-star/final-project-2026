<?php

namespace Database\Factories;

use App\Models\Discount;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Discount>
 */
class DiscountFactory extends Factory
{
    /**
     * Defaults to an active 10% discount on every plan, with no dates.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'خصم '.fake()->unique()->word(),
            'type' => 'percent',
            'percent_bp' => 1000,
            'fixed_amount' => null,
            'plan_id' => null,
            'valid_from' => null,
            'valid_until' => null,
            'notes' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Discount $discount) {
            if ($discount->created_by === null) {
                $discount->created_by = User::factory()->admin()->create()->id;
            }
            if ($discount->is_active === null) {
                $discount->is_active = true;
            }
        });
    }

    public function percent(string|int $basisPoints = 1000): static
    {
        return $this->state(fn () => ['type' => 'percent', 'percent_bp' => (int) $basisPoints, 'fixed_amount' => null]);
    }

    public function fixed(string $amount = '10.00'): static
    {
        return $this->state(fn () => ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => $amount]);
    }

    public function forPlan(Plan $plan): static
    {
        return $this->state(fn () => ['plan_id' => $plan->id]);
    }

    public function inactive(): static
    {
        return $this->afterMaking(fn (Discount $discount) => $discount->is_active = false);
    }
}
