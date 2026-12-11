<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MemberProfileService;
use App\Services\SubscriptionService;
use App\Support\BusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 9-0: one business day (Asia/Hebron, Palestine) for subscriptions,
 * their expiry, reports and cash closing, while storage stays UTC. The
 * interesting moments are between local midnight and 02:00/03:00, when the
 * local date is already the next day but the UTC date is not.
 */
class BusinessDayTest extends TestCase
{
    use RefreshDatabase;

    private const ENV_KEYS = ['APP_BUSINESS_TIMEZONE', 'APP_REPORT_TIMEZONE'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.business_timezone' => 'Asia/Hebron']);
    }

    private function travelToLocal(string $localTime): void
    {
        $this->travelTo(Carbon::parse($localTime, 'Asia/Hebron')->utc());
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    private function staff(): User
    {
        return User::factory()->cashier()->create();
    }

    // ---- Configuration ---------------------------------------------------

    /**
     * Reads config/app.php with the given environment, as a fresh boot would.
     *
     * @param  array<string, string|null>  $env
     */
    private function configuredZone(array $env): string
    {
        $saved = [];
        foreach (self::ENV_KEYS as $key) {
            $saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $value = $env[$key] ?? null;
            if ($value === null) {
                unset($_SERVER[$key], $_ENV[$key]);
                putenv($key);
            } else {
                $_SERVER[$key] = $_ENV[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        try {
            return (require config_path('app.php'))['business_timezone'];
        } finally {
            foreach ($saved as $key => [$server, $envValue, $putenv]) {
                $server === null ? $_SERVER = array_diff_key($_SERVER, [$key => 1]) : $_SERVER[$key] = $server;
                $envValue === null ? $_ENV = array_diff_key($_ENV, [$key => 1]) : $_ENV[$key] = $envValue;
                $putenv === false ? putenv($key) : putenv("{$key}={$putenv}");
            }
        }
    }

    public function test_the_default_business_time_zone_is_palestine(): void
    {
        $this->assertSame('Asia/Hebron', $this->configuredZone([]));
    }

    public function test_the_old_report_setting_is_still_read_when_the_new_one_is_unset(): void
    {
        $this->assertSame('Africa/Cairo', $this->configuredZone(['APP_REPORT_TIMEZONE' => 'Africa/Cairo']));
    }

    public function test_the_new_setting_wins_over_the_old_one(): void
    {
        $this->assertSame('Asia/Hebron', $this->configuredZone([
            'APP_BUSINESS_TIMEZONE' => 'Asia/Hebron', 'APP_REPORT_TIMEZONE' => 'Africa/Cairo',
        ]));
    }

    public function test_the_application_time_zone_and_storage_stay_utc(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function test_an_invalid_time_zone_is_refused_instead_of_shifting_days(): void
    {
        foreach (['Palestine', '+02:00', 'EET', ''] as $invalid) {
            config(['app.business_timezone' => $invalid]);
            try {
                BusinessDay::today();
                $this->fail("Accepted {$invalid}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not a valid time zone', $e->getMessage());
            }
        }
    }

    public function test_the_page_label_names_the_zone(): void
    {
        $this->assertSame('فلسطين', BusinessDay::label());
        config(['app.business_timezone' => 'Africa/Cairo']);
        $this->assertSame('القاهرة', BusinessDay::label());
        config(['app.business_timezone' => 'Europe/Berlin']);
        $this->assertSame('Europe/Berlin', BusinessDay::label());
    }

    // ---- Today at local midnight ------------------------------------------

    public function test_today_changes_at_local_midnight_not_utc_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 21:59:59')); // 23:59:59 local (+2)
        $this->assertSame('2026-12-10', BusinessDay::todayString());

        $this->travelTo(Carbon::parse('2026-12-10 22:00:00')); // 11 Dec 00:00 local
        $this->assertSame('2026-12-11', BusinessDay::todayString());
        $this->assertSame('2026-12-11 00:00:00', BusinessDay::today()->toDateTimeString());
        $this->assertSame('UTC', BusinessDay::today()->getTimezone()->getName());
    }

    public function test_today_across_both_palestine_daylight_saving_changes(): void
    {
        // Spring: +2 -> +3 at 2026-03-28 00:00 UTC (02:00 local -> 03:00).
        $this->travelTo(Carbon::parse('2026-03-27 21:59:59'));
        $this->assertSame('2026-03-27', BusinessDay::todayString());
        $this->travelTo(Carbon::parse('2026-03-27 22:00:00'));
        $this->assertSame('2026-03-28', BusinessDay::todayString());
        $this->travelTo(Carbon::parse('2026-03-28 20:59:59'));
        $this->assertSame('2026-03-28', BusinessDay::todayString());
        $this->travelTo(Carbon::parse('2026-03-28 21:00:00')); // local midnight is now 21:00 UTC
        $this->assertSame('2026-03-29', BusinessDay::todayString());
        $this->assertSame('2026-03-28 21:00:00', BusinessDay::dayStart('2026-03-29')->utc()->toDateTimeString());

        // Autumn: +3 -> +2 at 2026-10-23 23:00 UTC (02:00 local -> 01:00).
        $this->travelTo(Carbon::parse('2026-10-23 20:59:59'));
        $this->assertSame('2026-10-23', BusinessDay::todayString());
        $this->travelTo(Carbon::parse('2026-10-23 21:00:00'));
        $this->assertSame('2026-10-24', BusinessDay::todayString());
        $this->travelTo(Carbon::parse('2026-10-24 21:59:59')); // 25-hour day
        $this->assertSame('2026-10-24', BusinessDay::todayString());
        $this->travelTo(Carbon::parse('2026-10-24 22:00:00'));
        $this->assertSame('2026-10-25', BusinessDay::todayString());
    }

    public function test_a_stored_utc_time_gets_its_local_date(): void
    {
        $this->assertSame('2026-12-10', BusinessDay::dateOf('2026-12-10 21:59:59'));
        $this->assertSame('2026-12-11', BusinessDay::dateOf('2026-12-10 22:00:00'));
        $this->assertSame('2026-12-11 00:30', BusinessDay::local(Carbon::parse('2026-12-10 22:30:00'))->format('Y-m-d H:i'));
    }

    // ---- Subscriptions ----------------------------------------------------

    public function test_a_subscription_created_after_local_midnight_starts_on_the_local_date(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $this->travelToLocal('2026-12-11 00:30:00'); // still 10 December in UTC

        $pending = $this->service()->createSubscription(Member::factory()->create(), $plan, $this->staff());
        $paid = $this->service()->createSubscription(Member::factory()->create(), $plan, $this->staff(), true, 'cash');

        foreach ([$pending, $paid] as $subscription) {
            $subscription->refresh();
            $this->assertSame('2026-12-11', $subscription->starts_at->toDateString());
            $this->assertSame('2027-01-10', $subscription->ends_at->toDateString());
        }
        // The payment time itself is stored in UTC, unchanged.
        $this->assertSame('2026-12-10 22:30:00', DB::table('payments')->where('subscription_id', $paid->id)->value('paid_at'));
    }

    public function test_a_subscription_created_on_the_spring_daylight_saving_day(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $this->travelToLocal('2026-03-28 00:30:00'); // 2026-03-27 22:30 UTC

        $subscription = $this->service()->createSubscription(Member::factory()->create(), $plan, $this->staff(), true, 'cash');

        $this->assertSame(['2026-03-28', '2026-04-27'], [$subscription->starts_at->toDateString(), $subscription->ends_at->toDateString()]);
    }

    public function test_paying_a_pending_subscription_after_local_midnight_starts_it_on_the_local_date(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $this->travelToLocal('2026-12-10 12:00:00');
        $subscription = $this->service()->createSubscription(Member::factory()->create(), $plan, $this->staff());

        $this->travelToLocal('2026-12-12 01:00:00'); // 11 December 23:00 UTC
        $this->service()->recordPayment(Payment::where('subscription_id', $subscription->id)->sole(), $this->staff());

        $subscription->refresh();
        $this->assertSame(['active', '2026-12-12', '2027-01-11'], [$subscription->status, $subscription->starts_at->toDateString(), $subscription->ends_at->toDateString()]);
    }

    public function test_a_renewal_paid_before_the_end_date_extends_from_the_end_date(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create(['starts_at' => '2026-11-12', 'ends_at' => '2026-12-12', 'status' => 'active']);
        $this->travelToLocal('2026-12-11 00:30:00');

        $invoice = $this->service()->requestRenewal($subscription, $this->staff());
        $this->service()->recordPayment($invoice, $this->staff());

        $this->assertSame('2027-01-11', $subscription->fresh()->ends_at->toDateString());
    }

    public function test_a_renewal_paid_on_the_end_date_counts_from_that_local_day(): void
    {
        // Ends on local 11 December; paid at 00:30 local that day (UTC is
        // still the 10th). Today is the end date, so the extension starts
        // from it, giving the same date as extending from ends_at.
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create(['starts_at' => '2026-11-11', 'ends_at' => '2026-12-11', 'status' => 'active']);
        $this->travelToLocal('2026-12-11 00:30:00');

        $invoice = $this->service()->requestRenewal($subscription, $this->staff());
        $this->service()->recordPayment($invoice, $this->staff());

        $this->assertSame('2027-01-10', $subscription->fresh()->ends_at->toDateString());
    }

    public function test_a_renewal_paid_after_local_midnight_past_the_end_date_restarts_from_the_local_date(): void
    {
        // Ended on 10 December (still `active`: the hourly expiry has not run
        // yet). At 00:30 local on the 11th the end date has passed locally,
        // so the new period counts from the 11th, not from the UTC date.
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create(['starts_at' => '2026-11-10', 'ends_at' => '2026-12-10', 'status' => 'active']);
        $invoice = $this->service()->requestRenewal($subscription, $this->staff());

        $this->travelToLocal('2026-12-11 00:30:00');
        $this->service()->recordPayment($invoice, $this->staff());

        $this->assertSame(['active', '2027-01-10'], [$subscription->fresh()->status, $subscription->fresh()->ends_at->toDateString()]);
    }

    public function test_an_expired_subscription_renewed_after_local_midnight_restarts_from_the_local_date(): void
    {
        $plan = Plan::factory()->create(['duration_days' => 30]);
        $subscription = Subscription::factory()->for($plan)->create(['starts_at' => '2026-11-01', 'ends_at' => '2026-12-01', 'status' => 'expired']);
        $invoice = $this->service()->requestRenewal($subscription, $this->staff());

        $this->travelToLocal('2026-12-11 01:59:00');
        $this->service()->recordPayment($invoice, $this->staff());

        $this->assertSame(['active', '2027-01-10'], [$subscription->fresh()->status, $subscription->fresh()->ends_at->toDateString()]);
    }

    public function test_freeze_and_unfreeze_count_local_days(): void
    {
        $plan = Plan::factory()->create(['max_freeze_days' => 10]);
        $subscription = Subscription::factory()->for($plan)->create(['starts_at' => '2026-12-01', 'ends_at' => '2026-12-31', 'status' => 'active']);

        $this->travelToLocal('2026-12-11 00:30:00'); // 10 December in UTC
        $this->service()->freezeSubscription($subscription);
        $this->assertSame('2026-12-11', $subscription->fresh()->frozen_at->toDateString());

        $this->travelToLocal('2026-12-14 00:30:00'); // 13 December in UTC
        $this->service()->unfreezeSubscription($subscription);

        $subscription->refresh();
        $this->assertSame(['active', 3, '2027-01-03'], [$subscription->status, $subscription->frozen_days_used, $subscription->ends_at->toDateString()]);
    }

    public function test_unfreeze_late_in_the_local_evening_counts_the_local_days(): void
    {
        // Frozen on local 10 December 23:00 (21:00 UTC) and unfrozen on local
        // 13 December 00:30 (12 December 22:30 UTC): three local days. With
        // the UTC date this was two.
        $plan = Plan::factory()->create(['max_freeze_days' => 10]);
        $subscription = Subscription::factory()->for($plan)->create(['starts_at' => '2026-12-01', 'ends_at' => '2026-12-31', 'status' => 'active']);

        $this->travelToLocal('2026-12-10 23:00:00');
        $this->service()->freezeSubscription($subscription);
        $this->travelToLocal('2026-12-13 00:30:00');
        $this->service()->unfreezeSubscription($subscription);

        $this->assertSame([3, '2027-01-03'], [$subscription->fresh()->frozen_days_used, $subscription->fresh()->ends_at->toDateString()]);
    }

    public function test_remaining_days_and_the_expiry_agree_at_local_midnight(): void
    {
        $subscription = Subscription::factory()->create(['starts_at' => '2026-11-10', 'ends_at' => '2026-12-10', 'status' => 'active']);

        $this->travelToLocal('2026-12-10 23:59:59');
        $this->assertSame(1, MemberProfileService::remainingDays($subscription->fresh()));
        $this->assertSame(0, $this->service()->expireEndedSubscriptions());

        $this->travelToLocal('2026-12-11 00:00:00');
        $this->assertSame(0, MemberProfileService::remainingDays($subscription->fresh()));
        $this->assertSame(1, $this->service()->expireEndedSubscriptions());
        $this->assertSame('expired', $subscription->fresh()->status);
    }

    public function test_the_dashboard_shows_the_local_payment_date(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 08:00:00'));
        Payment::factory()->create(['status' => 'paid', 'payment_method' => 'cash', 'paid_at' => '2026-12-10 22:30:00']);

        $this->actingAs(User::factory()->admin()->create())->get('/')
            ->assertOk()
            ->assertSee('مدفوع (2026-12-11)');
    }
}
