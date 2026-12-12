<?php

namespace App\Models;

use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory, SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'name',
        'phone',
        'email',
        'status',
    ];

    /**
     * Members are only ever soft deleted. A permanent delete is a
     * programming error and is stopped before the query runs (the
     * database foreign keys would also refuse it while the member has
     * subscriptions or payments).
     */
    protected static function booted(): void
    {
        static::forceDeleting(function (): never {
            throw new LogicException('Members can only be soft deleted.');
        });
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function statusLabel(): string
    {
        return __($this->isActive() ? 'members.status.active' : 'members.status.inactive');
    }

    /** The membership number shown to staff: the id, e.g. #000123. */
    public function membershipNumber(): string
    {
        return self::formatMembershipNumber($this->id);
    }

    public static function formatMembershipNumber(int $id): string
    {
        return '#'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function hasUnpaidDues(): bool
    {
        return $this->payments()->where('status', 'unpaid')->exists();
    }

    public function unpaidAmount(): float
    {
        return (float) $this->payments()->where('status', 'unpaid')->sum('amount');
    }
}
