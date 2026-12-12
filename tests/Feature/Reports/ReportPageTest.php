<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\ReportController;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The reports page and its CSV: admins only, read only, validated ranges,
 * and a CSV that is safe to open in a spreadsheet.
 */
class ReportPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Africa/Cairo']);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function paid(string $paidAtUtc, string $amount, string $method = 'cash', ?Plan $plan = null): Payment
    {
        $member = Member::factory()->create();
        $subscription = $plan ? Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']) : null;

        return Payment::factory()->for($member)->create([
            'subscription_id' => $subscription?->id, 'status' => 'paid', 'payment_method' => $method,
            'amount' => $amount, 'paid_at' => $paidAtUtc,
        ]);
    }

    /** @return list<list<string>> */
    private function csv(string $body): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, substr($body, 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row === [null] ? [] : $row; // blank line between sections
        }
        fclose($stream);

        return $rows;
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/reports')->assertRedirect('/login');
        $this->get('/reports/export')->assertRedirect('/login');
    }

    public function test_cashiers_cannot_see_or_download_reports(): void
    {
        $cashier = User::factory()->cashier()->create();
        $this->paid('2026-03-10 10:00:00', '123.45');

        $this->actingAs($cashier)->get('/reports')->assertForbidden()->assertDontSee('123.45');
        $this->actingAs($cashier)->get('/reports/export')->assertForbidden()->assertDontSee('123.45');
        $this->actingAs($cashier)->get('/reports/export?type=month&from=2026-01-01&to=2026-12-31')->assertForbidden();
        $this->actingAs($cashier)->get('/')->assertOk()->assertDontSee(route('reports.index'));
    }

    public function test_reports_are_read_only(): void
    {
        $admin = $this->admin();
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->actingAs($admin)->{$method}('/reports')->assertStatus(405);
            $this->actingAs($admin)->{$method}('/reports/export')->assertStatus(405);
        }

        $reportRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'reports'));
        $this->assertSame(['reports', 'reports/export'], $reportRoutes->map->uri()->values()->all());
        $reportRoutes->each(fn ($r) => $this->assertSame(['GET', 'HEAD'], $r->methods()));
    }

    public function test_admins_see_the_report_in_arabic_rtl(): void
    {
        $plan = Plan::factory()->create(['name' => 'الباقة الشهرية']);
        $payment = $this->paid('2026-03-10 10:00:00', '123.45', 'card', $plan);
        Refund::factory()->for($payment)->create(['amount' => '23.45', 'refunded_at' => '2026-03-11 10:00:00']);

        $this->actingAs($this->admin())->get('/reports?type=day&from=2026-03-01&to=2026-03-31')
            ->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('التقارير المالية')
            ->assertSee('123.45')
            ->assertSee('23.45')
            ->assertSee('100.00')
            ->assertSee('الباقة الشهرية')
            ->assertSee('بطاقة')
            ->assertSee('تغيير اسم باقة قد يغيّر الاسم الظاهر في التقارير السابقة')
            ->assertSee('2026-03-31')
            ->assertSee('محسوبة بتوقيت القاهرة (Africa/Cairo)')
            ->assertDontSee('سجلات مستبعدة من الحساب')
            // No member data on the page.
            ->assertDontSee($payment->member->name)
            ->assertDontSee($payment->member->phone);
    }

    public function test_by_default_the_report_uses_palestine_time(): void
    {
        config(['app.business_timezone' => 'Asia/Hebron']);
        // 31 March 2026 21:30 UTC is 1 April 00:30 in Palestine (+3), but
        // still 31 March 23:30 in Cairo (+2).
        $this->paid('2026-03-31 21:30:00', '10.00');
        $this->travelTo('2026-03-31 21:45:00');

        $this->actingAs($this->admin())->get('/reports')
            ->assertOk()
            ->assertSee('محسوبة بتوقيت فلسطين (Asia/Hebron)')
            ->assertViewHas('report', fn ($r) => [$r['from'], $r['to'], $r['totals']['paid_cents']] === ['2026-04-01', '2026-04-01', 1000]);
    }

    public function test_the_page_warns_about_excluded_records(): void
    {
        $legacy = $this->paid('2026-03-10 10:00:00', '10.00');
        DB::table('payments')->where('id', $legacy->id)->update(['status' => 'refunded']);
        $undated = $this->paid('2026-03-10 10:00:00', '10.00');
        DB::table('payments')->where('id', $undated->id)->update(['paid_at' => null]);

        $this->actingAs($this->admin())->get('/reports')
            ->assertOk()
            ->assertSee('سجلات مستبعدة من الحساب (2)')
            ->assertSee('دفعات قديمة بحالة &quot;مسترد&quot; (حالة لم تعد مستخدمة): 1', false)
            ->assertSee('دفعات مسددة بدون تاريخ سداد: 1');
    }

    public function test_default_ranges(): void
    {
        $this->travelTo('2026-06-15 23:30:00'); // 16 June 02:30 in Cairo (+3)
        $admin = $this->admin();

        $this->actingAs($admin)->get('/reports')->assertOk()
            ->assertViewHas('report', fn ($r) => [$r['granularity'], $r['from'], $r['to']] === ['day', '2026-06-01', '2026-06-16']);
        $this->actingAs($admin)->get('/reports?type=month')->assertOk()
            ->assertViewHas('report', fn ($r) => [$r['from'], $r['to']] === ['2026-01-01', '2026-06-16']);
        $this->actingAs($admin)->get('/reports?type=year')->assertOk()
            ->assertViewHas('report', fn ($r) => [$r['from'], $r['to'], array_column($r['periods'], 'key')] === ['2022-01-01', '2026-06-16', ['2022', '2023', '2024', '2025', '2026']]);
    }

    public function test_invalid_filters_are_refused_with_arabic_messages(): void
    {
        $admin = $this->admin();
        $cases = [
            '/reports?from=2026-03-10&to=2026-03-09' => 'تاريخ النهاية يجب ألا يكون قبل تاريخ البداية.',
            '/reports?type=day&from=2025-01-01&to=2026-01-01' => 'لا يمكن أن يتجاوز التقرير اليومي سنة واحدة.',
            '/reports?type=month&from=2016-01-01&to=2026-01-01' => 'لا يمكن أن يتجاوز التقرير الشهري أو السنوي عشر سنوات.',
            '/reports?type=year&from=2016-01-01&to=2026-01-01' => 'لا يمكن أن يتجاوز التقرير الشهري أو السنوي عشر سنوات.',
            '/reports?from=10-03-2026' => 'تاريخ البداية غير صالح',
            '/reports?to=2026-02-30' => 'تاريخ النهاية غير صالح',
            '/reports?type=week' => 'نوع التقرير غير صالح.',
            '/reports/export?from=2026-03-10&to=2026-03-01' => 'تاريخ النهاية يجب ألا يكون قبل تاريخ البداية.',
        ];

        foreach ($cases as $url => $message) {
            $this->actingAs($admin)->get($url)->assertRedirect(route('reports.index'));
            $this->actingAs($admin)->get(route('reports.index'))->assertOk()->assertSee($message);
        }
    }

    public function test_the_longest_allowed_ranges_are_accepted(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/reports?type=day&from=2025-01-01&to=2025-12-31')->assertOk()
            ->assertViewHas('report', fn ($r) => count($r['periods']) === 365);
        $this->actingAs($admin)->get('/reports?type=month&from=2016-01-01&to=2025-12-31')->assertOk()
            ->assertViewHas('report', fn ($r) => count($r['periods']) === 120);
        $this->actingAs($admin)->get('/reports?type=year&from=2016-01-01&to=2025-12-31')->assertOk()
            ->assertViewHas('report', fn ($r) => count($r['periods']) === 10);
    }

    public function test_csv_export_content(): void
    {
        $plan = Plan::factory()->create(['name' => 'ذهبية']);
        $payment = $this->paid('2026-03-31 21:30:00', '100.10', 'transfer', $plan); // 31 Mar 23:30 local (+2)
        Refund::factory()->for($payment)->create(['amount' => '150.00', 'refunded_at' => '2026-04-01 10:00:00']); // not realistic, shows a negative net
        $this->paid('2026-04-30 21:30:00', '0.30', 'cash'); // 1 May 00:30 local (+3): outside April

        $response = $this->actingAs($this->admin())->get('/reports/export?type=month&from=2026-03-01&to=2026-04-30');

        $response->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=financial-report-month-2026-03-01-2026-04-30.csv', $response->headers->get('Content-Disposition'));
        $rows = $this->csv($response->streamedContent());

        $this->assertSame(['التقرير المالي', 'شهري'], $rows[0]);
        $this->assertSame(['من', '2026-03-01', 'إلى', '2026-04-30'], $rows[1]);
        $header = array_search('الفترة', array_map(fn ($row) => $row[0] ?? null, $rows), true);
        $this->assertSame(['الفترة', 'عدد الدفعات المسددة', 'عدد الدفعات بخصم', 'السعر الأصلي', 'الخصومات', 'المسدد (بعد الخصم)', 'عدد الاستردادات', 'الاستردادات', 'الصافي', 'عدد الفواتير الملغاة', 'مبلغ الفواتير الملغاة'], $rows[$header]);
        // Without discounts the discount columns are still there: no
        // discount, list price = paid.
        $this->assertSame(['2026-03', '1', '0', '100.10', '0.00', '100.10', '0', '0.00', '100.10', '0', '0.00'], $rows[$header + 1]);
        $this->assertSame(['2026-04', '0', '0', '0.00', '0.00', '0.00', '1', '150.00', '-150.00', '0', '0.00'], $rows[$header + 2]);
        $this->assertSame(['الإجمالي', '1', '0', '100.10', '0.00', '100.10', '1', '150.00', '-49.90', '0', '0.00'], $rows[$header + 3]);
        $this->assertContains(['ذهبية', '1', '0', '100.10', '0.00', '100.10', '1', '150.00', '-49.90'], $rows);
        $this->assertContains(['تحويل بنكي', '1', '0', '100.10', '0.00', '100.10', '1', '150.00', '-49.90'], $rows);
        $this->assertContains(['ملاحظة', ReportController::discountNote()], $rows);
        $this->assertContains([ReportController::discountMismatchLabel(), '0'], $rows);
        $this->assertContains(['دفعات مسددة بدون تاريخ سداد', '0'], $rows);
        // Numbers stay plain numbers: no apostrophe, even when negative.
        $this->assertStringContainsString(',-49.90,', $response->streamedContent());
        $this->assertStringNotContainsString("'-49.90", $response->streamedContent());
        // No member data.
        $this->assertStringNotContainsString($payment->member->name, $response->streamedContent());
    }

    public function test_csv_neutralises_formula_injection_in_text(): void
    {
        $names = ['=HYPERLINK("http://x","y")', '+1+2', '-2+3', '@SUM(A1)', "\tTAB", "\rCR", 'عادية'];
        foreach ($names as $i => $name) {
            $this->paid('2026-03-10 10:00:00', ($i + 1).'.00', 'cash', Plan::factory()->create(['name' => $name]));
        }

        $response = $this->actingAs($this->admin())->get('/reports/export?type=year&from=2026-01-01&to=2026-12-31');
        $rows = $this->csv($response->streamedContent());
        $firstCells = array_column($rows, 0);

        foreach (array_slice($names, 0, 6) as $name) {
            $this->assertContains("'".$name, $firstCells, "Not neutralised: {$name}");
            $this->assertNotContains($name, $firstCells);
        }
        $this->assertContains('عادية', $firstCells);
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+@\t\r]/', $cell);
            }
        }
    }

    public function test_csv_text_rule(): void
    {
        $this->assertSame("'=1+1", ReportController::csvText('=1+1'));
        $this->assertSame("'-1", ReportController::csvText('-1'));
        $this->assertSame("'@x", ReportController::csvText('@x'));
        $this->assertSame("'\tx", ReportController::csvText("\tx"));
        $this->assertSame("'\rx", ReportController::csvText("\rx"));
        $this->assertSame("'+x", ReportController::csvText('+x'));
        $this->assertSame('x=1', ReportController::csvText('x=1'));
        $this->assertSame('', ReportController::csvText(''));
    }
}
