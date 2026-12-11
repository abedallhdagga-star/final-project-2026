<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Database\Concerns\WithoutPaymentDiscounts;
use Tests\TestCase;

/**
 * The trigger migration's up() and down() create and drop triggers only:
 * rows stay the same. No delete is run.
 */
class PreventDeletesMigrationTest extends TestCase
{
    use DatabaseMigrations, WithoutPaymentDiscounts;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/'.$file);
    }

    /** Triggers of this migration only (refunds and cash closings have their own, from later migrations). */
    private function triggerCount(): int
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->pluck('name'),
            'pgsql' => collect(DB::select('select tgname as name from pg_trigger where not tgisinternal'))->pluck('name'),
            default => collect(DB::select('select trigger_name as name from information_schema.triggers where trigger_schema = database()'))->pluck('name'),
        };

        return $names->filter(fn ($name) => preg_match('/^prevent_(delete|truncate)_(members|subscriptions|payments)$/', $name))->count();
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        return collect(['members', 'plans', 'subscriptions', 'payments'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    private function seedHistory(): void
    {
        $now = now()->toDateTimeString();
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('members')->insert(['id' => 1, 'name' => 'عضو', 'phone' => '0590000001', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $now]);
        DB::table('subscriptions')->insert(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => 'expired', 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payments')->insert(['member_id' => 1, 'subscription_id' => 1, 'amount' => '45.00', 'status' => 'paid', 'payment_method' => 'cash', 'paid_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_up_and_down_only_create_and_drop_triggers(): void
    {
        $triggers = $this->migration('2026_12_10_000005_prevent_deletes_on_permanent_tables.php');
        $expected = DB::getDriverName() === 'pgsql' ? 6 : 3;

        $this->seedHistory();
        $before = $this->rows();
        $this->assertSame($expected, $this->triggerCount());

        // Roll back in migration order: the (empty) refunds and cash closing
        // tables use the PostgreSQL trigger function that this migration's
        // down() drops.
        $cashClosing = $this->migration('2026_12_10_000013_create_cash_closing_tables.php');
        $cashClosing->down();
        $refundSource = $this->migration('2026_12_10_000012_add_refund_source_and_method.php');
        $refundSource->down();
        $reportIndexes = $this->migration('2026_12_10_000010_add_report_indexes.php');
        $reportIndexes->down();
        $refunds = $this->migration('2026_12_10_000009_create_refunds_table.php');
        $refunds->down();

        $triggers->down();
        $this->assertSame(0, $this->triggerCount());
        $this->assertSame($before, $this->rows());

        $triggers->up();
        $this->assertSame($expected, $this->triggerCount());
        $this->assertSame($before, $this->rows());

        $refunds->up();
        $reportIndexes->up();
        $refundSource->up();
        $cashClosing->up();
    }

    public function test_rebuilding_tables_for_foreign_keys_keeps_the_triggers(): void
    {
        // On SQLite the foreign key migration rebuilds subscriptions and
        // payments; their triggers must come back with them.
        $foreignKeys = $this->migration('2026_12_10_000004_restrict_deletes_on_financial_foreign_keys.php');
        $expected = DB::getDriverName() === 'pgsql' ? 6 : 3;

        $this->seedHistory();
        $before = $this->rows();

        $foreignKeys->down();
        $this->assertSame($expected, $this->triggerCount());
        $foreignKeys->up();
        $this->assertSame($expected, $this->triggerCount());
        $this->assertSame($before, $this->rows());
    }
}
