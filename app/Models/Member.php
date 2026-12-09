<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Member extends Model
{
    protected $fillable = [
        'name',
        'phone',
        'email',
        'status',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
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