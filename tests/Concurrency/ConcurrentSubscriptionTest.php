<?php

namespace Tests\Concurrency;

use App\Models\CashClosing;
use App\Models\CashClosingAdjustment;
use App\Models\CashClosingItem;
use App\Models\Discount;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentDiscount;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CashClosingService;
use App\Services\StaffService;
use App\Support\BusinessDay;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real concurrency checks: each request runs in its own PHP process with
 * its own database connection, against a database that is shared and
 * committed (not the in-memory SQLite used by the normal suite).
 *
 * Opt-in, because DatabaseMigrations rebuilds the configured database:
 *   CONCURRENCY_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=... php artisan test --group=concurrency
 * CI runs it against SQLite (file), PostgreSQL and MySQL.
 */
#[Group('concurrency')]
class ConcurrentSubscriptionTest extends TestCase
{
    use DatabaseMigrations;

    private const WORKERS = 8;

    protected function setUp(): void
    {
        if (! getenv('CONCURRENCY_TESTS')) {
            $this->markTestSkipped('Set CONCURRENCY_TESTS=1 and a file/server database to run.');
        }

        parent::setUp();

        if (config('database.connections.'.config('database.default').'.database') === ':memory:') {
            $this->markTestSkipped('Needs a database shared between processes, not :memory:.');
        }

        Plan::factory()->create(['price' => 30, 'duration_days' => 7]);
        User::factory()->admin()->create(); // the worker runs every action as the first admin
    }

