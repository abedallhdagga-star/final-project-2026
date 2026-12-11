<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Discount;
use App\Models\User;
use App\Services\Concerns\LocksPlans;
use App\Support\BusinessDay;
use App\Support\Money;
use App\Support\Percent;
use Illuminate\Support\Facades\DB;

/**
 * The discount catalogue (admins, phase 11-1). Staff apply a discount
 * when an invoice is issued (SubscriptionService, phase 11-2), which keeps
 * a permanent snapshot on the invoice, so nothing done here ever changes
 * an invoice already issued.
 *
 * Every change runs in a transaction on the locked discount row, like
 * PlanService. A plan that a discount points at is read with a shared
 * lock (LocksPlans), so PlanService::deletePlan, which locks the plan for
 * update, either sees the discount and refuses or deletes first and this
 * refuses. The actors are the signed-in admin ($by), never request input.
 *
 * Once a discount has been used on an invoice (Discount::isUsed, answered
 * from the snapshots), its type, value and plan can't change and it can't
 * be deleted: it can only be renamed, re-dated, noted and disabled. An
 * invoice being issued holds a shared lock on the discount row until it
 * commits, and every method here locks that row FOR UPDATE first, so
 * isUsed() (a locking read) sees every committed snapshot.
 */
class DiscountService
{
    use LocksPlans;

    /**
     * @param  array{name: string, type: string, percent?: string|null, fixed_amount?: string|null, plan_id?: int|string|null, valid_from?: string|null, valid_until?: string|null, notes?: string|null}  $data
     */
    public function createDiscount(array $data, User $by): Discount
    {
        return DB::transaction(function () use ($data, $by) {
            $attributes = $this->attributes($data);
            $this->ensurePlanFits($attributes);
            $this->ensureNotEnded($attributes['valid_until']);

            $discount = new Discount($attributes);
            $discount->is_active = true;
            $discount->created_by = $by->id;
            $discount->updated_by = $by->id;
            $discount->save();

            return $discount;
        });
    }

