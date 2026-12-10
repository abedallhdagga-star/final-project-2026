<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Money returned from a paid payment. A refund is its own permanent row:
 * the payment it belongs to is never changed, and a refund is never
 * edited or deleted once recorded (create one through RefundService).
 *
 * refunded_by is who recorded it; refunded_from_user_id is whose cash
 * drawer the money left, and refund_method how it was given back. Refunds
 * from before migration 000012 have NULL in both and are never filled in:
 * the cash closing reads them as refunded_by's drawer and the payment's
 * method (CashClosingService).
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
        'refunded_from_user_id',
        'refund_method',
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

    /** The staff member whose cash drawer the money left (NULL on old refunds). */
    public function refundedFrom(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_from_user_id');
    }

    /** The daily cash closing that counted this refund, if any (read only). */
    public function cashClosingItem(): HasOne
    {
        return $this->hasOne(CashClosingItem::class);
    }
}
