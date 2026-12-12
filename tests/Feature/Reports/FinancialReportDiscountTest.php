<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\ReportController;
use App\Models\Discount;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\FinancialReportService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Reports\Concerns\CreatesDiscountedPayments;
use Tests\TestCase;

/**
 * Discounts in the financial reports (phase 11-4): list price, discounts
 * and paid (net) from each invoice's own snapshot, by paid_at in the
 * business time zone; net revenue = paid − refunded, never minus the
 * discount again; the page and the CSV show the same figures.
 */
class FinancialReportDiscountTest extends TestCase
{
    use CreatesDiscountedPayments, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Asia/Hebron']);
    }

    private function report(string $from, string $to, string $granularity = 'day'): array
    {
        return app(FinancialReportService::class)->report($from, $to, $granularity);
    }

    /** Three invoices in May 2026 (Palestine is +3 all month). */
    private function mayInvoices(): array
    {
        $gold = Plan::factory()->create(['name' => 'ذهبية', 'price' => '100.00']);
        $silver = Plan::factory()->create(['name' => 'فضية', 'price' => '250.00']);
        $this->discountedInvoice('2026-05-03 09:00:00', '100.00', '10.00', '90.00', $gold, 'cash', type: 'percent'); // 10%
        $this->discountedInvoice('2026-05-10 09:00:00', '250.00', '30.00', '220.00', $silver, 'card'); // fixed 30
        $this->paidInvoice('2026-05-12 09:00:00', '80.00', $gold, 'cash'); // no discount

        return [$gold, $silver];
    }

    public function test_list_price_discounts_and_paid_in_totals_periods_plans_and_methods(): void
    {
        [$gold, $silver] = $this->mayInvoices();

        $report = $this->report('2026-05-01', '2026-05-31');

        $this->assertSame([3, 2, 43000, 4000, 39000], $this->discountFigures($report['totals']));
        $this->assertSame(39000, $report['totals']['net_cents']);
        $this->assertSame([1, 1, 10000, 1000, 9000], $this->discountFigures($report['periods']['2026-05-03']));
        $this->assertSame([1, 1, 25000, 3000, 22000], $this->discountFigures($report['periods']['2026-05-10']));
        $this->assertSame([1, 0, 8000, 0, 8000], $this->discountFigures($report['periods']['2026-05-12']));
        $this->assertSame([0, 0, 0, 0, 0], $this->discountFigures($report['periods']['2026-05-20']));

        $byPlan = array_column($report['by_plan'], null, 'key');
        $this->assertSame([2, 1, 18000, 1000, 17000], $this->discountFigures($byPlan[$gold->id]));
        $this->assertSame([1, 1, 25000, 3000, 22000], $this->discountFigures($byPlan[$silver->id]));
        $byMethod = array_column($report['by_method'], null, 'key');
        $this->assertSame([2, 1, 18000, 1000, 17000], $this->discountFigures($byMethod['cash']));
        $this->assertSame([1, 1, 25000, 3000, 22000], $this->discountFigures($byMethod['card']));

        foreach ([$report['totals'], ...array_values($report['periods']), ...$report['by_plan'], ...$report['by_method']] as $row) {
            $this->assertListMinusDiscountIsPaid($row);
        }
        $this->assertSame(0, $report['discount_mismatches']);

        // Monthly and yearly reports add up the same way.
        foreach (['month', 'year'] as $granularity) {
            $this->assertSame([3, 2, 43000, 4000, 39000], $this->discountFigures($this->report('2026-05-01', '2026-05-31', $granularity)['totals']));
        }
    }

    public function test_the_discount_counts_on_paid_at_not_when_the_invoice_or_snapshot_was_created(): void
    {
        // Issued (and discounted) on 28 January, paid on 2 February.
        $payment = $this->invoice('85.00', attributes: ['status' => 'unpaid', 'created_at' => '2026-01-28 09:00:00']);
        $this->snapshot($payment, '100.00', '15.00', '85.00', createdAtUtc: '2026-01-28 09:00:00');
        DB::table('payments')->where('id', $payment->id)->update(['status' => 'paid', 'paid_at' => '2026-02-02 09:00:00']);

        $report = $this->report('2026-01-01', '2026-02-28', 'month');

        $this->assertSame([0, 0, 0, 0, 0], $this->discountFigures($report['periods']['2026-01']));
        $this->assertSame([1, 1, 10000, 1500, 8500], $this->discountFigures($report['periods']['2026-02']));
    }

    public function test_palestine_local_days_and_dst_decide_the_period(): void
    {
        // 27 Mar 21:59:59 UTC = 27 Mar 23:59:59 (+2); 22:00 = 28 Mar 00:00,
        // the day of the spring jump (23 hours).
        $this->discountedInvoice('2026-03-27 21:59:59', '11.00', '1.00', '10.00');
        $this->discountedInvoice('2026-03-27 22:00:00', '12.00', '2.00', '10.00');
        $this->discountedInvoice('2026-03-28 20:59:59', '14.00', '4.00', '10.00'); // 28 Mar 23:59:59 (+3)
        // 23 Oct 23:30 UTC = 24 Oct 01:30 (+2), the repeated hour of the 25-hour day.
        $this->discountedInvoice('2026-10-23 23:30:00', '18.00', '8.00', '10.00');
        $this->discountedInvoice('2026-10-23 20:59:59', '26.00', '16.00', '10.00'); // 23 Oct 23:59:59 (+3)
        // 30 Apr 21:30 UTC = 1 May 00:30 (+3): May, not April.
        $this->discountedInvoice('2026-04-30 21:30:00', '42.00', '32.00', '10.00');

        $spring = $this->report('2026-03-27', '2026-03-28');
        $this->assertSame([1, 1, 1100, 100, 1000], $this->discountFigures($spring['periods']['2026-03-27']));
        $this->assertSame([2, 2, 2600, 600, 2000], $this->discountFigures($spring['periods']['2026-03-28']));

        $autumn = $this->report('2026-10-23', '2026-10-24');
        $this->assertSame([1, 1, 2600, 1600, 1000], $this->discountFigures($autumn['periods']['2026-10-23']));
        $this->assertSame([1, 1, 1800, 800, 1000], $this->discountFigures($autumn['periods']['2026-10-24']));

        $months = $this->report('2026-04-01', '2026-05-31', 'month');
        $this->assertSame(0, $months['periods']['2026-04']['discount_cents']);
        $this->assertSame(3200, $months['periods']['2026-05']['discount_cents']);
    }

    public function test_the_current_plan_price_and_discount_catalogue_are_never_used(): void
    {
        [$gold] = $this->mayInvoices();
        $before = $this->report('2026-05-01', '2026-05-31');

        $gold->update(['price' => '500.00']);
        // A used discount can still be renamed, disabled and given new dates.
        foreach (Discount::all() as $discount) {
            DB::table('discounts')->where('id', $discount->id)->update([
                'name' => 'اسم جديد', 'is_active' => false, 'valid_from' => '2020-01-01', 'valid_until' => '2020-01-02',
            ]);
        }

        $this->assertSame($before, $this->report('2026-05-01', '2026-05-31'));
    }

    public function test_partial_and_full_refunds_never_reverse_or_repeat_the_discount(): void
    {
        $plan = Plan::factory()->create();
        // Partial refund in the same month: net revenue 90 − 45 = 45, not 35.
        $partial = $this->discountedInvoice('2026-05-03 09:00:00', '100.00', '10.00', '90.00', $plan);
        $this->refundOf($partial, '2026-05-20 09:00:00', '45.00');
        // Paid 30 Apr 23:30 local, fully refunded in May: the discount stays in April.
        $full = $this->discountedInvoice('2026-04-30 20:30:00', '200.00', '20.00', '180.00', $plan, 'card');
        $this->refundOf($full, '2026-05-02 09:00:00', '180.00');

        $report = $this->report('2026-04-01', '2026-05-31', 'month');
        $april = $report['periods']['2026-04'];
        $may = $report['periods']['2026-05'];

        $this->assertSame([1, 1, 20000, 2000, 18000], $this->discountFigures($april));
        $this->assertSame([0, 0, 18000], [$april['refund_count'], $april['refund_cents'], $april['net_cents']]);
        $this->assertSame([1, 1, 10000, 1000, 9000], $this->discountFigures($may));
        $this->assertSame([2, 22500, -13500], [$may['refund_count'], $may['refund_cents'], $may['net_cents']]);
        $this->assertSame([2, 2, 30000, 3000, 27000], $this->discountFigures($report['totals']));
        $this->assertSame(27000 - 22500, $report['totals']['net_cents']);

        $row = $report['by_plan'][0];
        $this->assertSame([2, 2, 30000, 3000, 27000, 22500, 4500], [...$this->discountFigures($row), $row['refund_cents'], $row['net_cents']]);
        $card = array_column($report['by_method'], null, 'key')['card'];
        $this->assertSame([2000, 18000, 18000, 0], [$card['discount_cents'], $card['paid_cents'], $card['refund_cents'], $card['net_cents']]);
    }

    public function test_a_discounted_payment_with_several_refunds_is_counted_once(): void
    {
        $plan = Plan::factory()->create();
        $payment = $this->discountedInvoice('2026-05-05 09:00:00', '100.00', '10.00', '90.00', $plan, 'card');
        foreach (['10.00', '20.00', '30.00'] as $i => $amount) {
            $this->refundOf($payment, '2026-05-0'.(6 + $i).' 09:00:00', $amount);
        }

        $report = $this->report('2026-05-01', '2026-05-31', 'month');

        $this->assertSame([1, 1, 10000, 1000, 9000], $this->discountFigures($report['totals']));
        $this->assertSame([3, 6000, 3000], [$report['totals']['refund_count'], $report['totals']['refund_cents'], $report['totals']['net_cents']]);
        $this->assertSame([1, 1, 10000, 1000, 9000], $this->discountFigures($report['by_plan'][0]));
        $this->assertSame([1, 1, 10000, 1000, 9000], $this->discountFigures($report['by_method'][0]));
    }

    public function test_unpaid_and_cancelled_discounted_invoices_add_no_discount(): void
    {
        $unpaid = $this->invoice('90.00', attributes: ['status' => 'unpaid', 'created_at' => '2026-05-03 09:00:00']);
        $this->snapshot($unpaid, '100.00', '10.00', '90.00');
        $cancelled = $this->invoice('80.00', attributes: [
            'status' => 'cancelled', 'created_at' => '2026-05-03 09:00:00', 'cancelled_at' => '2026-05-04 09:00:00',
            'cancelled_by' => $this->reportAdmin()->id, 'cancellation_reason' => 'سبب',
        ]);
        $this->snapshot($cancelled, '100.00', '20.00', '80.00');

        $report = $this->report('2026-05-01', '2026-05-31', 'month');

        $this->assertSame([0, 0, 0, 0, 0], $this->discountFigures($report['totals']));
        $this->assertSame([1, 8000], [$report['totals']['cancelled_count'], $report['totals']['cancelled_cents']]);
        $this->assertSame(['count' => 1, 'cents' => 9000], $report['unpaid_issued']);
        $this->assertSame([], $report['by_plan']);
    }

    public function test_excluded_records_stay_out_of_the_discounts_too(): void
    {
        $this->discountedInvoice('2026-05-03 09:00:00', '100.00', '10.00', '90.00');
        $undated = $this->discountedInvoice('2026-05-03 10:00:00', '100.00', '20.00', '80.00');
        DB::table('payments')->where('id', $undated->id)->update(['paid_at' => null]);
        $legacy = $this->discountedInvoice('2026-05-03 11:00:00', '100.00', '30.00', '70.00');
        DB::table('payments')->where('id', $legacy->id)->update(['status' => 'refunded']);

        $report = $this->report('2026-05-01', '2026-05-31', 'month');

        $this->assertSame([1, 1, 10000, 1000, 9000], $this->discountFigures($report['totals']));
        $this->assertSame(['legacy_refunded' => 1, 'paid_without_date' => 1, 'refunds_of_excluded' => 0], $report['anomalies']);
        $this->assertSame(0, $report['discount_mismatches']);
    }

    public function test_sums_are_exact_in_cents(): void
    {
        // 12.5% of 99.99 = 12.49875, rounded half up to 12.50 when issued.
        foreach (range(1, 7) as $i) {
            $this->discountedInvoice('2026-05-03 09:00:00', '99.99', '12.50', '87.49', type: 'percent');
        }
        $this->discountedInvoice('2026-05-03 09:00:00', '0.02', '0.01', '0.01');
        $this->discountedInvoice('2026-05-03 09:00:00', '33.33', '0.10', '33.23');
        $this->paidInvoice('2026-05-03 09:00:00', '0.10');

        $totals = $this->report('2026-05-01', '2026-05-31', 'month')['totals'];

        $this->assertSame([10, 9, 7 * 9999 + 2 + 3333 + 10, 7 * 1250 + 1 + 10, 7 * 8749 + 1 + 3323 + 10], $this->discountFigures($totals));
        $this->assertListMinusDiscountIsPaid($totals);
        $this->assertSame(['733.38', '87.61', '645.77'], [Money::format($totals['list_cents']), Money::format($totals['discount_cents']), Money::format($totals['paid_cents'])]);
    }

    public function test_the_query_count_stays_nine_with_discounted_invoices(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->report('2026-01-01', '2026-12-31');
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            return count($queries);
        };

        $empty = $count();
        foreach (Plan::factory()->count(4)->create() as $i => $plan) {
            foreach (['cash', 'card', 'transfer'] as $method) {
                $payment = $this->discountedInvoice(sprintf('2026-%02d-10 09:00:00', $i + 1), '50.00', '5.00', '45.00', $plan, $method);
                $this->refundOf($payment, sprintf('2026-%02d-12 09:00:00', $i + 2), '1.00');
                $this->paidInvoice(sprintf('2026-%02d-11 09:00:00', $i + 1), '12.34', $plan, $method);
            }
        }

        $this->assertSame(9, $empty);
        $this->assertSame(9, $count());
    }

    public function test_reports_and_their_csv_write_nothing(): void
    {
        $this->mayInvoices();
        $admin = User::factory()->admin()->create();
        $tables = ['payments', 'payment_discounts', 'discounts', 'refunds', 'plans', 'subscriptions'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toArray()])->all();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->get('/reports?type=day&from=2026-05-01&to=2026-05-31')->assertOk();
        $this->actingAs($admin)->get('/reports/export?type=day&from=2026-05-01&to=2026-05-31')->streamedContent();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        foreach ($queries as $sql) {
            foreach ($tables as $table) {
                $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete)\b[^;]*\b'.$table.'\b/i', $sql);
            }
        }
        foreach ($tables as $table) {
            $this->assertEquals($before[$table], DB::table($table)->orderBy('id')->get()->toArray());
        }
    }

    public function test_the_page_and_the_csv_show_the_same_figures(): void
    {
        [$gold, $silver] = $this->mayInvoices();
        $refunded = $this->discountedInvoice('2026-05-15 09:00:00', '60.00', '6.00', '54.00', $gold, 'transfer');
        $this->refundOf($refunded, '2026-05-16 09:00:00', '54.00');
        $admin = User::factory()->admin()->create();

        $page = $this->actingAs($admin)->get('/reports?type=month&from=2026-05-01&to=2026-05-31')->assertOk();
        $report = $page->viewData('report');
        $page->assertSee('إجمالي السعر الأصلي')
            ->assertSee('إجمالي الخصومات')
            ->assertSee('إجمالي المسدد (بعد الخصم)')
            ->assertSee('المسدد (بعد الخصم)')
            ->assertSee(ReportController::discountNote())
            ->assertSee(Money::display(49000))
            ->assertSee(Money::display(4600))
            ->assertSee(Money::display(44400))
            ->assertSee(Money::display(39000))
            ->assertDontSee('تنبيه الخصومات');
        $this->assertSame([4, 3, 49000, 4600, 44400], $this->discountFigures($report['totals']));
        $this->assertSame(44400 - 5400, $report['totals']['net_cents']);

        $body = $this->actingAs($admin)->get('/reports/export?type=month&from=2026-05-01&to=2026-05-31')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", substr($body, 3))));
        $byFirst = [];
        foreach ($rows as $row) {
            $byFirst[$row[0]] ??= $row;
        }
        $m = fn (int $cents) => Money::format($cents);
        $t = $report['totals'];
        $expected = fn (array $r) => [(string) $r['paid_count'], (string) $r['discounted_count'], $m($r['list_cents']), $m($r['discount_cents']), $m($r['paid_cents']), (string) $r['refund_count'], $m($r['refund_cents']), $m($r['net_cents'])];

        $this->assertSame(['2026-05', ...$expected($report['periods']['2026-05']), '0', '0.00'], $byFirst['2026-05']);
        $this->assertSame(['الإجمالي', ...$expected($t), '0', '0.00'], $byFirst['الإجمالي']);
        $this->assertSame(['ذهبية', ...$expected(array_column($report['by_plan'], null, 'key')[$gold->id])], $byFirst['ذهبية']);
        $this->assertSame(['فضية', ...$expected(array_column($report['by_plan'], null, 'key')[$silver->id])], $byFirst['فضية']);
        foreach ($report['by_method'] as $row) {
            $label = ReportController::methodLabel($row['key']);
            $this->assertSame([$label, ...$expected($row)], $byFirst[$label]);
        }
        $this->assertSame(['ملاحظة', ReportController::discountNote()], array_values(array_filter($rows, fn ($r) => $r === ['ملاحظة', ReportController::discountNote()]))[0]);
        $this->assertSame([ReportController::discountMismatchLabel(), '0'], $byFirst[ReportController::discountMismatchLabel()]);
    }

    public function test_csv_keeps_formula_protection_and_numeric_money_with_discounts(): void
    {
        $plan = Plan::factory()->create(['name' => '=HYPERLINK("http://x","y")']);
        $payment = $this->discountedInvoice('2026-05-03 09:00:00', '100.00', '10.00', '90.00', $plan);
        $this->refundOf($payment, '2026-05-04 09:00:00', '90.00');
        $this->refundOf($this->paidInvoice('2026-04-01 09:00:00', '50.00'), '2026-05-04 10:00:00', '50.00');

        $body = $this->actingAs(User::factory()->admin()->create())->get('/reports/export?type=month&from=2026-05-01&to=2026-05-31')->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x\"\",\"\"y\"\")\",1,1,100.00,10.00,90.00,1,90.00,0.00", $body);
        // Money stays numeric, negative too.
        $this->assertStringContainsString(',-50.00,', $body);
        $this->assertStringNotContainsString("'-50.00", $body);
        foreach (array_filter(explode("\n", substr($body, 3))) as $line) {
            foreach (str_getcsv($line, ',', '"', '') as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+@\t\r]/', (string) $cell);
            }
        }
    }

    public function test_access_is_unchanged(): void
    {
        $this->mayInvoices();
        $cashier = User::factory()->cashier()->create();

        $this->actingAs($cashier)->get('/reports')->assertForbidden();
        $this->actingAs($cashier)->get('/reports/export')->assertForbidden();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/reports')->assertOk();
        $this->actingAs($admin)->get('/reports/export')->assertOk();
        auth()->logout();
        $this->get('/reports')->assertRedirect(route('login'));
    }

    public function test_invoices_without_a_snapshot_are_never_given_a_discount(): void
    {
        // An old invoice below its plan's price is not assumed to be discounted.
        $plan = Plan::factory()->create(['price' => '150.00']);
        $old = $this->paidInvoice('2026-05-03 09:00:00', '120.00', $plan);
        $before = DB::table('payments')->where('id', $old->id)->first();

        $totals = $this->report('2026-05-01', '2026-05-31', 'month')['totals'];

        $this->assertSame([1, 0, 12000, 0, 12000], $this->discountFigures($totals));
        $this->assertSame(0, DB::table('payment_discounts')->count());
        $this->assertEquals($before, DB::table('payments')->where('id', $old->id)->first());
        $this->assertInstanceOf(Payment::class, $old);
    }
}
