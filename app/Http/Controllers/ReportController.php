<?php

namespace App\Http\Controllers;

use App\Models\Payment;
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

    /** The report types, in the order the filter offers them. */
    public const TYPES = ['day', 'month', 'year'];

    /**
     * Arabic payment method labels, kept only for the printable receipts
     * until they are translated (phase E-8). The reports page and CSV use
     * methodLabel(), which follows the language.
     */
    public const METHOD_LABELS = ['cash' => 'نقداً', 'card' => 'بطاقة', 'transfer' => 'تحويل بنكي', '' => 'بدون طريقة دفع'];

    /** @return array<string, string> type => label in the current language */
    public static function typeLabels(): array
    {
        return array_combine(self::TYPES, array_map(self::typeLabel(...), self::TYPES));
    }

    public static function typeLabel(string $type): string
    {
        return __('reports.types.'.$type);
    }

    /** A payment method label in the current language ('' = no method). */
    public static function methodLabel(string $method): string
    {
        return Payment::methodLabel($method);
    }

    /** Shown on the page and in the CSV (phase 11-4). */
    public static function discountNote(): string
    {
        return __('reports.note.discounts');
    }

    public static function discountMismatchLabel(): string
    {
        return __('reports.discount_alert.mismatch');
    }

    /** A by-plan row's name: the plan's current (stored) name, never translated. */
    public static function planLabel(array $row): string
    {
        if ($row['key'] === FinancialReportService::NO_PLAN) {
            return __('reports.table.no_plan');
        }

        return $row['name'] ?? __('reports.table.plan_number', ['id' => $row['key']]);
    }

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
     * counts are integers, so they stay numeric in a spreadsheet. Labels
     * follow the current language; dates stay Y-m-d and plan names stay as
     * stored.
     *
     * @return iterable<list<string|int>>
     */
    public static function csvRows(array $report): iterable
    {
        $t = fn (?string $s) => self::csvText($s ?? '');
        $l = fn (string $key) => self::csvText(__('reports.csv.'.$key));
        $m = fn (int $cents) => Money::format($cents);

        yield [$l('title'), $t(self::typeLabel($report['granularity']))];
        yield [$l('from'), $report['from'], $l('to'), $report['to']];
        yield [$l('timezone'), $t($report['timezone'])];
        yield [$l('note'), $l('plan_names')];
        yield [$l('note'), $t(self::discountNote())];
        yield [];

        // The discount columns come before the paid (net) amount: list
        // price − discounts = paid.
        $paid = fn (array $r) => [$r['paid_count'], $r['discounted_count'], $m($r['list_cents']), $m($r['discount_cents']), $m($r['paid_cents'])];
        $paidHeader = ['paid_count', 'discounted_count', 'list', 'discounts', 'paid'];

        yield array_map($l, ['period', ...$paidHeader, 'refund_count', 'refunds', 'net', 'cancelled_count', 'cancelled_amount']);
        foreach ($report['periods'] as $p) {
            yield [$p['key'], ...$paid($p), $p['refund_count'], $m($p['refund_cents']), $m($p['net_cents']), $p['cancelled_count'], $m($p['cancelled_cents'])];
        }
        $tot = $report['totals'];
        yield [$l('total'), ...$paid($tot), $tot['refund_count'], $m($tot['refund_cents']), $m($tot['net_cents']), $tot['cancelled_count'], $m($tot['cancelled_cents'])];
        yield [];

        yield array_map($l, ['unpaid', 'invoice_count', 'amount']);
        yield [$l('unpaid_now'), $report['unpaid_now']['count'], $m($report['unpaid_now']['cents'])];
        yield [$l('unpaid_issued'), $report['unpaid_issued']['count'], $m($report['unpaid_issued']['cents'])];
        yield [];

        $breakdownHeader = [...$paidHeader, 'refund_count', 'refunds', 'net'];
        yield array_map($l, ['plan', ...$breakdownHeader]);
        foreach ($report['by_plan'] as $row) {
            yield [$t(self::planLabel($row)), ...$paid($row), $row['refund_count'], $m($row['refund_cents']), $m($row['net_cents'])];
        }
        yield [];

        yield array_map($l, ['method', ...$breakdownHeader]);
        foreach ($report['by_method'] as $row) {
            yield [$t(self::methodLabel($row['key'])), ...$paid($row), $row['refund_count'], $m($row['refund_cents']), $m($row['net_cents'])];
        }
        yield [];

        yield array_map($l, ['excluded', 'count']);
        foreach (self::anomalyLabels() as $key => $label) {
            yield [$t($label), $report['anomalies'][$key]];
        }
        yield [];

        yield array_map($l, ['discount_alerts', 'count']);
        yield [$t(self::discountMismatchLabel()), $report['discount_mismatches']];
    }

    /** @return array<string, string> anomaly key => label in the current language */
    public static function anomalyLabels(): array
    {
        return [
            'legacy_refunded' => __('reports.anomalies.legacy_refunded'),
            'paid_without_date' => __('reports.anomalies.paid_without_date'),
            'refunds_of_excluded' => __('reports.anomalies.refunds_of_excluded'),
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
            'type.in' => __('reports.validation.type_in'),
            'from.date_format' => __('reports.validation.from_format'),
            'to.date_format' => __('reports.validation.to_format'),
            'from.after_or_equal' => __('reports.validation.from_min'),
            'to.before_or_equal' => __('reports.validation.to_max'),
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
            throw ValidationException::withMessages(['to' => __('reports.validation.to_before_from')]);
        }

        $years = self::MAX_YEARS[$type];
        if ($to >= $from->addYears($years)) {
            throw ValidationException::withMessages(['to' => $type === 'day'
                ? __('reports.validation.daily_too_long')
                : __('reports.validation.long_too_long')]);
        }

        return [$type, $from->format('Y-m-d'), $to->format('Y-m-d')];
    }
}
