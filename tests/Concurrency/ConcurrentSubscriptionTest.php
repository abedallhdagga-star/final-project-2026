<?php

namespace Tests\Concurrency;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\DatabaseMigrations;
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

    /**
     * @param  callable(int): array{0: string, 1: int, 2: string}  $args
     * @return list<array{result: string, message: string}>
     */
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
