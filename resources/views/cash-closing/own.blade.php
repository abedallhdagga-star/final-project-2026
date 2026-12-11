@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إغلاق الصندوق</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    $methodLabels = ['cash' => 'نقداً', 'card' => 'بطاقة', 'transfer' => 'تحويل بنكي', 'unspecified' => 'وسيلة غير محددة'];
    $statusLabels = ['submitted' => 'بانتظار الاعتماد', 'approved' => 'معتمد'];
    $m = fn ($amount) => \App\Support\Money::display(\App\Services\CashClosingService::toCents((string) $amount));
@endphp

    @include('cash-closing.partials.topbar', ['title' => 'إغلاق الصندوق'])

    @if(! $drawer['configured'])
        <div class="alert-warn">لم يُحدَّد تاريخ بدء نظام إغلاق الصندوق بعد، فلا يمكن الإغلاق الآن. تواصل مع المدير.</div>
    @else
        <div class="grid">
            <div class="card">
                <h3>عمليات صندوقك غير المغلقة</h3>
                <p class="audit-note">العدد فقط: يظهر المبلغ المتوقع بعد إدخال ما عددته وإغلاق الصندوق.</p>
                <table>
                    <thead><tr><th>الوسيلة</th><th class="num">دفعات مستلمة</th><th class="num">استردادات من صندوقك</th></tr></thead>
                    <tbody>
                        @foreach($methodLabels as $key => $label)
                            @continue($key === 'unspecified' && $drawer['payments'][$key] + $drawer['refunds'][$key] === 0)
                            <tr><td>{{ $label }}</td><td class="num">{{ $drawer['payments'][$key] }}</td><td class="num">{{ $drawer['refunds'][$key] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="audit-note">
                    آخر يوم أُغلق: {{ $drawer['last_closed'] ?? 'لا يوجد' }} · بداية النظام: {{ $drawer['start_date'] }}
                </div>
            </div>
            <div class="card">
                <h3>إغلاق الصندوق</h3>
                <p class="audit-note">عُدّ النقد في الدرج وأدخل المبلغ. تُغلق الأيام بالترتيب، الأقدم أولاً.</p>
                @include('cash-closing.partials.close-form', [
                    'action' => route('cash-closing.store'),
                    'date' => $drawer['next_date'],
                    'button' => 'إغلاق الصندوق',
                ])
            </div>
        </div>
    @endif

    <h3 class="section-title">إغلاقاتي السابقة</h3>
    <table>
        <thead>
            <tr><th>يوم العمل</th><th class="num">المتوقع نقداً</th><th class="num">المعدود</th><th class="num">الفرق</th><th>الحالة</th><th></th></tr>
        </thead>
        <tbody>
            @forelse($history as $closing)
                @php $difference = \App\Services\CashClosingService::adjustedDifferenceCents($closing, \App\Services\CashClosingService::toCents((string) ($closing->adjustments_sum_amount ?? 0))); @endphp
                <tr>
                    <td>{{ $closing->business_date->format('Y-m-d') }}</td>
                    <td class="num">{{ $m($closing->expected_cash) }}</td>
                    <td class="num">{{ $m($closing->counted_cash) }}</td>
                    <td class="num {{ $difference < 0 ? 'text-danger' : '' }}">{{ \App\Support\Money::display($difference) }}</td>
                    <td>{{ $statusLabels[$closing->status] }}</td>
                    <td><a href="{{ route('cash-closings.show', $closing) }}">التفاصيل</a></td>
                </tr>
            @empty
                <tr><td colspan="6">لا توجد إغلاقات بعد.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $history])
</body>
</html>
