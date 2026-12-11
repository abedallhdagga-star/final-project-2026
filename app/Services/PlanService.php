<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Plan;
use App\Services\Concerns\LocksPlans;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Plan administration. A plan that any subscription points at (active,
 * expired, cancelled, anything) is never deleted; it is deactivated
 * instead. Only a plan that was never used can be deleted.
 *
 * Editing a plan changes only the plan row. Existing subscriptions keep
 * their dates and status, and payments keep the amount they were created
 * with. New subscriptions and new renewal invoices use the plan's values
 * at the time they are created.
 */
class PlanService
{
    use LocksPlans;

    /**
     * @param  array{name: string, description?: string|null, price: string|float, duration_days: int, max_freeze_days: int}  $data
     */
    public function createPlan(array $data): Plan
    {
        return Plan::create($this->attributes($data) + ['is_active' => true]);
    }

    /**
     * @param  array{name: string, description?: string|null, price: string|float, duration_days: int, max_freeze_days: int}  $data
     */
    public function updatePlan(Plan $plan, array $data): Plan
    {
        return DB::transaction(function () use ($plan, $data) {
            $locked = Plan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $locked->update($this->attributes($data));

            return $locked->fresh();
        });
    }

    /**
     * An inactive plan isn't offered for new subscriptions. Subscriptions
     * already on it are not changed.
     */
    public function setActive(Plan $plan, bool $active): Plan
    {
        return DB::transaction(function () use ($plan, $active) {
            $locked = Plan::whereKey($plan->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_active === $active) {
                throw new BusinessRuleException($active ? 'هذه الباقة مفعّلة بالفعل.' : 'هذه الباقة معطّلة بالفعل.');
            }

            $locked->update(['is_active' => $active]);

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'duration_days' => (int) $data['duration_days'],
            'max_freeze_days' => (int) $data['max_freeze_days'],
        ];
    }

    /**
     * Delete a plan that no subscription has ever used. The plan row is
     * locked first and the check runs on it, and createSubscription takes a
     * shared lock on the plan, so a subscription can't be created on it
     * between the check and the delete. The RESTRICT foreign key on
     * subscriptions.plan_id is the last guard.
     *
     * A plan that a discount points at is not deleted either (RESTRICT on
     * discounts.plan_id). DiscountService reads the plan with a shared
     * lock, so this either sees the discount or deletes first and the
     * discount is then refused. On SQLite the lock is a no-op write taken
     * before anything is read (LocksPlans).
     */
    public function deletePlan(Plan $plan): void
    {
        DB::transaction(function () use ($plan) {
            $locked = $this->lockPlan($plan->id, forUpdate: true) ?? throw (new ModelNotFoundException)->setModel(Plan::class, [$plan->id]);

            if ($locked->subscriptions()->exists()) {
                throw new BusinessRuleException(
                    'لا يمكن حذف هذه الباقة لأنها مرتبطة باشتراكات (حتى المنتهية أو الملغاة). يمكنك تعطيلها بدلاً من حذفها.'
                );
            }

            if ($locked->discounts()->exists()) {
                throw new BusinessRuleException(
                    'لا يمكن حذف هذه الباقة لأنها مرتبطة بخصومات. احذف هذه الخصومات أو غيّر باقتها أولاً، أو عطّل الباقة بدلاً من حذفها.'
                );
            }

            $locked->delete();
        });
    }
}
