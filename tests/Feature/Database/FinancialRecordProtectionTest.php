<?php

namespace Tests\Feature\Database;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * Members are only soft deleted, and financial records (subscriptions,
 * invoices and payments; invoices are payments with status `unpaid`) are
 * never deleted, by the app or as a side effect of another delete.
 */
class FinancialRecordProtectionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A member with a paid subscription, a renewal invoice and a payment
     * that isn't linked to a subscription.
     *
     * @return array{0: Member, 1: Subscription}
     */
    private function memberWithHistory(): array
    {
        $member = Member::factory()->create();
        $subscription = Subscription::factory()->for($member)->for(Plan::factory())->expired()->create();
        Payment::factory()->for($member)->for($subscription)->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now()]);
        Payment::factory()->for($member)->for($subscription)->create(['status' => 'refunded', 'payment_method' => 'card', 'paid_at' => now()]);
        Payment::factory()->for($member)->create(['status' => 'paid', 'payment_method' => 'transfer', 'paid_at' => now(), 'subscription_id' => null]);

        return [$member, $subscription];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        return collect(['members', 'subscriptions', 'payments'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }

    /**
     * Runs a raw delete in a savepoint and reports whether the database
     * refused it. (On PostgreSQL a failed statement aborts the surrounding
     * test transaction unless it ran inside a savepoint.)
     */
    private function databaseRefuses(string $table, int $id): bool
    {
        try {
            DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
        } catch (QueryException) {
            return true;
        }

        return false;
    }

    // ---- Foreign keys --------------------------------------------------

    public function test_every_foreign_key_to_members_and_subscriptions_restricts_deletes(): void
    {
        $rules = collect(['subscriptions', 'payments', 'refunds', 'cash_closings', 'cash_closing_items', 'cash_closing_adjustments'])
            ->flatMap(fn (string $table) => collect(Schema::getForeignKeys($table))
                ->mapWithKeys(fn (array $fk) => [$table.'.'.implode(',', $fk['columns']) => strtolower($fk['on_delete'])]))
            ->sortKeys()
            ->all();

        $this->assertSame([
            'cash_closing_adjustments.cash_closing_id' => 'restrict',
            'cash_closing_adjustments.created_by' => 'restrict',
            'cash_closing_items.cash_closing_id' => 'restrict',
            'cash_closing_items.payment_id' => 'restrict',
            'cash_closing_items.refund_id' => 'restrict',
            'cash_closings.approved_by' => 'restrict',
            'cash_closings.closed_by' => 'restrict',
            'cash_closings.user_id' => 'restrict',
            'payments.cancelled_by' => 'restrict',
            'payments.created_by' => 'restrict',
            'payments.member_id' => 'restrict',
            'payments.paid_by' => 'restrict',
            'payments.subscription_id' => 'restrict',
            'refunds.payment_id' => 'restrict',
            'refunds.refunded_by' => 'restrict',
            'refunds.refunded_from_user_id' => 'restrict',
            'subscriptions.cancelled_by' => 'restrict',
            'subscriptions.created_by' => 'restrict',
            'subscriptions.member_id' => 'restrict',
            'subscriptions.plan_id' => 'restrict',
        ], $rules);
    }

    public function test_the_database_refuses_to_hard_delete_a_member_with_subscriptions(): void
    {
        $member = Member::factory()->create();
        Subscription::factory()->for($member)->cancelled()->create();
        $before = $this->rows();

        $this->assertTrue($this->databaseRefuses('members', $member->id), 'The database allowed deleting a member with subscriptions.');

        $this->assertSame($before, $this->rows());
    }

    public function test_the_database_refuses_to_hard_delete_a_member_with_payments(): void
    {
        $member = Member::factory()->create();
        Payment::factory()->for($member)->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now(), 'subscription_id' => null]);
        $before = $this->rows();

        $this->assertTrue($this->databaseRefuses('members', $member->id), 'The database allowed deleting a member with payments.');

        $this->assertSame($before, $this->rows());
    }

    public function test_the_database_refuses_to_delete_a_subscription_that_has_payments(): void
    {
        [, $subscription] = $this->memberWithHistory();
        $before = $this->rows();

        $this->assertTrue($this->databaseRefuses('subscriptions', $subscription->id), 'The database allowed deleting a subscription with payments.');

        // The payments keep their link (no SET NULL).
        $this->assertSame($before, $this->rows());
        $this->assertSame(2, Payment::where('subscription_id', $subscription->id)->count());
    }

    // ---- Soft delete from the UI --------------------------------------

    public function test_deleting_a_member_from_the_ui_is_a_soft_delete_that_keeps_all_history(): void
    {
        [$member, $subscription] = $this->memberWithHistory();
        $before = $this->rows();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('members.destroy', $member))
            ->assertSessionHas('success', 'تم حذف المشترك.');

        $after = $this->rows();

        // 1-2: only deleted_at (and updated_at) changed on the member row.
        $this->assertSoftDeleted($member);
        $memberBefore = $before['members'][0];
        $memberAfter = $after['members'][0];
        $this->assertNotNull($memberAfter['deleted_at']);
        $this->assertSame(
            array_diff_key($memberBefore, ['deleted_at' => 1, 'updated_at' => 1]),
            array_diff_key($memberAfter, ['deleted_at' => 1, 'updated_at' => 1]),
        );

        // 3-5: subscriptions, invoices and payments are untouched.
        $this->assertSame($before['subscriptions'], $after['subscriptions']);
        $this->assertSame($before['payments'], $after['payments']);
        $this->assertSame(1, $subscription->fresh()->payments()->where('status', 'paid')->count());
    }

    public function test_a_soft_deleted_member_with_history_still_cannot_be_hard_deleted_in_the_database(): void
    {
        [$member] = $this->memberWithHistory();
        $member->delete();
        $before = $this->rows();

        $this->assertTrue($this->databaseRefuses('members', $member->id));
        $this->assertSame($before, $this->rows());
    }

    // ---- Application guards -------------------------------------------

    public function test_force_deleting_a_member_is_blocked_by_the_application(): void
    {
        $member = Member::factory()->create(); // no history, so the database alone would allow it

        try {
            $member->forceDelete();
            $this->fail('forceDelete() was allowed.');
        } catch (LogicException) {
        }

        $this->assertDatabaseHas('members', ['id' => $member->id, 'deleted_at' => null]);
    }

    public function test_payments_and_subscriptions_cannot_be_deleted_through_the_models(): void
    {
        [, $subscription] = $this->memberWithHistory();
        $before = $this->rows();

        foreach ([Payment::first(), $subscription] as $record) {
            try {
                $record->delete();
                $this->fail(class_basename($record).' was deleted.');
            } catch (LogicException) {
            }
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_no_route_can_hard_delete_anything(): void
    {
        $deleteRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('DELETE', $route->methods(), true))
            ->map(fn ($route) => $route->getName())
            ->values()
            ->all();

        // The only DELETE routes are the member soft delete, deleting a
        // plan that no subscription uses (PlanManagementTest covers that)
        // and deleting a catalogue discount that no invoice used
        // (DiscountServiceTest). None of them touches a financial record.
        $this->assertSame(['members.destroy', 'plans.destroy', 'discounts.destroy'], $deleteRoutes);

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertStringNotContainsStringIgnoringCase('force', (string) $route->getName());
            $this->assertStringNotContainsStringIgnoringCase('force', $route->uri());
        }
    }

    public function test_no_code_calls_force_delete_or_deletes_financial_rows(): void
    {
        $files = collect([app_path(), base_path('routes'), database_path('seeders')])
            ->flatMap(fn (string $dir) => File::allFiles($dir))
            ->filter(fn ($file) => $file->getExtension() === 'php');

        foreach ($files as $file) {
            $code = $file->getContents();
            $this->assertStringNotContainsString('forceDelete(', $code, $file->getRelativePathname());
            $this->assertDoesNotMatchRegularExpression('/(Payment|Subscription)::[^;]*->delete\(/', $code, $file->getRelativePathname());
            $this->assertDoesNotMatchRegularExpression("/table\\('(payments|subscriptions|members)'\\)[^;]*->delete\\(/", $code, $file->getRelativePathname());
        }
    }
}
