<?php

namespace Tests\Feature\Database;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CancellationService;
use App\Services\CashClosingService;
use App\Services\RefundService;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * An invoice's amount (payments.amount) is fixed when it is created: the
 * Payment model refuses to change it, and the trigger
 * prevent_update_payments_amount (migration 000015) refuses it in the
 * database, even for SQL run outside Eloquent. Every other column keeps
 * its current behaviour, and creating, paying, renewing, cancelling,
 * refunding and closing the cash drawer never touch the amount.
 *
 * Runs on whichever database the suite uses; CI runs it on SQLite,
 * PostgreSQL and MySQL. Refused statements run inside DB::transaction
 * (a savepoint), so PostgreSQL keeps the test transaction usable.
 */
class PaymentAmountProtectionTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'The amount of an invoice in payments is fixed when it is created and cannot be changed.';

    private function invoice(array $attributes = []): Payment
    {
        $member = Member::factory()->create();
        $subscription = Subscription::factory()->for($member)->for(Plan::factory()->create(['price' => '45.00']))->pending()->create();

        return Payment::factory()->for($member)->for($subscription)->create($attributes + ['amount' => '45.00']);
    }

    private function storedAmount(Payment $payment): string
    {
        return number_format((float) DB::table('payments')->where('id', $payment->id)->value('amount'), 2, '.', '');
    }

    /** The database's error message, or null if the statement succeeded. */
    private function databaseError(callable $statement): ?string
    {
        try {
            DB::transaction(fn () => $statement());
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function assertDatabaseRefusesAmountChange(callable $statement): void
    {
        $error = $this->databaseError($statement);

        $this->assertNotNull($error, 'The database accepted a change of payments.amount.');
        $this->assertStringContainsString(self::MESSAGE, $error);
    }

    public function test_a_new_invoice_is_created_with_its_amount(): void
    {
        $payment = $this->invoice(['amount' => '12.34']);
        $this->assertSame('12.34', $this->storedAmount($payment));

        DB::table('payments')->insert([
            'member_id' => $payment->member_id, 'amount' => '99999999.99', 'status' => 'unpaid',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame('99999999.99', $this->storedAmount(Payment::query()->latest('id')->first()));
    }

    public function test_the_service_creates_invoices_with_the_plan_price(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->create(['price' => '30.50', 'duration_days' => 30]);

        $subscription = app(SubscriptionService::class)->createSubscription(Member::factory()->create(), $plan, $admin);

        $this->assertSame('30.50', $this->storedAmount($subscription->payments()->sole()));
    }

    public function test_eloquent_refuses_to_change_the_amount_after_it_is_saved(): void
    {
        $payment = $this->invoice();

        foreach ([
            fn () => $payment->update(['amount' => '1.00']),
            fn () => $payment->fresh()->forceFill(['amount' => '0.01'])->save(),
            fn () => tap($payment->fresh(), fn (Payment $p) => $p->amount = '45.01')->save(),
            fn () => $payment->fresh()->fill(['amount' => '45.00', 'notes' => 'x'])->forceFill(['amount' => '46'])->save(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Eloquent saved a changed amount.');
            } catch (LogicException $e) {
                $this->assertSame('Invoice amount is fixed when the invoice is created and cannot be changed.', $e->getMessage());
            }

            $this->assertSame('45.00', $this->storedAmount($payment));
        }

        $this->assertNull($payment->fresh()->notes);
    }

    public function test_query_builder_and_raw_sql_cannot_change_the_amount(): void
    {
        $payment = $this->invoice();
        $other = $this->invoice(['amount' => '10.00']);

        $this->assertDatabaseRefusesAmountChange(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => '1.00']));
        // Together with allowed columns, the whole statement is refused.
        $this->assertDatabaseRefusesAmountChange(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => '0', 'status' => 'paid', 'payment_method' => 'cash', 'paid_at' => now()]));
        $this->assertDatabaseRefusesAmountChange(fn () => DB::table('payments')->update(['amount' => DB::raw('amount * 0.5')]));
        // Eloquent's mass update skips model events, so only the trigger stops it.
        $this->assertDatabaseRefusesAmountChange(fn () => Payment::whereKey($payment->id)->update(['amount' => '2.00']));
        $this->assertDatabaseRefusesAmountChange(fn () => DB::update('update payments set amount = ? where id = ?', ['3.00', $payment->id]));
        $this->assertDatabaseRefusesAmountChange(fn () => DB::unprepared("update payments set amount = 4 where id = {$payment->id}"));
        $this->assertDatabaseRefusesAmountChange(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => null]));

        $this->assertSame('45.00', $this->storedAmount($payment));
        $this->assertSame('10.00', $this->storedAmount($other));
        $this->assertSame('unpaid', $payment->fresh()->status);
    }

    public function test_writing_back_the_same_amount_is_not_a_change(): void
    {
        $payment = $this->invoice();

        $this->assertNull($this->databaseError(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => '45.00', 'notes' => 'كما هو'])));
        $this->assertNull($this->databaseError(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => 45])));
        $this->assertSame('45.00', $this->storedAmount($payment));
        $this->assertSame('كما هو', $payment->fresh()->notes);
    }

    public function test_other_columns_can_still_be_updated(): void
    {
        $user = User::factory()->admin()->create();
        $payment = $this->invoice();

        $payment->update(['notes' => 'ملاحظة']);
        DB::table('payments')->where('id', $payment->id)->update(['notes' => 'ملاحظة 2', 'updated_at' => now()]);
        $payment = $payment->fresh();
        $payment->fill(['status' => 'paid', 'payment_method' => 'card', 'paid_at' => now()]);
        $payment->paid_by = $user->id;
        $payment->save();

        $fresh = $payment->fresh();
        $this->assertSame(['paid', 'card', 'ملاحظة 2', $user->id], [$fresh->status, $fresh->payment_method, $fresh->notes, $fresh->paid_by]);
        $this->assertSame('45.00', $this->storedAmount($payment));

        $unpaid = $this->invoice();
        $unpaid->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancellation_reason' => 'سبب']);
        $this->assertSame('cancelled', $unpaid->fresh()->status);
        $this->assertSame('45.00', $this->storedAmount($unpaid));
    }

    public function test_financial_operations_keep_every_amount(): void
    {
        config(['app.cash_closing_start_date' => '2026-12-01']);
        $this->travelTo('2026-12-02 08:00:00');

        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create();
        $service = app(SubscriptionService::class);
        $plan = Plan::factory()->create(['price' => '45.00', 'duration_days' => 30]);

        // Create (paid now and unpaid), pay, renew and pay the renewal.
        $paidNow = $service->createSubscription(Member::factory()->create(), $plan, $cashier, payNow: true, paymentMethod: 'cash');
        $pending = $service->createSubscription(Member::factory()->create(), $plan, $cashier);
        $service->recordPayment($pending->payments()->sole(), $cashier, 'cash');
        $plan->update(['price' => '50.00']);
        $renewal = $service->requestRenewal($pending->fresh(), $cashier);
        $service->recordPayment($renewal, $cashier, 'card');

        // Cancel an unpaid invoice and a subscription with an unpaid invoice.
        $toCancel = $service->createSubscription(Member::factory()->create(), $plan, $cashier);
        $cancellations = app(CancellationService::class);
        $cancellations->cancelInvoice($toCancel->payments()->sole(), $cashier, 'سبب');
        $withInvoice = $service->createSubscription(Member::factory()->create(), $plan, $cashier);
        $cancellations->cancelSubscription($withInvoice, $admin, 'سبب');

        // Partial, then full refund of the first payment.
        $refunds = app(RefundService::class);
        $first = $paidNow->payments()->sole();
        $refunds->refund($first, $admin, '10.00', 'جزئي', $cashier, 'cash');
        $refunds->refund($first, $admin, '35.00', 'الباقي', $cashier, 'cash');

        $this->assertSame(
            ['45.00', '45.00', '50.00', '50.00', '50.00'],
            Payment::query()->orderBy('id')->pluck('id')->map(fn ($id) => $this->storedAmount(Payment::find($id)))->all()
        );
        $this->assertSame(['paid', 'paid', 'paid', 'cancelled', 'cancelled'], Payment::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(2, Refund::count());

        // The drawer closing counts the amounts as they are.
        $this->travelTo('2026-12-03 08:00:00');
        $closing = app(CashClosingService::class)->close($cashier, $cashier, '2026-12-02', '45.00');

        $this->assertSame('45.00', number_format((float) $closing->expected_cash, 2, '.', ''));
        $this->assertSame(
            ['45.00', '45.00', '50.00', '50.00', '50.00'],
            Payment::query()->orderBy('id')->get()->map(fn (Payment $p) => $this->storedAmount($p))->all()
        );
    }
}
