<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migration 000017 (discount snapshots) on a database with financial
 * history and discounts: up() and down() change no existing row, down()
 * removes the table, its triggers, the trigger on discounts and the
 * PostgreSQL functions, and up() brings them all back.
 */
class PaymentDiscountsMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const NOW = '2026-12-01 09:00:00';

    private const TABLES = ['users', 'members', 'plans', 'subscriptions', 'payments', 'refunds', 'discounts'];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_11_000017_create_payment_discounts_table.php');
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(self::TABLES)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    /** @return list<string> the triggers and PostgreSQL functions this migration owns */
    private function objects(): array
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->pluck('name'),
            'pgsql' => collect(DB::select('select tgname as name from pg_trigger where not tgisinternal'))->pluck('name')
                ->merge(collect(DB::select("select proname as name from pg_proc where proname in ('check_payment_discount_net', 'prevent_used_discount_change', 'prevent_payment_discount_update')"))->pluck('name')),
            default => collect(DB::select('select trigger_name as name from information_schema.triggers where trigger_schema = database()'))->pluck('name'),
        };

        return $names->filter(fn ($name) => str_contains($name, 'payment_discount') || str_contains($name, 'used_discount'))->sort()->values()->all();
    }

    private function seedHistory(): void
    {
        $now = self::NOW;
        DB::table('users')->insert(['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'hash', 'role' => 'admin', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('members')->insert(['id' => 1, 'name' => 'عضو', 'phone' => '0590000001', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('subscriptions')->insert(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => 'active', 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payments')->insert(['id' => 1, 'member_id' => 1, 'subscription_id' => 1, 'amount' => '45.00', 'status' => 'paid', 'payment_method' => 'cash', 'paid_at' => $now, 'paid_by' => 1, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('refunds')->insert(['id' => 1, 'payment_id' => 1, 'amount' => '5.00', 'reason' => 'سبب', 'refunded_by' => 1, 'refunded_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('discounts')->insert(['id' => 1, 'name' => 'خصم', 'type' => 'percent', 'percent_bp' => 1000, 'plan_id' => 1, 'is_active' => true, 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_down_and_up_change_no_row_and_restore_every_trigger(): void
    {
        $this->seedHistory();
        $before = $this->rows();
        $objects = $this->objects();
        $expected = ['check_payment_discounts_net', 'prevent_change_used_discounts', 'prevent_delete_payment_discounts', 'prevent_update_payment_discounts'];
        if (DB::getDriverName() === 'pgsql') {
            $expected = [...$expected, 'check_payment_discount_net', 'prevent_payment_discount_update', 'prevent_truncate_payment_discounts', 'prevent_used_discount_change'];
            sort($expected);
        }
        $this->assertSame($expected, $objects);

        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('payment_discounts'));
        $this->assertSame([], $this->objects());
        $this->assertSame($before, $this->rows());
        // Without the trigger, the discount's value changes again.
        DB::table('discounts')->where('id', 1)->update(['percent_bp' => 1500]);
        DB::table('discounts')->where('id', 1)->update(['percent_bp' => 1000]);

        $this->migration()->up();
        $this->assertTrue(Schema::hasTable('payment_discounts'));
        $this->assertSame($expected, $this->objects());
        $this->assertSame($before, $this->rows());
        $this->assertSame(0, DB::table('payment_discounts')->count());
    }
}
