<?php

namespace Tests\Feature\Localization;

use App\Http\Controllers\ReportController;
use App\Models\Member;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\FinancialReportService;
use App\Support\BusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase E-7: the financial reports page and its CSV follow the language.
 * Labels are translated; amounts, counts, dates (Y-m-d), plan names and
 * the CSV's BOM and formula protection are the same in both languages.
 */
class ReportsTranslationsTest extends TestCase
{
    use RefreshDatabase;

    private const RAW_KEY = '/\b(reports|common|payments)\.[a-z_]+(\.[a-z0-9_]+)*\b/';

    private const ARABIC = '/[\x{0600}-\x{06FF}]/u';

    public static function languages(): array
    {
        return [
            'Arabic' => ['ar'],
            'English' => ['en'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
    }

    private function admin(string $locale): User
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin One']);
        $admin->forceFill(['locale' => $locale])->save();

        return $admin->fresh();
    }

    /** A paid invoice on a plan with an Arabic name, a plan named like a formula, an anomaly and a cancelled invoice. */
    private function seedPayments(): void
    {
        $member = Member::factory()->create(['name' => 'John Smith']);
        $gold = Plan::factory()->create(['name' => 'باقة ذهبية']);
        $formula = Plan::factory()->create(['name' => '=SUM(A1)']);
        foreach ([[$gold, 'cash', '50.00', '2026-12-05 08:00:00'], [$formula, 'card', '20.50', '2026-12-06 08:00:00']] as [$plan, $method, $amount, $paidAt]) {
            $subscription = Subscription::factory()->for($member)->for($plan)->create(['status' => 'active']);
            Payment::factory()->for($member)->create(['subscription_id' => $subscription->id, 'status' => 'paid', 'payment_method' => $method, 'amount' => $amount, 'paid_at' => $paidAt]);
        }
        Payment::factory()->for($member)->create(['status' => 'paid', 'payment_method' => 'transfer', 'amount' => '9.00', 'paid_at' => null]);
        Payment::factory()->for($member)->create(['status' => 'cancelled', 'amount' => '10.00', 'cancelled_at' => '2026-12-07 08:00:00']);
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
            $rows[] = $row === [null] ? [] : $row;
        }
        fclose($stream);

        return $rows;
    }

    private function visible(string $html): string
    {
        $text = preg_replace('/<(style|script)\b.*?<\/\1>/s', '', $html);

        return preg_replace('/(href|action|src)="[^"]*"/', '', $text);
    }

