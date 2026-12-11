<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use App\Support\Currency;
use App\Support\Money;
use App\Support\Percent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The permanent discount snapshot of one invoice (phase 11-2). Written
 * only by SubscriptionService, in the same transaction as the invoice,
 * with the discount as it was then: editing or disabling the discount
 * later never changes it. list_amount = discount_amount + net_amount,
 * and net_amount equals the invoice's payments.amount.
 *
 * Nothing is fillable (the service sets every value), there is no
 * updated_at, and a snapshot is never changed or deleted: the model
 * refuses it, and the triggers prevent_update_payment_discounts and
 * prevent_delete_payment_discounts refuse it in the database
 * (migration 2026_12_11_000017).
 */
class PaymentDiscount extends Model
{
    use PreventsDeletion;

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $casts = [
        'percent_bp' => 'integer',
        'fixed_amount' => 'decimal:2',
        'list_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Discount snapshots are financial history and cannot be changed.');
        });
    }

    /**
     * The value as it was when the invoice was issued: "10%" or
     * "5.00 ₪ شيكل" (receipts, phase 11-3).
     */
    public function valueLabel(): string
    {
        if ($this->type === 'percent') {
            return Percent::format((int) $this->percent_bp).'%';
        }

        return Money::display(Money::parseCents((string) $this->fixed_amount)).' '.Currency::label();
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function discount(): BelongsTo
    {
        return $this->belongsTo(Discount::class);
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }
}
