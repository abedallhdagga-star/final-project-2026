<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Member;
use App\Services\Concerns\LocksMembers;
use Illuminate\Support\Facades\DB;

/**
 * Member administration (edit, activate/deactivate, delete). Uses the same
 * member lock as SubscriptionService, so these changes and a concurrent
 * create/renew for the same member run one after the other.
 */
class MemberService
{
    use LocksMembers;

    /**
     * @param  array{name: string, phone: string, email?: string|null}  $data
     */
    public function updateMember(Member $member, array $data): Member
    {
        return DB::transaction(function () use ($member, $data) {
            $locked = $this->lockActiveRecord($member);

            $locked->update([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Deactivated members keep their history and can still pay existing
     * invoices, but cannot get new subscriptions or renewals.
     */
    public function setStatus(Member $member, string $status): Member
    {
        if (! in_array($status, [Member::STATUS_ACTIVE, Member::STATUS_INACTIVE], true)) {
            throw new BusinessRuleException(__('members.errors.invalid_status'));
        }

        return DB::transaction(function () use ($member, $status) {
            $locked = $this->lockActiveRecord($member);

            if ($locked->status === $status) {
                throw new BusinessRuleException(
                    __($status === Member::STATUS_ACTIVE ? 'members.errors.already_active' : 'members.errors.already_inactive')
                );
            }

            $locked->update(['status' => $status]);

            return $locked->fresh();
        });
    }

    /**
     * Soft delete a member. The row stays in the table (deleted_at is set),
     * and none of the member's subscriptions or payments is touched, so the
     * financial history is kept and still shows the member's name.
     *
     * Refused while the member has an active, frozen or pending
     * subscription, or any unpaid invoice. A member with only completed history (expired or
     * cancelled subscriptions, paid or refunded payments) can be deleted.
     * The checks run on the locked row, so a subscription or invoice
     * created at the same moment cannot slip in between check and delete.
     */
    public function deleteMember(Member $member): void
    {
        DB::transaction(function () use ($member) {
            $locked = $this->lockActiveRecord($member);

            if ($locked->subscriptions()->whereIn('status', ['active', 'frozen', 'pending'])->exists()) {
                throw new BusinessRuleException(
                    __('members.errors.delete_has_subscription')
                );
            }

            if ($locked->hasUnpaidDues()) {
                throw new BusinessRuleException(
                    __('members.errors.delete_has_dues', ['amount' => $locked->unpaidAmount()])
                );
            }

            $locked->delete();
        });
    }

    private function lockActiveRecord(Member $member): Member
    {
        $locked = $this->lockMember($member->id);

        if ($locked->trashed()) {
            throw new BusinessRuleException(__('members.errors.deleted'));
        }

        return $locked;
    }
}