    /**
     * @param  array{name: string, type: string, percent?: string|null, fixed_amount?: string|null, plan_id?: int|string|null, valid_from?: string|null, valid_until?: string|null, notes?: string|null}  $data
     */
    public function updateDiscount(Discount $discount, array $data, User $by): Discount
    {
        return DB::transaction(function () use ($discount, $data, $by) {
            $locked = $this->lockDiscount($discount->id);
            $attributes = $this->attributes($data);

            if ($this->isUsed($locked) && $this->valueChanged($locked, $attributes)) {
                throw new BusinessRuleException('لا يمكن تغيير نوع الخصم أو قيمته أو باقته بعد استخدامه في فواتير. أنشئ خصماً جديداً بدلاً من ذلك.');
            }

            $this->ensurePlanFits($attributes);
            if ($attributes['valid_until'] !== $locked->valid_until?->format('Y-m-d')) {
                $this->ensureNotEnded($attributes['valid_until']);
            }

            $locked->fill($attributes);
            $locked->updated_by = $by->id;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * A disabled discount isn't offered for new invoices (phase 11-2).
     * Invoices already issued with it keep their own snapshot.
     */
    public function setActive(Discount $discount, bool $active, User $by): Discount
    {
        return DB::transaction(function () use ($discount, $active, $by) {
            $locked = $this->lockDiscount($discount->id);

            if ($locked->is_active === $active) {
                throw new BusinessRuleException($active ? 'هذا الخصم مفعّل بالفعل.' : 'هذا الخصم معطّل بالفعل.');
            }

            $locked->is_active = $active;
            $locked->updated_by = $by->id;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Delete a discount that no invoice has used. A used one is refused
     * (disable it instead); the Discount deleting guard and the RESTRICT
     * foreign key from payment_discounts stop any other path.
     */
    public function deleteDiscount(Discount $discount): void
    {
        DB::transaction(function () use ($discount) {
            $locked = $this->lockDiscount($discount->id);

            if ($this->isUsed($locked)) {
                throw new BusinessRuleException('لا يمكن حذف خصم استُخدم في فواتير. يمكنك تعطيله بدلاً من حذفه.');
            }

            $locked->delete();
        });
    }

    /**
     * Whether the locked discount was used on an invoice. Every rule that
     * protects a used discount goes through here (Discount::isUsed,
     * answered from the per-invoice snapshots).
     */
    protected function isUsed(Discount $discount): bool
    {
        return $discount->isUsed();
    }

    /** Same SQLite no-op write as LocksMembers, then FOR UPDATE. */
    private function lockDiscount(int $id): Discount
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('discounts')->where('id', $id)->update(['id' => DB::raw('id')]);
        }

        return Discount::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The stored values: a percentage as basis points (never a float), a
     * fixed amount as a 2-decimal string, and only the column of the type.
     *
     * @param  array<string, mixed>  $data
     * @return array{name: string, type: string, percent_bp: int|null, fixed_amount: string|null, plan_id: int|null, valid_from: string|null, valid_until: string|null, notes: string|null}
     */
    private function attributes(array $data): array
    {
        $percent = $data['type'] === 'percent';

        return [
            'name' => $data['name'],
            'type' => $data['type'],
            'percent_bp' => $percent ? Percent::toBasisPoints((string) $data['percent']) : null,
            'fixed_amount' => $percent ? null : Money::format(Money::parseCents((string) $data['fixed_amount'])),
            'plan_id' => filled($data['plan_id'] ?? null) ? (int) $data['plan_id'] : null,
            'valid_from' => filled($data['valid_from'] ?? null) ? $data['valid_from'] : null,
            'valid_until' => filled($data['valid_until'] ?? null) ? $data['valid_until'] : null,
            'notes' => filled($data['notes'] ?? null) ? $data['notes'] : null,
        ];
    }

    /**
     * The plan must exist (read with a shared lock, so it can't be deleted
     * until this commits), and a fixed discount on one plan must be below
     * that plan's current price. A fixed discount on every plan is checked
     * against the price when it is applied (DiscountCalculator).
     *
     * @param  array{type: string, fixed_amount: string|null, plan_id: int|null}  $attributes
     */
    private function ensurePlanFits(array $attributes): void
    {
        if ($attributes['plan_id'] === null) {
            return;
        }

        $plan = $this->lockPlan($attributes['plan_id'], forUpdate: false);
        if ($plan === null) {
            throw new BusinessRuleException('الباقة المحددة غير موجودة.');
        }

        if ($attributes['type'] === 'fixed'
            && Money::parseCents((string) $attributes['fixed_amount']) >= Money::parseCents((string) $plan->price)) {
            throw new BusinessRuleException('قيمة الخصم الثابت يجب أن تكون أقل من سعر الباقة ('.$plan->price.').');
        }
    }

    /** A discount can't be created, or re-dated, to end before today (local business day). */
    private function ensureNotEnded(?string $validUntil): void
    {
        if ($validUntil !== null && $validUntil < BusinessDay::todayString()) {
            throw new BusinessRuleException('تاريخ انتهاء الخصم مضى. اختر اليوم أو تاريخاً لاحقاً، أو عطّل الخصم بدلاً من ذلك.');
        }
    }

    /**
     * @param  array{type: string, percent_bp: int|null, fixed_amount: string|null, plan_id: int|null}  $attributes
     */
    private function valueChanged(Discount $discount, array $attributes): bool
    {
        $storedFixed = $discount->fixed_amount === null ? null : Money::parseCents((string) $discount->fixed_amount);
        $newFixed = $attributes['fixed_amount'] === null ? null : Money::parseCents($attributes['fixed_amount']);

        return $discount->type !== $attributes['type']
            || $discount->percent_bp !== $attributes['percent_bp']
            || $storedFixed !== $newFixed
            || $discount->plan_id !== $attributes['plan_id'];
    }
}
