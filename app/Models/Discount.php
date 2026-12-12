<?php

namespace App\Models;

use App\Support\Currency;
use App\Support\Money;
use App\Support\Percent;
use Database\Factories\DiscountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A discount in the catalogue (phase 11-1), managed by admins through
 * DiscountService. Staff apply it when an invoice is issued (phase 11-2,
 * SubscriptionService), which writes a permanent snapshot on that invoice
 * (PaymentDiscount), so editing or disabling a discount never changes an
 * invoice already issued.
 *
 * A percent discount has percent_bp (basis points, 1..9999) and no
 * fixed_amount; a fixed one has fixed_amount (> 0) and no percent_bp
 * (CHECK discounts_value_check). plan_id NULL means every plan. The
 * validity dates are local business dates (BusinessDay), both inclusive.
 *
 * is_active, created_by and updated_by are not fillable: the status
 * changes only through DiscountService::setActive, and the actors come
 * from the signed-in admin.
 */
class Discount extends Model
{
    /** @use HasFactory<DiscountFactory> */
    use HasFactory;

    public const TYPES = ['percent', 'fixed'];

    /** The columns a used discount can no longer change. */
    public const VALUE_COLUMNS = ['type', 'percent_bp', 'fixed_amount', 'plan_id'];

    /** Availability values on a given local business date. */
    public const AVAILABILITIES = ['available', 'upcoming', 'expired', 'inactive'];

    /**
     * The type labels in the current language, keyed by the stored value.
     *
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return array_combine(self::TYPES, array_map(fn ($type) => __('discounts.types.'.$type), self::TYPES));
    }

    protected $fillable = [
        'name',
        'type',
        'percent_bp',
        'fixed_amount',
        'plan_id',
        'valid_from',
        'valid_until',
        'notes',
    ];

    protected $casts = [
        'percent_bp' => 'integer',
        'fixed_amount' => 'decimal:2',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(function (Discount $discount): void {
            if ($discount->isDirty('created_by') && $discount->getOriginal('created_by') !== null) {
                throw new LogicException('Discount created_by is recorded once and cannot be changed.');
            }

            // A used discount keeps its type, value and plan, so it always
            // matches the snapshots of the invoices that used it.
            // DiscountService refuses it with a message; this guard stops any
            // other code path, and the trigger prevent_change_used_discounts
            // (migration 000017) refuses it in the database.
            if ($discount->isDirty(self::VALUE_COLUMNS) && $discount->isUsed()) {
                throw new LogicException('The type, value and plan of a discount used on invoices cannot be changed.');
            }
        });

        // A discount used on an invoice is part of the history and is never
        // deleted. DiscountService refuses it with a message; this guard
        // stops any other code path, and the RESTRICT foreign key from
        // payment_discounts refuses it in the database.
        static::deleting(function (Discount $discount): void {
            if ($discount->isUsed()) {
                throw new LogicException('Discounts that were used on invoices cannot be deleted.');
            }
        });
    }

    /**
     * Whether any invoice used this discount (has a snapshot). Every rule
     * that protects a used discount (no change of type, value or plan, no
     * delete) asks this one method.
     *
     * It is a locking read (FOR SHARE), so inside a transaction it sees
     * the latest committed snapshot even under MySQL's REPEATABLE READ,
     * whose plain reads would use the transaction's older read view. A
     * snapshot is written while its invoice holds a shared lock on the
     * discount row, and DiscountService asks this after locking that row
     * FOR UPDATE, so it can't miss an invoice that is still being issued.
     */
    public function isUsed(): bool
    {
        return PaymentDiscount::query()
            ->where('discount_id', $this->getKey())
            ->sharedLock()
            ->limit(1)
            ->value('id') !== null;
    }

    public function paymentDiscounts(): HasMany
    {
        return $this->hasMany(PaymentDiscount::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function typeLabel(): string
    {
        return in_array($this->type, self::TYPES, true) ? __('discounts.types.'.$this->type) : (string) $this->type;
    }

    /** "12.5%" or "20.00 ₪ شيكل". */
    public function valueLabel(): string
    {
        if ($this->type === 'percent') {
            return Percent::format((int) $this->percent_bp).'%';
        }

        return Money::display(Money::parseCents((string) $this->fixed_amount)).' '.Currency::label();
    }

    /**
     * available | upcoming | expired | inactive on the local business date
     * $today (Y-m-d). Both validity dates are inclusive.
     */
    public function availability(string $today): string
    {
        return match (true) {
            ! $this->is_active => 'inactive',
            $this->valid_from !== null && $this->valid_from->format('Y-m-d') > $today => 'upcoming',
            $this->valid_until !== null && $this->valid_until->format('Y-m-d') < $today => 'expired',
            default => 'available',
        };
    }

    public function availabilityLabel(string $today): string
    {
        return __('discounts.availability.'.$this->availability($today));
    }
}
