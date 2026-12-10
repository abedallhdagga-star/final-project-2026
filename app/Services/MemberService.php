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
                    'لا يمكن حذف مشترك لديه اشتراك نشط أو مجمد أو بانتظار الدفع. يمكنك تعطيله بدلاً من ذلك.'
                );
            }

            if ($locked->hasUnpaidDues()) {
                throw new BusinessRuleException(
                    'لا يمكن حذف مشترك لديه مستحقات غير مسددة بقيمة: '.$locked->unpaidAmount()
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
