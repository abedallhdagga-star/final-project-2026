<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\Feature\Database\Concerns\WithoutPaymentDiscounts;
use Tests\TestCase;
use Throwable;

/**
 * The cancellation and refunds migrations on a database with history:
 * rows stay identical, constraints and delete triggers stay, and rollback
 * refuses once cancellations or refunds exist. No row is ever deleted.
 */
class CancellationMigrationTest extends TestCase
{
    use DatabaseMigrations, WithoutPaymentDiscounts;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/'.$file);
    }

    private function cancellation(): Migration
    {
        return $this->migration('2026_12_10_000008_add_cancellation_to_payments_and_subscriptions.php');
    }

    private function refunds(): Migration
    {
        return $this->migration('2026_12_10_000009_create_refunds_table.php');
    }

    private function reportIndexes(): Migration
    {
        return $this->migration('2026_12_10_000010_add_report_indexes.php');
    }

    private function refundSource(): Migration
    {
        return $this->migration('2026_12_10_000012_add_refund_source_and_method.php');
    }

    private function cashClosing(): Migration
    {
        return $this->migration('2026_12_10_000013_create_cash_closing_tables.php');
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        return collect(['users', 'members', 'plans', 'subscriptions', 'payments'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()
                ->map(fn ($row) => collect((array) $row)->except(['cancelled_at', 'cancelled_by', 'cancellation_reason'])->all())->all()])
            ->all();
    }

    private function triggerNames(): array
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->pluck('name'),
            'pgsql' => collect(DB::select('select tgname as name from pg_trigger where not tgisinternal'))->pluck('name'),
            default => collect(DB::select('select trigger_name as name from information_schema.triggers where trigger_schema = database()'))->pluck('name'),
        };

        return $names->filter(fn ($name) => str_starts_with($name, 'prevent_'))->sort()->values()->all();
    }

    private function seedHistory(): void
    {
        $now = '2026-12-01 09:00:00';
        DB::table('users')->insert(['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'x', 'role' => 'admin', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        foreach (range(1, 4) as $i) {
            DB::table('members')->insert(['id' => $i, 'name' => "عضو {$i}", 'phone' => "059000000{$i}", 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('subscriptions')->insert(['id' => $i, 'member_id' => $i, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => ['active', 'pending', 'frozen', 'cancelled'][$i - 1], 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('payments')->insert(['id' => $i, 'member_id' => $i, 'subscription_id' => $i, 'amount' => '45.00', 'status' => $i === 2 ? 'unpaid' : 'paid', 'payment_method' => $i === 2 ? null : 'cash', 'paid_at' => $i === 2 ? null : $now, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('payments')->insert(['id' => 5, 'member_id' => 1, 'subscription_id' => null, 'amount' => '10.50', 'status' => 'refunded', 'payment_method' => 'card', 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function assertRefused(callable $statement): void
    {
        $accepted = false;
        try {
            DB::transaction(function () use ($statement, &$accepted) {
                $statement();
                $accepted = true;
                throw new LogicException('rollback');
            });
        } catch (Throwable) {
        }

        $this->assertFalse($accepted, 'The database accepted the statement.');
    }

    private function assertAccepted(callable $statement): void
    {
        try {
            DB::transaction(function () use ($statement) {
                $statement();
                throw new LogicException('rollback');
            });
        } catch (LogicException) {
        }
    }

    public function test_up_and_down_keep_every_row_constraint_and_trigger(): void
    {
        // Later migrations that build on refunds, rolled back first.
        $this->cashClosing()->down();
        $this->refundSource()->down();
        $this->reportIndexes()->down();
        $this->refunds()->down();
        $this->cancellation()->down();
        $triggers = $this->triggerNames();
        $this->seedHistory();
        $before = $this->rows();

        $this->cancellation()->up();
        $this->refunds()->up();

        $this->assertSame($before, $this->rows());
        $this->assertTrue(Schema::hasColumns('payments', ['cancelled_at', 'cancelled_by', 'cancellation_reason']));
        $this->assertTrue(Schema::hasColumns('subscriptions', ['cancelled_at', 'cancelled_by', 'cancellation_reason']));
        $this->assertSame([...$triggers, ...(DB::getDriverName() === 'pgsql' ? ['prevent_delete_refunds', 'prevent_truncate_refunds'] : ['prevent_delete_refunds'])], $this->sortedLike($this->triggerNames(), $triggers));
        $this->assertNull(DB::table('payments')->whereNotNull('cancelled_at')->orWhereNotNull('cancelled_by')->first());

        // The status constraint now allows 'cancelled' and still rejects
        // anything else; the new foreign key to users is enforced.
        $this->assertAccepted(fn () => DB::table('payments')->where('id', 2)->update(['status' => 'cancelled']));
        $this->assertRefused(fn () => DB::table('payments')->where('id', 2)->update(['status' => 'bogus']));
        $this->assertRefused(fn () => DB::table('payments')->where('id', 2)->update(['cancelled_by' => 999]));
        $this->assertRefused(fn () => DB::table('subscriptions')->where('id', 2)->update(['cancelled_by' => 999]));
        $this->assertRefused(fn () => DB::table('subscriptions')->where('id', 2)->update(['status' => 'bogus']));
        $this->assertRefused(fn () => DB::table('payments')->where('id', 5)->delete());
        $this->assertRefused(fn () => DB::table('subscriptions')->where('id', 1)->delete());

        // Rolling back without any cancellation restores the old schema and keeps the rows.
        $this->refunds()->down();
        $this->cancellation()->down();
        $this->assertSame($before, $this->rows());
        $this->assertFalse(Schema::hasColumn('payments', 'cancelled_at'));
        $this->assertFalse(Schema::hasColumn('subscriptions', 'cancelled_at'));
        $this->assertSame($triggers, $this->triggerNames());
        $this->assertRefused(fn () => DB::table('payments')->where('id', 2)->update(['status' => 'cancelled']));
        $this->assertRefused(fn () => DB::table('payments')->where('id', 5)->delete());

        $this->cancellation()->up();
        $this->refunds()->up();
        $this->reportIndexes()->up();
        $this->refundSource()->up();
        $this->cashClosing()->up();
        $this->assertSame($before, $this->rows());
    }

    public function test_rollback_is_refused_once_cancellations_or_refunds_exist(): void
    {
        $this->seedHistory();
        DB::table('payments')->where('id', 2)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => 1, 'cancellation_reason' => 'سبب']);
        DB::table('refunds')->insert(['payment_id' => 1, 'amount' => '5.00', 'reason' => 'سبب', 'refunded_by' => 1, 'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->rows();

        // Outside the throwaway test databases, rollback must not erase history.
        $this->app['env'] = 'production';
        try {
            foreach ([$this->refunds(), $this->cancellation()] as $migration) {
                try {
                    $migration->down();
                    $this->fail('Rollback ran although history exists.');
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('Rollback refused, nothing was changed', $e->getMessage());
                }
            }
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame($before, $this->rows());
        $this->assertSame(1, DB::table('refunds')->count());
        $this->assertSame('سبب', DB::table('payments')->where('id', 2)->value('cancellation_reason'));
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $first
     * @return list<string>
     */
    private function sortedLike(array $names, array $first): array
    {
        return [...$first, ...array_values(array_diff($names, $first))];
    }
}
