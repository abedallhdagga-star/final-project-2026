<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Database\Concerns\WithoutPaymentDiscounts;
use Tests\TestCase;

/**
 * Runs the foreign key migration against a database that already holds
 * data, on whichever database the suite runs on (CI runs it on SQLite,
 * PostgreSQL and MySQL), and checks that up() and down() change only the
 * delete rules: every row, column and index stays the same.
 *
 * Uses DatabaseMigrations instead of RefreshDatabase because the
 * migration must run outside a transaction (SQLite ignores
 * PRAGMA foreign_keys inside one).
 */
class RestrictDeletesMigrationTest extends TestCase
{
    use DatabaseMigrations, WithoutPaymentDiscounts;

    private const FILE = '2026_12_10_000004_restrict_deletes_on_financial_foreign_keys.php';

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::FILE);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $state = [];
        foreach (['members', 'plans', 'subscriptions', 'payments'] as $table) {
            $state['rows'][$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            $state['columns'][$table] = Schema::getColumns($table);
            $state['indexes'][$table] = collect(Schema::getIndexes($table))->sortBy('name')->values()->all();
        }

        return $state;
    }

    /**
     * @return array<string, string>
     */
    private function deleteRules(): array
    {
        return collect(['subscriptions', 'payments'])
            ->flatMap(fn (string $table) => collect(Schema::getForeignKeys($table))
                ->mapWithKeys(fn (array $fk) => [$table.'.'.implode(',', $fk['columns']) => strtolower($fk['on_delete'])]))
            // Only the keys this migration changes (later migrations add
            // cancelled_by keys to users, which are always RESTRICT).
            ->reject(fn (string $rule, string $key) => preg_match('/\.(cancelled_by|created_by|paid_by)$/', $key) === 1)
            ->sortKeys()
            ->all();
    }

    private function seedHistory(): void
    {
        $now = now()->toDateTimeString();
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

        foreach (range(1, 5) as $i) {
            DB::table('members')->insert(['id' => $i, 'name' => "عضو {$i}", 'phone' => "059000000{$i}", 'email' => null, 'status' => $i === 5 ? 'inactive' : 'active', 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $i === 4 ? $now : null]);
            DB::table('subscriptions')->insert(['id' => $i, 'member_id' => $i, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => ['active', 'expired', 'cancelled', 'expired', 'pending'][$i - 1], 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('payments')->insert(['member_id' => $i, 'subscription_id' => $i, 'amount' => '45.00', 'status' => $i === 5 ? 'unpaid' : 'paid', 'payment_method' => $i === 5 ? null : 'cash', 'paid_at' => $i === 5 ? null : $now, 'notes' => 'رسوم', 'idempotency_key' => "key-{$i}", 'created_at' => $now, 'updated_at' => $now]);
            DB::table('payments')->insert(['member_id' => $i, 'subscription_id' => null, 'amount' => '10.50', 'status' => 'refunded', 'payment_method' => 'card', 'paid_at' => $now, 'notes' => null, 'idempotency_key' => null, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function test_up_and_down_change_only_the_delete_rules_and_keep_every_row(): void
    {
        $migration = $this->migration();

        // Go back to the old rules, then fill the tables.
        $migration->down();
        $this->assertSame([
            'payments.member_id' => 'cascade',
            'payments.subscription_id' => 'set null',
            'subscriptions.member_id' => 'cascade',
            'subscriptions.plan_id' => 'restrict',
        ], $this->deleteRules());

        $this->seedHistory();
        $before = $this->state();
        $this->assertCount(10, $before['rows']['payments']);

        $migration->up();

        $this->assertSame($before, $this->state());
        $this->assertSame([
            'payments.member_id' => 'restrict',
            'payments.subscription_id' => 'restrict',
            'subscriptions.member_id' => 'restrict',
            'subscriptions.plan_id' => 'restrict',
        ], $this->deleteRules());

        // down() keeps every row too.
        $migration->down();
        $this->assertSame($before, $this->state());

        $migration->up();
        $this->assertSame($before, $this->state());
    }

    public function test_status_checks_still_reject_invalid_values_after_the_migration(): void
    {
        $this->seedHistory();

        $this->expectException(QueryException::class);

        DB::table('payments')->where('id', 1)->update(['status' => 'deleted']);
    }

    public function test_hard_deletes_are_refused_after_the_migration(): void
    {
        $this->seedHistory();
        $before = $this->state();

        foreach ([['members', 2], ['subscriptions', 2]] as [$table, $id]) {
            try {
                DB::table($table)->where('id', $id)->delete();
                $this->fail("The database allowed deleting {$table} #{$id}.");
            } catch (QueryException) {
            }
        }

        $this->assertSame($before, $this->state());
    }
}
