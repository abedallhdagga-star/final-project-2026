<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Money returned from a paid payment. A refund is its own permanent row:
 * the payment it belongs to is never changed, and a refund is never
 * edited or deleted once recorded (create one through RefundService).
 */
class Refund extends Model
{
    /** @use HasFactory<RefundFactory> */
    use HasFactory, PreventsDeletion;

    protected $fillable = [
        'payment_id',
        'amount',
        'reason',
        'refunded_by',
        'refunded_at',
        'idempotency_key',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Refund records are financial history and cannot be changed.');
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
