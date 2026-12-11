<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A payment or a refund counted by a cash closing, with its amount, method
 * and time as they were when it was counted. payment_id and refund_id are
 * unique in the database, so an operation can never be counted twice.
 * Never changed or deleted.
 */
class CashClosingItem extends Model
{
    use PreventsDeletion;

    public const KIND_PAYMENT = 'payment';

    public const KIND_REFUND = 'refund';

    protected $guarded = ['*'];

    protected $casts = [
        'amount' => 'decimal:2',
        'occurred_at' => 'datetime',
        'is_late' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (CashClosingItem $item) {
            $valid = match ($item->kind) {
                self::KIND_PAYMENT => $item->payment_id !== null && $item->refund_id === null,
                self::KIND_REFUND => $item->refund_id !== null && $item->payment_id === null,
                default => false,
            };

            if (! $valid) {
                throw new LogicException('A cash closing item is exactly one payment or one refund.');
            }
        });

        static::updating(function (): never {
            throw new LogicException('Cash closing items are financial history and cannot be changed.');
        });
    }

    public function closing(): BelongsTo
    {
        return $this->belongsTo(CashClosing::class, 'cash_closing_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }
}
