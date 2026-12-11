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
 * Migration 000011 on a database with history: existing accounts stay
 * active, existing rows keep NULL actors, nothing else changes, rollback
 * restores the old schema, and rollback is refused once data was recorded.
 */
class StaffAccountsMigrationTest extends TestCase
{
    use DatabaseMigrations, WithoutPaymentDiscounts;

    private const NEW_COLUMNS = ['is_active', 'must_change_password', 'deactivated_at', 'deactivated_by', 'created_by', 'paid_by'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_10_000011_add_staff_accounts_and_operation_actors.php');
    }

    /** @return array<string, list<array<string, mixed>>> rows without the new columns */
    private function rows(): array
    {
        return collect(['users', 'members', 'plans', 'subscriptions', 'payments', 'refunds'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()
                ->map(fn ($row) => collect((array) $row)->except(self::NEW_COLUMNS)->all())->all()])
            ->all();
    }

    private function triggerNames(): array
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->pluck('name'),
            'pgsql' => collect(DB::select('select tgname as name from pg_trigger where not tgisinternal'))->pluck('name'),
            default => collect(DB::select('select trigger_name as name from information_schema.triggers where trigger_schema = database()'))->pluck('name'),
        };

        return $names->sort()->values()->all();
    }

    private function seedHistory(): void
    {
        $now = '2026-12-01 09:00:00';
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'hash-a', 'remember_token' => 'tok-a', 'role' => 'admin', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'كاشير', 'email' => 'c@example.com', 'password' => 'hash-c', 'remember_token' => null, 'role' => 'cashier', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        foreach (range(1, 3) as $i) {
            DB::table('members')->insert(['id' => $i, 'name' => "عضو {$i}", 'phone' => "059000000{$i}", 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('subscriptions')->insert(['id' => $i, 'member_id' => $i, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => ['active', 'pending', 'cancelled'][$i - 1], 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('payments')->insert(['id' => $i, 'member_id' => $i, 'subscription_id' => $i, 'amount' => '45.00', 'status' => ['paid', 'unpaid', 'cancelled'][$i - 1], 'payment_method' => $i === 1 ? 'cash' : null, 'paid_at' => $i === 1 ? $now : null, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('payments')->where('id', 3)->update(['cancelled_at' => $now, 'cancelled_by' => 2, 'cancellation_reason' => 'سبب']);
        DB::table('refunds')->insert(['id' => 1, 'payment_id' => 1, 'amount' => '5.00', 'reason' => 'سبب', 'refunded_by' => 1, 'refunded_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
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

    public function test_up_keeps_every_row_and_existing_accounts_active(): void
    {
        $this->migration()->down();
        $triggers = $this->triggerNames();
        $this->seedHistory();
        $before = $this->rows();

        $this->migration()->up();

        $this->assertSame($before, $this->rows());
        $this->assertSame($triggers, $this->triggerNames());
        $this->assertEquals([[1, 0, null, null], [1, 0, null, null]], DB::table('users')->orderBy('id')->get()
            ->map(fn ($u) => [(int) $u->is_active, (int) $u->must_change_password, $u->deactivated_at, $u->deactivated_by])->all());
        $this->assertSame(0, DB::table('subscriptions')->whereNotNull('created_by')->count());
        $this->assertSame(0, DB::table('payments')->where(fn ($q) => $q->whereNotNull('created_by')->orWhereNotNull('paid_by'))->count());

        // Existing constraints still hold, and the new keys are enforced.
        $this->assertRefused(fn () => DB::table('users')->where('id', 2)->update(['role' => 'owner']));
        $this->assertRefused(fn () => DB::table('payments')->where('id', 2)->update(['status' => 'bogus']));
        $this->assertRefused(fn () => DB::table('payments')->where('id', 2)->delete());
        foreach ([['users', 'deactivated_by'], ['subscriptions', 'created_by'], ['payments', 'created_by'], ['payments', 'paid_by']] as [$table, $column]) {
            $this->assertRefused(fn () => DB::table($table)->where('id', 2)->update([$column => 999]));
        }
        $this->assertSame(['users.deactivated_by' => 'restrict'], collect(Schema::getForeignKeys('users'))
            ->mapWithKeys(fn ($fk) => ['users.'.implode(',', $fk['columns']) => strtolower($fk['on_delete'])])->all());
    }

    public function test_down_restores_the_old_schema_and_rows(): void
    {
        $this->migration()->down();
        $triggers = $this->triggerNames();
        $this->seedHistory();
        $before = $this->rows();
        $schema = DB::getDriverName() === 'sqlite' ? DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all() : null;

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($before, $this->rows());
        $this->assertSame($triggers, $this->triggerNames());
        foreach (['users' => ['is_active', 'must_change_password', 'deactivated_at', 'deactivated_by'], 'subscriptions' => ['created_by'], 'payments' => ['created_by', 'paid_by']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column} still exists.");
            }
        }
        if ($schema !== null) {
            $this->assertSame($schema, DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all());
        }

        $this->migration()->up();
        $this->assertSame($before, $this->rows());
    }

    public function test_rollback_is_refused_once_anything_was_recorded(): void
    {
        $this->seedHistory();
        DB::table('payments')->where('id', 1)->update(['created_by' => 1, 'paid_by' => 2]);
        $before = $this->rows();

        $this->app['env'] = 'production';
        try {
            $this->migration()->down();
            $this->fail('Rollback ran although actors were recorded.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback refused, nothing was changed', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame($before, $this->rows());
        $this->assertSame([1, 2], [(int) DB::table('payments')->where('id', 1)->value('created_by'), (int) DB::table('payments')->where('id', 1)->value('paid_by')]);
    }
}
