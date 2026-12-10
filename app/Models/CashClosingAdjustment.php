<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A correction an admin added to a cash closing, with a required reason.
 * The amount is signed and is added to the closing's cash difference (for
 * example +50.00 when cash that was missing is found later). The closing
 * itself is never changed, and an adjustment is never changed or deleted.
 */
class CashClosingAdjustment extends Model
{
    use PreventsDeletion;

    protected $guarded = ['*'];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Cash closing adjustments are financial history and cannot be changed.');
        });
    }

    public function closing(): BelongsTo
    {
        return $this->belongsTo(CashClosing::class, 'cash_closing_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
