<?php

namespace App\Services\Concerns;

use App\Models\Member;
use Illuminate\Support\Facades\DB;

trait LocksMembers
{
    /**
     * Lock the member row for the rest of the current transaction, so that
     * concurrent create/renew requests for the same member run one after
     * the other and each one sees the previous one's invoice.
     *
     * PostgreSQL / MySQL: SELECT ... FOR UPDATE blocks the other request
     * until this transaction ends.
     *
     * SQLite: there are no row locks and Laravel drops FOR UPDATE. On PHP
     * 8.3 transactions also start as DEFERRED (the `transaction_mode`
     * setting only applies on PHP 8.4+). A no-op UPDATE is therefore run
     * first: it takes SQLite's database-wide write lock immediately, so a
     * second request waits (busy timeout) before it reads anything, instead
     * of reading stale data. It changes no values and does not touch
     * updated_at.
     */
    protected function lockMember(int $memberId): Member
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('members')->where('id', $memberId)->update(['id' => DB::raw('id')]);
        }

        // withTrashed: callers decide what a deleted member means for them.
        return Member::withTrashed()->whereKey($memberId)->lockForUpdate()->firstOrFail();
    }
}
