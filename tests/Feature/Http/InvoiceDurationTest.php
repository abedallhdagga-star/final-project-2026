<?php

namespace Tests\Feature\Http;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * An invoice keeps the plan duration in force when it was created: paying
 * it later grants that many days, even if the admin edited the plan since.
 */
class InvoiceDurationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create();
        $this->cashier = User::factory()->cashier()->create();
    }

    private function editPlanDuration(Plan $plan, int $days): void
    {
        $this->actingAs($this->admin)
            ->put(route('plans.update', $plan), [
                'name' => $plan->name,
                'price' => $plan->price,
                'duration_days' => $days,
                'max_freeze_days' => 0,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($days, $plan->fresh()->duration_days);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function createUnpaidSubscription(Member $member, Plan $plan, array $extra = []): Subscription
    {
        $this->actingAs($this->cashier)
            ->post(route('subscriptions.store'), $extra + [
                'member_id' => $member->id,
                'plan_id' => $plan->id,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasNoErrors();

        return Subscription::where('member_id', $member->id)->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function pay(Payment $payment, array $extra = []): void
    {
        $this->actingAs($this->cashier)
            ->post(route('payments.pay', $payment), $extra + ['payment_method' => 'cash'])
            ->assertSessionHasNoErrors();
    }

    private function daysGranted(Subscription $subscription): int
    {
        $subscription->refresh();

        return (int) $subscription->starts_at->diffInDays($subscription->ends_at);
    }

    public function test_old_invoice_keeps_30_days_after_the_plan_changes_to_60(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $subscription = $this->createUnpaidSubscription(Member::factory()->create(), $plan);
        $invoice = Payment::where('subscription_id', $subscription->id)->sole();
        $this->assertSame(30, $invoice->duration_days);

        $this->editPlanDuration($plan, 60);
        $this->travel(2)->days();
        $this->pay($invoice);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2026-12-12', $subscription->starts_at->toDateString());
        $this->assertSame('2027-01-11', $subscription->ends_at->toDateString());
        $this->assertSame(30, $this->daysGranted($subscription));
        $this->assertSame(30, $invoice->fresh()->duration_days);
    }

    public function test_new_invoice_after_the_edit_gets_60_days(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $this->editPlanDuration($plan, 60);

        $subscription = $this->createUnpaidSubscription(Member::factory()->create(), $plan);
        $invoice = Payment::where('subscription_id', $subscription->id)->sole();
        $this->assertSame(60, $invoice->duration_days);

        $this->pay($invoice);

        $this->assertSame(60, $this->daysGranted($subscription));
        $this->assertSame('2027-02-08', $subscription->ends_at->toDateString());
    }

    public function test_subscription_paid_on_creation_uses_and_records_the_current_duration(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $this->editPlanDuration($plan, 45);

        $subscription = $this->createUnpaidSubscription(Member::factory()->create(), $plan, ['pay_now' => '1', 'payment_method' => 'card']);

        $this->assertSame(45, $this->daysGranted($subscription));
        $this->assertSame(45, Payment::where('subscription_id', $subscription->id)->sole()->duration_days);
    }

    public function test_renewal_invoice_keeps_its_duration_after_the_plan_changes(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $subscription = Subscription::factory()->for($plan)->create([
            'starts_at' => '2026-11-20', 'ends_at' => '2026-12-20', 'status' => 'active',
        ]);

        $this->actingAs($this->cashier)
            ->post(route('subscriptions.renew', $subscription), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $renewal = Payment::where('subscription_id', $subscription->id)->sole();
        $this->assertSame(30, $renewal->duration_days);

        $this->editPlanDuration($plan, 90);
        $this->pay($renewal);

        // Extends from the current end date by the 30 days on the invoice.
        $this->assertSame('2027-01-19', $subscription->fresh()->ends_at->toDateString());
    }

    public function test_several_plan_edits_do_not_change_earlier_invoices(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $invoices = [];

        foreach ([30, 60, 7, 365] as $i => $days) {
            if ($i > 0) {
                $this->editPlanDuration($plan, $days);
            }
            $subscription = $this->createUnpaidSubscription(Member::factory()->create(), $plan);
            $invoices[$days] = [Payment::where('subscription_id', $subscription->id)->sole(), $subscription];
        }

        $this->editPlanDuration($plan, 14);

        foreach ($invoices as $days => [$invoice, $subscription]) {
            $this->assertSame($days, $invoice->fresh()->duration_days);
            $this->pay($invoice);
            $this->assertSame($days, $this->daysGranted($subscription), "invoice created at {$days} days");
        }
    }

    public function test_paid_invoices_and_past_subscriptions_are_not_affected(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $paidNow = $this->createUnpaidSubscription(Member::factory()->create(), $plan, ['pay_now' => '1', 'payment_method' => 'cash']);
        $paidLater = $this->createUnpaidSubscription(Member::factory()->create(), $plan);
        $this->pay(Payment::where('subscription_id', $paidLater->id)->sole());
        $expired = Subscription::factory()->for($plan)->expired()->create();
        Payment::factory()->for($expired->member)->for($expired)->paid()->create();

        $snapshot = fn () => [
            DB::table('subscriptions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('payments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
        $before = $snapshot();

        $this->editPlanDuration($plan, 60);
        $this->editPlanDuration($plan, 10);

        $this->assertSame($before, $snapshot());
        $this->assertSame(30, $this->daysGranted($paidNow));
        $this->assertSame(30, $this->daysGranted($paidLater));
    }

    public function test_the_duration_cannot_be_set_through_a_forged_request(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $member = Member::factory()->create();

        // Extra fields on the create form are ignored.
        $subscription = $this->createUnpaidSubscription($member, $plan, ['duration_days' => 365, 'ends_at' => '2030-01-01']);
        $invoice = Payment::where('subscription_id', $subscription->id)->sole();
        $this->assertSame(30, $invoice->duration_days);

        // Extra fields on the pay form are ignored too.
        $this->pay($invoice, ['duration_days' => 365, 'ends_at' => '2030-01-01', 'starts_at' => '2020-01-01']);

        $this->assertSame(30, $this->daysGranted($subscription));
        $this->assertSame(30, $invoice->fresh()->duration_days);
        $this->assertSame('2026-12-10', $subscription->fresh()->starts_at->toDateString());
    }

    public function test_the_duration_on_an_invoice_cannot_be_changed_once_set(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $subscription = $this->createUnpaidSubscription(Member::factory()->create(), $plan);
        $invoice = Payment::where('subscription_id', $subscription->id)->sole();

        try {
            $invoice->update(['duration_days' => 60]);
            $this->fail('The invoice duration was changed.');
        } catch (LogicException) {
        }

        $this->assertSame(30, $invoice->fresh()->duration_days);
        $this->pay($invoice);
        $this->assertSame(30, $this->daysGranted($subscription));
    }

    public function test_an_invoice_without_a_fixed_duration_is_never_paid_with_the_current_plan_duration(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 0]);
        $subscription = $this->createUnpaidSubscription(Member::factory()->create(), $plan);
        $invoice = Payment::where('subscription_id', $subscription->id)->sole();
        DB::table('payments')->where('id', $invoice->id)->update(['duration_days' => null]);
        $before = [$subscription->fresh()->toArray(), $invoice->fresh()->toArray()];

        $this->actingAs($this->cashier)
            ->from(route('dashboard'))
            ->post(route('payments.pay', $invoice), ['payment_method' => 'cash'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('error');

        // Nothing was written: the payment and the subscription are unchanged.
        $this->assertSame($before, [$subscription->fresh()->toArray(), $invoice->fresh()->toArray()]);
    }
}
