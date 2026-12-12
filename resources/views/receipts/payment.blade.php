@extends('receipts.layout')
@use('App\Http\Controllers\ReportController')
@use('App\Support\BusinessDay')
@use('App\Support\Currency')
@use('App\Support\Money')
@use('App\Support\ReceiptNumber')
@php
    $member = $payment->member;
    $notRecorded = 'غير مسجّل';
    $money = fn (int $cents) => Money::display($cents);
@endphp

@section('title', 'إيصال دفع '.ReceiptNumber::payment($payment->id))
@section('kind', 'إيصال دفع')
@section('number', ReceiptNumber::payment($payment->id))

@section('back')
    <a href="{{ route('members.show', $member) }}">صفحة المشترك</a>
@endsection

@section('content')
    @if($payment->paid_at === null)
        <div class="notice">تنبيه: سجل قديم ناقص، وقت السداد غير محفوظ.</div>
    @endif
    @if($discount_mismatch)
        <div class="notice">تنبيه: تعذّر عرض تفاصيل الخصم لهذه الفاتورة. المبلغ المعروض هو المبلغ المسجّل في الفاتورة.</div>
    @endif

    <table>
        <tbody>
            <tr>
                <th>المشترك</th>
                <td><bdi>{{ $member->name }}</bdi>@if($member->trashed()) <span class="badge">محذوف</span>@endif</td>
            </tr>
            <tr><th>رقم العضوية</th><td><span class="ltr">{{ $member->membershipNumber() }}</span></td></tr>
            {{-- The description saved when the invoice was issued, never the plan's current name. --}}
            <tr><th>البيان</th><td><bdi>{{ filled($payment->notes) ? $payment->notes : '-' }}</bdi></td></tr>
            <tr><th>المدة</th><td>{{ $payment->duration_days !== null ? $payment->duration_days.' يوم' : '-' }}</td></tr>
            @if($discount)
                {{-- From the invoice's own snapshot, as it was when issued (phase 11-3). --}}
                <tr><th>السعر الأصلي</th><td><span class="ltr">{{ $money($discount['list_cents']) }}</span> {{ Currency::label() }}</td></tr>
                <tr><th>الخصم</th><td><bdi>{{ $discount['name'] }}</bdi> (<span class="ltr">{{ $discount['value_label'] }}</span>)</td></tr>
                <tr><th>قيمة الخصم</th><td><span class="ltr">{{ $money($discount['discount_cents']) }}</span> {{ Currency::label() }}</td></tr>
                <tr class="amount">
                    <th>الصافي المستحق والمدفوع</th>
                    <td><span class="ltr">{{ $money($amount_cents) }}</span> {{ Currency::label() }}</td>
                </tr>
            @else
            <tr class="amount">
                <th>المبلغ المدفوع</th>
                <td><span class="ltr">{{ $money($amount_cents) }}</span> {{ Currency::label() }}</td>
            </tr>
            @endif
            <tr>
                <th>طريقة الدفع</th>
                <td>{{ $payment->payment_method ? (ReportController::METHOD_LABELS[$payment->payment_method] ?? $payment->payment_method) : $notRecorded }}</td>
            </tr>
            <tr>
                <th>وقت السداد</th>
                <td>
                    @if($payment->paid_at)
                        <span class="ltr">{{ BusinessDay::local($payment->paid_at)->format('Y-m-d H:i') }}</span>
                    @else
                        {{ $notRecorded }}
                    @endif
                </td>
            </tr>
            <tr><th>سجّل السداد</th><td>@if($payment->paidBy)<bdi>{{ $payment->paidBy->name }}</bdi>@else{{ $notRecorded }}@endif</td></tr>
        </tbody>
    </table>

    @if($refund_numbers !== [])
        <div class="notice">
            تنبيه: أُجري على هذه الدفعة استرداد. إيصالات الاسترداد:
            @foreach($refund_numbers as $id)
                <span class="ltr">{{ ReceiptNumber::refund($id) }}</span>@if(! $loop->last)، @endif
            @endforeach
            @if($showRefundTotals)
                <br>إجمالي المسترد: <span class="ltr">{{ $money($refunded_cents) }}</span> {{ Currency::label() }}
                · المتبقي: <span class="ltr">{{ $money($remaining_cents) }}</span> {{ Currency::label() }}
            @endif
        </div>
    @endif
@endsection
