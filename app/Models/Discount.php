<?php

namespace App\Models;

use App\Support\Currency;
use App\Support\Money;
use App\Support\Percent;
use Database\Factories\DiscountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A discount in the catalogue (phase 11-1), managed by admins through
 * DiscountService. It is not applied to any invoice yet: phase 11-2 adds
 * that, with a permanent snapshot on each invoice, so editing or
 * disabling a discount never changes an invoice already issued.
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

    public const TYPE_LABELS = [
        'percent' => 'نسبة مئوية',
        'fixed' => 'مبلغ ثابت',
    ];

    /** Availability on a given local business date. */
    public const AVAILABILITY_LABELS = [
        'available' => 'متاح اليوم',
        'upcoming' => 'لم يبدأ',
        'expired' => 'منتهٍ',
        'inactive' => 'معطّل',
    ];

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
        });

        // A discount used on an invoice is part of the history and is never
        // deleted. DiscountService refuses it with a message; this guard
        // stops any other code path. (Phase 11-2 adds the per-invoice
        // snapshots, a RESTRICT foreign key and the check in isUsed().)
        static::deleting(function (Discount $discount): void {
            if ($discount->isUsed()) {
                throw new LogicException('Discounts that were used on invoices cannot be deleted.');
            }
        });
    }

    /**
     * Whether any invoice used this discount. No invoice can use one
     * before phase 11-2, which adds the per-invoice snapshot table and
     * answers this from it. Every rule that protects a used discount
     * (no change of type, value or plan, no delete) asks this one method.
     */
    public function isUsed(): bool
    {
        return false;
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
        return self::TYPE_LABELS[$this->type] ?? $this->type;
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
        return self::AVAILABILITY_LABELS[$this->availability($today)];
    }
}
