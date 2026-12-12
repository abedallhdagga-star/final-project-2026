@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('reports.title') }}</title>
    <meta name="color-scheme" content="light">
    <style>
        @include('partials.styles')
        .filters { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; }
        .filters label { display: block; font-size: 13px; color: var(--text-muted); }
        .note { background: var(--surface-muted); border: 1px solid var(--border); padding: 10px 14px; border-radius: 10px; font-size: 13px; color: var(--text-muted); margin-bottom: 18px; }
        .alert-warn { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; padding: 12px 14px; border-radius: 10px; margin-bottom: 18px; }
        .alert-warn ul { margin: 6px 0 0; padding-inline-start: 20px; }
        /* Numbers stay LTR inside; the column is aligned left in Arabic (as before) and right in English. */
        td.num, th.num { text-align: left; direction: ltr; font-variant-numeric: tabular-nums; }
        [dir="ltr"] td.num, [dir="ltr"] th.num { text-align: right; }
        tfoot td { font-weight: bold; background: var(--surface-muted); }
        .section-title { margin: 8px 0 10px; }
        a.btn-link { display: inline-block; padding: 7px 12px; margin: 4px 0; border-radius: 8px; text-decoration: none; font-size: 14px; }
    </style>
</head>
<body>
@php
    use App\Support\Money;
    use App\Http\Controllers\ReportController;
    $m = fn (int $cents) => Money::display($cents);
    $periodLabel = __('reports.period_units.'.$type);
    $anomalyTotal = array_sum($report['anomalies']);
