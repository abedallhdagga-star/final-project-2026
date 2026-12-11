<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;
use Throwable;

/**
 * Migration 000015 (trigger refusing changes to payments.amount) on a
 * database with financial history: up() and down() read, change and
 * delete no row; down() removes only the trigger (and the PostgreSQL
 * function), can run twice, and up() can run again after it.
 */
class PaymentAmountMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const TRIGGER = 'prevent_update_payments_amount';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_11_000015_prevent_payment_amount_changes.php');
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(['users', 'members', 'plans', 'subscriptions', 'payments', 'refunds'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    /** @return list<string> */
    private function triggerNames(): array
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->pluck('name'),
            'pgsql' => collect(DB::select('select tgname as name from pg_trigger where not tgisinternal'))->pluck('name'),
            default => collect(DB::select('select trigger_name as name from information_schema.triggers where trigger_schema = database()'))->pluck('name'),
        };

        return $names->sort()->values()->all();
    }

    private function pgFunctionExists(): bool
    {
        return DB::getDriverName() === 'pgsql'
            && DB::scalar("select count(*) from pg_proc where proname = 'prevent_payment_amount_change'") > 0;
    }

    private function seedHistory(): void
    {
        $now = '2026-12-01 09:00:00';
        DB::table('users')->insert(['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'hash', 'role' => 'admin', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('members')->insert(['id' => 1, 'name' => 'عضو', 'phone' => '0590000001', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('subscriptions')->insert(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => 'active', 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payments')->insert([
            ['id' => 1, 'member_id' => 1, 'subscription_id' => 1, 'amount' => '45.00', 'status' => 'paid', 'payment_method' => 'cash', 'paid_at' => $now, 'paid_by' => 1, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'member_id' => 1, 'subscription_id' => 1, 'amount' => '33.33', 'status' => 'unpaid', 'payment_method' => null, 'paid_at' => null, 'paid_by' => null, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 3, 'member_id' => 1, 'subscription_id' => null, 'amount' => '10.50', 'status' => 'refunded', 'payment_method' => 'card', 'paid_at' => $now, 'paid_by' => null, 'duration_days' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('refunds')->insert(['id' => 1, 'payment_id' => 1, 'amount' => '5.00', 'reason' => 'سبب', 'refunded_by' => 1, 'refunded_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** Whether the database accepts the statement (always rolled back). */
    private function accepts(callable $statement): bool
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

        return $accepted;
    }

    public function test_up_and_down_change_no_data_and_down_removes_only_the_trigger(): void
    {
        $this->migration()->down();
        $triggersWithout = $this->triggerNames();
        $schema = DB::getDriverName() === 'sqlite' ? DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all() : null;
        $this->assertFalse($this->pgFunctionExists());

        $this->seedHistory();
        $before = $this->rows();
        $this->assertTrue($this->accepts(fn () => DB::table('payments')->where('id', 1)->update(['amount' => '1.00'])));

        $this->migration()->up();

        $this->assertSame($before, $this->rows());
        $this->assertSame([...$triggersWithout, self::TRIGGER], $this->sortedLike($this->triggerNames(), $triggersWithout));
        $this->assertFalse($this->accepts(fn () => DB::table('payments')->where('id', 1)->update(['amount' => '1.00'])));
        $this->assertFalse($this->accepts(fn () => DB::table('payments')->update(['amount' => '0.01'])));
        $this->assertTrue($this->accepts(fn () => DB::table('payments')->where('id', 2)->update(['status' => 'cancelled'])));

        $this->migration()->down();
        $this->migration()->down(); // safe to repeat

        $this->assertSame($before, $this->rows());
        $this->assertSame($triggersWithout, $this->triggerNames());
        $this->assertFalse($this->pgFunctionExists());
        if ($schema !== null) {
            $this->assertSame($schema, DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all());
        }

        $this->migration()->up();
        $this->assertSame($before, $this->rows());
        $this->assertFalse($this->accepts(fn () => DB::table('payments')->where('id', 2)->update(['amount' => '33.34'])));
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $first
     * @return list<string>
     */
    private function sortedLike(array $names, array $first): array
    {
        return [...array_values(array_intersect($names, $first)), ...array_values(array_diff($names, $first))];
    }
}
