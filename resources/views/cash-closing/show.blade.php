@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إغلاق الصندوق {{ $closing->business_date->format('Y-m-d') }}</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    use App\Services\CashClosingService;
    use App\Support\BusinessDay;
    use App\Support\Money;
    $methodLabels = ['cash' => 'نقداً', 'card' => 'بطاقة', 'transfer' => 'تحويل بنكي', 'unspecified' => 'وسيلة غير محددة'];
    $cents = fn ($amount) => CashClosingService::toCents((string) $amount);
    $m = fn ($amount) => Money::display($cents($amount));
    $local = fn ($moment) => BusinessDay::local($moment)->format('Y-m-d H:i');
    $adjustmentsCents = $closing->adjustments->sum(fn ($a) => $cents($a->amount));
    $adjusted = CashClosingService::adjustedDifferenceCents($closing, $adjustmentsCents);
@endphp

    @include('cash-closing.partials.topbar', ['title' => 'إغلاق الصندوق ليوم '.$closing->business_date->format('Y-m-d')])

    <div class="note">
        صاحب الصندوق: <bdi>{{ $closing->user->name }}</bdi> · أغلقه: <bdi>{{ $closing->closedBy->name }}</bdi> في {{ $local($closing->closed_at) }} (بتوقيت {{ BusinessDay::label() }})
        · الحالة: {{ $closing->isApproved() ? 'معتمد' : 'بانتظار الاعتماد' }}
        @if($closing->isApproved()) · اعتمده: <bdi>{{ $closing->approvedBy?->name }}</bdi> في {{ $local($closing->approved_at) }} @endif
        @if($closing->notes)<br>ملاحظة: <bdi>{{ $closing->notes }}</bdi>@endif
    </div>

    <div class="stats">
        <div class="stat"><div class="label">النقد المتوقع في الدرج</div><div class="value">{{ $m($closing->expected_cash) }}</div><div class="hint">الدفعات النقدية ناقص الاستردادات النقدية</div></div>
        <div class="stat"><div class="label">النقد المعدود</div><div class="value">{{ $m($closing->counted_cash) }}</div></div>
        <div class="stat"><div class="label">الفرق (عجز أو زيادة)</div><div class="value {{ $cents($closing->cash_difference) < 0 ? 'text-danger' : '' }}">{{ $m($closing->cash_difference) }}</div></div>
        @if($closing->adjustments->isNotEmpty())
            <div class="stat"><div class="label">الفرق بعد التصحيح</div><div class="value {{ $adjusted < 0 ? 'text-danger' : '' }}">{{ Money::display($adjusted) }}</div></div>
        @endif
    </div>

    <h3 class="section-title">المجاميع حسب الوسيلة</h3>
    <table>
        <thead><tr><th>الوسيلة</th><th class="num">المستلم</th><th class="num">المسترد من الصندوق</th><th class="num">الصافي</th></tr></thead>
        <tbody>
            @foreach($methodLabels as $key => $label)
                @continue($key === 'unspecified' && $cents($closing->unspecified_paid) === 0 && $cents($closing->unspecified_refunded) === 0)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="num">{{ $m($closing->{$key.'_paid'}) }}</td>
                    <td class="num">{{ $m($closing->{$key.'_refunded'}) }}</td>
                    <td class="num">{{ Money::display($cents($closing->{$key.'_paid'}) - $cents($closing->{$key.'_refunded'})) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3 class="section-title">العمليات ({{ $closing->payments_count }} دفعة، {{ $closing->refunds_count }} استرداد@if($closing->late_count), منها {{ $closing->late_count }} متأخرة من أيام سابقة@endif)</h3>
    <table>
        <thead><tr><th>النوع</th><th>المشترك</th><th>الوسيلة</th><th class="num">المبلغ</th><th>الوقت ({{ BusinessDay::label() }})</th><th>ملاحظات</th></tr></thead>
        <tbody>
            @forelse($closing->items as $item)
                <tr>
                    <td>{{ $item->kind === 'payment' ? 'دفعة #'.$item->payment_id : 'استرداد #'.$item->refund_id }}</td>
                    <td><bdi>{{ $item->kind === 'payment' ? $item->payment?->member?->name : $item->refund?->payment?->member?->name }}</bdi></td>
                    <td>{{ $methodLabels[CashClosingService::methodKey($item->method)] }}</td>
                    <td class="num">{{ $item->kind === 'refund' ? '-' : '' }}{{ $m($item->amount) }}</td>
                    <td>{{ $local($item->occurred_at) }}</td>
                    <td>
                        @if($item->is_late)<span class="badge">متأخرة من يوم سابق</span>@endif
                        @if($item->kind === 'refund')<div class="audit-note">نفّذه: <bdi>{{ $item->refund?->refundedBy?->name }}</bdi></div>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">لا توجد عمليات في هذا الإغلاق.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3 class="section-title">قيود التصحيح</h3>
    <table>
        <thead><tr><th class="num">المبلغ</th><th>السبب</th><th>أضافه</th><th>الوقت ({{ BusinessDay::label() }})</th></tr></thead>
        <tbody>
            @forelse($closing->adjustments as $adjustment)
                <tr>
                    <td class="num">{{ $m($adjustment->amount) }}</td>
                    <td><bdi>{{ $adjustment->reason }}</bdi></td>
                    <td><bdi>{{ $adjustment->createdBy->name }}</bdi></td>
                    <td>{{ $local($adjustment->created_at) }}</td>
                </tr>
            @empty
                <tr><td colspan="4">لا توجد قيود تصحيح.</td></tr>
            @endforelse
        </tbody>
    </table>

    @can('approve-cash-closing')
        <div class="grid">
            @unless($closing->isApproved())
                <div class="card">
                    <h3>اعتماد الإغلاق</h3>
                    @if($selfApprovalBlocked)
                        <p class="audit-note">هذا إغلاق صندوقك، ويوجد مدير فعّال آخر، فيجب أن يعتمده مدير آخر.</p>
                    @else
                        <form method="POST" action="{{ route('cash-closings.approve', $closing) }}"
                              onsubmit="return confirm('هل تريد اعتماد هذا الإغلاق؟ لا يمكن التراجع عن الاعتماد.');">
                            @csrf
                            <button class="btn-success" type="submit">اعتماد الإغلاق</button>
                        </form>
                    @endif
                </div>
            @endunless
            <div class="card">
                <h3>إضافة قيد تصحيح</h3>
                <p class="audit-note">يُضاف المبلغ (موجباً أو سالباً) إلى فرق الإغلاق، ولا يتغير الإغلاق نفسه.</p>
                <form method="POST" action="{{ route('cash-closings.adjustments.store', $closing) }}" class="plan-form"
                      onsubmit="return confirm('هل تريد إضافة قيد التصحيح؟ لا يمكن تعديله أو حذفه بعد إضافته.');">
                    @csrf
                    <label>المبلغ<input type="number" name="amount" step="0.01" required></label>
                    <label>السبب<textarea name="reason" dir="auto" required maxlength="500" rows="2"></textarea></label>
                    <button class="btn-warn" type="submit">إضافة القيد</button>
                </form>
            </div>
        </div>
    @endcan
</body>
</html>
