<?php

namespace App\Models;

use App\Models\Concerns\PreventsDeletion;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Lang;
use LogicException;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory, PreventsDeletion;

    /**
     * The label of a status value in the current language. "refunded" is
     * a legacy value (refunds live in the refunds table) and is shown as
     * such; an unknown value is shown as it is.
     */
    public static function statusLabel(string $status): string
    {
        $key = 'payments.status.'.$status;

        return Lang::has($key) ? __($key) : $status;
    }

    /**
     * The label of a payment or refund method (cash, card, transfer) in
     * the current language; NULL or '' is "no payment method", and an
     * unknown value is shown as it is.
     */
    public static function methodLabel(?string $method): string
    {
        if ($method === null || $method === '') {
            return __('payments.methods.none');
        }

        $key = 'payments.methods.'.$method;

        return Lang::has($key) ? __($key) : $method;
    }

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

            // The amount is fixed when the invoice is created: paying,
            // cancelling and refunding never change it (refunds are their
            // own rows). The trigger prevent_update_payments_amount
            // (migration 000015) refuses it in the database too.
            if ($payment->isDirty('amount')) {
                throw new LogicException('Invoice amount is fixed when the invoice is created and cannot be changed.');
            }

            // Who issued and who collected an invoice is permanent once recorded.
            foreach (['created_by', 'paid_by'] as $actor) {
                if ($payment->isDirty($actor) && $payment->getOriginal($actor) !== null) {
                    throw new LogicException("Payment {$actor} is recorded once and cannot be changed.");
                }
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

    /** The staff member who issued the invoice (NULL before this was recorded). */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The staff member who recorded the payment (NULL before this was recorded). */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('refunded_at')->orderBy('id');
    }

    /** The discount snapshot of this invoice, if it was issued with a discount (phase 11-2). */
    public function discount(): HasOne
    {
        return $this->hasOne(PaymentDiscount::class);
    }

    /** The daily cash closing that counted this payment, if any (read only). */
    public function cashClosingItem(): HasOne
    {
        return $this->hasOne(CashClosingItem::class);
    }
}
