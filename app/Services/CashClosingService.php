<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\CashClosing;
use App\Models\CashClosingAdjustment;
use App\Models\CashClosingItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily cash closing per staff member.
 *
 * A staff member's drawer for a business day (a calendar day in
 * config('app.report_timezone'), Africa/Cairo) holds:
 *  - every payment they recorded themselves (payments.paid_by), status
 *    `paid` with a paid_at; never who issued the invoice (created_by);
 *  - minus every refund whose money left their drawer
 *    (refunds.refunded_from_user_id; for refunds from before that column,
 *    refunded_by), under the refund's own method (refunds.refund_method; for
 *    old refunds, the payment's method).
 * Unpaid and cancelled invoices never count. Payments without paid_by
 * (recorded before migration 000011) belong to no drawer and are never
 * counted. Nothing before config('app.cash_closing_start_date') is counted.
 *
 * Closing links each counted payment and refund to the closing in
 * cash_closing_items, where payment_id and refund_id are UNIQUE: the
 * database refuses to count an operation twice. An operation not yet linked
 * when a day was closed (recorded after the closing, or committed a moment
 * after it read the drawer) is picked up by the next closing and flagged as
 * late. A closing never changes afterwards; admins approve it once and add
 * corrections as separate adjustment rows.
 *
 * Locking: the closing takes no exclusive lock on users or payments rows (on
 * MySQL, recording a payment takes a shared lock on the users row of
 * paid_by, so an exclusive lock there could deadlock); it takes shared locks
 * on the owner's and closer's users rows, in id order. Concurrent closings
 * of the same day are stopped by the unique (user_id, business_date) key,
 * and a payment or refund linked by two closings at once by the unique item
 * keys. On SQLite a no-op UPDATE first takes the database write lock, like
 * LocksMembers::lockMember.
 */
class CashClosingService
{
    /** Methods with their own totals; operations without one go to 'unspecified'. */
    public const METHODS = ['cash', 'card', 'transfer'];