    public function test_a_second_request_waits_for_the_member_lock_and_rechecks_dues(): void
    {
        $member = Member::factory()->create();

        // "Request A": holds the member lock exactly like the service does,
        // and creates an unpaid invoice that is not committed yet.
        DB::beginTransaction();
        if (DB::getDriverName() === 'sqlite') {
            DB::table('members')->where('id', $member->id)->update(['id' => DB::raw('id')]);
        }
        Member::whereKey($member->id)->lockForUpdate()->firstOrFail();
        Payment::factory()->for($member)->create(['status' => 'unpaid']);

        // "Request B": tries to create a subscription for the same member.
        $worker = $this->worker('create', $member->id, 'key-b', microtime(true));
        $worker->start();

        usleep(1_500_000);
        $this->assertTrue($worker->isRunning(), 'Request B should be blocked by the member lock: '.$worker->getOutput().$worker->getErrorOutput());

        DB::commit();
        $worker->wait();

        $result = $this->parse($worker);
        $this->assertSame('business', $result['result'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('مستحقات', $result['message']);
        $this->assertSame(0, Subscription::count());
        $this->assertSame(1, Payment::count());
    }

    public function test_parallel_create_requests_for_one_member_create_one_subscription(): void
    {
        $member = Member::factory()->create();

        $results = $this->runParallel(fn (int $i) => ['create', $member->id, "create-$i"]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, Payment::where('status', 'unpaid')->count());
    }

    public function test_parallel_renewals_create_one_invoice(): void
    {
        $subscription = Subscription::factory()->create(['status' => 'active']);

        $results = $this->runParallel(fn (int $i) => ['renew', $subscription->id, "renew-$i"]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame(1, Payment::where('subscription_id', $subscription->id)->count());
    }

    public function test_parallel_double_submit_with_one_key_creates_one_paid_subscription(): void
    {
        $member = Member::factory()->create();

        $results = $this->runParallel(fn () => ['create-paid', $member->id, 'same-form']);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, Payment::where('status', 'paid')->count());
    }

    public function test_parallel_refunds_never_exceed_the_amount_paid(): void
    {
        User::factory()->admin()->create();
        $payment = Payment::factory()->paid()->create(['amount' => 100]);

        // 8 refunds of 30.00 at once: only 3 fit in 100.00.
        $results = $this->runParallel(fn (int $i) => ['refund', $payment->id, "refund-$i"]);

        $this->assertResults($results, ok: 3, business: self::WORKERS - 3);
        $this->assertSame(3, Refund::where('payment_id', $payment->id)->count());
        $this->assertEquals(90, (float) Refund::where('payment_id', $payment->id)->sum('amount'));
        $this->assertSame(['paid', '100.00'], [$payment->fresh()->status, $payment->fresh()->amount]);
    }

    public function test_parallel_pay_and_cancel_of_one_invoice_lets_exactly_one_win(): void
    {
        User::factory()->admin()->create();
        $subscription = Subscription::factory()->pending()->create();
        $payment = Payment::factory()->for($subscription->member)->for($subscription)->create(['status' => 'unpaid']);

        $results = $this->runParallel(fn (int $i) => [$i % 2 === 0 ? 'pay' : 'cancel-invoice', $payment->id, "x-$i"]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $payment->refresh();
        $subscription->refresh();
        $this->assertContains($payment->status, ['paid', 'cancelled']);
        // The subscription always matches the winner.
        $this->assertSame($payment->status === 'paid' ? 'active' : 'cancelled', $subscription->status);
        $this->assertSame($payment->status === 'paid', $payment->cancelled_at === null);
    }

    public function test_parallel_subscription_cancellations_cancel_once(): void
    {
        User::factory()->admin()->create();
        $subscription = Subscription::factory()->create(['status' => 'active']);

        $results = $this->runParallel(fn (int $i) => ['cancel-subscription', $subscription->id, "c-$i"]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame('cancelled', $subscription->fresh()->status);
    }

    public function test_two_admins_deactivating_each_other_leave_one_active_admin(): void
    {
        [$a, $b] = [User::query()->orderBy('id')->first(), User::factory()->admin()->create()];

        // Half the workers: A deactivates B; the other half: B deactivates A.
        $results = $this->runParallel(fn (int $i) => ['deactivate-staff', $i % 2 === 0 ? $b->id : $a->id, (string) ($i % 2 === 0 ? $a->id : $b->id)]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame(1, User::where('role', 'admin')->where('is_active', true)->count());
    }

    public function test_admins_demoting_each_other_leave_one_admin(): void
    {
        $admins = collect([User::query()->orderBy('id')->first(), User::factory()->admin()->create(), User::factory()->admin()->create()]);

        // Every admin tries to demote every other admin at once.
        $pairs = $admins->crossJoin($admins)->reject(fn ($pair) => $pair[0]->id === $pair[1]->id)->values();
        $results = $this->runParallel(fn (int $i) => ['demote-staff', $pairs[$i % $pairs->count()][1]->id, (string) $pairs[$i % $pairs->count()][0]->id]);

        $this->assertSame(0, count(array_filter($results, fn ($r) => $r['result'] === 'error')), json_encode($results, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, User::where('role', 'admin')->where('is_active', true)->count());
    }

    public function test_deactivating_a_drawer_owner_while_refunds_leave_it_neither_deadlocks_nor_slips_through(): void
    {
        $admin = User::query()->orderBy('id')->first();
        $cashier = User::factory()->cashier()->create();
        $payments = collect(range(1, self::WORKERS / 2))->map(fn () => Payment::factory()->paid()->create(['amount' => '50.00']));

        // Half the workers refund from the cashier's drawer, the other half
        // deactivate the cashier (as the admin).
        $results = $this->runParallel(fn (int $i) => $i % 2 === 0
            ? ['refund-from', $payments[intdiv($i, 2)]->id, (string) $cashier->id]
            : ['deactivate-staff', $cashier->id, (string) $admin->id]);

        $refunds = Refund::where('refunded_from_user_id', $cashier->id)->count();
        $this->assertResults($results, ok: $refunds + 1, business: self::WORKERS - $refunds - 1);
        $this->assertFalse($cashier->fresh()->is_active);
        // No refund from the cashier's drawer was recorded after the deactivation.
        $this->assertSame(0, Refund::where('refunded_from_user_id', $cashier->id)->where('created_at', '>', $cashier->fresh()->deactivated_at)->count());
    }

    public function test_parallel_closings_of_one_drawer_and_day_close_it_once(): void
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $admin = User::query()->orderBy('id')->first();
        Payment::factory()->count(3)->paid()->create(['paid_by' => $admin->id, 'amount' => '10.00']);

        $results = $this->runParallel(fn (int $i) => ['close-cash', $admin->id, "close-$i"]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame(1, CashClosing::count());
        $this->assertSame(3, CashClosingItem::count());
        $this->assertSame('30.00', CashClosing::sole()->cash_paid);
    }

    public function test_closing_while_payments_are_recorded_counts_every_payment_exactly_once(): void
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $admin = User::query()->orderBy('id')->first();
        $invoices = collect(range(1, self::WORKERS - 1))->map(fn () => Payment::factory()->create(['status' => 'unpaid', 'amount' => '10.00']));

        // Worker 0 closes the admin's drawer while the others record payments
        // (as that admin) for seven different invoices.
        $results = $this->runParallel(fn (int $i) => $i === 0 ? ['close-cash', $admin->id, 'close'] : ['pay', $invoices[$i - 1]->id, "pay-$i"]);

        $this->assertResults($results, ok: self::WORKERS, business: 0);
        $this->assertSame(self::WORKERS - 1, Payment::where('status', 'paid')->where('paid_by', $admin->id)->count());

        // Whatever the first closing missed is counted by the next one, once.
        $this->travel(1)->days();
        app(CashClosingService::class)->close($admin, $admin, BusinessDay::todayString(), '0');

        $this->assertSame(2, CashClosing::count());
        $this->assertSame($invoices->pluck('id')->sort()->values()->all(), CashClosingItem::orderBy('payment_id')->pluck('payment_id')->all());
        $this->assertSame('70.00', number_format((float) CashClosing::sum('cash_paid'), 2, '.', ''));
    }

    public function test_closing_while_refunds_are_recorded_counts_every_refund_exactly_once(): void
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $admin = User::query()->orderBy('id')->first();
        $payments = collect(range(1, self::WORKERS - 1))->map(fn () => Payment::factory()->paid()->create(['amount' => '50.00']));

        // Worker 0 closes the admin's drawer while the others refund 30.00
        // of seven payments from that drawer.
        $results = $this->runParallel(fn (int $i) => $i === 0 ? ['close-cash', $admin->id, 'close'] : ['refund', $payments[$i - 1]->id, "refund-$i"]);

        $this->assertResults($results, ok: self::WORKERS, business: 0);
        $this->assertSame(self::WORKERS - 1, Refund::count());

        $this->travel(1)->days();
        app(CashClosingService::class)->close($admin, $admin, BusinessDay::todayString(), '0');

        $this->assertSame(Refund::orderBy('id')->pluck('id')->all(), CashClosingItem::whereNotNull('refund_id')->orderBy('refund_id')->pluck('refund_id')->all());
        $this->assertSame('210.00', number_format((float) CashClosing::sum('cash_refunded'), 2, '.', ''));
    }

    // ---- The acting account changes while the operation runs ----------
    //
    // Half the workers run an operation as admin B (loaded before the start,
    // like an already authorised request); the other half have the first
    // admin deactivate or demote B at the same moment. Whatever wins, nothing
    // may be recorded by B after the change committed, the operations that
    // lose get the normal Arabic refusal, and nothing deadlocks or errors.

    public function test_deactivating_or_demoting_the_refunding_admin_during_refunds(): void
    {
        foreach (['deactivate-staff', 'demote-staff'] as $change) {
            $b = User::factory()->admin()->create();
            $payments = collect(range(1, self::WORKERS / 2))->map(fn () => Payment::factory()->paid()->create(['amount' => '50.00']));

            $this->raceActorChange($b, $change, fn (int $n) => ['refund-as', $payments[$n]->id, (string) $b->id],
                'لم تعد تملك صلاحية استرداد الدفعات.', fn () => Refund::where('refunded_by', $b->id)->pluck('created_at'));
        }
    }

    public function test_deactivating_or_demoting_an_admin_closing_other_drawers(): void
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);

        foreach (['deactivate-staff', 'demote-staff'] as $change) {
            $b = User::factory()->admin()->create();
            $owners = collect(range(1, self::WORKERS / 2))->map(function () {
                $cashier = User::factory()->cashier()->create();
                Payment::factory()->paid()->create(['amount' => '10.00', 'paid_by' => $cashier->id]);

                return $cashier;
            });

            $this->raceActorChange($b, $change, fn (int $n) => ['close-cash-for', $owners[$n]->id, (string) $b->id],
                $change === 'deactivate-staff' ? 'لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.' : 'لم تعد تملك صلاحية إغلاق صندوق موظف آخر.',
                fn () => CashClosing::where('closed_by', $b->id)->pluck('closed_at'));
        }
    }

    public function test_deactivating_a_staff_member_while_they_close_their_own_drawer(): void
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $admin = User::query()->orderBy('id')->first();
        $cashier = User::factory()->cashier()->create();
        Payment::factory()->paid()->create(['amount' => '10.00', 'paid_by' => $cashier->id]);

        // Worker 0 closes the cashier's own drawer; the others deactivate the cashier.
        $results = $this->runParallel(fn (int $i) => $i === 0 ? ['close-cash', $cashier->id, 'own'] : ['deactivate-staff', $cashier->id, (string) $admin->id]);

        $this->assertSame(0, count(array_filter($results, fn ($r) => $r['result'] === 'error')), json_encode($results, JSON_UNESCAPED_UNICODE));
        $deactivatedAt = $cashier->fresh()->deactivated_at;
        $this->assertNotNull($deactivatedAt);
        if ($results[0]['result'] === 'ok') {
            $this->assertFalse(CashClosing::sole()->closed_at->greaterThan($deactivatedAt));
        } else {
            $this->assertSame('لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.', $results[0]['message']);
            $this->assertSame(0, CashClosing::count());
        }
    }

    public function test_deactivating_or_demoting_the_approving_admin(): void
    {
        foreach (['deactivate-staff', 'demote-staff'] as $change) {
            $b = User::factory()->admin()->create();
            $closings = $this->emptyClosings();

            $this->raceActorChange($b, $change, fn (int $n) => ['approve-closing', $closings[$n]->id, (string) $b->id],
                'لم تعد تملك صلاحية اعتماد الإغلاق.', fn () => CashClosing::where('approved_by', $b->id)->pluck('approved_at'));
        }
    }

    public function test_deactivating_or_demoting_the_correcting_admin(): void
    {
        foreach (['deactivate-staff', 'demote-staff'] as $change) {
            $b = User::factory()->admin()->create();
            $closings = $this->emptyClosings();

            $this->raceActorChange($b, $change, fn (int $n) => ['adjust-closing', $closings[$n]->id, (string) $b->id],
                'لم تعد تملك صلاحية إضافة قيد تصحيح.', fn () => CashClosingAdjustment::where('created_by', $b->id)->pluck('created_at'));
        }
    }

    /**
     * Deterministic version: another admin deactivates or demotes B in a
     * transaction that is not committed yet (holding B's row lock, or
     * SQLite's write lock). B's request, already authorised with B loaded as
     * active admin, starts and must wait on that lock. Once the change
     * commits, the request has to re-read B on the locked row and refuse:
     * without that re-check it would be recorded by an account that had
     * just lost the right.
     */
    public function test_an_operation_waiting_on_its_actors_row_is_refused_once_the_change_commits(): void
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $admin = User::query()->orderBy('id')->first();

        $cases = [
            'refund' => [fn (User $b) => ['refund-as', Payment::factory()->paid()->create(['amount' => '50.00'])->id, (string) $b->id],
                'لم تعد تملك صلاحية استرداد الدفعات.', fn (User $b) => Refund::where('refunded_by', $b->id)->count()],
            'close for another' => [function (User $b) {
                $cashier = User::factory()->cashier()->create();
                Payment::factory()->paid()->create(['amount' => '10.00', 'paid_by' => $cashier->id]);

                return ['close-cash-for', $cashier->id, (string) $b->id];
            }, null, fn (User $b) => CashClosing::where('closed_by', $b->id)->count()],
            'approve' => [fn (User $b) => ['approve-closing', $this->emptyClosings()->first()->id, (string) $b->id],
                'لم تعد تملك صلاحية اعتماد الإغلاق.', fn (User $b) => CashClosing::where('approved_by', $b->id)->count()],
            'correct' => [fn (User $b) => ['adjust-closing', $this->emptyClosings()->first()->id, (string) $b->id],
                'لم تعد تملك صلاحية إضافة قيد تصحيح.', fn (User $b) => CashClosingAdjustment::where('created_by', $b->id)->count()],
        ];

        foreach ($cases as $name => [$operation, $refusal, $recorded]) {
            foreach (['deactivate', 'demote'] as $change) {
                $b = User::factory()->admin()->create();
                [$action, $id, $key] = $operation($b);
                $expected = $refusal ?? ($change === 'deactivate' ? 'لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.' : 'لم تعد تملك صلاحية إغلاق صندوق موظف آخر.');

                $result = $this->runWhileActorChangeIsUncommitted($admin, $b, $change, $action, $id, $key, "{$name} / {$change}");

                $this->assertSame(['business', $expected], [$result['result'], $result['message']], "{$name} / {$change}");
                $this->assertSame(0, $recorded($b), "{$name} / {$change}");
            }
        }

        // A staff member closing their own drawer while being deactivated.
        $cashier = User::factory()->cashier()->create();
        Payment::factory()->paid()->create(['amount' => '10.00', 'paid_by' => $cashier->id]);
        $result = $this->runWhileActorChangeIsUncommitted($admin, $cashier, 'deactivate', 'close-cash', $cashier->id, 'own', 'close own / deactivate');
        $this->assertSame(['business', 'لم تعد تملك صلاحية إغلاق الصندوق، فحسابك معطّل.'], [$result['result'], $result['message']]);
        $this->assertSame(0, CashClosing::where('user_id', $cashier->id)->count());
    }

