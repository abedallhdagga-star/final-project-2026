@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إغلاقات الصندوق</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    $statusLabels = ['submitted' => 'بانتظار الاعتماد', 'approved' => 'معتمد'];
    $m = fn ($amount) => \App\Support\Money::display(\App\Services\CashClosingService::toCents((string) $amount));
@endphp

    @include('cash-closing.partials.topbar', ['title' => 'إغلاقات الصندوق'])

    @if(! $configured)
        <div class="alert-warn">لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق (CASH_CLOSING_START_DATE)، فلا يمكن لأحد الإغلاق حتى يُضبط.</div>
    @else
        <div class="note">بداية النظام: {{ $startDate }}. العمليات قبل هذا التاريخ لا تدخل أي إغلاق.</div>
    @endif

    <h3 class="section-title">صناديق الموظفين</h3>
    <table>
        <thead>
            <tr><th>الموظف</th><th>الحالة</th><th class="num">عمليات غير مغلقة</th><th>آخر يوم أُغلق</th><th>إغلاق نيابة عنه</th></tr>
        </thead>
        <tbody>
            @foreach($staff as $row)
                <tr class="{{ $row['user']->is_active ? '' : 'row-muted' }}">
                    <td><bdi>{{ $row['user']->name }}</bdi> <span class="badge">{{ $row['user']->roleLabel() }}</span></td>
                    <td>{{ $row['user']->is_active ? 'فعّال' : 'معطّل' }}</td>
                    <td class="num">{{ $row['open_count'] }}</td>
                    <td>{{ $row['last_closed'] ?? 'لا يوجد' }}</td>
                    <td>
                        @if($configured)
                            @can('close-cash-for-others')
                            <details class="row-edit">
                                <summary>إغلاق الصندوق</summary>
                                @include('cash-closing.partials.close-form', [
                                    'action' => route('cash-closings.store-for', $row['user']),
                                    'date' => $row['next_date'],
                                    'button' => 'إغلاق صندوق '.$row['user']->name,
                                ])
                            </details>
                            @endcan
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3 class="section-title">الإغلاقات</h3>
    <table>
        <thead>
            <tr>
                <th>يوم العمل</th><th>صاحب الصندوق</th><th>أغلقه</th>
                <th class="num">المتوقع نقداً</th><th class="num">المعدود</th><th class="num">الفرق بعد التصحيح</th>
                <th>الحالة</th><th></th>
            </tr>
        </thead>
        <tbody>
            @forelse($closings as $closing)
                @php $difference = \App\Services\CashClosingService::adjustedDifferenceCents($closing, \App\Services\CashClosingService::toCents((string) ($closing->adjustments_sum_amount ?? 0))); @endphp
                <tr>
                    <td>{{ $closing->business_date->format('Y-m-d') }}</td>
                    <td><bdi>{{ $closing->user->name }}</bdi></td>
                    <td><bdi>{{ $closing->closedBy->name }}</bdi></td>
                    <td class="num">{{ $m($closing->expected_cash) }}</td>
                    <td class="num">{{ $m($closing->counted_cash) }}</td>
                    <td class="num {{ $difference < 0 ? 'text-danger' : '' }}">{{ \App\Support\Money::display($difference) }}</td>
                    <td>{{ $statusLabels[$closing->status] }}@if($closing->approvedBy)<div class="audit-note"><bdi>{{ $closing->approvedBy->name }}</bdi></div>@endif</td>
                    <td><a href="{{ route('cash-closings.show', $closing) }}">التفاصيل</a></td>
                </tr>
            @empty
                <tr><td colspan="8">لا توجد إغلاقات بعد.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $closings])
</body>
</html>
