<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory, PreventsDeletion;

    protected $fillable = [
        'member_id',
        'subscription_id',
        'amount',
        'status',
        'payment_method',
        'paid_at',
        'notes',
        'idempotency_key',
        'duration_days',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'duration_days' => 'integer',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // The duration is fixed when the invoice is created, so paying it
        // later grants what was agreed then, whatever the plan says now.
        static::updating(function (Payment $payment) {
            if ($payment->isDirty('duration_days') && $payment->getOriginal('duration_days') !== null) {
                throw new LogicException('Invoice duration is fixed when the invoice is created and cannot be changed.');
            }
        });
    }

    public function member(): BelongsTo
    {
        // Keep showing the member on financial records even if they were
        // soft deleted later.
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('refunded_at')->orderBy('id');
    }
}
