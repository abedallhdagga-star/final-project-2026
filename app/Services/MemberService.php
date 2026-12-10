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
            throw new BusinessRuleException('حالة المشترك غير صالحة.');
        }

        return DB::transaction(function () use ($member, $status) {
            $locked = $this->lockActiveRecord($member);

            if ($locked->status === $status) {
                throw new BusinessRuleException(
                    $status === Member::STATUS_ACTIVE ? 'هذا المشترك مفعّل بالفعل.' : 'هذا المشترك معطّل بالفعل.'
                );
            }

            $locked->update(['status' => $status]);

            return $locked->fresh();
        });
    }

    /**
     * Soft delete a member who has no financial history. A member with any
     * subscription or payment (paid, unpaid or refunded) is refused: those
     * rows are the financial record, so such members should be deactivated
     * instead. The check runs on the locked row, so a subscription created
     * at the same moment cannot slip in between the check and the delete.
     */
    public function deleteMember(Member $member): void
    {
        DB::transaction(function () use ($member) {
            $locked = $this->lockActiveRecord($member);

            if ($locked->payments()->exists() || $locked->subscriptions()->exists()) {
                throw new BusinessRuleException(
                    'لا يمكن حذف مشترك لديه اشتراكات أو سجلات مالية. يمكنك تعطيله بدلاً من ذلك.'
                );
            }

            $locked->delete();
        });
    }

    private function lockActiveRecord(Member $member): Member
    {
        $locked = $this->lockMember($member->id);

        if ($locked->trashed()) {
            throw new BusinessRuleException('هذا المشترك محذوف.');
        }

        return $locked;
    }
}