@endphp

    <div class="topbar">
        <h2>{{ __('reports.title') }}</h2>
        <div class="user-box">
            <span><bdi>{{ auth()->user()->name }}</bdi></span>
            <span class="badge">{{ __('common.roles.'.auth()->user()->role) }}</span>
            <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">{{ __('common.nav.dashboard') }}</a>
            @can('manage-staff')
                <a class="btn-plain topbar-link" href="{{ route('staff.index') }}">{{ __('common.nav.staff') }}</a>
            @endcan
            @can('manage-discounts')
                <a class="btn-plain topbar-link" href="{{ route('discounts.index') }}">{{ __('common.nav.discounts') }}</a>
            @endcan
            @can('close-own-cash')
                <a class="btn-plain topbar-link" href="{{ route('cash-closing.own') }}">{{ __('common.nav.my_cash_closing') }}</a>
            @endcan
            @can('view-cash-closings')
                <a class="btn-plain topbar-link" href="{{ route('cash-closings.index') }}">{{ __('common.nav.cash_closings_log') }}</a>
            @endcan
            <a class="btn-plain topbar-link" href="{{ route('account.password.edit') }}">{{ __('common.nav.password') }}</a>
            @include('partials.locale-switch')
            <form class="inline-form" method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn-plain" type="submit">{{ __('common.nav.logout') }}</button>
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
                <label for="type">{{ __('reports.filters.type') }}</label>
                <select id="type" name="type">
                    @foreach(ReportController::typeLabels() as $value => $label)
                        <option value="{{ $value }}" @selected($type === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="from">{{ __('reports.filters.from') }}</label>
                <input id="from" type="date" name="from" value="{{ $report['from'] }}">
            </div>
            <div>
                <label for="to">{{ __('reports.filters.to') }}</label>
                <input id="to" type="date" name="to" value="{{ $report['to'] }}">
            </div>
            <div>
                <button type="submit">{{ __('reports.filters.show') }}</button>
                @can('export-reports')
                    <a class="btn-plain btn-link" href="{{ route('reports.export', ['type' => $type, 'from' => $report['from'], 'to' => $report['to']]) }}">{{ __('reports.filters.download_csv') }}</a>
                @endcan
            </div>
        </form>
        <div class="audit-note">
            {{ __('reports.filters.limits', ['zone' => \App\Support\BusinessDay::label(), 'timezone' => $report['timezone']]) }}
        </div>
    </div>

    <div class="note">
        {{ __('reports.note.revenue') }}
        {{ __('reports.note.plan_names') }}
        <br>{{ ReportController::discountNote() }}
    </div>

    @if($anomalyTotal > 0)
        <div class="alert-warn" role="alert">
            <strong>{{ __('reports.anomalies.title', ['count' => $anomalyTotal]) }}</strong>: {{ __('reports.anomalies.explain') }}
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
            <strong>{{ __('reports.discount_alert.title') }}</strong>: {{ ReportController::discountMismatchLabel() }}: {{ $report['discount_mismatches'] }}
        </div>
    @endif

    <div class="stats" aria-label="{{ __('reports.stats.summary') }}">
        <div class="stat">
            <div class="label">{{ __('reports.stats.list_total') }}</div>
            <div class="value">{{ $m($report['totals']['list_cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.list_hint', $report['totals']['paid_count'], ['count' => $report['totals']['paid_count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.discount_total') }}</div>
            <div class="value">{{ $m($report['totals']['discount_cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.discount_hint', $report['totals']['discounted_count'], ['count' => $report['totals']['discounted_count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.paid_total') }}</div>
            <div class="value text-success">{{ $m($report['totals']['paid_cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.paid_hint', $report['totals']['paid_count'], ['count' => $report['totals']['paid_count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.refund_total') }}</div>
            <div class="value">{{ $m($report['totals']['refund_cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.refund_hint', $report['totals']['refund_count'], ['count' => $report['totals']['refund_count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.net') }}</div>
            <div class="value {{ $report['totals']['net_cents'] < 0 ? 'text-danger' : 'text-success' }}">{{ $m($report['totals']['net_cents']) }}</div>
            <div class="hint">{{ __('reports.stats.net_hint') }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.unpaid_now') }}</div>
            <div class="value text-danger">{{ $m($report['unpaid_now']['cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.unpaid_now_hint', $report['unpaid_now']['count'], ['count' => $report['unpaid_now']['count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.unpaid_issued') }}</div>
            <div class="value">{{ $m($report['unpaid_issued']['cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.invoices_hint', $report['unpaid_issued']['count'], ['count' => $report['unpaid_issued']['count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('reports.stats.cancelled') }}</div>
            <div class="value">{{ $m($report['totals']['cancelled_cents']) }}</div>
            <div class="hint">{{ trans_choice('reports.stats.cancelled_hint', $report['totals']['cancelled_count'], ['count' => $report['totals']['cancelled_count']]) }}</div>
        </div>
    </div>

    <h3 class="section-title">{{ __('reports.table.heading', ['type' => ReportController::typeLabel($type), 'from' => $report['from'], 'to' => $report['to']]) }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ $periodLabel }}</th>
                <th class="num">{{ __('reports.table.payments') }}</th>
                <th class="num">{{ __('reports.table.list') }}</th>
                <th class="num">{{ __('reports.table.discounts') }}</th>
                <th class="num">{{ __('reports.table.paid') }}</th>
                <th class="num">{{ __('reports.table.refunds_count') }}</th>
                <th class="num">{{ __('reports.table.refunds') }}</th>
                <th class="num">{{ __('reports.table.net') }}</th>
                <th class="num">{{ __('reports.table.cancelled_count') }}</th>
                <th class="num">{{ __('reports.table.cancelled_amount') }}</th>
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
                <td>{{ __('reports.table.total') }}</td>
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
        <div class="audit-note" style="margin: -20px 0 24px">{{ __('reports.table.partial_period.'.$type) }}</div>
    @endif

    <div class="grid">
        @foreach([['by_plan', __('reports.table.by_plan')], ['by_method', __('reports.table.by_method')]] as [$key, $title])
            <div>
                <h3 class="section-title">{{ $title }}</h3>
                <table>
                    <thead>
                        <tr>
                            <th>{{ $key === 'by_plan' ? __('reports.table.plan') : __('reports.table.method') }}</th>
                            <th class="num">{{ __('reports.table.list') }}</th>
                            <th class="num">{{ __('reports.table.discounts') }}</th>
                            <th class="num">{{ __('reports.table.paid') }}</th>
                            <th class="num">{{ __('reports.table.refunds') }}</th>
                            <th class="num">{{ __('reports.table.net') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($report[$key] as $row)
                            <tr>
                                <td>
                                    @if($key === 'by_plan')
                                        <bdi>{{ ReportController::planLabel($row) }}</bdi>
                                    @else
                                        {{ ReportController::methodLabel($row['key']) }}
                                    @endif
                                </td>
                                <td class="num">{{ $m($row['list_cents']) }}</td>
                                <td class="num">{{ $m($row['discount_cents']) }} <span class="audit-note">({{ $row['discounted_count'] }})</span></td>
                                <td class="num">{{ $m($row['paid_cents']) }} <span class="audit-note">({{ $row['paid_count'] }})</span></td>
                                <td class="num">{{ $m($row['refund_cents']) }} <span class="audit-note">({{ $row['refund_count'] }})</span></td>
                                <td class="num {{ $row['net_cents'] < 0 ? 'text-danger' : '' }}">{{ $m($row['net_cents']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6">{{ __('reports.table.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endforeach
    </div>
</body>
</html>