    // ---- Self-approval of an admin's own closing (owner's rule) --------
    //
    // Admin A may approve their own closing only while no other admin is
    // active. The decision must hold against B being deactivated or demoted
    // at the same moment.

    /**
     * Deterministic: A deactivates or demotes B in a transaction that is not
     * committed yet. A's self-approval starts and must wait on the admins'
     * rows. If the change commits, A is now the only active admin and may
     * approve; if it is rolled back, B is still an active admin and the
     * approval is refused.
     */
    public function test_self_approval_waits_for_a_change_of_the_other_admin_and_decides_on_its_outcome(): void
    {
        $a = User::query()->orderBy('id')->first();
        $b = User::factory()->admin()->create();
        $closings = $this->ownClosings($a, 4);

        foreach ([['deactivate', true], ['deactivate', false], ['demote', true], ['demote', false]] as $n => [$change, $commit]) {
            $label = "{$change} ".($commit ? 'committed' : 'rolled back');
            $result = $this->runWhileActorChangeIsUncommitted($a, $b, $change, 'approve-closing', $closings[$n]->id, (string) $a->id, $label, $commit);

            $this->assertSame($commit ? ['ok', ''] : ['business', CashClosingService::SELF_APPROVAL_REFUSED], [$result['result'], $result['message']], $label);
            $this->assertSame($commit ? CashClosing::STATUS_APPROVED : CashClosing::STATUS_SUBMITTED, $closings[$n]->fresh()->status, $label);

            DB::table('users')->where('id', $b->id)->update(['is_active' => true, 'role' => User::ROLE_ADMIN]);
        }
    }

