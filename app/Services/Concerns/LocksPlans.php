<?php

namespace App\Services\Concerns;

use App\Models\Plan;
use Illuminate\Support\Facades\DB;

trait LocksPlans
{
    /**
     * Lock a plan row for the rest of the current transaction: FOR UPDATE
     * (deleting the plan) or FOR SHARE (pointing a discount at it), so a
     * plan can't be deleted while a discount is being pointed at it, and
     * the delete sees every discount committed before it.
     *
     * SQLite has no row locks (see LocksMembers::lockMember): a no-op
     * UPDATE takes the database-wide write lock first, so the other
     * request waits before it reads anything. It changes no values and
     * does not touch updated_at. Returns null when the plan doesn't exist.
     */
    protected function lockPlan(int $planId, bool $forUpdate): ?Plan
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('plans')->where('id', $planId)->update(['id' => DB::raw('id')]);
        }

        $query = Plan::whereKey($planId);

        return ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->first();
    }
}
