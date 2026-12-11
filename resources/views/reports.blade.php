<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>التقارير المالية</title>
    <meta name="color-scheme" content="light">
    <style>
        :root {
            color-scheme: light;
            --bg: #fbfcfe;
            --surface: #ffffff;
            --surface-muted: #f5f8fc;
            --border: #e8edf3;
            --border-strong: #d6dee8;
            --text: #1e293b;
            --text-muted: #64748b;
            --primary: #3b82f6;
            --primary-hover: #2563eb;
            --primary-soft: #eff6ff;
            --warn: #f59e0b;
            --warn-hover: #d97706;
            --success: #16a34a;
            --success-hover: #15803d;
            --danger: #dc2626;
        }
        body { font-family: Tahoma, Arial, sans-serif; margin: 0; padding: 28px; background: var(--bg); color: var(--text); line-height: 1.6; }
        h2 { color: var(--text); margin: 0 0 20px; font-size: 24px; }
        h3 { color: var(--text); margin: 0 0 12px; font-size: 17px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px; margin-bottom: 28px; }
        .card { background: var(--surface); padding: 20px; border-radius: 12px; border: 1px solid var(--border); box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
        table { width: 100%; border-collapse: separate; border-spacing: 0; background: var(--surface); margin-bottom: 28px; border: 1px solid var(--border); border-radius: 12px; overflow: hidden; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
        th, td { padding: 12px 14px; border-bottom: 1px solid var(--border); text-align: right; font-size: 14px; }
        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: var(--surface-muted); }
        th { background: var(--surface-muted); color: var(--text-muted); font-weight: 600; }
        input, select, button { font-family: inherit; font-size: 14px; padding: 7px 12px; margin: 4px 0; border-radius: 8px; border: 1px solid var(--border-strong); background: var(--surface); color: var(--text); }
        input:focus, select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-soft); }
        input[type="checkbox"] { accent-color: var(--primary); }
        button { background: var(--primary); color: #fff; border: none; cursor: pointer; transition: background-color .15s ease; }
        button:hover { background: var(--primary-hover); }
        .btn-warn { background: var(--warn); }
        .btn-warn:hover { background: var(--warn-hover); }
        .btn-success { background: var(--success); }
        .btn-success:hover { background: var(--success-hover); }
        .btn-danger { background: var(--danger); }
        .btn-danger:hover { background: #b91c1c; }
        .row-edit { display: inline-block; margin-left: 4px; vertical-align: middle; }
        .row-edit summary { cursor: pointer; color: var(--primary-hover); padding: 7px 4px; }
        .row-edit[open] { display: block; margin-bottom: 6px; }
        textarea { font-family: inherit; font-size: 14px; padding: 7px 12px; margin: 4px 0; border-radius: 8px; border: 1px solid var(--border-strong); width: 100%; box-sizing: border-box; }
        .row-muted td { color: var(--text-muted); }
        .plan-form label { display: block; font-size: 13px; color: var(--text-muted); }
        .plan-form input, .plan-form textarea { display: block; width: 100%; max-width: 320px; box-sizing: border-box; }
        .alert-success { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .text-danger { color: var(--danger); font-weight: bold; }
        .text-success { color: var(--success); font-weight: bold; }
        .inline-form { display: inline-block; margin-left: 4px; }
        .audit-note { font-size: 12px; color: var(--text-muted); margin-top: 4px; }
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
        .topbar h2 { margin: 0; }
        .user-box { display: flex; align-items: center; gap: 10px; color: var(--text-muted); font-size: 14px; }
        .badge { background: var(--primary-soft); color: var(--primary-hover); padding: 2px 10px; border-radius: 999px; font-size: 12px; }
        .btn-plain { background: var(--surface); color: var(--text); border: 1px solid var(--border-strong); }
        .btn-plain:hover { background: var(--surface-muted); }
        .topbar-link { padding: 6px 14px; border-radius: 8px; text-decoration: none; font-size: 14px; }
        .pagination { display: flex; align-items: center; gap: 10px; margin: -16px 0 28px; font-size: 14px; color: var(--text-muted); }
        .pagination a, .pagination span.disabled { padding: 5px 12px; border-radius: 8px; border: 1px solid var(--border-strong); text-decoration: none; color: var(--text); background: var(--surface); }
        .pagination span.disabled { color: var(--text-muted); opacity: .6; }
        .pagination span.current { padding: 5px 12px; border-radius: 8px; background: var(--primary); color: #fff; border: 1px solid var(--primary); }
        .pagination .pages { display: flex; gap: 6px; flex-wrap: wrap; }
        .pagination .summary { margin-inline-start: auto; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 24px; }
        .stat { background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 14px 16px; }
        .stat .label { color: var(--text-muted); font-size: 13px; }
        .stat .value { font-size: 22px; font-weight: bold; margin-top: 4px; }
        .stat .hint { color: var(--text-muted); font-size: 12px; }
        .filters { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; }
        .filters label { display: block; font-size: 13px; color: var(--text-muted); }
        .note { background: var(--surface-muted); border: 1px solid var(--border); padding: 10px 14px; border-radius: 10px; font-size: 13px; color: var(--text-muted); margin-bottom: 18px; }
        .alert-warn { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .alert-warn ul { margin: 6px 0 0; padding-inline-start: 20px; }
        td.num, th.num { text-align: left; direction: ltr; font-variant-numeric: tabular-nums; }
        tfoot td { font-weight: bold; background: var(--surface-muted); }
        .section-title { margin: 8px 0 10px; }
        a.btn-link { display: inline-block; padding: 7px 12px; margin: 4px 0; border-radius: 8px; text-decoration: none; font-size: 14px; }
    </style>
</head>
<body>
@php
    use App\Support\Money;
    use App\Http\Controllers\ReportController;
    use App\Services\FinancialReportService;
    $m = fn (int $cents) => Money::display($cents);
    $periodLabel = ['day' => 'اليوم', 'month' => 'الشهر', 'year' => 'السنة'][$type];
    $anomalyTotal = array_sum($report['anomalies']);
@endphp

    <div class="topbar">
        <h2>التقارير المالية</h2>
        <div class="user-box">
            <span>{{ auth()->user()->name }}</span>
            <span class="badge">{{ auth()->user()->roleLabel() }}</span>
            <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">لوحة التحكم</a>
            @can('manage-staff')
                <a class="btn-plain topbar-link" href="{{ route('staff.index') }}">الموظفون</a>
            @endcan
            @can('manage-discounts')
                <a class="btn-plain topbar-link" href="{{ route('discounts.index') }}">الخصومات</a>
            @endcan
            @can('close-own-cash')
                <a class="btn-plain topbar-link" href="{{ route('cash-closing.own') }}">إغلاق الصندوق</a>
            @endcan
            @can('view-cash-closings')
                <a class="btn-plain topbar-link" href="{{ route('cash-closings.index') }}">إغلاقات الصندوق</a>
            @endcan
            <a class="btn-plain topbar-link" href="{{ route('account.password.edit') }}">كلمة المرور</a>
            <form class="inline-form" method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn-plain" type="submit">تسجيل الخروج</button>
            </form>
        </div>
    </div>

    @if($errors->any())
        <div class="alert-error">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="card" style="margin-bottom: 18px">
        <form class="filters" method="GET" action="{{ route('reports.index') }}">
            <div>
                <label for="type">نوع التقرير</label>
                <select id="type" name="type">
                    @foreach(ReportController::TYPE_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected($type === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="from">من تاريخ</label>
                <input id="from" type="date" name="from" value="{{ $report['from'] }}">
            </div>
            <div>
                <label for="to">إلى تاريخ</label>
                <input id="to" type="date" name="to" value="{{ $report['to'] }}">
            </div>
            <div>
                <button type="submit">عرض التقرير</button>
                @can('export-reports')
                    <a class="btn-plain btn-link" href="{{ route('reports.export', ['type' => $type, 'from' => $report['from'], 'to' => $report['to']]) }}">تنزيل CSV</a>
                @endcan
            </div>
        </form>
        <div class="audit-note">
            الحد الأقصى: سنة واحدة للتقرير اليومي، وعشر سنوات للتقرير الشهري والسنوي. الأيام والأشهر محسوبة بتوقيت {{ \App\Support\BusinessDay::label() }} ({{ $report['timezone'] }}) مع التوقيت الصيفي.
        </div>
    </div>

    <div class="note">
        الإيراد يُحسب بتاريخ السداد، والاستردادات تُخصم في فترة تاريخ الاسترداد وتُنسب إلى باقة الدفعة الأصلية وطريقة دفعها. الفواتير الملغاة لا تدخل في الإيراد ولا في غير المدفوع.
        أسماء الباقات المعروضة هي أسماؤها الحالية؛ تغيير اسم باقة قد يغيّر الاسم الظاهر في التقارير السابقة، لكنه لا يغيّر المبالغ.
        <br>{{ ReportController::DISCOUNT_NOTE }}
    </div>

    @if($anomalyTotal > 0)
        <div class="alert-warn" role="alert">
            <strong>سجلات مستبعدة من الحساب ({{ $anomalyTotal }})</strong>: لم تُحتسب في أي رقم في هذه الصفحة ولم تُعدَّل.
            <ul>
                @foreach(ReportController::anomalyLabels() as $key => $label)
                    @if($report['anomalies'][$key] > 0)
                        <li>{{ $label }}: {{ $report['anomalies'][$key] }}</li>
                    @endif
                @endforeach
            </ul>
        </div>
    @endif

    @if($report['discount_mismatches'] > 0)
        <div class="alert-warn" role="alert">
            <strong>تنبيه الخصومات</strong>: {{ ReportController::DISCOUNT_MISMATCH_LABEL }}: {{ $report['discount_mismatches'] }}
        </div>
    @endif

    <div class="stats" aria-label="ملخص الفترة">
        <div class="stat">
            <div class="label">إجمالي السعر الأصلي</div>
            <div class="value">{{ $m($report['totals']['list_cents']) }}</div>
            <div class="hint">قبل الخصومات، لـ {{ $report['totals']['paid_count'] }} دفعة</div>
        </div>
        <div class="stat">
            <div class="label">إجمالي الخصومات</div>
            <div class="value">{{ $m($report['totals']['discount_cents']) }}</div>
            <div class="hint">على {{ $report['totals']['discounted_count'] }} دفعة مخصومة</div>
        </div>
        <div class="stat">
            <div class="label">إجمالي المسدد (بعد الخصم)</div>
            <div class="value text-success">{{ $m($report['totals']['paid_cents']) }}</div>
            <div class="hint">{{ $report['totals']['paid_count'] }} دفعة</div>
        </div>
        <div class="stat">
            <div class="label">إجمالي الاستردادات</div>
            <div class="value">{{ $m($report['totals']['refund_cents']) }}</div>
            <div class="hint">{{ $report['totals']['refund_count'] }} استرداد</div>
        </div>
        <div class="stat">
            <div class="label">صافي الإيراد</div>
            <div class="value {{ $report['totals']['net_cents'] < 0 ? 'text-danger' : 'text-success' }}">{{ $m($report['totals']['net_cents']) }}</div>
            <div class="hint">المسدد ناقص الاستردادات</div>
        </div>
        <div class="stat">
            <div class="label">غير المدفوع حالياً</div>
            <div class="value text-danger">{{ $m($report['unpaid_now']['cents']) }}</div>
            <div class="hint">{{ $report['unpaid_now']['count'] }} فاتورة مستحقة الآن (كل الفترات)</div>
        </div>
        <div class="stat">
            <div class="label">صادرة في الفترة وغير مدفوعة</div>
            <div class="value">{{ $m($report['unpaid_issued']['cents']) }}</div>
            <div class="hint">{{ $report['unpaid_issued']['count'] }} فاتورة</div>
        </div>
        <div class="stat">
            <div class="label">الفواتير الملغاة</div>
            <div class="value">{{ $m($report['totals']['cancelled_cents']) }}</div>
            <div class="hint">{{ $report['totals']['cancelled_count'] }} فاتورة حسب تاريخ الإلغاء</div>
        </div>
    </div>

    <h3 class="section-title">التقرير {{ ReportController::TYPE_LABELS[$type] }} من {{ $report['from'] }} إلى {{ $report['to'] }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ $periodLabel }}</th>
                <th class="num">دفعات</th>
                <th class="num">السعر الأصلي</th>
                <th class="num">الخصومات</th>
                <th class="num">المسدد (بعد الخصم)</th>
                <th class="num">استردادات</th>
                <th class="num">الاستردادات</th>
                <th class="num">الصافي</th>
                <th class="num">ملغاة</th>
                <th class="num">مبلغ الملغاة</th>
            </tr>
        </thead>
        <tbody>
            @foreach($report['periods'] as $p)
                <tr @class(['row-muted' => $p['paid_count'] + $p['refund_count'] + $p['cancelled_count'] === 0])>
                    <td>{{ $p['key'] }}</td>
                    <td class="num">{{ $p['paid_count'] }}</td>
                    <td class="num">{{ $m($p['list_cents']) }}</td>
                    <td class="num">{{ $m($p['discount_cents']) }} <span class="audit-note">({{ $p['discounted_count'] }})</span></td>
                    <td class="num">{{ $m($p['paid_cents']) }}</td>
                    <td class="num">{{ $p['refund_count'] }}</td>
                    <td class="num">{{ $m($p['refund_cents']) }}</td>
                    <td class="num {{ $p['net_cents'] < 0 ? 'text-danger' : '' }}">{{ $m($p['net_cents']) }}</td>
                    <td class="num">{{ $p['cancelled_count'] }}</td>
                    <td class="num">{{ $m($p['cancelled_cents']) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td>الإجمالي</td>
                <td class="num">{{ $report['totals']['paid_count'] }}</td>
                <td class="num">{{ $m($report['totals']['list_cents']) }}</td>
                <td class="num">{{ $m($report['totals']['discount_cents']) }} <span class="audit-note">({{ $report['totals']['discounted_count'] }})</span></td>
                <td class="num">{{ $m($report['totals']['paid_cents']) }}</td>
                <td class="num">{{ $report['totals']['refund_count'] }}</td>
                <td class="num">{{ $m($report['totals']['refund_cents']) }}</td>
                <td class="num">{{ $m($report['totals']['net_cents']) }}</td>
                <td class="num">{{ $report['totals']['cancelled_count'] }}</td>
                <td class="num">{{ $m($report['totals']['cancelled_cents']) }}</td>
            </tr>
        </tfoot>
    </table>
    @if($type !== 'day')
        <div class="audit-note" style="margin: -20px 0 24px">إذا بدأت الفترة أو انتهت في منتصف {{ $periodLabel }}، فإن أول وآخر {{ $periodLabel }} يشملان الأيام داخل الفترة فقط.</div>
    @endif

    <div class="grid">
        @foreach([['by_plan', 'حسب الباقة'], ['by_method', 'حسب طريقة الدفع']] as [$key, $title])
            <div>
                <h3 class="section-title">{{ $title }}</h3>
                <table>
                    <thead>
                        <tr>
                            <th>{{ $key === 'by_plan' ? 'الباقة' : 'طريقة الدفع' }}</th>
                            <th class="num">السعر الأصلي</th>
                            <th class="num">الخصومات</th>
                            <th class="num">المسدد (بعد الخصم)</th>
                            <th class="num">الاستردادات</th>
                            <th class="num">الصافي</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($report[$key] as $row)
                            <tr>
                                <td>
                                    @if($key === 'by_plan')
                                        {{ $row['key'] === FinancialReportService::NO_PLAN ? 'بدون باقة' : ($row['name'] ?? 'باقة #'.$row['key']) }}
                                    @else
                                        {{ ReportController::METHOD_LABELS[$row['key']] ?? $row['key'] }}
                                    @endif
                                </td>
                                <td class="num">{{ $m($row['list_cents']) }}</td>
                                <td class="num">{{ $m($row['discount_cents']) }} <span class="audit-note">({{ $row['discounted_count'] }})</span></td>
                                <td class="num">{{ $m($row['paid_cents']) }} <span class="audit-note">({{ $row['paid_count'] }})</span></td>
                                <td class="num">{{ $m($row['refund_cents']) }} <span class="audit-note">({{ $row['refund_count'] }})</span></td>
                                <td class="num {{ $row['net_cents'] < 0 ? 'text-danger' : '' }}">{{ $m($row['net_cents']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6">لا توجد دفعات أو استردادات في هذه الفترة.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endforeach
    </div>
</body>
</html>
