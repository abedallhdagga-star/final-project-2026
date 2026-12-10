<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * The migration that adds payments.duration_days. It fills only unpaid
 * invoices that belong to a subscription, with their plan's duration, and
 * stops without changing anything if the data shows that a plan duration
 * was changed since an invoice was created. No row is deleted.
 */
class InvoiceDurationMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_10_000007_add_duration_days_to_payments_table.php');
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

    /**
     * History as it could exist before this migration: a pending
     * subscription with its unpaid first invoice, an active one with an
     * unpaid renewal, paid invoices and an invoice with no subscription.
     */
    private function seedLegacyHistory(int $pendingSpanDays = 30): void
    {
        $now = '2026-12-01 09:00:00';
        $row = fn (array $values) => $values + ['created_at' => $now, 'updated_at' => $now];

        DB::table('plans')->insert([
            $row(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true]),
            $row(['id' => 2, 'name' => 'أسبوعي', 'price' => 30, 'duration_days' => 7, 'max_freeze_days' => 2, 'is_active' => false]),
        ]);
        DB::table('members')->insert([
            $row(['id' => 1, 'name' => 'أ', 'phone' => '0590000001', 'status' => 'active', 'deleted_at' => null]),
            $row(['id' => 2, 'name' => 'ب', 'phone' => '0590000002', 'status' => 'active', 'deleted_at' => null]),
            $row(['id' => 3, 'name' => 'ج', 'phone' => '0590000003', 'status' => 'inactive', 'deleted_at' => $now]),
        ]);
        DB::table('subscriptions')->insert([
            $row(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-12-01', 'ends_at' => date('Y-m-d', strtotime("2026-12-01 +{$pendingSpanDays} days")), 'status' => 'pending', 'frozen_days_used' => 0]),
            $row(['id' => 2, 'member_id' => 2, 'plan_id' => 2, 'starts_at' => '2026-11-28', 'ends_at' => '2026-12-05', 'status' => 'active', 'frozen_days_used' => 0]),
            $row(['id' => 3, 'member_id' => 3, 'plan_id' => 1, 'starts_at' => '2026-10-01', 'ends_at' => '2026-10-31', 'status' => 'expired', 'frozen_days_used' => 0]),
        ]);
        DB::table('payments')->insert([
            $row(['id' => 1, 'member_id' => 1, 'subscription_id' => 1, 'amount' => '45.00', 'status' => 'unpaid', 'payment_method' => null, 'paid_at' => null, 'notes' => 'رسوم اشتراك']),
            $row(['id' => 2, 'member_id' => 2, 'subscription_id' => 2, 'amount' => '30.00', 'status' => 'paid', 'payment_method' => 'cash', 'paid_at' => '2026-11-28 10:00:00', 'notes' => null]),
            $row(['id' => 3, 'member_id' => 2, 'subscription_id' => 2, 'amount' => '30.00', 'status' => 'unpaid', 'payment_method' => null, 'paid_at' => null, 'notes' => 'تجديد']),
            $row(['id' => 4, 'member_id' => 3, 'subscription_id' => 3, 'amount' => '45.00', 'status' => 'paid', 'payment_method' => 'card', 'paid_at' => '2026-10-01 10:00:00', 'notes' => null]),
            $row(['id' => 5, 'member_id' => 3, 'subscription_id' => 3, 'amount' => '45.00', 'status' => 'refunded', 'payment_method' => 'card', 'paid_at' => '2026-10-01 10:00:00', 'notes' => null]),
            $row(['id' => 6, 'member_id' => 1, 'subscription_id' => null, 'amount' => '12.50', 'status' => 'unpaid', 'payment_method' => null, 'paid_at' => null, 'notes' => 'رسوم أخرى']),
        ]);
    }

    public function test_up_fixes_the_current_plan_duration_on_old_unpaid_invoices_only(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->seedLegacyHistory();
        $before = $this->rows();

        $migration->up();

        $after = $this->rows();
        $this->assertSame(
            [1 => 30, 2 => null, 3 => 7, 4 => null, 5 => null, 6 => null],
            collect($after['payments'])->mapWithKeys(fn ($p) => [$p['id'] => $p['duration_days'] === null ? null : (int) $p['duration_days']])->all()
        );

        // Nothing else changed: no other column, no timestamp, no other table.
        $withoutDuration = collect($after['payments'])->map(fn ($p) => collect($p)->except('duration_days')->all())->all();
        $this->assertSame($before['payments'], $withoutDuration);
        $this->assertSame(collect($before)->except('payments')->all(), collect($after)->except('payments')->all());
    }

    public function test_up_stops_without_changes_when_a_plan_duration_no_longer_matches(): void
    {
        $migration = $this->migration();
        $migration->down();
        // The pending subscription was created for 30 days but the plan now
        // says 60: its original duration can't be confirmed from the plan.
        $this->seedLegacyHistory();
        DB::table('plans')->where('id', 1)->update(['duration_days' => 60]);
        $before = $this->rows();

        try {
            $migration->up();
            $this->fail('The migration ran although a plan duration changed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nothing was changed', $e->getMessage());
            $this->assertStringContainsString('invoice id(s) 1', $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('payments', 'duration_days'));
        $this->assertSame($before, $this->rows());

        // Once the duration is settled (here: restored), the migration runs.
        DB::table('plans')->where('id', 1)->update(['duration_days' => 30]);
        $migration->up();
        $this->assertSame(30, (int) DB::table('payments')->where('id', 1)->value('duration_days'));
    }

    public function test_down_and_up_keep_rows_constraints_and_delete_triggers(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->seedLegacyHistory();
        $migration->up();
        $withDuration = $this->rows();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('payments', 'duration_days'));
        $this->assertSame(
            collect($withDuration['payments'])->map(fn ($p) => collect($p)->except('duration_days')->all())->all(),
            $this->rows()['payments']
        );

        $migration->up();
        $this->assertSame($withDuration, $this->rows());

        // The status CHECK/enum and the RESTRICT foreign keys still hold.
        $this->assertDatabaseRefuses(fn () => DB::table('payments')->insert(['member_id' => 1, 'amount' => 1, 'status' => 'bogus', 'created_at' => now(), 'updated_at' => now()]));
        $this->assertDatabaseRefuses(fn () => DB::table('payments')->insert(['member_id' => 999, 'amount' => 1, 'status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]));

        // The delete trigger is still there (checked inside a transaction
        // that is rolled back, so no row is ever deleted).
        $this->assertDatabaseRefuses(fn () => DB::table('payments')->where('id', 6)->delete());
        $this->assertSame($withDuration, $this->rows());
    }

    private function assertDatabaseRefuses(callable $statement): void
    {
        $accepted = false;

        try {
            DB::transaction(function () use ($statement, &$accepted) {
                $statement();
                $accepted = true;
                // Roll back whatever the statement did.
                throw new LogicException('rollback');
            });
        } catch (Throwable) {
        }

        $this->assertFalse($accepted, 'The database accepted the statement.');
    }
}