    /** First business day counted, or null while it is not configured. */
    public static function startDate(): ?string
    {
        $date = config('app.cash_closing_start_date');

        if ($date === null || $date === '') {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', (string) $date, 'UTC');
        if ($parsed === false || $parsed->format('Y-m-d') !== (string) $date) {
            throw new \LogicException('CASH_CLOSING_START_DATE must be a date written as YYYY-MM-DD.');
        }

        return (string) $date;
    }

    /**
     * What is still open in a staff member's drawer: operations not yet
     * counted by a closing (counts only, so the cashier counts blind), the
     * business day to close next, and the last closed day.
     *
     * @return array{configured: bool, start_date: ?string, today: string, last_closed: ?string, next_date: string, payments: array<string, int>, refunds: array<string, int>, open_count: int}
     */
    public function openDrawer(User $owner): array
    {
        $start = self::startDate();
        $today = FinancialReportService::today()->format('Y-m-d');
        $lastClosed = $this->lastClosedDate($owner->id);
        $empty = array_fill_keys([...self::METHODS, 'unspecified'], 0);
        $summary = ['configured' => $start !== null, 'start_date' => $start, 'today' => $today, 'last_closed' => $lastClosed,
            'next_date' => $today, 'payments' => $empty, 'refunds' => $empty, 'open_count' => 0];

        if ($start === null) {
            return $summary;
        }

        $from = FinancialReportService::localDayStart($start);
        $until = CarbonImmutable::now('UTC')->startOfSecond()->addSecond();
        $payments = $this->openPayments($owner->id, $from, $until)->get();
        $refunds = $this->openRefunds($owner->id, $from, $until)->get();

        foreach ([[$payments, 'payments'], [$refunds, 'refunds']] as [$rows, $key]) {
            foreach ($rows as $row) {
                $summary[$key][self::methodKey($row->method)]++;
            }
        }
        $summary['open_count'] = $payments->count() + $refunds->count();
        $summary['next_date'] = $this->nextDateToClose($owner->id, $payments, $refunds, $lastClosed, $today, $start);

        return $summary;
    }

    /**
     * Close $owner's drawer for $businessDate. $by is who closes it: the
     * owner, or an admin closing on their behalf (checked by the routes'
     * gates and again here). $countedCash is the cash the closer counted in
     * the drawer.
     */
    public function close(User $owner, User $by, string $businessDate, string $countedCash, ?string $notes = null, ?string $idempotencyKey = null): CashClosing
    {
        if ($by->id !== $owner->id && ! ($by->isActive() && $by->isAdmin())) {
            throw new BusinessRuleException('لا تملك صلاحية إغلاق صندوق موظف آخر.');
        }

        $start = self::startDate();
        if ($start === null) {
            throw new BusinessRuleException('لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق بعد (CASH_CLOSING_START_DATE). تواصل مع المدير.');
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $businessDate, 'UTC');
        if ($date === false || $date->format('Y-m-d') !== $businessDate) {
            throw new BusinessRuleException('تاريخ يوم العمل غير صالح.');
        }
        if ($businessDate < $start) {
            throw new BusinessRuleException("لا يمكن إغلاق يوم قبل تاريخ بدء نظام إغلاق الصندوق ({$start}).");
        }
        if ($businessDate > FinancialReportService::today()->format('Y-m-d')) {
            throw new BusinessRuleException('لا يمكن إغلاق يوم لم يأتِ بعد.');
        }

        $countedCents = self::toCents($countedCash);
        if ($countedCents < 0) {
            throw new BusinessRuleException('لا يمكن أن يكون المبلغ المعدود سالباً.');
        }

        try {
            return DB::transaction(function () use ($owner, $by, $businessDate, $countedCents, $notes, $idempotencyKey, $start) {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('users')->where('id', $owner->id)->update(['id' => DB::raw('id')]);
                }
                // Shared locks on the owner and the closer, in id order like
                // StaffService's locks. Saving the closing takes shared locks
                // on both rows for its foreign keys anyway; taking them in a
                // different order than a concurrent deactivation could
                // deadlock. Shared locks never block recording a payment.
                // The closer is re-read here, on the locked row: an account
                // deactivated or demoted since the request started can no
                // longer close. The owner's own state is not checked when an
                // admin closes on their behalf (a deactivated staff member's
                // drawer must still be closable).
                $this->ensureCloser($this->lockUsers([$owner->id, $by->id])->get($by->id), $owner);

                if ($idempotencyKey !== null && CashClosing::where('idempotency_key', $idempotencyKey)->exists()) {
                    throw new BusinessRuleException('تمت معالجة هذا الطلب مسبقاً.');
                }
                if (CashClosing::where('user_id', $owner->id)->whereDate('business_date', $businessDate)->exists()) {
                    throw new BusinessRuleException('تم إغلاق صندوق هذا اليوم بالفعل، ولا يمكن إغلاقه مرة أخرى.');
                }

                $lastClosed = $this->lastClosedDate($owner->id);
                if ($lastClosed !== null && $businessDate < $lastClosed) {
                    throw new BusinessRuleException("لا يمكن إغلاق يوم أقدم من آخر يوم أُغلق لهذا الصندوق ({$lastClosed}).");
                }

                $from = FinancialReportService::localDayStart($start);
                $dayStart = FinancialReportService::localDayStart($businessDate);
                $dayEnd = FinancialReportService::localDayStart(FinancialReportService::nextDate($businessDate));
                $now = CarbonImmutable::now('UTC');
                // Stored times have whole seconds: an operation recorded in
                // this very second is included. The day's end is exclusive.
                $endOfNow = $now->startOfSecond()->addSecond();
                $cutoff = ($endOfNow->lessThan($dayEnd) ? $endOfNow : $dayEnd)->setTimezone('UTC');

                $payments = $this->openPayments($owner->id, $from, $cutoff)->get();
                $refunds = $this->openRefunds($owner->id, $from, $cutoff)->get();

                // Days must be closed in order: an earlier day that still has
                // open operations and was never closed must be closed first.
                // (Open operations of a day already closed are late ones and
                // are carried into this closing.)
                $closedDates = $this->closedDates($owner->id);
                $openEarlier = $payments->concat($refunds)
                    ->map(fn ($row) => self::localDate($row->occurred_at))
                    ->filter(fn (string $day) => $day < $businessDate && ! in_array($day, $closedDates, true))
                    ->sort()->values();
                if ($openEarlier->isNotEmpty()) {
                    throw new BusinessRuleException("يجب إغلاق يوم {$openEarlier->first()} أولاً، ففيه عمليات لم تُغلق بعد.");
                }

                $totals = array_fill_keys([...self::METHODS, 'unspecified'], ['paid' => 0, 'refunded' => 0]);
                $late = 0;
                foreach ([[$payments, 'paid'], [$refunds, 'refunded']] as [$rows, $kind]) {
                    foreach ($rows as $row) {
                        $totals[self::methodKey($row->method)][$kind] += self::toCents((string) $row->amount);
                        if (self::isBefore($row->occurred_at, $dayStart)) {
                            $late++;
                        }
                    }
                }
                $expectedCents = $totals['cash']['paid'] - $totals['cash']['refunded'];

                // The header first: a second closing of the same day waits on
                // (and then fails) the unique (user_id, business_date) key.
                $closing = new CashClosing;
                $closing->user_id = $owner->id;
                $closing->business_date = $businessDate;
                $closing->cutoff_at = $cutoff;
                $closing->status = CashClosing::STATUS_SUBMITTED;
                $closing->closed_by = $by->id;
                $closing->closed_at = $now;
                foreach ($totals as $method => $sums) {
                    $closing->{"{$method}_paid"} = self::fromCents($sums['paid']);
                    $closing->{"{$method}_refunded"} = self::fromCents($sums['refunded']);
                }
                $closing->payments_count = $payments->count();
                $closing->refunds_count = $refunds->count();
                $closing->late_count = $late;
                $closing->expected_cash = self::fromCents($expectedCents);
                $closing->counted_cash = self::fromCents($countedCents);
                $closing->cash_difference = self::fromCents($countedCents - $expectedCents);
                $closing->notes = $notes === null || trim($notes) === '' ? null : $notes;
                $closing->idempotency_key = $idempotencyKey;
                $closing->save();

                foreach ([[$payments, CashClosingItem::KIND_PAYMENT], [$refunds, CashClosingItem::KIND_REFUND]] as [$rows, $kind]) {
                    foreach ($rows as $row) {
                        $item = new CashClosingItem;
                        $item->cash_closing_id = $closing->id;
                        $item->kind = $kind;
                        $item->payment_id = $kind === CashClosingItem::KIND_PAYMENT ? $row->id : null;
                        $item->refund_id = $kind === CashClosingItem::KIND_REFUND ? $row->id : null;
                        $item->method = $row->method;
                        $item->amount = self::fromCents(self::toCents((string) $row->amount));
                        $item->occurred_at = $row->occurred_at;
                        $item->is_late = self::isBefore($row->occurred_at, $dayStart);
                        $item->save();
                    }
                }

                return $closing->fresh();
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null && CashClosing::where('idempotency_key', $idempotencyKey)->exists()) {
                throw new BusinessRuleException('تمت معالجة هذا الطلب مسبقاً.');
            }
            if (CashClosing::where('user_id', $owner->id)->whereDate('business_date', $businessDate)->exists()) {
                throw new BusinessRuleException('تم إغلاق صندوق هذا اليوم بالفعل، ولا يمكن إغلاقه مرة أخرى.');
            }

            // Another closing of this drawer counted one of these operations
            // at the same moment; nothing of this closing was saved.
            throw new BusinessRuleException('تغيّرت عمليات الصندوق أثناء الإغلاق، ولم يُحفظ شيء. أعد المحاولة.');
        }
    }

    public const SELF_APPROVAL_REFUSED = 'لا يمكنك اعتماد إغلاق صندوقك بنفسك ما دام هناك مدير فعّال آخر. يجب أن يعتمده مدير آخر.';

    /**
     * Approve a submitted closing (admins). Only once; nothing else changes.
     *
     * Owner's rule: an admin may approve the closing of their own drawer only
     * while they are the only active admin; otherwise another active admin
     * must approve it. A cashier's closing is approved by any active admin.
     * Decided inside the transaction, after locking the closing, on the
     * share-locked rows of the approver and of every active admin (id order,
     * like StaffService's FOR UPDATE locks), so a concurrent deactivation,
     * demotion or reactivation of an admin either commits first and is seen
     * here, or waits until this approval commits.
     */
    public function approve(CashClosing $closing, User $by): CashClosing
    {
        if (! ($by->isActive() && $by->isAdmin())) {
            throw new BusinessRuleException('اعتماد الإغلاق للمدير فقط.');
        }

        return DB::transaction(function () use ($closing, $by) {
            $locked = $this->lockClosing($closing->id);
            $admins = $this->lockApproverAndActiveAdmins($by->id);
            $this->ensureActiveAdmin($admins->get($by->id), 'لم تعد تملك صلاحية اعتماد الإغلاق.');

            if ($locked->isApproved()) {
                throw new BusinessRuleException('هذا الإغلاق معتمد بالفعل.');
            }

            if ((int) $locked->user_id === $by->id && self::hasOtherActiveAdmin($admins, $by->id)) {
                throw new BusinessRuleException(self::SELF_APPROVAL_REFUSED);
            }

            $locked->status = CashClosing::STATUS_APPROVED;
            $locked->approved_by = $by->id;
            $locked->approved_at = CarbonImmutable::now();
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Add a correction to a closing (admins, required reason). $amount is
     * signed and is added to the closing's cash difference; the closing
     * itself does not change.
     */
    public function addAdjustment(CashClosing $closing, User $by, string $amount, string $reason): CashClosingAdjustment
    {
        if (! ($by->isActive() && $by->isAdmin())) {
            throw new BusinessRuleException('إضافة قيد تصحيح للمدير فقط.');
        }

        $cents = self::toCents($amount);
        if ($cents === 0) {
            throw new BusinessRuleException('يجب ألا يكون مبلغ التصحيح صفراً.');
        }
        if (trim($reason) === '') {
            throw new BusinessRuleException('يجب كتابة سبب التصحيح.');
        }

        return DB::transaction(function () use ($closing, $by, $cents, $reason) {
            $locked = $this->lockClosing($closing->id);
            $this->ensureActiveAdmin($this->lockUsers([$by->id])->get($by->id), 'لم تعد تملك صلاحية إضافة قيد تصحيح.');

            $adjustment = new CashClosingAdjustment;
            $adjustment->cash_closing_id = $locked->id;
            $adjustment->amount = self::fromCents($cents);
            $adjustment->reason = $reason;
            $adjustment->created_by = $by->id;
            $adjustment->save();

            return $adjustment;
        });
    }

    /** The closing's cash difference plus its corrections, in cents. */
    public static function adjustedDifferenceCents(CashClosing $closing, int $adjustmentsCents): int
    {
        return self::toCents((string) $closing->cash_difference) + $adjustmentsCents;
    }

    /**
     * Open (not yet counted) payments recorded by $ownerId, paid from $from
     * (inclusive) to $until (exclusive).
     */
    public function openPayments(int $ownerId, CarbonImmutable $from, CarbonImmutable $until): QueryBuilder
    {
        return DB::table('payments')
            ->where('payments.paid_by', $ownerId)
            ->where('payments.status', 'paid')
            ->whereNotNull('payments.paid_at')
            ->where('payments.paid_at', '>=', self::utc($from))
            ->where('payments.paid_at', '<', self::utc($until))
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('cash_closing_items')
                ->whereColumn('cash_closing_items.payment_id', 'payments.id'))
            ->orderBy('payments.paid_at')->orderBy('payments.id')
            ->select('payments.id', 'payments.amount', 'payments.payment_method as method', 'payments.paid_at as occurred_at');
    }

    /**
     * Open (not yet counted) refunds whose money left $ownerId's drawer,
     * refunded from $from (inclusive) to $until (exclusive). Old refunds
     * (no recorded drawer or method) count for refunded_by, under the
     * payment's method; they are read that way, never changed.
     */
    public function openRefunds(int $ownerId, CarbonImmutable $from, CarbonImmutable $until): QueryBuilder
    {
        return DB::table('refunds')
            ->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->where(fn (QueryBuilder $q) => $q->where('refunds.refunded_from_user_id', $ownerId)
                ->orWhere(fn (QueryBuilder $q) => $q->whereNull('refunds.refunded_from_user_id')->where('refunds.refunded_by', $ownerId)))
            ->where('refunds.refunded_at', '>=', self::utc($from))
            ->where('refunds.refunded_at', '<', self::utc($until))
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('cash_closing_items')
                ->whereColumn('cash_closing_items.refund_id', 'refunds.id'))
            ->orderBy('refunds.refunded_at')->orderBy('refunds.id')
            ->select('refunds.id', 'refunds.amount', 'refunds.refunded_at as occurred_at')
            ->selectRaw('COALESCE(refunds.refund_method, payments.payment_method) as method');
    }

    /**
     * Open operations per staff member since the start date (for the
     * admin's overview): two grouped queries, whatever the number of rows.
     *
     * @return array<int, array{count: int, oldest: ?string}>
     */
    public function openCountsByOwner(): array
    {
        $start = self::startDate();
        if ($start === null) {
            return [];
        }

        $from = self::utc(FinancialReportService::localDayStart($start));
        $result = [];

        $payments = DB::table('payments')
            ->whereNotNull('paid_by')->where('status', 'paid')->whereNotNull('paid_at')->where('paid_at', '>=', $from)
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('cash_closing_items')->whereColumn('cash_closing_items.payment_id', 'payments.id'))
            ->groupBy('paid_by')
            ->selectRaw('paid_by as owner_id, COUNT(*) as n, MIN(paid_at) as oldest')
            ->get();

        $owner = 'COALESCE(refunded_from_user_id, refunded_by)';
        $refunds = DB::table('refunds')
            ->where('refunded_at', '>=', $from)
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('cash_closing_items')->whereColumn('cash_closing_items.refund_id', 'refunds.id'))
            ->groupByRaw($owner)
            ->selectRaw("{$owner} as owner_id, COUNT(*) as n, MIN(refunded_at) as oldest")
            ->get();

        foreach ($payments->concat($refunds) as $row) {
            $id = (int) $row->owner_id;
            $result[$id] ??= ['count' => 0, 'oldest' => null];
            $result[$id]['count'] += (int) $row->n;
            $oldest = self::localDate($row->oldest);
            $result[$id]['oldest'] = $result[$id]['oldest'] === null ? $oldest : min($result[$id]['oldest'], $oldest);
        }

        return $result;
    }

