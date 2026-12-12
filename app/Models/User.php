<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use LogicException;

// role, is_active, must_change_password, deactivated_* and locale are not
// fillable: only StaffService (and staff:create) set them explicitly, and
// LocaleController sets locale for the signed-in account itself.
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_CASHIER = 'cashier';

    public const ROLES = [self::ROLE_ADMIN, self::ROLE_CASHIER];

    /** Same defaults as the database columns, so new models have them in memory. */
    protected $attributes = [
        'is_active' => true,
        'must_change_password' => false,
    ];

    protected static function booted(): void
    {
        // Staff accounts are never deleted (they may be named on financial
        // records); deactivate them instead.
        static::deleting(function (): never {
            throw new LogicException('Staff accounts cannot be deleted; deactivate them instead.');
        });
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    public function deactivatedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'deactivated_by');
    }

    public function roleLabel(): string
    {
        return __($this->isAdmin() ? 'common.roles.admin' : 'common.roles.cashier');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'deactivated_at' => 'datetime',
        ];
    }
}
