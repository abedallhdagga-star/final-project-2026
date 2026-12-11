<?php

namespace Tests\Feature\Reports;

use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Services\FinancialReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Financial report figures: cash basis (paid_at), refunds by refunded_at
 * on the original payment's plan and method, cancelled invoices apart,
 * two unpaid figures, anomalies excluded, Cairo and Palestine days with
 * DST, cents.
 * All times below are the UTC values stored in the database.
 */
class FinancialReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Africa/Cairo']);
        $this->member = Member::factory()->create();
        $this->admin = User::factory()->admin()->create();
    }

    private function service(): FinancialReportService
    {
        return app(FinancialReportService::class);
    }

    private function paid(string $paidAtUtc, string $amount = '10.00', string $method = 'cash', ?Plan $plan = null): Payment
    {
        $subscription = $plan ? Subscription::factory()->for($this->member)->for($plan)->create(['status' => 'active']) : null;

        return Payment::factory()->for($this->member)->create([
            'subscription_id' => $subscription?->id,
            'status' => 'paid',
            'payment_method' => $method,
            'amount' => $amount,
            'paid_at' => $paidAtUtc,
        ]);
    }

    private function refund(Payment $payment, string $refundedAtUtc, string $amount): Refund
    {
        return Refund::factory()->for($payment)->create([
            'amount' => $amount, 'refunded_at' => $refundedAtUtc, 'refunded_by' => $this->admin->id,
        ]);
    }

    private function unpaid(string $createdAtUtc, string $amount): Payment
    {
        return Payment::factory()->for($this->member)->create(['status' => 'unpaid', 'amount' => $amount, 'created_at' => $createdAtUtc]);
    }

    private function cancelled(string $cancelledAtUtc, string $amount, string $createdAtUtc = '2026-01-05 10:00:00'): Payment
    {
        return Payment::factory()->for($this->member)->create([
            'status' => 'cancelled', 'amount' => $amount, 'created_at' => $createdAtUtc,
            'cancelled_at' => $cancelledAtUtc, 'cancelled_by' => $this->admin->id, 'cancellation_reason' => 'سبب',
        ]);
    }

    public function test_spring_dst_day_has_23_hours_and_its_edges_fall_on_the_right_days(): void
    {
        // Cairo moves from +2 to +3 at 2026-04-23 22:00 UTC: local 24 April
        // is UTC [04-23 22:00, 04-24 21:00), only 23 hours long.
        $this->paid('2026-04-23 21:59:59', '1.00'); // 23 Apr 23:59:59 (+2)
        $this->paid('2026-04-23 22:00:00', '2.00'); // 24 Apr 01:00 (+3), first second of the day
        $this->paid('2026-04-24 20:59:59', '4.00'); // 24 Apr 23:59:59 (+3)
        $this->paid('2026-04-24 21:00:00', '8.00'); // 25 Apr 00:00 (+3)

        $report = $this->service()->report('2026-04-23', '2026-04-25', 'day');

        $this->assertSame(['2026-04-23', '2026-04-24', '2026-04-25'], array_keys($report['periods']));
        $this->assertSame(100, $report['periods']['2026-04-23']['paid_cents']);
        $this->assertSame(600, $report['periods']['2026-04-24']['paid_cents']);
        $this->assertSame(2, $report['periods']['2026-04-24']['paid_count']);
        $this->assertSame(800, $report['periods']['2026-04-25']['paid_cents']);
        $this->assertSame('2026-04-22 22:00:00', $report['utc_start']);
        $this->assertSame('2026-04-25 21:00:00', $report['utc_end']);

        // A report of 24 April alone covers exactly its 23 hours.
        $day = $this->service()->report('2026-04-24', '2026-04-24', 'day');
        $this->assertSame(['2026-04-23 22:00:00', '2026-04-24 21:00:00'], [$day['utc_start'], $day['utc_end']]);
        $this->assertSame(600, $day['totals']['paid_cents']);
    }

    public function test_autumn_dst_day_has_25_hours_and_its_edges_fall_on_the_right_days(): void
    {
        // Cairo moves back from +3 to +2 at 2026-10-29 21:00 UTC: local
        // 29 October is UTC [10-28 21:00, 10-29 22:00), 25 hours long.
        $this->paid('2026-10-28 20:59:59', '1.00'); // 28 Oct 23:59:59 (+3)
        $this->paid('2026-10-28 21:00:00', '2.00'); // 29 Oct 00:00 (+3)
        $this->paid('2026-10-29 20:30:00', '4.00'); // 29 Oct 23:30 (+3), before the change
        $this->paid('2026-10-29 21:30:00', '8.00'); // 29 Oct 23:30 (+2), the repeated hour
        $this->paid('2026-10-29 21:59:59', '16.00'); // 29 Oct 23:59:59 (+2)
        $this->paid('2026-10-29 22:00:00', '32.00'); // 30 Oct 00:00 (+2)

        $report = $this->service()->report('2026-10-28', '2026-10-30', 'day');

        $this->assertSame(100, $report['periods']['2026-10-28']['paid_cents']);
        $this->assertSame(3000, $report['periods']['2026-10-29']['paid_cents']);
        $this->assertSame(4, $report['periods']['2026-10-29']['paid_count']);
        $this->assertSame(3200, $report['periods']['2026-10-30']['paid_cents']);

        $day = $this->service()->report('2026-10-29', '2026-10-29', 'day');
        $this->assertSame(['2026-10-28 21:00:00', '2026-10-29 22:00:00'], [$day['utc_start'], $day['utc_end']]);
        $this->assertSame(3000, $day['totals']['paid_cents']);
    }

    public function test_refunds_and_cancellations_also_follow_local_days_across_dst(): void
    {
        $payment = $this->paid('2026-04-20 10:00:00', '50.00');
        $this->refund($payment, '2026-04-23 21:30:00', '5.00'); // 23 Apr 23:30 (+2)
        $this->refund($payment, '2026-04-23 22:30:00', '7.00'); // 24 Apr 01:30 (+3)
        $this->cancelled('2026-10-29 21:30:00', '9.00'); // 29 Oct 23:30 (+2)
        $this->cancelled('2026-10-29 22:00:00', '11.00'); // 30 Oct 00:00 (+2)

        $april = $this->service()->report('2026-04-23', '2026-04-24', 'day')['periods'];
        $this->assertSame([500, 700], [$april['2026-04-23']['refund_cents'], $april['2026-04-24']['refund_cents']]);

        $october = $this->service()->report('2026-10-29', '2026-10-30', 'day')['periods'];
        $this->assertSame([900, 1100], [$october['2026-10-29']['cancelled_cents'], $october['2026-10-30']['cancelled_cents']]);
    }

    public function test_hourly_folding_matches_converting_every_row_for_the_whole_dst_year(): void
    {
        $this->assertFoldingMatchesEveryRow('Africa/Cairo');
    }

    public function test_hourly_folding_matches_converting_every_row_for_the_whole_dst_year_in_palestine(): void
    {
        config(['app.business_timezone' => 'Asia/Hebron']);

        $this->assertFoldingMatchesEveryRow('Asia/Hebron');
    }

    public function test_palestine_spring_dst_day_has_23_hours(): void
    {
        config(['app.business_timezone' => 'Asia/Hebron']);

        // Palestine moves from +2 to +3 at 2026-03-28 00:00 UTC (02:00 local
        // becomes 03:00): local 28 March is UTC [03-27 22:00, 03-28 21:00).
        $this->paid('2026-03-27 21:59:59', '1.00'); // 27 Mar 23:59:59 (+2)
        $this->paid('2026-03-27 22:00:00', '2.00'); // 28 Mar 00:00 (+2)
        $this->paid('2026-03-28 00:00:00', '4.00'); // 28 Mar 03:00 (+3), right after the jump
        $this->paid('2026-03-28 20:59:59', '8.00'); // 28 Mar 23:59:59 (+3)
        $this->paid('2026-03-28 21:00:00', '16.00'); // 29 Mar 00:00 (+3)

        $report = $this->service()->report('2026-03-27', '2026-03-29', 'day');

        $this->assertSame(100, $report['periods']['2026-03-27']['paid_cents']);
        $this->assertSame(1400, $report['periods']['2026-03-28']['paid_cents']);
        $this->assertSame(3, $report['periods']['2026-03-28']['paid_count']);
        $this->assertSame(1600, $report['periods']['2026-03-29']['paid_cents']);
        $this->assertSame('Asia/Hebron', $report['timezone']);

        $day = $this->service()->report('2026-03-28', '2026-03-28', 'day');
        $this->assertSame(['2026-03-27 22:00:00', '2026-03-28 21:00:00'], [$day['utc_start'], $day['utc_end']]);
    }

    public function test_palestine_autumn_dst_day_has_25_hours(): void
    {
        config(['app.business_timezone' => 'Asia/Hebron']);

        // Palestine moves back from +3 to +2 at 2026-10-23 23:00 UTC (02:00
        // local becomes 01:00): local 24 October is UTC [10-23 21:00, 10-24 22:00).
        $this->paid('2026-10-23 20:59:59', '1.00'); // 23 Oct 23:59:59 (+3)
        $this->paid('2026-10-23 21:00:00', '2.00'); // 24 Oct 00:00 (+3)
        $this->paid('2026-10-23 22:30:00', '4.00'); // 24 Oct 01:30 (+3)
        $this->paid('2026-10-23 23:30:00', '8.00'); // 24 Oct 01:30 (+2), the repeated hour
        $this->paid('2026-10-24 21:59:59', '16.00'); // 24 Oct 23:59:59 (+2)
        $this->paid('2026-10-24 22:00:00', '32.00'); // 25 Oct 00:00 (+2)

        $report = $this->service()->report('2026-10-23', '2026-10-25', 'day');

        $this->assertSame(100, $report['periods']['2026-10-23']['paid_cents']);
        $this->assertSame(3000, $report['periods']['2026-10-24']['paid_cents']);
        $this->assertSame(4, $report['periods']['2026-10-24']['paid_count']);
        $this->assertSame(3200, $report['periods']['2026-10-25']['paid_cents']);

        $day = $this->service()->report('2026-10-24', '2026-10-24', 'day');
        $this->assertSame(['2026-10-23 21:00:00', '2026-10-24 22:00:00'], [$day['utc_start'], $day['utc_end']]);
    }

    private function assertFoldingMatchesEveryRow(string $zone): void
    {
        // A row every 5h37m through 2026 (crossing both DST changes, every
        // hour of the day), checked against converting each row in PHP.
        $expected = [];
        $rows = [];
        $at = CarbonImmutable::parse('2025-12-31 18:00:00', 'UTC');
        $i = 0;
        while ($at < CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC')) {
            $cents = 1 + ($i * 37) % 5000;
            $rows[] = ['member_id' => $this->member->id, 'status' => 'paid', 'payment_method' => 'cash',
                'amount' => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100), 'paid_at' => $at->format('Y-m-d H:i:s'),
                'created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $at->format('Y-m-d H:i:s')];
            $local = $at->setTimezone($zone)->format('Y-m-d');
            if ($local >= '2026-01-01' && $local <= '2026-12-31') {
                $expected[$local] = ($expected[$local] ?? 0) + $cents;
            }
            $at = $at->addMinutes(5 * 60 + 37);
            $i++;
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('payments')->insert($chunk);
        }

        $report = $this->service()->report('2026-01-01', '2026-12-31', 'day');

        $this->assertCount(365, $report['periods']);
        foreach ($report['periods'] as $day => $period) {
            $this->assertSame($expected[$day] ?? 0, $period['paid_cents'], "Day {$day}");
        }
        $this->assertSame(array_sum($expected), $report['totals']['paid_cents']);
    }

    public function test_month_and_year_edges_use_local_midnight(): void
    {
        // Local 1 January 2026 00:00 (+2) is 2025-12-31 22:00 UTC.
        $this->paid('2025-12-31 21:59:59', '1.00'); // 31 Dec 2025 local
        $this->paid('2025-12-31 22:00:00', '2.00'); // 1 Jan 2026 local
        $this->paid('2026-01-31 21:59:59', '4.00'); // 31 Jan local
        $this->paid('2026-01-31 22:00:00', '8.00'); // 1 Feb local
        $this->paid('2026-05-31 20:59:59', '16.00'); // 31 May 23:59:59 (+3)
        $this->paid('2026-05-31 21:00:00', '32.00'); // 1 Jun 00:00 (+3)

        $months = $this->service()->report('2025-12-01', '2026-06-30', 'month')['periods'];
        $this->assertSame(['2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'], array_keys($months));
        $this->assertSame([100, 600, 800, 0, 0, 1600, 3200], array_column($months, 'paid_cents'));

        $years = $this->service()->report('2025-01-01', '2026-12-31', 'year')['periods'];
        $this->assertSame(['2025', '2026'], array_column($years, 'key'));
        $this->assertSame([100, 6200], array_column($years, 'paid_cents'));
    }

    public function test_ranges_are_half_open_and_clip_partial_months(): void
    {
        $this->paid('2026-03-09 22:00:00', '1.00'); // 10 Mar 00:00 local: first instant, included
        $this->paid('2026-03-20 21:59:59', '2.00'); // 20 Mar 23:59:59 local: included
        $this->paid('2026-03-20 22:00:00', '4.00'); // 21 Mar 00:00 local: the end, excluded
        $this->paid('2026-03-09 21:59:59', '8.00'); // 9 Mar local: before the start

        $report = $this->service()->report('2026-03-10', '2026-03-20', 'month');

        $this->assertSame(['2026-03'], array_keys($report['periods']));
        $this->assertSame(300, $report['totals']['paid_cents']);
        $this->assertSame(2, $report['totals']['paid_count']);
    }

    public function test_every_period_is_listed_even_when_empty(): void
    {
        $report = $this->service()->report('2026-02-27', '2026-03-02', 'day');

        $this->assertSame(['2026-02-27', '2026-02-28', '2026-03-01', '2026-03-02'], array_keys($report['periods']));
        $this->assertSame(0, $report['totals']['paid_cents']);
        $this->assertSame(0, $report['totals']['net_cents']);
        $this->assertSame([], $report['by_plan']);
    }

    public function test_sums_are_exact_in_cents(): void
    {
        // 0.10 added 30 times is 3.0000000000000013 in floating point.
        foreach (range(1, 30) as $i) {
            $this->paid('2026-02-10 08:00:00', '0.10');
        }
        $this->paid('2026-02-10 09:00:00', '0.20');
        $this->paid('2026-02-10 09:00:00', '99999999.99');
        $refunded = $this->paid('2026-02-10 09:00:00', '0.30');
        $this->refund($refunded, '2026-02-11 08:00:00', '0.10');
        $this->refund($refunded, '2026-02-11 08:00:00', '0.20');

        $report = $this->service()->report('2026-02-10', '2026-02-11', 'day');

        $this->assertSame(300 + 20 + 9999999999 + 30, $report['totals']['paid_cents']);
        $this->assertSame(30, $report['totals']['refund_cents']);
        $this->assertSame(10000000349 - 30, $report['totals']['net_cents']);
        $this->assertIsInt($report['totals']['paid_cents']);
    }

    public function test_refunds_count_in_their_own_period_and_net_may_be_negative(): void
    {
        $payment = $this->paid('2026-03-15 10:00:00', '100.00');
        $this->refund($payment, '2026-04-02 10:00:00', '60.00');

        $months = $this->service()->report('2026-03-01', '2026-04-30', 'month')['periods'];

        $this->assertSame(['paid' => 10000, 'refund' => 0, 'net' => 10000], ['paid' => $months['2026-03']['paid_cents'], 'refund' => $months['2026-03']['refund_cents'], 'net' => $months['2026-03']['net_cents']]);
        $this->assertSame(['paid' => 0, 'refund' => 6000, 'net' => -6000], ['paid' => $months['2026-04']['paid_cents'], 'refund' => $months['2026-04']['refund_cents'], 'net' => $months['2026-04']['net_cents']]);

        // April alone: a refund of a payment made outside the range.
        $april = $this->service()->report('2026-04-01', '2026-04-30', 'day');
        $this->assertSame(-6000, $april['totals']['net_cents']);
        $this->assertSame(0, $april['totals']['paid_cents']);
    }

    public function test_a_payment_with_several_refunds_is_counted_once(): void
    {
        $plan = Plan::factory()->create();
        $payment = $this->paid('2026-05-05 10:00:00', '90.00', 'card', $plan);
        $this->refund($payment, '2026-05-06 10:00:00', '10.00');
        $this->refund($payment, '2026-05-07 10:00:00', '20.00');
        $this->refund($payment, '2026-05-08 10:00:00', '30.00');

        $report = $this->service()->report('2026-05-01', '2026-05-31', 'month');

        $this->assertSame(['paid_count' => 1, 'paid_cents' => 9000, 'refund_count' => 3, 'refund_cents' => 6000, 'net_cents' => 3000],
            array_intersect_key($report['totals'], array_flip(['paid_count', 'paid_cents', 'refund_count', 'refund_cents', 'net_cents'])));
        $this->assertSame([['key' => $plan->id, 'paid_count' => 1, 'paid_cents' => 9000, 'discounted_count' => 0, 'discount_cents' => 0, 'refund_count' => 3, 'refund_cents' => 6000, 'list_cents' => 9000, 'net_cents' => 3000, 'name' => $plan->name]], $report['by_plan']);
        $this->assertSame([['key' => 'card', 'paid_count' => 1, 'paid_cents' => 9000, 'discounted_count' => 0, 'discount_cents' => 0, 'refund_count' => 3, 'refund_cents' => 6000, 'list_cents' => 9000, 'net_cents' => 3000]], $report['by_method']);
    }

    public function test_refunds_are_attributed_to_the_original_payments_plan_and_method(): void
    {
        $gold = Plan::factory()->create(['name' => 'ذهبية']);
        $silver = Plan::factory()->create(['name' => 'فضية']);
        $goldCash = $this->paid('2026-01-10 10:00:00', '200.00', 'cash', $gold);
        $this->paid('2026-06-10 10:00:00', '50.00', 'transfer', $silver);
        $this->paid('2026-06-11 10:00:00', '5.00', 'card'); // no subscription
        $this->refund($goldCash, '2026-06-15 10:00:00', '25.00'); // paid in January, refunded in June

        $june = $this->service()->report('2026-06-01', '2026-06-30', 'day');

        $plans = collect($june['by_plan'])->keyBy('key');
        $this->assertSame([0, 2500, -2500], [$plans[$gold->id]['paid_cents'], $plans[$gold->id]['refund_cents'], $plans[$gold->id]['net_cents']]);
        $this->assertSame([5000, 0], [$plans[$silver->id]['paid_cents'], $plans[$silver->id]['refund_cents']]);
        $this->assertSame([500, null], [$plans[FinancialReportService::NO_PLAN]['paid_cents'], $plans[FinancialReportService::NO_PLAN]['name']]);
        $this->assertSame('ذهبية', $plans[$gold->id]['name']);

        $methods = collect($june['by_method'])->keyBy('key');
        $this->assertSame([0, 2500], [$methods['cash']['paid_cents'], $methods['cash']['refund_cents']]);
        $this->assertSame(5000, $methods['transfer']['paid_cents']);
        $this->assertSame(500, $methods['card']['paid_cents']);

        // Breakdowns add up to the totals.
        $this->assertSame($june['totals']['paid_cents'], array_sum(array_column($june['by_plan'], 'paid_cents')));
        $this->assertSame($june['totals']['refund_cents'], array_sum(array_column($june['by_method'], 'refund_cents')));
    }

    public function test_renaming_a_plan_changes_the_name_shown_but_not_the_amounts(): void
    {
        $plan = Plan::factory()->create(['name' => 'الاسم القديم']);
        $this->paid('2026-02-02 10:00:00', '40.00', 'cash', $plan);
        $before = $this->service()->report('2026-02-01', '2026-02-28', 'month');

        $plan->update(['name' => 'الاسم الجديد']);
        $after = $this->service()->report('2026-02-01', '2026-02-28', 'month');

        $this->assertSame('الاسم القديم', $before['by_plan'][0]['name']);
        $this->assertSame('الاسم الجديد', $after['by_plan'][0]['name']);
        $this->assertSame($before['totals'], $after['totals']);
        $this->assertSame($before['by_plan'][0]['paid_cents'], $after['by_plan'][0]['paid_cents']);
    }

    public function test_cancelled_invoices_are_separate_and_by_cancellation_date(): void
    {
        $this->cancelled('2026-07-05 10:00:00', '30.00', createdAtUtc: '2026-06-20 10:00:00');
        $this->cancelled('2026-08-01 10:00:00', '99.00', createdAtUtc: '2026-07-02 10:00:00'); // cancelled after the range
        $this->unpaid('2026-07-03 10:00:00', '15.00');

        $july = $this->service()->report('2026-07-01', '2026-07-31', 'month');

        $this->assertSame([1, 3000], [$july['totals']['cancelled_count'], $july['totals']['cancelled_cents']]);
        $this->assertSame(0, $july['totals']['paid_cents']);
        $this->assertSame(0, $july['totals']['net_cents']);
        // Cancelled invoices are never unpaid, now or in the period.
        $this->assertSame(['count' => 1, 'cents' => 1500], $july['unpaid_now']);
        $this->assertSame(['count' => 1, 'cents' => 1500], $july['unpaid_issued']);
    }

    public function test_unpaid_now_and_unpaid_issued_in_the_period_are_separate(): void
    {
        $this->unpaid('2025-11-10 10:00:00', '100.00'); // issued before the range
        $this->unpaid('2026-03-01 10:00:00', '20.05'); // issued in the range
        $this->unpaid('2026-04-01 10:00:00', '7.00'); // issued after the range
        $paidLater = Payment::factory()->for($this->member)->create([
            'status' => 'paid', 'amount' => '50.00', 'payment_method' => 'cash',
            'created_at' => '2026-03-02 10:00:00', 'paid_at' => '2026-04-05 10:00:00',
        ]);

        $march = $this->service()->report('2026-03-01', '2026-03-31', 'day');

        $this->assertSame(['count' => 3, 'cents' => 12705], $march['unpaid_now']);
        $this->assertSame(['count' => 1, 'cents' => 2005], $march['unpaid_issued']);
        $this->assertSame(0, $march['totals']['paid_cents']);
        $this->assertNotNull($paidLater->paid_at);
    }

    public function test_anomalies_are_excluded_counted_and_left_unchanged(): void
    {
        $this->paid('2026-09-10 10:00:00', '10.00');
        $legacy = $this->paid('2026-09-10 11:00:00', '70.00');
        $this->refund($legacy, '2026-09-11 10:00:00', '5.00');
        DB::table('payments')->where('id', $legacy->id)->update(['status' => 'refunded']); // legacy status
        $undated = $this->paid('2026-09-10 12:00:00', '80.00');
        DB::table('payments')->where('id', $undated->id)->update(['paid_at' => null]);
        $before = DB::table('payments')->orderBy('id')->get()->toArray();
        $refundsBefore = DB::table('refunds')->orderBy('id')->get()->toArray();

        $report = $this->service()->report('2026-09-01', '2026-09-30', 'month');

        $this->assertSame([1, 1000, 0, 0, 1000], [$report['totals']['paid_count'], $report['totals']['paid_cents'], $report['totals']['refund_count'], $report['totals']['refund_cents'], $report['totals']['net_cents']]);
        $this->assertSame(['legacy_refunded' => 1, 'paid_without_date' => 1, 'refunds_of_excluded' => 1], $report['anomalies']);
        $this->assertSame(1000, array_sum(array_column($report['by_plan'], 'paid_cents')));
        $this->assertSame(0, array_sum(array_column($report['by_method'], 'refund_cents')));
        $this->assertEquals($before, DB::table('payments')->orderBy('id')->get()->toArray());
        $this->assertEquals($refundsBefore, DB::table('refunds')->orderBy('id')->get()->toArray());
    }

    public function test_the_query_count_does_not_depend_on_rows_plans_or_methods(): void
    {
        $count = function (): int {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->service()->report('2026-01-01', '2026-12-31', 'day');

            return $queries;
        };

        $empty = $this->withoutListeners($count);

        foreach (Plan::factory()->count(6)->create() as $i => $plan) {
            foreach (['cash', 'card', 'transfer'] as $method) {
                $payment = $this->paid(sprintf('2026-%02d-10 10:00:00', $i + 1), '12.34', $method, $plan);
                $this->refund($payment, sprintf('2026-%02d-12 10:00:00', $i + 2), '1.00');
                $this->unpaid(sprintf('2026-%02d-11 10:00:00', $i + 1), '3.00');
                $this->cancelled(sprintf('2026-%02d-13 10:00:00', $i + 1), '4.00');
            }
        }

        $full = $this->withoutListeners($count);

        $this->assertSame($empty, $full);
        $this->assertSame(9, $full);
    }

    private function withoutListeners(callable $callback): int
    {
        $dispatcher = DB::getEventDispatcher();
        $events = clone $dispatcher;
        DB::setEventDispatcher($events);
        try {
            return $callback();
        } finally {
            DB::setEventDispatcher($dispatcher);
        }
    }
}
