<?php

namespace App\Models;

use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'price',
        'duration_days',
        'max_freeze_days',
        'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * A plan that any subscription points at (whatever its status) is part
     * of the history and is never deleted, and neither is a plan that a
     * discount points at. PlanService refuses both with a message; this
     * guard stops any other code path, and the RESTRICT foreign keys on
     * subscriptions.plan_id and discounts.plan_id stop raw SQL.
     */
    protected static function booted(): void
    {
        static::deleting(function (Plan $plan): void {
            if ($plan->subscriptions()->exists()) {
                throw new LogicException('Plans that have subscriptions cannot be deleted.');
            }

            if ($plan->discounts()->exists()) {
                throw new LogicException('Plans that discounts point at cannot be deleted.');
            }
        });
    }

    public function statusLabel(): string
    {
        return __($this->is_active ? 'plans.status.active' : 'plans.status.inactive');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Discounts limited to this plan (phase 11-1). */
    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class);
    }
}
