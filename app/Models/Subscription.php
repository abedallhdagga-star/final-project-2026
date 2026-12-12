<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Lang;
use LogicException;

class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory, PreventsDeletion;

    /**
     * The label of a status value in the current language (the stored
     * values stay English); an unknown value is shown as it is.
     */
    public static function statusLabel(string $status): string
    {
        $key = 'subscriptions.status.'.$status;

        return Lang::has($key) ? __($key) : $status;
    }

    protected $fillable = [
        'member_id',
        'plan_id',
        'starts_at',
        'ends_at',
        'status',
        'frozen_at',
        'frozen_days_used',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected $casts = [
        'starts_at' => 'date',
        'ends_at' => 'date',
        'frozen_at' => 'date',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Who created a subscription is permanent once recorded.
        static::updating(function (Subscription $subscription) {
            if ($subscription->isDirty('created_by') && $subscription->getOriginal('created_by') !== null) {
                throw new LogicException('Subscription created_by is recorded once and cannot be changed.');
            }
        });
    }

    /** The staff member who created the subscription (NULL before this was recorded). */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function member(): BelongsTo
    {
        // Keep showing the member on financial records even if they were
        // soft deleted later.
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
