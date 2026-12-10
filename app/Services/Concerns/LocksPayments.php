<?php

namespace App\Services\Concerns;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

trait LocksPayments
{
    /**
     * Lock the payment row for the rest of the current transaction.
     * PostgreSQL / MySQL: SELECT ... FOR UPDATE. SQLite has no row locks,
     * so a no-op UPDATE first takes the database write lock (same reason as
     * LocksMembers::lockMember); it changes no values and not updated_at.
     */
    protected function lockPayment(int $paymentId): Payment
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('payments')->where('id', $paymentId)->update(['id' => DB::raw('id')]);
        }

        return Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
    }
}