    public function test_self_approvals_racing_the_other_admins_deactivation_or_demotion_never_bypass_the_rule(): void
    {
        $a = User::query()->orderBy('id')->first();

        foreach (['deactivate-staff', 'demote-staff'] as $change) {
            $b = User::factory()->admin()->create();
            $closings = $this->ownClosings($a, self::WORKERS / 2);

            // Half the workers: A approves one of A's own closings; the other
            // half: A deactivates or demotes B.
            $results = $this->runParallel(fn (int $i) => $i % 2 === 0
                ? ['approve-closing', $closings[intdiv($i, 2)]->id, (string) $a->id]
                : [$change, $b->id, (string) $a->id]);
            $summary = $change.' '.json_encode($results, JSON_UNESCAPED_UNICODE);

            $this->assertSame(0, count(array_filter($results, fn ($r) => $r['result'] === 'error')), $summary);
            foreach ($results as $i => $result) {
                if ($i % 2 === 0 && $result['result'] === 'business') {
                    $this->assertSame(CashClosingService::SELF_APPROVAL_REFUSED, $result['message'], $summary);
                }
            }

            // Every self-approval happened once B no longer counted.
            $fresh = $b->fresh();
            $changedAt = $change === 'deactivate-staff' ? $fresh->deactivated_at : $fresh->updated_at;
            foreach ($closings as $closing) {
                $closing = $closing->fresh();
                if ($closing->isApproved()) {
                    $this->assertSame($a->id, $closing->approved_by, $summary);
                    $this->assertFalse($closing->approved_at->lessThan($changedAt), "Approved at {$closing->approved_at} while B still counted (changed at {$changedAt}). {$summary}");
                }
            }
            $this->assertSame(count(array_filter($results, fn ($r, $i) => $i % 2 === 0 && $r['result'] === 'ok', ARRAY_FILTER_USE_BOTH)),
                $closings->filter(fn ($c) => $c->fresh()->isApproved())->count(), $summary);
        }
    }

