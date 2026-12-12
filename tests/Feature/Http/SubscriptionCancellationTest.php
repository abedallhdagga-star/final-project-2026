<?php

namespace Tests\Feature\Http;

use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cancelling a subscription (admin only): effective at once, recorded with
 * who, when and why; dates, paid payments and fixed durations unchanged.
 */
class SubscriptionCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->admin = User::factory()->admin()->create(['name' => 'المدير']);
        $this->cashier = User::factory()->cashier()->create();
    }

    private function activeSubscription(): Subscription
    {
        $plan = Plan::factory()->create(['price' => 45, 'duration_days' => 30, 'max_freeze_days' => 7]);
        $subscription = Subscription::factory()->for($plan)->create([
            'starts_at' => '2026-11-20', 'ends_at' => '2026-12-20', 'status' => 'active',
        ]);
        Payment::factory()->for($subscription->member)->for($subscription)->paid()->create(['amount' => 45]);

        return $subscription;
    }

    private function cancel(User $user, Subscription $subscription, array $data = ['reason' => 'طلب العضو']): TestResponse
    {
        return $this->actingAs($user)->from(route('dashboard'))->post(route('subscriptions.cancel', $subscription), $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function dates(Subscription $subscription): array
    {
        $subscription = $subscription->fresh();

        return [
            $subscription->starts_at->toDateString(), $subscription->ends_at->toDateString(),
            $subscription->created_at->toDateTimeString(), $subscription->frozen_days_used, $subscription->plan_id, $subscription->member_id,
        ];
    }

    public function test_admin_cancels_an_active_subscription_at_once(): void
    {
        $subscription = $this->activeSubscription();
        $dates = $this->dates($subscription);
        $paid = Payment::sole()->toArray();

        $this->cancel($this->admin, $subscription, ['reason' => 'انتقل العضو لمدينة أخرى'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $subscription->refresh();
        $this->assertSame('cancelled', $subscription->status);
        $this->assertSame($this->admin->id, $subscription->cancelled_by);
        $this->assertSame('انتقل العضو لمدينة أخرى', $subscription->cancellation_reason);
        $this->assertSame('2026-12-10 10:00:00', $subscription->cancelled_at->toDateTimeString());
        // The sold period stays on record; paid money is not touched.
        $this->assertSame($dates, $this->dates($subscription));
        $this->assertSame($paid, Payment::sole()->toArray());
        $this->assertSame(0, Refund::count());
    }

    public function test_a_cancelled_subscription_is_no_longer_active_anywhere(): void
    {
        $subscription = $this->activeSubscription();
        $this->cancel($this->admin, $subscription)->assertSessionHasNoErrors();

        // Not counted as active on the dashboard.
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertViewHas('stats', fn (array $stats) => ($stats['subscriptions_by_status']['active'] ?? 0) === 0
                && $stats['subscriptions_by_status']['cancelled'] === 1);

        // Can't be renewed, frozen or expired, and stays cancelled.
        $this->actingAs($this->cashier)->from(route('dashboard'))
            ->post(route('subscriptions.renew', $subscription), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors(['error' => 'لا يمكن طلب تجديد لاشتراك مجمد أو ملغى.']);
        $this->actingAs($this->admin)->from(route('dashboard'))
            ->post(route('subscriptions.freeze', $subscription))
            ->assertSessionHasErrors(['error' => 'يمكن تجميد الاشتراكات النشطة فقط.']);

        $this->travelTo(Carbon::parse('2027-01-05'));
        app(SubscriptionService::class)->expireEndedSubscriptions();

        $this->assertSame('cancelled', $subscription->fresh()->status);
        $this->assertSame(0, Payment::where('subscription_id', $subscription->id)->where('status', 'unpaid')->count());
    }

    public function test_admin_can_cancel_a_frozen_subscription(): void
    {
        $subscription = $this->activeSubscription();
        $subscription->update(['status' => 'frozen', 'frozen_at' => '2026-12-05']);
        $dates = $this->dates($subscription);

        $this->cancel($this->admin, $subscription)->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $subscription->fresh()->status);
        $this->assertSame('2026-12-05', $subscription->fresh()->frozen_at->toDateString());
        $this->assertSame($dates, $this->dates($subscription));
    }

    public function test_cancelling_a_pending_subscription_cancels_its_unpaid_invoice(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->pending()->create();
        $invoice = Payment::factory()->for($subscription->member)->for($subscription)->create(['status' => 'unpaid']);

        $this->cancel($this->admin, $subscription, ['reason' => 'لم يدفع'])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame('cancelled', $subscription->fresh()->status);
        $this->assertSame(['cancelled', $this->admin->id, 'لم يدفع', 30], [$invoice->status, $invoice->cancelled_by, $invoice->cancellation_reason, $invoice->duration_days]);
        $this->assertFalse($subscription->member->fresh()->hasUnpaidDues());
    }

    public function test_cancelling_an_active_subscription_cancels_its_unpaid_renewal_but_not_paid_payments(): void
    {
        $subscription = $this->activeSubscription();
        $this->actingAs($this->cashier)->post(route('subscriptions.renew', $subscription), ['idempotency_key' => (string) Str::uuid()]);
        $renewal = Payment::where('status', 'unpaid')->sole();
        $paid = Payment::where('status', 'paid')->sole()->toArray();
        $other = Payment::factory()->paid()->create();
        $otherBefore = $other->fresh()->toArray();

        $this->cancel($this->admin, $subscription)->assertSessionHasNoErrors();

        $this->assertSame(['cancelled', 30, '45.00'], [$renewal->fresh()->status, $renewal->fresh()->duration_days, $renewal->fresh()->amount]);
        $this->assertSame($paid, Payment::whereKey($paid['id'])->sole()->toArray());
        $this->assertSame($otherBefore, $other->fresh()->toArray());
        $this->assertSame(3, Payment::count());
    }

    public function test_cancelled_and_expired_subscriptions_cannot_be_cancelled(): void
    {
        $subscription = $this->activeSubscription();
        $this->cancel($this->admin, $subscription, ['reason' => 'الأول']);
        $first = $subscription->fresh()->toArray();

        $this->cancel($this->admin, $subscription, ['reason' => 'الثاني'])
            ->assertSessionHasErrors(['error' => 'هذا الاشتراك ملغى بالفعل.']);
        $this->assertSame($first, $subscription->fresh()->toArray());

        $expired = Subscription::factory()->expired()->create();
        $this->cancel($this->admin, $expired)->assertSessionHasErrors(['error' => 'لا يمكن إلغاء اشتراك منتهٍ.']);
        $this->assertSame('expired', $expired->fresh()->status);
    }

    public function test_cashier_cannot_cancel_a_subscription_even_by_direct_request(): void
    {
        $subscription = $this->activeSubscription();

        $this->cancel($this->cashier, $subscription)->assertForbidden();
        $this->post('/logout');
        $this->post(route('subscriptions.cancel', $subscription), ['reason' => 'x'])->assertRedirect(route('login'));

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertNull($subscription->fresh()->cancelled_at);
    }

    public function test_reason_is_required_and_forged_fields_are_ignored(): void
    {
        $subscription = $this->activeSubscription();

        $this->cancel($this->admin, $subscription, [])->assertSessionHasErrors(['reason' => 'يجب كتابة سبب الإلغاء.']);
        $this->cancel($this->admin, $subscription, ['reason' => str_repeat('ا', 501)])->assertSessionHasErrors(['reason']);
        $this->assertSame('active', $subscription->fresh()->status);

        $other = User::factory()->admin()->create();
        $this->cancel($this->admin, $subscription, [
            'reason' => 'سبب', 'cancelled_by' => $other->id, 'ends_at' => '2030-01-01', 'status' => 'expired',
        ])->assertSessionHasNoErrors();

        $subscription->refresh();
        $this->assertSame(['cancelled', $this->admin->id, '2026-12-20'], [$subscription->status, $subscription->cancelled_by, $subscription->ends_at->toDateString()]);
    }

    public function test_nothing_is_deleted(): void
    {
        $subscription = $this->activeSubscription();
        $this->actingAs($this->cashier)->post(route('subscriptions.renew', $subscription), ['idempotency_key' => (string) Str::uuid()]);
        $counts = fn () => collect(['members', 'plans', 'subscriptions', 'payments', 'refunds'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $before = $counts();

        $this->cancel($this->admin, $subscription)->assertSessionHasNoErrors();

        $this->assertSame($before, $counts());
    }

    public function test_the_cancel_form_is_shown_to_admins_only_and_the_reason_after(): void
    {
        $subscription = $this->activeSubscription();
        $action = 'action="'.route('subscriptions.cancel', $subscription).'"';

        $this->actingAs($this->cashier)->get(route('dashboard'))->assertDontSee($action, false);
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee($action, false)
            ->assertSee('هل تريد إلغاء هذا الاشتراك فوراً؟', false);

        $this->cancel($this->admin, $subscription, ['reason' => 'طلب العضو']);

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertDontSee($action, false)
            ->assertDontSee('action="'.route('subscriptions.renew', $subscription).'"', false)
            ->assertSeeText('ملغى في 2026-12-10 10:00 بواسطة المدير')
            ->assertSeeText('السبب: طلب العضو');
    }

    public function test_a_member_whose_subscriptions_are_cancelled_can_be_deleted_with_history_kept(): void
    {
        $subscription = $this->activeSubscription();
        $this->cancel($this->admin, $subscription)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->delete(route('members.destroy', $subscription->member))->assertSessionHasNoErrors();

        $this->assertSoftDeleted($subscription->member);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, Payment::count());
    }
}
