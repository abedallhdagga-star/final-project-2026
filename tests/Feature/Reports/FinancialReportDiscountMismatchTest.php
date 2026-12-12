<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\ReportController;
use App\Models\User;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Reports\Concerns\CreatesDiscountedPayments;
use Tests\TestCase;

/**
 * A discount snapshot that does not match its invoice (phase 11-4, the
 * receipts' rule): its discount is not counted, the invoice amount stays
 * revenue with a list price equal to it, and the report warns about it.
 *
 * The database cannot hold such a row (the check constraint keeps list =
 * discount + net, the insert trigger keeps net = the invoice amount), so
 * this test drops the insert trigger to make one. DROP TRIGGER commits on
 * MySQL, hence DatabaseMigrations (a fresh schema per test) here instead
 * of RefreshDatabase.
 */
class FinancialReportDiscountMismatchTest extends TestCase
{
    use CreatesDiscountedPayments, DatabaseMigrations;

    public function test_a_mismatched_snapshot_adds_no_discount_keeps_its_revenue_and_is_reported(): void
    {
        config(['app.business_timezone' => 'Asia/Hebron']);
        $this->discountedInvoice('2026-05-03 09:00:00', '100.00', '10.00', '90.00'); // a valid one

        DB::unprepared(match (DB::connection()->getDriverName()) {
            'pgsql' => 'DROP TRIGGER check_payment_discounts_net ON "payment_discounts"',
            default => 'DROP TRIGGER check_payment_discounts_net',
        });
        // The invoice is 90.00 but its snapshot says 100.00 net.
        $bad = $this->paidInvoice('2026-05-04 09:00:00', '90.00', method: 'card');
        $this->snapshot($bad, '110.00', '10.00', '100.00');

        $report = app(FinancialReportService::class)->report('2026-05-01', '2026-05-31', 'month');

        $this->assertSame([2, 1, 19000, 1000, 18000], $this->discountFigures($report['totals']));
        $this->assertSame(18000, $report['totals']['net_cents']);
        $this->assertSame(1, $report['discount_mismatches']);
        $card = array_column($report['by_method'], null, 'key')['card'];
        $this->assertSame([1, 0, 9000, 0, 9000], $this->discountFigures($card));
        $this->assertSame(['legacy_refunded' => 0, 'paid_without_date' => 0, 'refunds_of_excluded' => 0], $report['anomalies']);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/reports?type=month&from=2026-05-01&to=2026-05-31')
            ->assertOk()
            ->assertSee('تنبيه الخصومات')
            ->assertSee(ReportController::discountMismatchLabel().': 1')
            ->assertDontSee('سجلات مستبعدة من الحساب')
            ->assertDontSee('110.00');
        $body = $this->actingAs($admin)->get('/reports/export?type=month&from=2026-05-01&to=2026-05-31')->streamedContent();
        $this->assertStringContainsString(ReportController::discountMismatchLabel().'",1', $body);
        $this->assertStringContainsString('الإجمالي,2,1,190.00,10.00,180.00,', $body);
    }
}
