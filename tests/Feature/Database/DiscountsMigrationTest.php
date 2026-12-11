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
 * Migration 000016 (discount catalogue) on a database with financial
 * history: no existing row changes, the CHECK constraints and RESTRICT
 * keys hold on SQLite, PostgreSQL and MySQL, down() restores the old
 * schema, and down() is refused once a discount exists.
 */
class DiscountsMigrationTest extends TestCase
{
    use DatabaseMigrations, WithoutPaymentDiscounts;

    private const NOW = '2026-12-01 09:00:00';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_11_000016_create_discounts_table.php');
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(['users', 'members', 'plans', 'subscriptions', 'payments', 'refunds'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    private function seedHistory(): void
    {
        $now = self::NOW;
        DB::table('users')->insert(['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'hash', 'role' => 'admin', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'سنوي', 'price' => 400, 'duration_days' => 365, 'max_freeze_days' => 30, 'is_active' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('members')->insert(['id' => 1, 'name' => 'عضو', 'phone' => '0590000001', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('subscriptions')->insert(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => 'active', 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payments')->insert(['id' => 1, 'member_id' => 1, 'subscription_id' => 1, 'amount' => '45.00', 'status' => 'paid', 'payment_method' => 'cash', 'paid_at' => $now, 'paid_by' => 1, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('refunds')->insert(['id' => 1, 'payment_id' => 1, 'amount' => '5.00', 'reason' => 'سبب', 'refunded_by' => 1, 'refunded_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @param  array<string, mixed>  $values */
    private function insertDiscount(array $values): void
    {
        DB::table('discounts')->insert($values + [
            'name' => 'خصم', 'type' => 'percent', 'percent_bp' => 1000, 'fixed_amount' => null, 'plan_id' => null,
            'valid_from' => null, 'valid_until' => null, 'is_active' => true, 'created_by' => 1,
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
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

    public function test_up_changes_no_row_and_down_restores_the_old_schema(): void
    {
        $this->migration()->down();
        $schema = DB::getDriverName() === 'sqlite' ? DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all() : null;
        $this->seedHistory();
        $before = $this->rows();

        $this->migration()->up();

        $this->assertSame($before, $this->rows());
        $this->assertTrue(Schema::hasTable('discounts'));
        $this->assertSame(0, DB::table('discounts')->count());

        $this->migration()->down();

        $this->assertSame($before, $this->rows());
        $this->assertFalse(Schema::hasTable('discounts'));
        if ($schema !== null) {
            $this->assertSame($schema, DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all());
        }

        $this->migration()->up();
        $this->assertSame($before, $this->rows());
    }

    public function test_check_constraints_keep_values_consistent_with_the_type(): void
    {
        $this->seedHistory();

        $valid = [
            'percent' => ['type' => 'percent', 'percent_bp' => 1],
            'percent max' => ['type' => 'percent', 'percent_bp' => 9999],
            'fixed' => ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '0.01'],
            'fixed max' => ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '99999999.99'],
            'dates' => ['valid_from' => '2026-12-01', 'valid_until' => '2026-12-01'],
            'open start' => ['valid_until' => '2026-12-01'],
            'one plan' => ['plan_id' => 2],
        ];
        foreach ($valid as $case => $values) {
            $this->assertTrue($this->accepts(fn () => $this->insertDiscount($values)), "Refused valid row: {$case}");
        }

        $invalid = [
            'percent 0' => ['percent_bp' => 0],
            'percent 100%' => ['percent_bp' => 10000],
            'percent missing' => ['percent_bp' => null],
            'percent with amount' => ['fixed_amount' => '5.00'],
            'fixed missing' => ['type' => 'fixed', 'percent_bp' => null],
            'fixed zero' => ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '0'],
            'fixed negative' => ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '-1.00'],
            'fixed with percent' => ['type' => 'fixed', 'percent_bp' => 1000, 'fixed_amount' => '5.00'],
            'unknown type' => ['type' => 'bogo'],
            'reversed dates' => ['valid_from' => '2026-12-02', 'valid_until' => '2026-12-01'],
            'missing plan' => ['plan_id' => 999],
            'missing creator' => ['created_by' => 999],
            'no creator' => ['created_by' => null],
            'no name' => ['name' => null],
        ];
        foreach ($invalid as $case => $values) {
            $this->assertFalse($this->accepts(fn () => $this->insertDiscount($values)), "Accepted invalid row: {$case}");
        }

        $this->insertDiscount(['id' => 50]);
        $this->assertFalse($this->accepts(fn () => DB::table('discounts')->where('id', 50)->update(['fixed_amount' => '1.00'])));
        $this->assertFalse($this->accepts(fn () => DB::table('discounts')->where('id', 50)->update(['type' => 'fixed'])));
        $this->assertTrue($this->accepts(fn () => DB::table('discounts')->where('id', 50)->update(['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '1.00'])));
        $this->assertTrue($this->accepts(fn () => DB::table('discounts')->where('id', 50)->delete()), 'An unused discount can be deleted.');
    }

    public function test_plans_and_users_that_a_discount_points_at_cannot_be_deleted(): void
    {
        $this->seedHistory();
        $this->insertDiscount(['plan_id' => 2, 'updated_by' => 1]);

        $this->assertFalse($this->accepts(fn () => DB::table('plans')->where('id', 2)->delete()));
        $this->assertFalse($this->accepts(fn () => DB::table('users')->where('id', 1)->delete()));
        $this->assertSame(2, DB::table('plans')->count());
    }

    public function test_rollback_is_refused_once_a_discount_exists(): void
    {
        $this->seedHistory();
        $this->insertDiscount([]);

        $this->app['env'] = 'production';
        try {
            $this->migration()->down();
            $this->fail('Rollback ran although discounts exist.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback refused, nothing was changed', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(1, DB::table('discounts')->count());
    }
}
