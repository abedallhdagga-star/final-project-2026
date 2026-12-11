<?php

namespace App\Http\Controllers;

use App\Services\FinancialReportService;
use App\Support\BusinessDay;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Financial reports (read only, admins only through the view-reports and
 * export-reports gates on the routes).
 */
class ReportController extends Controller
{
    /** Longest range, in years, per report type. */
    public const MAX_YEARS = ['day' => 1, 'month' => 10, 'year' => 10];

    public const TYPE_LABELS = ['day' => 'يومي', 'month' => 'شهري', 'year' => 'سنوي'];

    public const METHOD_LABELS = ['cash' => 'نقداً', 'card' => 'بطاقة', 'transfer' => 'تحويل بنكي', '' => 'بدون طريقة دفع'];

    public function __construct(
        private readonly FinancialReportService $reports
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        try {
            [$type, $from, $to] = $this->filters($request);
        } catch (ValidationException $e) {
            return redirect()->route('reports.index')->withErrors($e->errors())->withInput();
        }

        return view('reports', [
            'report' => $this->reports->report($from, $to, $type),
            'type' => $type,
        ]);
    }

    public function export(Request $request): StreamedResponse|RedirectResponse
    {
        try {
            [$type, $from, $to] = $this->filters($request);
        } catch (ValidationException $e) {
            return redirect()->route('reports.index')->withErrors($e->errors())->withInput();
        }

        $report = $this->reports->report($from, $to, $type);
        $filename = "financial-report-{$type}-{$from}-{$to}.csv";

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM, so spreadsheet apps read Arabic correctly
            foreach (self::csvRows($report) as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The CSV rows. Text cells go through csvText() against formula
     * injection; money cells are plain decimal numbers (e.g. -12.50) and
     * counts are integers, so they stay numeric in a spreadsheet.
     *
     * @return iterable<list<string|int>>
     */
    public static function csvRows(array $report): iterable
    {
        $t = fn (?string $s) => self::csvText($s ?? '');
        $m = fn (int $cents) => Money::format($cents);

        yield [$t('التقرير المالي'), $t(self::TYPE_LABELS[$report['granularity']])];
        yield [$t('من'), $report['from'], $t('إلى'), $report['to']];
        yield [$t('المنطقة الزمنية'), $t($report['timezone'])];
        yield [$t('ملاحظة'), $t('أسماء الباقات هي أسماؤها الحالية؛ تغيير اسم باقة قد يغيّر الاسم الظاهر في التقارير السابقة دون أن يغيّر المبالغ.')];
        yield [];

        yield array_map($t, ['الفترة', 'عدد الدفعات المسددة', 'المسدد', 'عدد الاستردادات', 'الاستردادات', 'الصافي', 'عدد الفواتير الملغاة', 'مبلغ الفواتير الملغاة']);
        foreach ($report['periods'] as $p) {
            yield [$p['key'], $p['paid_count'], $m($p['paid_cents']), $p['refund_count'], $m($p['refund_cents']), $m($p['net_cents']), $p['cancelled_count'], $m($p['cancelled_cents'])];
        }
        $tot = $report['totals'];
        yield [$t('الإجمالي'), $tot['paid_count'], $m($tot['paid_cents']), $tot['refund_count'], $m($tot['refund_cents']), $m($tot['net_cents']), $tot['cancelled_count'], $m($tot['cancelled_cents'])];
        yield [];

        yield array_map($t, ['غير المدفوع', 'عدد الفواتير', 'المبلغ']);
        yield [$t('المستحق حالياً'), $report['unpaid_now']['count'], $m($report['unpaid_now']['cents'])];
        yield [$t('صادرة في الفترة وما زالت غير مدفوعة'), $report['unpaid_issued']['count'], $m($report['unpaid_issued']['cents'])];
        yield [];

        $breakdownHeader = ['عدد الدفعات المسددة', 'المسدد', 'عدد الاستردادات', 'الاستردادات', 'الصافي'];
        yield array_map($t, ['الباقة', ...$breakdownHeader]);
        foreach ($report['by_plan'] as $row) {
            $name = $row['key'] === FinancialReportService::NO_PLAN ? 'بدون باقة' : ($row['name'] ?? 'باقة #'.$row['key']);
            yield [$t($name), $row['paid_count'], $m($row['paid_cents']), $row['refund_count'], $m($row['refund_cents']), $m($row['net_cents'])];
        }
        yield [];

        yield array_map($t, ['طريقة الدفع', ...$breakdownHeader]);
        foreach ($report['by_method'] as $row) {
            yield [$t(self::METHOD_LABELS[$row['key']] ?? $row['key']), $row['paid_count'], $m($row['paid_cents']), $row['refund_count'], $m($row['refund_cents']), $m($row['net_cents'])];
        }
        yield [];

        yield array_map($t, ['سجلات مستبعدة من الحساب', 'العدد']);
        foreach (self::anomalyLabels() as $key => $label) {
            yield [$t($label), $report['anomalies'][$key]];
        }
    }

    /** @return array<string, string> */
    public static function anomalyLabels(): array
    {
        return [
            'legacy_refunded' => 'دفعات قديمة بحالة "مسترد" (حالة لم تعد مستخدمة)',
            'paid_without_date' => 'دفعات مسددة بدون تاريخ سداد',
            'refunds_of_excluded' => 'استردادات على دفعات مستبعدة',
        ];
    }

    /**
     * A text cell that a spreadsheet must not run as a formula: text that
     * starts with = + - @ Tab or CR gets a leading apostrophe.
     */
    public static function csvText(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /**
     * Validated type and local from/to dates (Y-m-d), with defaults:
     * daily = this month so far, monthly = this year so far, yearly = the
     * last five calendar years.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function filters(Request $request): array
    {
        $messages = [
            'type.in' => 'نوع التقرير غير صالح.',
            'from.date_format' => 'تاريخ البداية غير صالح، استخدم الصيغة سنة-شهر-يوم.',
            'to.date_format' => 'تاريخ النهاية غير صالح، استخدم الصيغة سنة-شهر-يوم.',
            'from.after_or_equal' => 'تاريخ البداية يجب أن يكون في 2000 أو بعدها.',
            'to.before_or_equal' => 'تاريخ النهاية يجب أن يكون في 2100 أو قبلها.',
        ];

        $validated = Validator::make($request->query(), [
            'type' => ['nullable', 'in:day,month,year'],
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:2100-12-31'],
        ], $messages)->validate();

        $type = $validated['type'] ?? 'day';

        // Calendar dates only (no time of day): today is the business
        // day's date; the defaults and limits are date arithmetic.
        $date = fn (string $ymd) => CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC');
        $to = $date($validated['to'] ?? BusinessDay::todayString());
        $from = isset($validated['from'])
            ? $date($validated['from'])
            : match ($type) {
                'day' => $to->startOfMonth(),
                'month' => $to->startOfYear(),
                'year' => $to->startOfYear()->subYears(4),
            };

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => 'تاريخ النهاية يجب ألا يكون قبل تاريخ البداية.']);
        }

        $years = self::MAX_YEARS[$type];
        if ($to >= $from->addYears($years)) {
            throw ValidationException::withMessages(['to' => $type === 'day'
                ? 'لا يمكن أن يتجاوز التقرير اليومي سنة واحدة. اختر فترة أقصر أو استخدم التقرير الشهري.'
                : 'لا يمكن أن يتجاوز التقرير الشهري أو السنوي عشر سنوات. اختر فترة أقصر.']);
        }

        return [$type, $from->format('Y-m-d'), $to->format('Y-m-d')];
    }
}