    /** $count submitted closings of $owner's own drawer, for consecutive past days, oldest first. */
    private function ownClosings(User $owner, int $count): Collection
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $last = CashClosing::where('user_id', $owner->id)->max('business_date');
        $first = $last === null ? BusinessDay::todayImmutable()->subDays(30) : Carbon::parse($last)->addDay();

        return collect(range(0, $count - 1))->map(fn (int $n) => app(CashClosingService::class)
            ->close($owner, $owner, $first->copy()->addDays($n)->format('Y-m-d'), '0'));
    }

    /** @return array{result: string, message: string} */
    private function runWhileActorChangeIsUncommitted(User $admin, User $actor, string $change, string $action, int $id, string $key, string $label, bool $commit = true): array
    {
        DB::beginTransaction();
        $change === 'deactivate'
            ? app(StaffService::class)->setActive($admin, $actor, false)
            : app(StaffService::class)->updateStaff($admin, $actor, $actor->name, User::ROLE_CASHIER);

        $worker = $this->worker($action, $id, $key, microtime(true));
        $worker->start();

        usleep(1_500_000);
        $this->assertTrue($worker->isRunning(), "{$label}: the request should wait for the account change: ".$worker->getOutput().$worker->getErrorOutput());

        $commit ? DB::commit() : DB::rollBack();
        $worker->wait();

        return $this->parse($worker);
    }

    /** Four empty closings of today, by four new cashiers, closed by the first admin. */
    private function emptyClosings(): Collection
    {
        config(['app.cash_closing_start_date' => '2000-01-01']);
        $admin = User::query()->orderBy('id')->first();

        return collect(range(1, self::WORKERS / 2))->map(fn () => app(CashClosingService::class)
            ->close(User::factory()->cashier()->create(), $admin, BusinessDay::todayString(), '0'));
    }

    /**
     * @param  callable(int): array{0: string, 1: int, 2: string}  $operation  the n-th operation (0..3), run as $actor
     * @param  callable(): Collection<int, mixed>  $recordedAt  when each record $actor made was written, read after the race
     */
    private function raceActorChange(User $actor, string $change, callable $operation, string $refusal, callable $recordedAt): void
    {
        $admin = User::query()->orderBy('id')->first();
        $results = $this->runParallel(fn (int $i) => $i % 2 === 0 ? $operation(intdiv($i, 2)) : [$change, $actor->id, (string) $admin->id]);
        $summary = $change.' '.json_encode($results, JSON_UNESCAPED_UNICODE);

        $this->assertSame(0, count(array_filter($results, fn ($r) => $r['result'] === 'error')), $summary);

        $fresh = $actor->fresh();
        $changedAt = $change === 'deactivate-staff' ? $fresh->deactivated_at : $fresh->updated_at;
        $this->assertTrue($change === 'deactivate-staff' ? ! $fresh->is_active : $fresh->role === User::ROLE_CASHIER, $summary);

        $operations = array_values(array_filter($results, fn ($r, $i) => $i % 2 === 0, ARRAY_FILTER_USE_BOTH));
        $ok = count(array_filter($operations, fn ($r) => $r['result'] === 'ok'));
        foreach ($operations as $result) {
            if ($result['result'] === 'business') {
                $this->assertSame($refusal, $result['message'], $summary);
            }
        }

        // Every operation that succeeded is recorded, and none was written
        // after the change committed.
        $times = $recordedAt();
        $this->assertCount($ok, $times, $summary);
        foreach ($times as $time) {
            $this->assertFalse(Carbon::parse($time)->greaterThan($changedAt), "Recorded at {$time}, after the change at {$changedAt}. {$summary}");
        }
    }

    /**
     * @param  callable(int): array{0: string, 1: int, 2: string}  $args
     * @return list<array{result: string, message: string}>
     */
    public function test_creating_discounts_on_a_plan_while_it_is_deleted_never_leaves_a_discount_without_its_plan(): void
    {
        $plan = Plan::factory()->create();

        // Worker 3 deletes the plan; the others point a new discount at it.
        $results = $this->runParallel(fn (int $i) => [$i === 3 ? 'delete-plan' : 'create-discount', $plan->id, "discount-$i"]);
        $summary = json_encode($results, JSON_UNESCAPED_UNICODE);

        $this->assertSame([], array_values(array_filter($results, fn ($r) => $r['result'] === 'error')), $summary);
        $creates = array_values(array_filter($results, fn ($r, $i) => $i !== 3, ARRAY_FILTER_USE_BOTH));
        $deletes = [$results[3]];
        $created = count(array_filter($creates, fn ($r) => $r['result'] === 'ok'));
        $this->assertSame($created, Discount::count(), $summary);

        if (Plan::whereKey($plan->id)->exists()) {
            // A discount got in first: the delete saw it and was refused.
            $this->assertGreaterThan(0, $created, $summary);
            $this->assertStringContainsString('مرتبطة بخصومات', $deletes[0]['message'], $summary);
        } else {
            // The plan went first: every discount was refused with a message.
            $this->assertSame(0, $created, $summary);
            $this->assertSame('ok', $deletes[0]['result'], $summary);
            foreach ($creates as $result) {
                $this->assertStringContainsString('الباقة المحددة غير موجودة', $result['message'], $summary);
            }
        }
    }

    private function discount(int $basisPoints = 1000): Discount
    {
        return Discount::factory()->create(['percent_bp' => $basisPoints, 'plan_id' => Plan::query()->orderBy('id')->value('id')]);
    }

    /**
     * Every snapshot matches its invoice and the discount's current value:
     * once a discount has been used, its value never changed.
     */
    private function assertSnapshotsMatch(Discount $discount): void
    {
        $discount->refresh();
        foreach (PaymentDiscount::with('payment')->get() as $snapshot) {
            $this->assertSame($snapshot->payment->amount, $snapshot->net_amount);
            $this->assertSame([$discount->type, $discount->percent_bp, $discount->plan_id], [$snapshot->type, $snapshot->percent_bp, (int) $snapshot->payment->subscription->plan_id]);
            // 30.00 at 10% = 27.00, at 20% = 24.00.
            $this->assertSame($discount->percent_bp === 1000 ? '27.00' : '24.00', $snapshot->net_amount);
        }
    }

    public function test_a_value_change_waiting_for_an_invoice_sees_its_committed_snapshot(): void
    {
        $discount = $this->discount();
        $member = Member::factory()->create();
        $admin = User::query()->orderBy('id')->firstOrFail();

        // "Request A" applies the discount like the service: it holds the
        // shared lock on the discount and has written the invoice and its
        // snapshot, not committed yet.
        DB::beginTransaction();
        if (DB::getDriverName() === 'sqlite') {
            DB::table('members')->where('id', $member->id)->update(['id' => DB::raw('id')]);
        }
        Discount::whereKey($discount->id)->sharedLock()->firstOrFail();
        $payment = Payment::factory()->for($member)->create(['status' => 'unpaid', 'amount' => '27.00']);
        $snapshot = new PaymentDiscount;
        $snapshot->forceFill([
            'payment_id' => $payment->id, 'discount_id' => $discount->id, 'applied_by' => $admin->id, 'name' => $discount->name,
            'type' => 'percent', 'percent_bp' => 1000, 'list_amount' => '30.00', 'discount_amount' => '3.00', 'net_amount' => '27.00',
        ])->save();

        // "Request B" changes the discount's value. On PostgreSQL and MySQL
        // its transaction first reads payment_discounts without a lock, so
        // under MySQL's REPEATABLE READ its read view predates A's commit;
        // isUsed() must still see A's snapshot (a locking read). SQLite has
        // one writer at a time, so B is the plain service call there.
        $action = DB::getDriverName() === 'sqlite' ? 'update-discount' : 'update-discount-after-read';
        $worker = $this->worker($action, $discount->id, '-', microtime(true));
        $worker->start();

        usleep(1_500_000);
        $this->assertTrue($worker->isRunning(), 'B should wait for the discount lock: '.$worker->getOutput().$worker->getErrorOutput());

        DB::commit();
        $worker->wait();

        $result = $this->parse($worker);
        $this->assertSame('business', $result['result'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('لا يمكن تغيير نوع الخصم أو قيمته أو باقته بعد استخدامه', $result['message']);
        $this->assertSame(1000, $discount->fresh()->percent_bp);
        $this->assertSame('27.00', PaymentDiscount::sole()->net_amount);
    }

    public function test_applying_a_discount_while_its_value_is_changed_never_leaves_a_used_discount_changed(): void
    {
        $discount = $this->discount();
        $members = Member::factory()->count(self::WORKERS)->create();
        $updaters = [2, 5];
        $action = fn (int $i) => in_array($i, $updaters, true)
            ? [DB::getDriverName() === 'sqlite' ? 'update-discount' : 'update-discount-after-read', $discount->id, '-']
            : ['create-discounted', $members[$i]->id, (string) $discount->id];

        $results = $this->runParallel($action);
        $summary = json_encode($results, JSON_UNESCAPED_UNICODE);

        $this->assertSame([], array_values(array_filter($results, fn ($r) => $r['result'] === 'error')), $summary);
        $creates = array_values(array_filter($results, fn ($r, $i) => ! in_array($i, $updaters, true), ARRAY_FILTER_USE_BOTH));
        $this->assertSame(['ok'], array_values(array_unique(array_column($creates, 'result'))), $summary);
        foreach ($updaters as $i) {
            if ($results[$i]['result'] !== 'ok') {
                $this->assertStringContainsString('بعد استخدامه', $results[$i]['message'], $summary);
            }
        }

        $this->assertSame(count($creates), PaymentDiscount::count(), $summary);
        $this->assertSame(count($creates), Payment::count(), $summary);
        $this->assertSnapshotsMatch($discount);
    }

    public function test_applying_a_discount_while_it_is_disabled(): void
    {
        $discount = $this->discount();
        $members = Member::factory()->count(self::WORKERS)->create();

        $results = $this->runParallel(fn (int $i) => $i === 3 ? ['deactivate-discount', $discount->id, '-'] : ['create-discounted', $members[$i]->id, (string) $discount->id]);
        $summary = json_encode($results, JSON_UNESCAPED_UNICODE);

        $this->assertSame('ok', $results[3]['result'], $summary);
        $this->assertFalse($discount->fresh()->is_active);
        $created = 0;
        foreach ($results as $i => $result) {
            if ($i === 3) {
                continue;
            }
            $this->assertContains($result['result'], ['ok', 'business'], $summary);
            if ($result['result'] === 'business') {
                $this->assertSame('هذا الخصم معطّل.', $result['message'], $summary);
            } else {
                $created++;
            }
        }
        $this->assertSame([$created, $created, $created], [PaymentDiscount::count(), Payment::count(), Subscription::count()], $summary);
        $this->assertSnapshotsMatch($discount);
    }

    public function test_applying_a_discount_while_it_is_deleted(): void
    {
        $discount = $this->discount();
        $members = Member::factory()->count(self::WORKERS)->create();

        $results = $this->runParallel(fn (int $i) => $i === 3 ? ['delete-discount', $discount->id, '-'] : ['create-discounted', $members[$i]->id, (string) $discount->id]);
        $summary = json_encode($results, JSON_UNESCAPED_UNICODE);

        $this->assertSame([], array_values(array_filter($results, fn ($r) => $r['result'] === 'error')), $summary);
        $creates = array_values(array_filter($results, fn ($r, $i) => $i !== 3, ARRAY_FILTER_USE_BOTH));
        $created = count(array_filter($creates, fn ($r) => $r['result'] === 'ok'));

        if (Discount::whereKey($discount->id)->exists()) {
            // An invoice used it first: the delete saw the snapshot.
            $this->assertGreaterThan(0, $created, $summary);
            $this->assertStringContainsString('لا يمكن حذف خصم استُخدم', $results[3]['message'], $summary);
        } else {
            $this->assertSame([0, 'ok'], [$created, $results[3]['result']], $summary);
        }
        foreach ($creates as $result) {
            if ($result['result'] !== 'ok') {
                $this->assertSame('الخصم المحدد غير موجود.', $result['message'], $summary);
            }
        }
        $this->assertSame([$created, $created, $created], [PaymentDiscount::count(), Payment::count(), Subscription::count()], $summary);
    }

    public function test_a_parallel_double_submit_with_a_discount_issues_one_invoice_and_one_snapshot(): void
    {
        $discount = $this->discount();
        $member = Member::factory()->create();

        $results = $this->runParallel(fn () => ['create-discounted', $member->id, $discount->id.':same-form']);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame([1, 1, 1], [Subscription::count(), Payment::count(), PaymentDiscount::count()]);
        $this->assertSame('27.00', Payment::sole()->amount);
    }

    public function test_parallel_discounted_renewals_create_one_invoice_and_one_snapshot(): void
    {
        $discount = $this->discount();
        $subscription = Subscription::factory()->create(['status' => 'active', 'plan_id' => $discount->plan_id]);

        $results = $this->runParallel(fn (int $i) => ['renew-discounted', $subscription->id, $discount->id.":renew-$i"]);

        $this->assertResults($results, ok: 1, business: self::WORKERS - 1);
        $this->assertSame([1, 1], [Payment::where('subscription_id', $subscription->id)->count(), PaymentDiscount::count()]);
        $this->assertSnapshotsMatch($discount);
    }

    private function runParallel(callable $args): array
    {
        $startAt = microtime(true) + 2.0;
        $workers = [];

        for ($i = 0; $i < self::WORKERS; $i++) {
            [$action, $id, $key] = $args($i);
            $workers[$i] = $this->worker($action, $id, $key, $startAt);
            $workers[$i]->start();
        }

        return array_map(function (Process $worker) {
            $worker->wait();

            return $this->parse($worker);
        }, $workers);
    }

    private function worker(string $action, int $id, string $key, float $startAt): Process
    {
        return new Process(
            [PHP_BINARY, base_path('tests/Concurrency/worker.php'), $action, (string) $id, $key, sprintf('%.6F', $startAt)],
            base_path(),
            timeout: 60,
        );
    }

    /**
     * @return array{result: string, message: string}
     */
    private function parse(Process $worker): array
    {
        $decoded = json_decode(trim($worker->getOutput()), true);

        $this->assertIsArray($decoded, 'Worker output: '.$worker->getOutput().$worker->getErrorOutput());

        return $decoded;
    }

    /**
     * @param  list<array{result: string, message: string}>  $results
     */
    private function assertResults(array $results, int $ok, int $business): void
    {
        $summary = json_encode($results, JSON_UNESCAPED_UNICODE);

        $this->assertSame($ok, count(array_filter($results, fn ($r) => $r['result'] === 'ok')), $summary);
        $this->assertSame($business, count(array_filter($results, fn ($r) => $r['result'] === 'business')), $summary);
        $this->assertSame(0, count(array_filter($results, fn ($r) => $r['result'] === 'error')), $summary);
    }
}
