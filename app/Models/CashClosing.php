<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One staff member's cash closing for one business day (BusinessDay, Asia/Hebron), made
 * through CashClosingService. Its totals are frozen when it is closed and
 * never change: the only change allowed is approval (submitted -> approved,
 * once). Mistakes are corrected with CashClosingAdjustment rows.
 */
class CashClosing extends Model
{
    use PreventsDeletion;

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const METHODS = ['cash', 'card', 'transfer', 'unspecified'];

    /** Nothing is mass assignable: CashClosingService sets every column. */
    protected $guarded = ['*'];

    protected $casts = [
        'business_date' => 'date:Y-m-d',
        'cutoff_at' => 'datetime',
        'closed_at' => 'datetime',
        'approved_at' => 'datetime',
        'cash_paid' => 'decimal:2', 'cash_refunded' => 'decimal:2',
        'card_paid' => 'decimal:2', 'card_refunded' => 'decimal:2',
        'transfer_paid' => 'decimal:2', 'transfer_refunded' => 'decimal:2',
        'unspecified_paid' => 'decimal:2', 'unspecified_refunded' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'counted_cash' => 'decimal:2',
        'cash_difference' => 'decimal:2',
        'payments_count' => 'integer',
        'refunds_count' => 'integer',
        'late_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (CashClosing $closing) {
            $changed = array_keys($closing->getDirty());
            $isApproval = $closing->getOriginal('status') === self::STATUS_SUBMITTED
                && $closing->status === self::STATUS_APPROVED
                && array_diff($changed, ['status', 'approved_by', 'approved_at', 'updated_at']) === [];

            if (! $isApproval) {
                throw new LogicException('Cash closings are financial history: only approving a submitted closing is allowed.');
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CashClosingItem::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(CashClosingAdjustment::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
