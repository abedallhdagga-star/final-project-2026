<?php

namespace Tests\Feature\Console;

use App\Console\Commands\ExpireSubscriptions;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ExpireSubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.business_timezone' => 'Asia/Hebron']);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
    }

    /** Travel to a local Palestine time (the business day), stored as UTC. */
    private function travelToLocal(string $localTime): void
    {
        $this->travelTo(Carbon::parse($localTime, 'Asia/Hebron')->utc());
    }

    private function activeEndingOn(string $date): Subscription
    {
        return Subscription::factory()->create([
            'starts_at' => Carbon::parse($date)->subDays(30),
            'ends_at' => Carbon::parse($date),
            'status' => 'active',
        ]);
    }

    public function test_an_active_subscription_stays_active_for_its_whole_end_date(): void
    {
        $endsToday = $this->activeEndingOn('2026-12-10');

        // Last second of the local end date (21:59:59 UTC).
        $this->travelToLocal('2026-12-10 23:59:59');
        $this->artisan('subscriptions:expire')
            ->expectsOutput('Expired subscriptions: 0')
            ->assertSuccessful();

        $this->assertSame('active', $endsToday->fresh()->status);
    }

    public function test_an_active_subscription_expires_on_the_day_after_its_end_date(): void
    {
        $endedYesterday = $this->activeEndingOn('2026-12-09');

        // Local midnight (9 December 22:00 UTC, still the 9th in UTC).
        $this->travelToLocal('2026-12-10 00:00:00');
        $this->artisan('subscriptions:expire')
            ->expectsOutput('Expired subscriptions: 1')
            ->assertSuccessful();

        $this->assertSame('expired', $endedYesterday->fresh()->status);
    }

    public function test_an_active_subscription_whose_end_date_passed_long_ago_expires(): void
    {
        $endedLastWeek = $this->activeEndingOn('2026-12-03');

        $this->artisan('subscriptions:expire')->assertSuccessful();

        $this->assertSame('expired', $endedLastWeek->fresh()->status);
    }

    public function test_a_subscription_is_never_expired_before_or_on_its_end_date(): void
    {
        $endsTomorrow = $this->activeEndingOn('2026-12-11');

        foreach (['2026-12-10 23:59:59', '2026-12-11 00:00:00', '2026-12-11 23:59:59'] as $moment) {
            $this->travelToLocal($moment);
            $this->artisan('subscriptions:expire')->assertSuccessful();
            $this->assertSame('active', $endsTomorrow->fresh()->status, "Expired too early at {$moment} local");
        }

        // Local midnight after the end date: 11 December 22:00 UTC, when the
        // UTC date is still the end date.
        $this->travelToLocal('2026-12-12 00:00:00');
        $this->artisan('subscriptions:expire')->assertSuccessful();

        $this->assertSame('expired', $endsTomorrow->fresh()->status);
    }

    public function test_expiry_follows_the_local_day_not_the_utc_day(): void
    {
        $endsToday = $this->activeEndingOn('2026-12-10');

        // 10 December 23:30 UTC is already 11 December 01:30 in Palestine:
        // the end date has passed locally, so it expires (with the old UTC
        // day it stayed active until 02:00 local).
        $this->travelTo(Carbon::parse('2026-12-10 23:30:00'));
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 1');

        $this->assertSame('expired', $endsToday->fresh()->status);
    }

    public function test_expiry_on_the_spring_daylight_saving_day(): void
    {
        // Palestine moves from +2 to +3 at 2026-03-28 00:00 UTC (02:00 local
        // becomes 03:00), so 28 March has 23 hours.
        $endsBefore = $this->activeEndingOn('2026-03-27');
        $endsOnDstDay = $this->activeEndingOn('2026-03-28');

        $this->travelToLocal('2026-03-27 23:59:59'); // 21:59:59 UTC (+2)
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 0');

        $this->travelToLocal('2026-03-28 00:00:00'); // 2026-03-27 22:00 UTC
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 1');
        $this->assertSame('expired', $endsBefore->fresh()->status);

        $this->travelToLocal('2026-03-28 23:59:59'); // 20:59:59 UTC (+3)
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 0');
        $this->assertSame('active', $endsOnDstDay->fresh()->status);

        $this->travelToLocal('2026-03-29 00:00:00'); // 2026-03-28 21:00 UTC
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 1');
        $this->assertSame('expired', $endsOnDstDay->fresh()->status);
    }

    public function test_expiry_on_the_autumn_daylight_saving_day(): void
    {
        // Palestine moves back from +3 to +2 at 2026-10-23 23:00 UTC (02:00
        // local becomes 01:00), so 24 October has 25 hours.
        $endsOnDstDay = $this->activeEndingOn('2026-10-24');

        $this->travelToLocal('2026-10-24 00:00:00'); // 2026-10-23 21:00 UTC (+3)
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 0');

        $this->travelToLocal('2026-10-24 23:59:59'); // 21:59:59 UTC (+2)
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 0');
        $this->assertSame('active', $endsOnDstDay->fresh()->status);

        $this->travelToLocal('2026-10-25 00:00:00'); // 2026-10-24 22:00 UTC
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 1');
        $this->assertSame('expired', $endsOnDstDay->fresh()->status);
    }

    public function test_only_active_subscriptions_are_expired(): void
    {
        $past = ['starts_at' => '2026-11-01', 'ends_at' => '2026-12-01'];

        $frozen = Subscription::factory()->frozen(Carbon::parse('2026-11-25'))->create($past);
        $pending = Subscription::factory()->pending()->create($past);
        $cancelled = Subscription::factory()->cancelled()->create($past);
        $expired = Subscription::factory()->expired()->create();

        $this->artisan('subscriptions:expire')
            ->expectsOutput('Expired subscriptions: 0')
            ->assertSuccessful();

        $this->assertSame('frozen', $frozen->fresh()->status);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->status);
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        $ended = $this->activeEndingOn('2026-12-05');
        $running = $this->activeEndingOn('2026-12-20');

        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 1');
        $afterFirstRun = $ended->fresh()->updated_at;

        $this->travel(5)->minutes();
        $this->artisan('subscriptions:expire')->expectsOutput('Expired subscriptions: 0');

        $this->assertSame('expired', $ended->fresh()->status);
        $this->assertEquals($afterFirstRun, $ended->fresh()->updated_at);
        $this->assertSame('active', $running->fresh()->status);
        $this->assertSame(1, Subscription::where('status', 'expired')->count());
    }

    public function test_expiry_changes_no_dates_and_no_payments(): void
    {
        $subscription = $this->activeEndingOn('2026-12-01');
        $payment = Payment::factory()->create([
            'member_id' => $subscription->member_id,
            'subscription_id' => $subscription->id,
            'status' => 'paid',
            'payment_method' => 'cash',
            'paid_at' => Carbon::parse('2026-11-01 09:00:00'),
        ]);
        $paymentBefore = $payment->fresh()->toArray();

        $this->artisan('subscriptions:expire')->assertSuccessful();

        $subscription->refresh();
        $this->assertSame('expired', $subscription->status);
        $this->assertSame('2026-11-01', $subscription->starts_at->toDateString());
        $this->assertSame('2026-12-01', $subscription->ends_at->toDateString());
        $this->assertSame($paymentBefore, $payment->fresh()->toArray());
    }

    public function test_an_expired_subscription_restarts_from_today_when_its_renewal_is_paid(): void
    {
        $plan = Plan::factory()->create(['price' => 45, 'duration_days' => 30]);
        $member = Member::factory()->create();
        $subscription = Subscription::factory()->for($plan)->for($member)->create([
            'starts_at' => '2026-11-01',
            'ends_at' => '2026-12-01',
            'status' => 'active',
        ]);

        $this->artisan('subscriptions:expire')->assertSuccessful();
        $this->assertSame('expired', $subscription->fresh()->status);

        $service = $this->app->make(SubscriptionService::class);
        $invoice = $service->requestRenewal($subscription->fresh(), User::factory()->cashier()->create());
        $service->recordPayment($invoice, User::factory()->cashier()->create(), 'cash');

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame('2027-01-09', $subscription->ends_at->toDateString());
    }

    public function test_the_count_is_logged_without_member_data(): void
    {
        $this->activeEndingOn('2026-12-01');
        $this->activeEndingOn('2026-12-02');

        Log::spy();

        $this->artisan('subscriptions:expire')->assertSuccessful();

        Log::shouldHaveReceived('info')->once()->with(
            'Subscriptions expired.',
            ['operation' => 'subscriptions:expire', 'count' => 2],
        );
    }

    public function test_the_command_is_scheduled_hourly_without_overlapping(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'subscriptions:expire'));

        $this->assertCount(1, $events);

        $event = $events->first();
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }

    public function test_the_command_supports_isolated_runs(): void
    {
        $this->assertContains(
            Isolatable::class,
            class_implements(ExpireSubscriptions::class),
        );

        $this->activeEndingOn('2026-12-01');

        $this->artisan('subscriptions:expire', ['--isolated' => true])
            ->expectsOutput('Expired subscriptions: 1')
            ->assertSuccessful();
    }
}
