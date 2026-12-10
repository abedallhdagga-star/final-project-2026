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
     * of the history and is never deleted. PlanService refuses it with a
     * message; this guard stops any other code path, and the RESTRICT
     * foreign key on subscriptions.plan_id stops raw SQL.
     */
    protected static function booted(): void
    {
        static::deleting(function (Plan $plan): void {
            if ($plan->subscriptions()->exists()) {
                throw new LogicException('Plans that have subscriptions cannot be deleted.');
            }
        });
    }

    public function statusLabel(): string
    {
        return $this->is_active ? 'نشطة' : 'معطّلة';
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
