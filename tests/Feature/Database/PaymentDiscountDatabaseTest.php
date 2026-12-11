<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The database's own protection of discount snapshots and used discounts
 * (migration 000017), with raw SQL that bypasses Laravel. Runs on
 * whichever database the suite uses; CI runs it on SQLite, PostgreSQL
 * and MySQL. Every refused statement runs in a savepoint, so PostgreSQL
 * keeps the test transaction usable.
 */
class PaymentDiscountDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private const NET = 'The net_amount of a discount snapshot must equal the amount of its invoice in payments.';

    private const USED = 'The type, value and plan of a discount used on invoices cannot be changed.';

    private string $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = now()->toDateTimeString();
        DB::table('users')->insert(['id' => 1, 'name' => 'مدير', 'email' => 'admin@example.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true, 'created_at' => $this->now, 'updated_at' => $this->now]);
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'شهري', 'price' => '45.00', 'duration_days' => 30, 'max_freeze_days' => 7, 'is_active' => true, 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 2, 'name' => 'سنوي', 'price' => '400.00', 'duration_days' => 365, 'max_freeze_days' => 30, 'is_active' => true, 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
        DB::table('members')->insert(['id' => 1, 'name' => 'عضو', 'phone' => '0590000001', 'status' => 'active', 'created_at' => $this->now, 'updated_at' => $this->now]);
        DB::table('subscriptions')->insert(['id' => 1, 'member_id' => 1, 'plan_id' => 1, 'starts_at' => '2026-12-11', 'ends_at' => '2027-01-10', 'status' => 'pending', 'frozen_days_used' => 0, 'created_at' => $this->now, 'updated_at' => $this->now]);
        foreach ([1 => '40.50', 2 => '40.50', 3 => '45.00'] as $id => $amount) {
            DB::table('payments')->insert(['id' => $id, 'member_id' => 1, 'subscription_id' => 1, 'amount' => $amount, 'status' => 'unpaid', 'duration_days' => 30, 'created_at' => $this->now, 'updated_at' => $this->now]);
        }
        DB::table('discounts')->insert([
            ['id' => 1, 'name' => 'خصم الطلاب', 'type' => 'percent', 'percent_bp' => 1000, 'fixed_amount' => null, 'plan_id' => 1, 'is_active' => true, 'created_by' => 1, 'updated_by' => 1, 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 2, 'name' => 'خصم غير مستخدم', 'type' => 'percent', 'percent_bp' => 1000, 'fixed_amount' => null, 'plan_id' => null, 'is_active' => true, 'created_by' => 1, 'updated_by' => 1, 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function snapshot(array $overrides = []): array
    {
        return $overrides + [
            'payment_id' => 1, 'discount_id' => 1, 'applied_by' => 1, 'name' => 'خصم الطلاب', 'type' => 'percent',
            'percent_bp' => 1000, 'fixed_amount' => null, 'list_amount' => '45.00', 'discount_amount' => '4.50',
            'net_amount' => '40.50', 'note' => null, 'created_at' => $this->now,
        ];
    }

    /** The database error, or null if the statement succeeded (in a savepoint). */
    private function errorFrom(callable $statement): ?string
    {
        try {
            DB::transaction(fn () => $statement());
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_a_consistent_snapshot_is_accepted(): void
    {
        $this->assertNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot())));
        $this->assertSame(1, DB::table('payment_discounts')->count());
    }

    public function test_a_snapshot_whose_net_differs_from_its_invoice_is_refused(): void
    {
        foreach ([
            // Consistent with itself, but the invoice (40.50) says otherwise.
            ['list_amount' => '45.00', 'discount_amount' => '5.00', 'net_amount' => '40.00'],
            ['list_amount' => '45.01', 'discount_amount' => '4.50', 'net_amount' => '40.51'],
            // Invoice 3 is 45.00: a snapshot of 40.50 can't be attached to it.
            ['payment_id' => 3],
        ] as $overrides) {
            $error = $this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot($overrides)));
            $this->assertNotNull($error, 'Accepted: '.json_encode($overrides));
            $this->assertStringContainsString(self::NET, $error);
        }

        // A missing invoice is refused too (trigger or foreign key).
        $this->assertNotNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot(['payment_id' => 999]))));
        $this->assertSame(0, DB::table('payment_discounts')->count());
    }

    public function test_check_constraints_refuse_inconsistent_values(): void
    {
        foreach ([
            'percent with an amount' => ['fixed_amount' => '4.50'],
            'percent without basis points' => ['percent_bp' => null],
            'percent of 0' => ['percent_bp' => 0],
            'percent of 100%' => ['percent_bp' => 10000],
            'fixed with basis points' => ['type' => 'fixed', 'fixed_amount' => '4.50'],
            'fixed without an amount' => ['type' => 'fixed', 'percent_bp' => null],
            'list is not discount + net' => ['list_amount' => '46.00'],
            'no discount' => ['list_amount' => '40.50', 'discount_amount' => '0.00'],
            'negative discount' => ['list_amount' => '36.00', 'discount_amount' => '-4.50'],
        ] as $case => $overrides) {
            $this->assertNotNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot($overrides))), "Accepted: {$case}");
        }

        $this->assertSame(0, DB::table('payment_discounts')->count());
    }

    public function test_one_snapshot_per_invoice_and_a_real_discount(): void
    {
        DB::table('payment_discounts')->insert($this->snapshot());

        $this->assertNotNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot())));
        $this->assertNotNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot(['payment_id' => 2, 'discount_id' => null]))));
        $this->assertNotNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot(['payment_id' => 2, 'discount_id' => 999]))));
        $this->assertNull($this->errorFrom(fn () => DB::table('payment_discounts')->insert($this->snapshot(['payment_id' => 2]))));
        $this->assertSame(2, DB::table('payment_discounts')->count());
    }

    public function test_a_snapshot_is_never_updated_or_deleted(): void
    {
        // The id comes from the sequence (PostgreSQL doesn't reset it between tests).
        $id = DB::table('payment_discounts')->insertGetId($this->snapshot());
        $before = $this->rows('payment_discounts');

        foreach ([['note' => 'تغيير'], ['name' => 'اسم آخر'], ['net_amount' => '40.50'], ['created_at' => $this->now]] as $change) {
            $error = $this->errorFrom(fn () => DB::table('payment_discounts')->where('id', $id)->update($change));
            $this->assertNotNull($error, 'Updated: '.json_encode($change));
            $this->assertStringContainsString('Rows in payment_discounts are kept permanently and cannot be changed.', $error);
        }

        foreach (['DELETE FROM payment_discounts', "DELETE FROM payment_discounts WHERE id = {$id}"] as $sql) {
            $error = $this->errorFrom(fn () => DB::statement($sql));
            $this->assertNotNull($error, "Allowed: {$sql}");
        }
        if (DB::getDriverName() === 'pgsql') {
            $this->assertNotNull($this->errorFrom(fn () => DB::statement('TRUNCATE payment_discounts')));
        }

        $this->assertSame($before, $this->rows('payment_discounts'));
    }

    public function test_a_used_discount_keeps_its_type_value_and_plan(): void
    {
        DB::table('payment_discounts')->insert($this->snapshot());
        $before = $this->rows('discounts');

        foreach ([
            ['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '4.50'],
            ['percent_bp' => 1001],
            ['plan_id' => null],
            ['plan_id' => 2],
        ] as $change) {
            $error = $this->errorFrom(fn () => DB::table('discounts')->where('id', 1)->update($change));
            $this->assertNotNull($error, 'Changed: '.json_encode($change));
            $this->assertStringContainsString(self::USED, $error);
        }
        $this->assertSame($before, $this->rows('discounts'));

        // Writing back the same values, and changing the name, dates, notes
        // and status, is allowed.
        $this->assertNull($this->errorFrom(fn () => DB::table('discounts')->where('id', 1)->update(['type' => 'percent', 'percent_bp' => 1000, 'fixed_amount' => null, 'plan_id' => 1])));
        $this->assertNull($this->errorFrom(fn () => DB::table('discounts')->where('id', 1)->update(['name' => 'اسم جديد', 'valid_until' => '2027-12-31', 'notes' => 'ملاحظة', 'is_active' => false])));
        $this->assertSame(['اسم جديد', 1000, 1], [DB::table('discounts')->where('id', 1)->value('name'), (int) DB::table('discounts')->where('id', 1)->value('percent_bp'), (int) DB::table('discounts')->where('id', 1)->value('plan_id')]);

        // A used discount can't be deleted (RESTRICT foreign key).
        $this->assertNotNull($this->errorFrom(fn () => DB::table('discounts')->where('id', 1)->delete()));

        // An unused discount still changes and deletes freely.
        $this->assertNull($this->errorFrom(fn () => DB::table('discounts')->where('id', 2)->update(['type' => 'fixed', 'percent_bp' => null, 'fixed_amount' => '5.00', 'plan_id' => 2])));
        $this->assertNull($this->errorFrom(fn () => DB::table('discounts')->where('id', 2)->delete()));
        $this->assertSame(1, DB::table('discounts')->count());
    }

    public function test_the_invoice_of_a_snapshot_keeps_its_amount_and_is_not_deleted(): void
    {
        DB::table('payment_discounts')->insert($this->snapshot());

        $this->assertNotNull($this->errorFrom(fn () => DB::table('payments')->where('id', 1)->update(['amount' => '45.00'])));
        $this->assertNotNull($this->errorFrom(fn () => DB::table('payments')->where('id', 1)->delete()));
        $this->assertSame('40.50', number_format((float) DB::table('payments')->where('id', 1)->value('amount'), 2, '.', ''));
    }

    public function test_rollback_is_refused_once_a_snapshot_exists(): void
    {
        DB::table('payment_discounts')->insert($this->snapshot());

        $this->app['env'] = 'production';
        try {
            (require database_path('migrations/2026_12_11_000017_create_payment_discounts_table.php'))->down();
            $this->fail('Rollback ran although snapshots exist.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback refused, nothing was changed', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(1, DB::table('payment_discounts')->count());
    }
}
