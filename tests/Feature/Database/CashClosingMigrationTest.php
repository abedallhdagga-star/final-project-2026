<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\CashClosingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Migrations 000012 (refund drawer and method) and 000013 (cash closing
 * tables) on a database with history: old refunds keep NULL in the new
 * columns and every row stays as it was, rollback restores the old schema,
 * and rollback is refused once anything was recorded.
 */
class CashClosingMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function refundSource(): Migration
    {
        return require database_path('migrations/2026_12_10_000012_add_refund_source_and_method.php');
    }

    private function cashClosing(): Migration
    {
        return require database_path('migrations/2026_12_10_000013_create_cash_closing_tables.php');
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(['users', 'members', 'plans', 'subscriptions', 'payments', 'refunds'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()
                ->map(fn ($row) => collect((array) $row)->except(['refunded_from_user_id', 'refund_method'])->all())->all()])
            ->all();
    }

    private function seedHistory(): void
    {
        $now = '2026-12-01 09:00:00';
        DB::table('users')->insert(['id' => 1, 'name' => 'مدير', 'email' => 'a@example.com', 'password' => 'hash', 'role' => 'admin', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plans')->insert(['id' => 1, 'name' => 'شهري', 'price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('members')->insert(['id' => 1, 'name' => 'عضو', 'phone' => '0590000001', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('subscriptions')->insert(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => 'active', 'frozen_days_used' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('payments')->insert(['id' => 1, 'member_id' => 1, 'subscription_id' => 1, 'amount' => '45.00', 'status' => 'paid', 'payment_method' => 'card', 'paid_at' => $now, 'paid_by' => 1, 'duration_days' => 30, 'created_at' => $now, 'updated_at' => $now]);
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

    public function test_up_keeps_old_refunds_as_they_are_and_down_restores_the_old_schema(): void
    {
        $this->cashClosing()->down();
        $this->refundSource()->down();
        $schema = DB::getDriverName() === 'sqlite' ? DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all() : null;
        $this->seedHistory();
        $before = $this->rows();

        $this->refundSource()->up();
        $this->cashClosing()->up();

        $this->assertSame($before, $this->rows());
        $this->assertEquals([[null, null]], DB::table('refunds')->get()->map(fn ($r) => [$r->refunded_from_user_id, $r->refund_method])->all());
        $this->assertRefused(fn () => DB::table('refunds')->where('id', 1)->update(['refund_method' => 'cheque']));
        $this->assertRefused(fn () => DB::table('refunds')->where('id', 1)->update(['refunded_from_user_id' => 999]));
        $this->assertRefused(fn () => DB::table('refunds')->where('id', 1)->delete());

        $this->cashClosing()->down();
        $this->refundSource()->down();

        $this->assertSame($before, $this->rows());
        $this->assertFalse(Schema::hasColumn('refunds', 'refunded_from_user_id'));
        $this->assertFalse(Schema::hasTable('cash_closings'));
        if ($schema !== null) {
            $this->assertSame($schema, DB::table('sqlite_master')->orderBy('name')->pluck('sql', 'name')->all());
        }

        $this->refundSource()->up();
        $this->cashClosing()->up();
        $this->assertSame($before, $this->rows());
    }

    public function test_rollback_is_refused_once_a_drawer_or_a_closing_was_recorded(): void
    {
        $this->seedHistory();
        DB::table('refunds')->where('id', 1)->update(['refunded_from_user_id' => 1, 'refund_method' => 'cash']);
        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo('2026-12-02 10:00:00');
        app(CashClosingService::class)->close(User::find(1), User::find(1), '2026-12-01', '40.00');

        $this->app['env'] = 'production';
        try {
            foreach ([$this->cashClosing(), $this->refundSource()] as $migration) {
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

        $this->assertSame(1, DB::table('cash_closings')->count());
        $this->assertSame(2, DB::table('cash_closing_items')->count());
        $this->assertSame('cash', DB::table('refunds')->where('id', 1)->value('refund_method'));
    }
}