    public static function methodKey(?string $method): string
    {
        return in_array($method, self::METHODS, true) ? $method : 'unspecified';
    }

    /** Money as whole cents ("12.50" or 12.5 => 1250), exact for 2 decimals. */
    public static function toCents(string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromCents(int $cents): string
    {
        return Money::format($cents);
    }

    /** The local business date (Y-m-d) of a stored UTC timestamp. */
    public static function localDate(mixed $utc): string
    {
        return CarbonImmutable::parse((string) $utc, 'UTC')->setTimezone(FinancialReportService::timezone())->format('Y-m-d');
    }

    private function nextDateToClose(int $ownerId, Collection $payments, Collection $refunds, ?string $lastClosed, string $today, string $start): string
    {
        $closedDates = $this->closedDates($ownerId);
        $open = $payments->concat($refunds)
            ->map(fn ($row) => self::localDate($row->occurred_at))
            ->reject(fn (string $day) => in_array($day, $closedDates, true))
            ->sort()->values();

        if ($open->isNotEmpty()) {
            return $open->first();
        }

        // Nothing open: today, unless today is already closed.
        return $lastClosed !== null && $lastClosed >= $today ? $today : max($today, $start);
    }

    /** @return list<string> */
    private function closedDates(int $ownerId): array
    {
        return CashClosing::where('user_id', $ownerId)->get(['business_date'])
            ->map(fn (CashClosing $c) => $c->business_date->format('Y-m-d'))->all();
    }

    private function lastClosedDate(int $ownerId): ?string
    {
        $last = CashClosing::where('user_id', $ownerId)->orderByDesc('business_date')->first(['business_date']);

        return $last?->business_date->format('Y-m-d');
    }

    /**
     * Shared locks on these users rows, in id order like StaffService's
     * FOR UPDATE locks, read from the locked rows (a locking read sees the
     * latest committed state, also under MySQL's REPEATABLE READ). A
     * concurrent deactivation or role change waits until this transaction
     * commits, or has committed and is seen here.
     *
     * @param  list<int>  $ids
     * @return Collection<int, User> keyed by id
     */
    private function lockUsers(array $ids): Collection
    {
        return User::whereIn('id', array_values(array_unique($ids)))->orderBy('id')
            ->sharedLock()->get(['id', 'role', 'is_active'])->keyBy('id');
    }

    /**
     * Shared locks, in id order, on the approver's row and on every active
     * admin's row, read from the locked rows.
     *
     * @return Collection<int, User> keyed by id
     */
    private function lockApproverAndActiveAdmins(int $approverId): Collection
    {
        return User::where(fn ($q) => $q->whereKey($approverId)
            ->orWhere(fn ($q) => $q->where('role', User::ROLE_ADMIN)->where('is_active', true)))
            ->orderBy('id')->sharedLock()->get(['id', 'role', 'is_active'])->keyBy('id');
    }

    /** @param  Collection<int, User>  $users */
    private static function hasOtherActiveAdmin(Collection $users, int $exceptId): bool
    {
        return $users->contains(fn (User $u) => $u->id !== $exceptId && $u->isActive() && $u->isAdmin());
    }

    /**
     * Whether $admin may approve $closing as far as the self-approval rule
     * goes, read now without locks: only for showing or hiding the button.
     * approve() decides again on locked rows.
     */
    public static function selfApprovalBlocked(CashClosing $closing, User $admin): bool
    {
        return (int) $closing->user_id === $admin->id
            && User::where('role', User::ROLE_ADMIN)->where('is_active', true)->whereKeyNot($admin->id)->exists();
    }

    /** The closer, re-read on its locked row, may still close $owner's drawer. */
    private function ensureCloser(?User $closer, User $owner): void
    {
        if ($closer === null || ! $closer->isActive()) {
            throw new BusinessRuleException('لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.');
        }
        if ($closer->id === $owner->id) {
            if (! in_array($closer->role, User::ROLES, true)) {
                throw new BusinessRuleException('لم تعد تملك صلاحية إغلاق الصندوق.');
            }

            return;
        }
        if (! $closer->isAdmin()) {
            throw new BusinessRuleException('لم تعد تملك صلاحية إغلاق صندوق موظف آخر.');
        }
    }

    private function ensureActiveAdmin(?User $actor, string $message): void
    {
        if ($actor === null || ! $actor->isActive() || ! $actor->isAdmin()) {
            throw new BusinessRuleException($message);
        }
    }

    private function lockClosing(int $id): CashClosing
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('cash_closings')->where('id', $id)->update(['id' => DB::raw('id')]);
        }

        return CashClosing::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private static function isBefore(mixed $utc, CarbonImmutable $instant): bool
    {
        return CarbonImmutable::parse((string) $utc, 'UTC')->lessThan($instant);
    }

    /** A moment as the UTC "Y-m-d H:i:s" text the database stores. */
    private static function utc(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('UTC')->format('Y-m-d H:i:s');
    }
}
