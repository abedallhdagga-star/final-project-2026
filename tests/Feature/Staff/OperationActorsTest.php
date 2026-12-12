<?php

namespace Tests\Feature\Staff;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\StaffService;
use App\Services\SubscriptionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Who issued each invoice and who recorded each payment: taken from the
 * signed-in user on the server, never from the request; permanent; NULL
 * on records made before it was recorded.
 */
class OperationActorsTest extends StaffTestCase
{
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plan = Plan::factory()->create(['price' => 45, 'duration_days' => 30]);
    }

    private function forged(User $someoneElse): array
    {
        return ['created_by' => $someoneElse->id, 'paid_by' => $someoneElse->id, 'user_id' => $someoneElse->id, 'by' => $someoneElse->id];
    }

    public function test_creating_a_subscription_records_who_created_it_and_its_invoice(): void
    {
        $cashier = User::factory()->cashier()->create();
        $other = User::factory()->admin()->create();
        $member = Member::factory()->create();

        $this->actingAs($cashier)->post(route('subscriptions.store'), [
            'member_id' => $member->id, 'plan_id' => $this->plan->id, 'idempotency_key' => 'k1',
        ] + $this->forged($other))->assertSessionHasNoErrors();

        $subscription = Subscription::sole();
        $invoice = Payment::sole();
        $this->assertSame($cashier->id, $subscription->created_by);
        $this->assertSame([$cashier->id, null], [$invoice->created_by, $invoice->paid_by]);
    }

    public function test_paying_at_creation_records_the_same_user_as_payer(): void
    {
        $cashier = User::factory()->cashier()->create();
        $member = Member::factory()->create();

        $this->actingAs($cashier)->post(route('subscriptions.store'), [
            'member_id' => $member->id, 'plan_id' => $this->plan->id, 'pay_now' => '1', 'payment_method' => 'cash', 'idempotency_key' => 'k2',
        ] + $this->forged(User::factory()->admin()->create()))->assertSessionHasNoErrors();

        $invoice = Payment::sole();
        $this->assertSame(['paid', $cashier->id, $cashier->id], [$invoice->status, $invoice->created_by, $invoice->paid_by]);
        $this->assertSame($cashier->id, Subscription::sole()->created_by);
    }

    public function test_paying_an_invoice_records_who_collected_it(): void
    {
        $issuer = User::factory()->cashier()->create();
        $collector = User::factory()->cashier()->create();
        $member = Member::factory()->create();
        $subscription = app(SubscriptionService::class)->createSubscription($member, $this->plan, $issuer);

        $this->actingAs($collector)->post(route('payments.pay', $subscription->payments()->sole()), [
            'payment_method' => 'card',
        ] + $this->forged($issuer))->assertSessionHasNoErrors();

        $invoice = $subscription->payments()->sole();
        $this->assertSame(['paid', $issuer->id, $collector->id], [$invoice->status, $invoice->created_by, $invoice->paid_by]);
        $this->assertSame($issuer->id, $subscription->fresh()->created_by);
    }

    public function test_a_renewal_records_who_issued_and_who_paid_the_renewal_invoice(): void
    {
        $creator = User::factory()->cashier()->create();
        $renewer = User::factory()->cashier()->create();
        $payer = User::factory()->admin()->create();
        $member = Member::factory()->create();
        $service = app(SubscriptionService::class);
        $subscription = $service->createSubscription($member, $this->plan, $creator, payNow: true, paymentMethod: 'cash');

        $this->actingAs($renewer)->post(route('subscriptions.renew', $subscription), ['idempotency_key' => 'r1'] + $this->forged($payer))
            ->assertSessionHasNoErrors();
        $renewal = Payment::where('idempotency_key', 'r1')->sole();
        $this->assertSame([$renewer->id, null], [$renewal->created_by, $renewal->paid_by]);

        $this->actingAs($payer)->post(route('payments.pay', $renewal), ['payment_method' => 'transfer'] + $this->forged($renewer))
            ->assertSessionHasNoErrors();
        $renewal->refresh();
        $this->assertSame([$renewer->id, $payer->id], [$renewal->created_by, $renewal->paid_by]);

        // A renewal extends the same subscription (no new one is created),
        // whose creator stays the original one.
        $this->assertSame(1, Subscription::count());
        $this->assertSame($creator->id, $subscription->fresh()->created_by);
        $first = Payment::where('id', '!=', $renewal->id)->sole();
        $this->assertSame([$creator->id, $creator->id], [$first->created_by, $first->paid_by]);
    }

    public function test_old_records_keep_no_actor(): void
    {
        $member = Member::factory()->create();
        $legacySub = Subscription::factory()->for($member)->for($this->plan)->pending()->create();
        $legacyInvoice = Payment::factory()->for($member)->for($legacySub)->create(['status' => 'unpaid']);
        $this->assertNull($legacySub->fresh()->created_by);
        $this->assertSame([null, null], [$legacyInvoice->fresh()->created_by, $legacyInvoice->fresh()->paid_by]);

        // Paying an old invoice records the payer only; who issued it stays unknown.
        $cashier = User::factory()->cashier()->create();
        $this->actingAs($cashier)->post(route('payments.pay', $legacyInvoice), ['payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame([null, $cashier->id], [$legacyInvoice->fresh()->created_by, $legacyInvoice->fresh()->paid_by]);
        $this->assertNull($legacySub->fresh()->created_by);

        $this->actingAs($cashier)->get('/')->assertOk()->assertSeeText('سجّل السداد: '.$cashier->name)->assertDontSee('أصدرها:');
    }

    public function test_deactivating_a_staff_member_keeps_their_name_on_records(): void
    {
        $admin = User::factory()->admin()->create();
        $cashier = User::factory()->cashier()->create(['name' => 'كاشير سابق']);
        $subscription = app(SubscriptionService::class)->createSubscription(Member::factory()->create(), $this->plan, $cashier, payNow: true, paymentMethod: 'cash');

        app(StaffService::class)->setActive($admin, $cashier, false);

        $invoice = $subscription->payments()->sole();
        $this->assertSame([$cashier->id, $cashier->id, $cashier->id], [$subscription->fresh()->created_by, $invoice->created_by, $invoice->paid_by]);
        $this->actingAs($admin)->get('/')->assertOk()
            ->assertSeeText('أنشأه: كاشير سابق')->assertSeeText('أصدرها: كاشير سابق')->assertSeeText('سجّل السداد: كاشير سابق');
    }

    public function test_actors_cannot_be_changed_once_recorded(): void
    {
        $cashier = User::factory()->cashier()->create();
        $other = User::factory()->cashier()->create();
        $subscription = app(SubscriptionService::class)->createSubscription(Member::factory()->create(), $this->plan, $cashier, payNow: true, paymentMethod: 'cash');
        $invoice = $subscription->payments()->sole();

        foreach ([[$subscription, 'created_by'], [$invoice, 'created_by'], [$invoice, 'paid_by']] as [$model, $column]) {
            try {
                $model->fresh()->forceFill([$column => $other->id])->save();
                $this->fail("{$column} was changed.");
            } catch (LogicException $e) {
                $this->assertStringContainsString('cannot be changed', $e->getMessage());
            }
        }

        $this->assertFalse(in_array('created_by', (new Payment)->getFillable(), true));
        $this->assertFalse(in_array('paid_by', (new Payment)->getFillable(), true));
        $this->assertFalse(in_array('created_by', (new Subscription)->getFillable(), true));
    }

    public function test_the_database_refuses_to_delete_a_user_named_on_a_financial_record(): void
    {
        $cashier = User::factory()->cashier()->create();
        app(SubscriptionService::class)->createSubscription(Member::factory()->create(), $this->plan, $cashier);

        $refused = false;
        try {
            DB::transaction(function () use ($cashier) {
                DB::table('users')->where('id', $cashier->id)->delete();
            });
        } catch (QueryException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'A user named on a financial record was deleted.');
        $this->assertNotNull($cashier->fresh());
    }
}
