<?php

namespace Tests\Feature\Database;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Database triggers refuse every DELETE on members, subscriptions and
 * payments, even when Laravel is bypassed. Runs on whichever database the
 * suite uses; CI runs it on SQLite, PostgreSQL and MySQL. All of this is
 * inside the test database's rolled-back transaction, and no delete ever
 * succeeds.
 */
class PermanentRecordsTriggerTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['members', 'subscriptions', 'payments'];

    /**
     * @return array<string, array{0: string}>
     */
    public static function tables(): array
    {
        return ['members' => ['members'], 'subscriptions' => ['subscriptions'], 'payments' => ['payments']];
    }

    /**
     * A member with no history at all (so foreign keys alone would allow
     * deleting the member), plus a member with a subscription and payments.
     */
    private function seedRows(): void
    {
        Member::factory()->create();
        $member = Member::factory()->create();
        $subscription = Subscription::factory()->for($member)->for(Plan::factory())->expired()->create();
        Payment::factory()->for($member)->for($subscription)->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now()]);
        Payment::factory()->for($member)->create(['status' => 'refunded', 'payment_method' => 'card', 'paid_at' => now(), 'subscription_id' => null]);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        return collect(self::TABLES)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    /**
     * Runs a statement in a savepoint and returns the database's error
     * message, or null if it succeeded. (On PostgreSQL a failed statement
     * would otherwise abort the test's transaction.)
     */
    private function errorFrom(callable $statement): ?string
    {
        try {
            DB::transaction(fn () => $statement());
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function triggerNames(): array
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => DB::table('sqlite_master')->where('type', 'trigger')->pluck('name'),
            'pgsql' => collect(DB::select("select tgname as name from pg_trigger where not tgisinternal and tgname like 'prevent_%'"))->pluck('name'),
            default => collect(DB::select('select trigger_name as name from information_schema.triggers where trigger_schema = database()'))->pluck('name'),
        };

        return $names->filter(fn ($name) => str_starts_with($name, 'prevent_'))->sort()->values()->all();
    }

    public function test_the_triggers_exist(): void
    {
        $tables = ['members', 'payments', 'refunds', 'subscriptions', 'cash_closings', 'cash_closing_items', 'cash_closing_adjustments', 'payment_discounts'];
        $expected = array_map(fn ($table) => "prevent_delete_{$table}", $tables);
        if (DB::getDriverName() === 'pgsql') {
            $expected = [...$expected, ...array_map(fn ($table) => "prevent_truncate_{$table}", $tables)];
        }
        // Not a delete trigger: refuses changing payments.amount (migration 000015).
        $expected[] = 'prevent_update_payments_amount';
        // Discount snapshots never change, and a used discount keeps its
        // type, value and plan (migration 000017; check_payment_discounts_net
        // is tested in PaymentDiscountDatabaseTest).
        $expected[] = 'prevent_update_payment_discounts';
        $expected[] = 'prevent_change_used_discounts';
        sort($expected);

        $this->assertSame($expected, $this->triggerNames());
    }

    #[DataProvider('tables')]
    public function test_a_direct_delete_of_one_row_is_refused_with_a_clear_message(string $table): void
    {
        $this->seedRows();
        $before = $this->rows();
        $id = DB::table($table)->min('id');

        $error = $this->errorFrom(fn () => DB::table($table)->where('id', $id)->delete());

        $this->assertNotNull($error, "Deleting from {$table} was allowed.");
        $this->assertStringContainsString("Rows in {$table} are kept permanently and cannot be deleted", $error);
        $this->assertSame($before, $this->rows());
    }

    #[DataProvider('tables')]
    public function test_raw_sql_deletes_are_refused(string $table): void
    {
        $this->seedRows();
        $before = $this->rows();

        foreach (["DELETE FROM {$table}", "DELETE FROM {$table} WHERE id > 0"] as $sql) {
            $this->assertNotNull($this->errorFrom(fn () => DB::unprepared($sql)), "Allowed: {$sql}");
            $this->assertNotNull($this->errorFrom(fn () => DB::statement($sql)), "Allowed: {$sql}");
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_truncate_is_refused_on_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('TRUNCATE triggers exist only on PostgreSQL.');
        }

        $this->seedRows();
        $before = $this->rows();

        foreach (self::TABLES as $table) {
            $this->assertNotNull($this->errorFrom(fn () => DB::statement("TRUNCATE {$table} CASCADE")), "TRUNCATE {$table} was allowed.");
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_soft_deleting_a_member_still_works(): void
    {
        $member = Member::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('members.destroy', $member))
            ->assertSessionHas('success', 'تم حذف المشترك.');

        $this->assertSoftDeleted($member);
        $this->assertSame(1, DB::table('members')->count());
    }

    public function test_creating_renewing_paying_editing_and_deactivating_still_work(): void
    {
        $service = app(SubscriptionService::class);
        $member = Member::factory()->create();
        $plan = Plan::factory()->create(['duration_days' => 30]);

        $subscription = $service->createSubscription($member, $plan, User::factory()->cashier()->create());
        $service->recordPayment($subscription->payments()->sole(), User::factory()->cashier()->create(), 'cash');
        $renewal = $service->requestRenewal($subscription->fresh(), User::factory()->cashier()->create());
        $service->recordPayment($renewal, User::factory()->cashier()->create(), 'card');
        $service->freezeSubscription($subscription->fresh());
        $service->unfreezeSubscription($subscription->fresh());

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertSame(2, Payment::where('status', 'paid')->count());

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->put(route('members.update', $member), ['name' => 'اسم جديد', 'phone' => '0597777777'])
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->post(route('members.status', $member), ['status' => 'inactive'])
            ->assertSessionHas('success');

        $this->assertSame('inactive', $member->fresh()->status);
    }

    public function test_expiring_subscriptions_still_works(): void
    {
        $subscription = Subscription::factory()->create(['starts_at' => now()->subDays(40), 'ends_at' => now()->subDays(10), 'status' => 'active']);

        $this->artisan('subscriptions:expire')->assertSuccessful();

        $this->assertSame('expired', $subscription->fresh()->status);
    }
}
