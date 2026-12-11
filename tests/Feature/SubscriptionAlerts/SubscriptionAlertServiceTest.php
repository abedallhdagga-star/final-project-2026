<?php

namespace Tests\Feature\SubscriptionAlerts;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MemberProfileService;
use App\Services\SubscriptionAlertService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Which subscriptions the alerts show (phase 9A). "Today" is the local
 * business day in Palestine; the tests start on 10 December 2026 at 12:00
 * local (10:00 UTC, +2).
 */
class SubscriptionAlertServiceTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.business_timezone' => 'Asia/Hebron', 'app.subscription_alert_days' => 7]);
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->plan = Plan::factory()->create(['duration_days' => 30, 'max_freeze_days' => 10]);
    }

    private function service(): SubscriptionAlertService
    {
        return app(SubscriptionAlertService::class);
    }

    private function travelToLocal(string $localTime): void
    {
        $this->travelTo(Carbon::parse($localTime, 'Asia/Hebron')->utc());
    }

    private function sub(string $endsAt, string $status = 'active', ?Member $member = null): Subscription
    {
        return Subscription::factory()->for($member ?? Member::factory()->create())->for($this->plan)->create([
            'status' => $status,
            'starts_at' => Carbon::parse($endsAt)->subDays(30),
            'ends_at' => $endsAt,
        ]);
    }

    /** @return list<int> */
    private function endingIds(int $days = 7): array
    {
        return collect($this->service()->endingSoon($days)->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> */
    private function endedIds(): array
    {
        return collect($this->service()->endedNotRenewed()->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function endingRow(Subscription $subscription, int $days = 7): Subscription
    {
        return collect($this->service()->endingSoon($days)->items())->firstOrFail(fn ($row) => (int) $row->id === $subscription->id);
    }

    private function endedRow(Subscription $subscription): Subscription
    {
        return collect($this->service()->endedNotRenewed()->items())->firstOrFail(fn ($row) => (int) $row->id === $subscription->id);
    }

    private function cardCount(int $days): int
    {
        [$sql, $bindings] = SubscriptionAlertService::endingSoonCountSql($days);

        return (int) DB::table('subscriptions')->selectRaw($sql.' as n', $bindings)->value('n');
    }

    // ---- Section 1: ending within N days --------------------------------

    public function test_ending_within_7_days_counts_today_and_the_end_date(): void
    {
        $today = $this->sub('2026-12-10');
        $inTwo = $this->sub('2026-12-12');
        $lastDay = $this->sub('2026-12-16'); // 7 days left: 10..16
        $tooFar = $this->sub('2026-12-17'); // 8 days left
        $yesterday = $this->sub('2026-12-09'); // ended (expiry not run yet)

        $this->assertSame([$today->id, $inTwo->id, $lastDay->id], $this->endingIds(7));
        $this->assertSame(1, MemberProfileService::remainingDays($today->fresh()));
        $this->assertSame(7, MemberProfileService::remainingDays($lastDay->fresh()));
        $this->assertNotContains($tooFar->id, $this->endingIds(7));
        $this->assertNotContains($yesterday->id, $this->endingIds(7));
    }

    public function test_ending_within_3_days(): void
    {
        $today = $this->sub('2026-12-10');
        $lastDay = $this->sub('2026-12-12');
        $out = $this->sub('2026-12-13');

        $this->assertSame([$today->id, $lastDay->id], $this->endingIds(3));
        $this->assertContains($out->id, $this->endingIds(7));
    }

    public function test_ending_within_14_days(): void
    {
        $lastDay = $this->sub('2026-12-23');
        $out = $this->sub('2026-12-24');

        $this->assertSame([$lastDay->id], $this->endingIds(14));
        $this->assertSame([], $this->endingIds(7));
        $this->assertNotContains($out->id, $this->endingIds(14));
    }

    public function test_only_active_subscriptions_are_ending_soon(): void
    {
        $active = $this->sub('2026-12-12');
        foreach (['pending', 'frozen', 'cancelled', 'expired'] as $status) {
            $this->sub('2026-12-12', $status);
        }

        $this->assertSame([$active->id], $this->endingIds());
    }

    public function test_the_soonest_end_comes_first_and_ties_by_id(): void
    {
        $later = $this->sub('2026-12-14');
        $first = $this->sub('2026-12-11');
        $tieA = $this->sub('2026-12-12');
        $tieB = $this->sub('2026-12-12');

        $this->assertSame([$first->id, $tieA->id, $tieB->id, $later->id], $this->endingIds());
    }

    public function test_a_later_subscription_is_flagged_and_the_ending_one_stays(): void
    {
        $member = Member::factory()->create();
        $ending = $this->sub('2026-12-12', 'active', $member);
        $later = $this->sub('2027-01-11', 'active', $member);

        $this->assertSame([$ending->id], $this->endingIds());
        $this->assertSame(1, (int) $this->endingRow($ending)->later_count);

        // A frozen later one counts too.
        $other = Member::factory()->create();
        $endingToo = $this->sub('2026-12-13', 'active', $other);
        $this->sub('2027-01-20', 'frozen', $other);
        $this->assertSame(1, (int) $this->endingRow($endingToo)->later_count);
        $this->assertSame(0, (int) $this->endingRow($ending)->pending_count);
    }

    public function test_two_active_subscriptions_ending_soon_are_two_rows_and_only_the_earlier_is_flagged(): void
    {
        $member = Member::factory()->create();
        $earlier = $this->sub('2026-12-11', 'active', $member);
        $later = $this->sub('2026-12-15', 'active', $member);

        $this->assertSame([$earlier->id, $later->id], $this->endingIds());
        $this->assertSame(1, (int) $this->endingRow($earlier)->later_count);
        $this->assertSame(0, (int) $this->endingRow($later)->later_count);
    }

    public function test_a_pending_subscription_is_flagged_but_is_not_a_later_subscription(): void
    {
        $member = Member::factory()->create();
        $ending = $this->sub('2026-12-12', 'active', $member);
        Subscription::factory()->for($member)->for($this->plan)->pending()->create();

        $row = $this->endingRow($ending);
        $this->assertSame([0, 1], [(int) $row->later_count, (int) $row->pending_count]);
    }

    public function test_an_unpaid_renewal_invoice_is_flagged_and_does_not_hide_the_subscription(): void
    {
        $ending = $this->sub('2026-12-12');
        app(SubscriptionService::class)->requestRenewal($ending, User::factory()->cashier()->create());

        $this->assertSame(1, (int) $this->endingRow($ending)->unpaid_invoice_count);

        // Paid: the end date moves 30 days on, so it is no longer ending soon.
        app(SubscriptionService::class)->recordPayment(Payment::where('subscription_id', $ending->id)->where('status', 'unpaid')->sole(), User::factory()->cashier()->create());
        $this->assertSame('2027-01-11', $ending->fresh()->ends_at->toDateString());
        $this->assertSame([], $this->endingIds());
    }

    // ---- Section 2: ended in the last 30 days, not renewed ----------------

    public function test_ended_in_the_last_30_days(): void
    {
        $yesterday = $this->sub('2026-12-09', 'expired');
        $thirtyDays = $this->sub('2026-11-10', 'expired'); // today - 30
        $tooOld = $this->sub('2026-11-09', 'expired'); // today - 31
        $cancelled = $this->sub('2026-12-05', 'cancelled');
        $endsToday = $this->sub('2026-12-10');

        $this->assertSame([$yesterday->id, $thirtyDays->id], $this->endedIds());
        $this->assertNotContains($tooOld->id, $this->endedIds());
        $this->assertNotContains($cancelled->id, $this->endedIds());
        $this->assertNotContains($endsToday->id, $this->endedIds());
    }

    public function test_an_active_subscription_whose_end_date_passed_is_shown_as_ended_and_not_changed(): void
    {
        $notExpiredYet = $this->sub('2026-12-08');

        $this->assertSame([$notExpiredYet->id], $this->endedIds());
        $this->assertSame('active', $this->endedRow($notExpiredYet)->status);
        $this->assertSame('active', $notExpiredYet->fresh()->status);
    }

    public function test_renewing_and_paying_the_same_subscription_removes_it(): void
    {
        $expired = $this->sub('2026-12-05', 'expired');
        $service = app(SubscriptionService::class);
        $invoice = $service->requestRenewal($expired, User::factory()->cashier()->create());

        // Unpaid renewal invoice: not a renewal yet.
        $this->assertSame([$expired->id], $this->endedIds());
        $this->assertSame(1, (int) $this->endedRow($expired)->unpaid_invoice_count);

        $service->recordPayment($invoice, User::factory()->cashier()->create());
        $this->assertSame('active', $expired->fresh()->status);
        $this->assertSame([], $this->endedIds());
    }

    public function test_another_active_subscription_ending_today_or_later_covers_it(): void
    {
        $member = Member::factory()->create();
        $ended = $this->sub('2026-12-05', 'expired', $member);
        $current = $this->sub('2026-12-10', 'active', $member); // ends today: still running

        $this->assertSame([], $this->endedIds());

        DB::table('subscriptions')->where('id', $current->id)->update(['status' => 'cancelled']);
        $this->assertSame([$ended->id], $this->endedIds());
    }

    public function test_another_frozen_subscription_covers_it(): void
    {
        $member = Member::factory()->create();
        $this->sub('2026-12-05', 'expired', $member);
        $this->sub('2026-12-01', 'frozen', $member); // frozen, even with a past end date

        $this->assertSame([], $this->endedIds());
    }

    public function test_a_pending_subscription_or_an_unpaid_invoice_is_not_a_renewal(): void
    {
        $member = Member::factory()->create();
        $ended = $this->sub('2026-12-05', 'expired', $member);
        Subscription::factory()->for($member)->for($this->plan)->pending()->create();

        $this->assertSame([$ended->id], $this->endedIds());
        $this->assertSame(1, (int) $this->endedRow($ended)->pending_count);
    }

    public function test_one_row_per_member_their_latest_ended_subscription(): void
    {
        $member = Member::factory()->create();
        $this->sub('2026-11-20', 'expired', $member);
        $latest = $this->sub('2026-12-01', 'expired', $member);
        $other = $this->sub('2026-11-25', 'expired');

        $this->assertSame([$latest->id, $other->id], $this->endedIds());

        // Same end date: the newer subscription.
        $twins = Member::factory()->create();
        $this->sub('2026-12-03', 'expired', $twins);
        $newer = $this->sub('2026-12-03', 'expired', $twins);
        $this->assertSame([$newer->id, $latest->id, $other->id], $this->endedIds());
    }

    public function test_an_older_ended_subscription_does_not_hide_a_member_whose_latest_is_outside_the_window(): void
    {
        // The latest ended subscription is in the window; an older one out
        // of the window never shows on its own.
        $member = Member::factory()->create();
        $this->sub('2026-10-01', 'expired', $member);

        $this->assertSame([], $this->endedIds());
    }

    // ---- Members ----------------------------------------------------------

    public function test_inactive_members_are_shown_with_their_status(): void
    {
        $member = Member::factory()->inactive()->create();
        $ending = $this->sub('2026-12-12', 'active', $member);
        $ended = $this->sub('2026-12-01', 'expired', Member::factory()->inactive()->create());

        $this->assertSame('inactive', $this->endingRow($ending)->member_status);
        $this->assertSame('inactive', $this->endedRow($ended)->member_status);
    }

    public function test_deleted_members_never_appear_and_are_not_counted(): void
    {
        $member = Member::factory()->create();
        $this->sub('2026-12-05', 'expired', $member);
        $member->delete(); // soft delete (no current subscription)

        // An active subscription of a deleted member can't be created by
        // the app; the alerts still leave it out.
        $ghost = Member::factory()->create();
        $this->sub('2026-12-12', 'active', $ghost);
        DB::table('members')->where('id', $ghost->id)->update(['deleted_at' => now()]);

        $this->assertSame([], $this->endingIds());
        $this->assertSame([], $this->endedIds());
        $this->assertSame(0, $this->cardCount(7));
    }

    // ---- Card count -------------------------------------------------------

    public function test_the_card_count_matches_the_list_for_every_period(): void
    {
        foreach (['2026-12-10', '2026-12-12', '2026-12-16', '2026-12-17', '2026-12-23', '2026-12-24', '2026-12-09'] as $date) {
            $this->sub($date);
        }
        $this->sub('2026-12-12', 'frozen');
        $this->sub('2026-12-12', 'pending');
        $member = Member::factory()->inactive()->create();
        $this->sub('2026-12-11', 'active', $member);

        foreach (SubscriptionAlertService::DAY_OPTIONS as $days) {
            $this->assertSame($this->service()->endingSoon($days)->total(), $this->cardCount($days), "{$days} days");
        }
        $this->assertSame([3, 4, 6], array_map(fn ($d) => $this->cardCount($d), [3, 7, 14]));
    }

    // ---- Day boundaries (Asia/Hebron) ------------------------------------

    public function test_at_local_midnight_ending_today_becomes_ended_together_with_the_expiry(): void
    {
        $sub = $this->sub('2026-12-10');

        $this->travelToLocal('2026-12-10 23:59:59'); // 21:59:59 UTC
        $this->assertSame([$sub->id], $this->endingIds());
        $this->assertSame([], $this->endedIds());
        $this->assertSame(1, MemberProfileService::remainingDays($sub->fresh()));
        $this->assertSame(0, app(SubscriptionService::class)->expireEndedSubscriptions());

        $this->travelToLocal('2026-12-11 00:00:00'); // 22:00 UTC, still 10 December in UTC
        $this->assertSame([], $this->endingIds());
        $this->assertSame([$sub->id], $this->endedIds());
        $this->assertSame(1, app(SubscriptionService::class)->expireEndedSubscriptions());
        $this->assertSame([$sub->id], $this->endedIds());
        $this->assertSame('expired', $this->endedRow($sub)->status);
    }

    public function test_the_last_day_of_the_7_day_window_moves_at_local_midnight(): void
    {
        $sub = $this->sub('2026-12-17');

        $this->travelToLocal('2026-12-10 23:59:59');
        $this->assertSame([], $this->endingIds());
        $this->assertSame(0, $this->cardCount(7));

        $this->travelToLocal('2026-12-11 00:00:00');
        $this->assertSame([$sub->id], $this->endingIds());
        $this->assertSame(1, $this->cardCount(7));
    }

    public function test_the_30_day_window_moves_at_local_midnight(): void
    {
        $sub = $this->sub('2026-11-10', 'expired');

        $this->travelToLocal('2026-12-10 23:59:59');
        $this->assertSame([$sub->id], $this->endedIds());

        $this->travelToLocal('2026-12-11 00:00:00');
        $this->assertSame([], $this->endedIds());
    }

    public function test_spring_daylight_saving_day(): void
    {
        // 28 March 2026 starts at 2026-03-27 22:00 UTC (+2) and ends at
        // 2026-03-28 21:00 UTC (+3): 23 hours.
        $endsOnDstDay = $this->sub('2026-03-28');

        $this->travelTo(Carbon::parse('2026-03-27 21:59:59')); // 27 Mar 23:59:59 local
        $this->assertSame([$endsOnDstDay->id], $this->endingIds(3)); // 27, 28 = 2 days left
        $this->assertSame(2, MemberProfileService::remainingDays($endsOnDstDay->fresh()));

        $this->travelTo(Carbon::parse('2026-03-28 20:59:59')); // 28 Mar 23:59:59 local (+3)
        $this->assertSame([$endsOnDstDay->id], $this->endingIds(3));
        $this->assertSame([], $this->endedIds());

        $this->travelTo(Carbon::parse('2026-03-28 21:00:00')); // 29 Mar 00:00 local
        $this->assertSame([], $this->endingIds(3));
        $this->assertSame([$endsOnDstDay->id], $this->endedIds());
        $this->assertSame(1, app(SubscriptionService::class)->expireEndedSubscriptions());
    }

    public function test_autumn_daylight_saving_day(): void
    {
        // 24 October 2026 runs from 2026-10-23 21:00 UTC (+3) to
        // 2026-10-24 22:00 UTC (+2): 25 hours, 01:00-02:00 twice.
        $endsOnDstDay = $this->sub('2026-10-24');

        $this->travelTo(Carbon::parse('2026-10-23 23:30:00')); // 24 Oct 01:30 local, the second time
        $this->assertSame([$endsOnDstDay->id], $this->endingIds(3));

        $this->travelTo(Carbon::parse('2026-10-24 21:59:59')); // 24 Oct 23:59:59 local (+2)
        $this->assertSame([$endsOnDstDay->id], $this->endingIds(3));
        $this->assertSame([], $this->endedIds());

        $this->travelTo(Carbon::parse('2026-10-24 22:00:00')); // 25 Oct 00:00 local
        $this->assertSame([], $this->endingIds(3));
        $this->assertSame([$endsOnDstDay->id], $this->endedIds());
    }

    public function test_bounds_work_with_dates_stored_with_or_without_a_time(): void
    {
        // Eloquent stores "Y-m-d 00:00:00" on SQLite; a plain "Y-m-d"
        // written by SQL must fall on the same side of every bound.
        $subs = [];
        foreach (['2026-12-10', '2026-12-16', '2026-12-17', '2026-12-09', '2026-11-10', '2026-11-09'] as $date) {
            $subs[$date] = $this->sub($date, $date < '2026-12-10' ? 'expired' : 'active');
        }
        $expectedEnding = [$subs['2026-12-10']->id, $subs['2026-12-16']->id];
        $expectedEnded = [$subs['2026-12-09']->id, $subs['2026-11-10']->id];

        $this->assertSame($expectedEnding, $this->endingIds());
        $this->assertSame($expectedEnded, $this->endedIds());

        foreach ($subs as $date => $sub) {
            DB::table('subscriptions')->where('id', $sub->id)->update(['ends_at' => $date]);
        }

        $this->assertSame($expectedEnding, $this->endingIds());
        $this->assertSame($expectedEnded, $this->endedIds());
        $this->assertSame(2, $this->cardCount(7));
    }

    // ---- Setting ----------------------------------------------------------

    public function test_the_default_period_comes_from_the_setting_and_only_allows_the_filters(): void
    {
        $cases = [7 => 7, 3 => 3, 14 => 14, '14' => 14, ' 3 ' => 3, 10 => 7, '10' => 7, 'abc' => 7, '' => 7, '-7' => 7, '7.5' => 7];
        foreach ($cases as $value => $expected) {
            config(['app.subscription_alert_days' => $value]);
            $this->assertSame($expected, SubscriptionAlertService::defaultDays(), var_export($value, true));
        }
        config(['app.subscription_alert_days' => null]);
        $this->assertSame(7, SubscriptionAlertService::defaultDays());
    }

    // ---- Read only --------------------------------------------------------

    public function test_reading_the_alerts_changes_nothing(): void
    {
        $this->sub('2026-12-12');
        $this->sub('2026-12-01'); // active with a past end date: shown, not expired
        $this->sub('2026-12-05', 'expired');
        $snapshot = fn () => [
            DB::table('subscriptions')->orderBy('id')->get()->toArray(),
            DB::table('payments')->orderBy('id')->get()->toArray(),
            DB::table('members')->orderBy('id')->get()->toArray(),
        ];
        $before = $snapshot();

        $this->service()->endingSoon(14);
        $this->service()->endedNotRenewed();

        $this->assertEquals($before, $snapshot());
    }
}