    public function test_every_key_has_text_in_both_languages(): void
    {
        $flat = [];
        $walk = function (array $items, string $prefix) use (&$walk, &$flat) {
            foreach ($items as $key => $value) {
                is_array($value) ? $walk($value, "{$prefix}{$key}.") : $flat[] = $prefix.$key;
            }
        };
        $walk(require lang_path('ar/reports.php'), 'reports.');
        $this->assertNotEmpty($flat);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ($flat as $key) {
                $this->assertNotSame($key, __($key), "{$locale}: {$key}");
                $this->assertNotSame('', trim(__($key)), "{$locale}: {$key}");
                if ($locale === 'en') {
                    $this->assertDoesNotMatchRegularExpression(self::ARABIC, __($key), $key);
                    // A CSV label never needs the formula guard.
                    $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', __($key), $key);
                }
            }
        }
    }

    public function test_the_label_functions_follow_the_language(): void
    {
        app()->setLocale('ar');
        $this->assertSame(['day' => 'يومي', 'month' => 'شهري', 'year' => 'سنوي'], ReportController::typeLabels());
        $this->assertSame('نقداً', ReportController::methodLabel('cash'));
        $this->assertSame('بدون طريقة دفع', ReportController::methodLabel(''));
        $this->assertSame('دفعات مسددة بدون تاريخ سداد', ReportController::anomalyLabels()['paid_without_date']);
        $this->assertStringStartsWith('السعر الأصلي والخصومات', ReportController::discountNote());
        $this->assertStringStartsWith('دفعات مسددة بنسخة خصم', ReportController::discountMismatchLabel());
        $this->assertSame('بدون باقة', ReportController::planLabel(['key' => FinancialReportService::NO_PLAN, 'name' => null]));
        $this->assertSame('باقة #7', ReportController::planLabel(['key' => 7, 'name' => null]));

        app()->setLocale('en');
        $this->assertSame(['day' => 'Daily', 'month' => 'Monthly', 'year' => 'Yearly'], ReportController::typeLabels());
        $this->assertSame('Bank transfer', ReportController::methodLabel('transfer'));
        $this->assertSame('No payment method', ReportController::methodLabel(''));
        $this->assertSame('mystery', ReportController::methodLabel('mystery'));
        $this->assertSame(['legacy_refunded', 'paid_without_date', 'refunds_of_excluded'], array_keys(ReportController::anomalyLabels()));
        $this->assertSame('Paid payments without a payment date', ReportController::anomalyLabels()['paid_without_date']);
        $this->assertStringStartsWith('List prices and discounts', ReportController::discountNote());
        $this->assertStringStartsWith('Paid payments whose discount copy', ReportController::discountMismatchLabel());
        $this->assertSame('No plan', ReportController::planLabel(['key' => FinancialReportService::NO_PLAN, 'name' => null]));
        $this->assertSame('Plan #7', ReportController::planLabel(['key' => 7, 'name' => null]));
        // A stored plan name is shown as it is.
        $this->assertSame('باقة ذهبية', ReportController::planLabel(['key' => 3, 'name' => 'باقة ذهبية']));

        // The receipts keep their Arabic labels until phase E-8.
        $this->assertSame('نقداً', ReportController::METHOD_LABELS['cash']);
    }

    #[DataProvider('languages')]
    public function test_the_reports_page_is_in_the_language(string $locale): void
    {
        $this->seedPayments();
        $ar = $locale === 'ar';

        $html = $this->actingAs($this->admin($locale))->get(route('reports.index', ['type' => 'month', 'from' => '2026-03-15']))->assertOk()->getContent();
        $text = $this->visible($html);

        $phrases = $ar
            ? ['التقارير المالية', 'نوع التقرير', 'شهري', 'تنزيل CSV', 'التقرير شهري من 2026-03-15 إلى 2026-12-10', 'سجلات مستبعدة من الحساب (1)', 'دفعات مسددة بدون تاريخ سداد: 1', 'صافي الإيراد', 'قبل الخصومات، لـ 2 دفعة', '1 فاتورة حسب تاريخ الإلغاء', 'حسب طريقة الدفع', 'نقداً', 'بطاقة', 'إذا بدأت الفترة أو انتهت في منتصف الشهر']
            : ['Financial reports', 'Report type', 'Monthly', 'Download CSV', 'Monthly report from 2026-03-15 to 2026-12-10', 'Records excluded from the totals (1)', 'Paid payments without a payment date: 1', 'Net revenue', 'Before discounts, for 2 payments', '1 invoice by cancellation date', 'By payment method', 'Cash', 'Card', 'If the range starts or ends mid-month'];
        foreach ($phrases as $phrase) {
            $this->assertStringContainsString(e($phrase), $text, $phrase);
        }

        // Amounts, dates and stored plan names are the same in both languages.
        foreach (['70.50', '50.00', '20.50', '2026-12', 'باقة ذهبية', '=SUM(A1)'] as $value) {
            $this->assertStringContainsString(e($value), $text, $value);
        }
        $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, $text);

        if (! $ar) {
            $rest = preg_replace('/<button[^>]*lang="ar"[^>]*>[^<]*<\/button>/u', '', $text);
            $rest = str_replace([BusinessDay::label(), 'باقة ذهبية'], '', $rest);
            $this->assertDoesNotMatchRegularExpression(self::ARABIC, $rest);
        }
    }

    public function test_an_empty_english_report_says_so(): void
    {
        $text = $this->visible($this->actingAs($this->admin('en'))->get(route('reports.index', ['type' => 'year']))->assertOk()->getContent());

        $this->assertStringContainsString('No payments or refunds in this period.', $text);
        $this->assertStringContainsString('0 payments', $text);
        $this->assertStringContainsString('If the range starts or ends mid-year', $text);
    }

    #[DataProvider('languages')]
    public function test_the_csv_is_in_the_language(string $locale): void
    {
        $this->seedPayments();
        $ar = $locale === 'ar';

        $response = $this->actingAs($this->admin($locale))->get(route('reports.export', ['type' => 'month', 'from' => '2026-11-01', 'to' => '2026-12-10']));
        $response->assertOk();
        $this->assertStringContainsString('financial-report-month-2026-11-01-2026-12-10.csv', $response->headers->get('Content-Disposition'));
        $rows = $this->csv($response->streamedContent());

        $header = $ar
            ? ['الفترة', 'عدد الدفعات المسددة', 'عدد الدفعات بخصم', 'السعر الأصلي', 'الخصومات', 'المسدد (بعد الخصم)', 'عدد الاستردادات', 'الاستردادات', 'الصافي', 'عدد الفواتير الملغاة', 'مبلغ الفواتير الملغاة']
            : ['Period', 'Paid payments', 'Discounted payments', 'List price', 'Discounts', 'Paid (after discount)', 'Refunds', 'Refunded', 'Net', 'Cancelled invoices', 'Cancelled invoices amount'];

        $this->assertSame($ar ? ['التقرير المالي', 'شهري'] : ['Financial report', 'Monthly'], $rows[0]);
        $this->assertSame($ar ? ['من', '2026-11-01', 'إلى', '2026-12-10'] : ['From', '2026-11-01', 'To', '2026-12-10'], $rows[1]);
        $this->assertSame([$ar ? 'ملاحظة' : 'Note', ReportController::discountNote()], [$rows[4][0], $rows[4][1]]);
        $this->assertContains($header, $rows);
        $this->assertContains(['2026-12', '2', '0', '70.50', '0.00', '70.50', '0', '0.00', '70.50', '1', '10.00'], $rows);
        $this->assertContains([$ar ? 'الإجمالي' : 'Total', '2', '0', '70.50', '0.00', '70.50', '0', '0.00', '70.50', '1', '10.00'], $rows);
        $this->assertContains([$ar ? 'المستحق حالياً' : 'Due now', '0', '0.00'], $rows);
        // Stored plan names stay as they are; a formula-like one is guarded.
        $this->assertContains(['باقة ذهبية', '1', '0', '50.00', '0.00', '50.00', '0', '0.00', '50.00'], $rows);
        $this->assertContains(["'=SUM(A1)", '1', '0', '20.50', '0.00', '20.50', '0', '0.00', '20.50'], $rows);
        $this->assertContains([$ar ? 'نقداً' : 'Cash', '1', '0', '50.00', '0.00', '50.00', '0', '0.00', '50.00'], $rows);
        $this->assertContains([$ar ? 'دفعات مسددة بدون تاريخ سداد' : 'Paid payments without a payment date', '1'], $rows);
        $this->assertContains([ReportController::discountMismatchLabel(), '0'], $rows);

        if (! $ar) {
            $cells = array_merge(...array_filter($rows));
            $rest = array_filter($cells, fn ($cell) => $cell !== 'باقة ذهبية');
            $this->assertDoesNotMatchRegularExpression(self::ARABIC, implode("\n", $rest));
            $this->assertDoesNotMatchRegularExpression(self::RAW_KEY, implode("\n", $rest));
        }
    }

    #[DataProvider('languages')]
    public function test_filter_messages_are_in_the_language(string $locale): void
    {
        $ar = $locale === 'ar';
        $this->actingAs($this->admin($locale));

        $this->get(route('reports.index', ['type' => 'week', 'from' => '2026/01/01']))
            ->assertRedirect(route('reports.index'))
            ->assertSessionHasErrors([
                'type' => $ar ? 'نوع التقرير غير صالح.' : 'The report type is invalid.',
                'from' => $ar ? 'تاريخ البداية غير صالح، استخدم الصيغة سنة-شهر-يوم.' : 'The start date is invalid; use the format year-month-day.',
            ]);

        $this->get(route('reports.export', ['from' => '2026-12-09', 'to' => '2026-12-01']))
            ->assertSessionHasErrors(['to' => $ar ? 'تاريخ النهاية يجب ألا يكون قبل تاريخ البداية.' : 'The end date must not be before the start date.']);

        $this->get(route('reports.index', ['from' => '2020-01-01']))
            ->assertSessionHasErrors(['to' => $ar ? 'لا يمكن أن يتجاوز التقرير اليومي سنة واحدة. اختر فترة أقصر أو استخدم التقرير الشهري.' : 'A daily report cannot be longer than one year. Choose a shorter range or use the monthly report.']);

        $this->get(route('reports.index', ['type' => 'year', 'from' => '2000-01-01']))
            ->assertSessionHasErrors(['to' => $ar ? 'لا يمكن أن يتجاوز التقرير الشهري أو السنوي عشر سنوات. اختر فترة أقصر.' : 'A monthly or yearly report cannot be longer than ten years. Choose a shorter range.']);
    }
}
