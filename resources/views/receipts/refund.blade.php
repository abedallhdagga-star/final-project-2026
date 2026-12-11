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
    $methodLabel = fn (?string $value) => $value ? (ReportController::METHOD_LABELS[$value] ?? $value) : null;
@endphp

@section('title', 'إيصال استرداد '.ReceiptNumber::refund($refund->id))
@section('kind', 'إيصال استرداد')
@section('number', ReceiptNumber::refund($refund->id))

@section('back')
    <a href="{{ route('members.show', $member) }}">صفحة المشترك</a>
    @if($payment->status === 'paid')
        <a href="{{ route('receipts.payment', ['payment' => $payment, 'format' => $format]) }}">إيصال الدفعة الأصلية</a>
    @endif
@endsection

@section('content')
    @if($discount_mismatch)
        <div class="notice">تنبيه: تعذّر عرض تفاصيل الخصم لهذه الدفعة. المبلغ المعروض هو المبلغ المسجّل في الفاتورة.</div>
    @endif
    <table>
        <tbody>
            <tr><th>الدفعة الأصلية</th><td><span class="ltr">{{ ReceiptNumber::payment($payment->id) }}</span></td></tr>
            <tr>
                <th>المشترك</th>
                <td>{{ $member->name }}@if($member->trashed()) <span class="badge">محذوف</span>@endif</td>
            </tr>
            <tr><th>رقم العضوية</th><td><span class="ltr">{{ $member->membershipNumber() }}</span></td></tr>
            <tr><th>البيان الأصلي</th><td>{{ filled($payment->notes) ? $payment->notes : '-' }}</td></tr>
            @if($discount)
                {{-- From the payment's own snapshot, as it was when issued (phase 11-3). --}}
                <tr><th>السعر الأصلي</th><td><span class="ltr">{{ $money($discount['list_cents']) }}</span> {{ Currency::label() }}</td></tr>
                <tr><th>الخصم</th><td>{{ $discount['name'] }} (<span class="ltr">{{ $discount['value_label'] }}</span>)</td></tr>
                <tr><th>قيمة الخصم</th><td><span class="ltr">{{ $money($discount['discount_cents']) }}</span> {{ Currency::label() }}</td></tr>
                <tr>
                    <th>صافي المبلغ المدفوع</th>
                    <td><span class="ltr">{{ $money($payment_cents) }}</span> {{ Currency::label() }}</td>
                </tr>
            @else
            <tr>
                <th>مبلغ الدفعة الأصلية</th>
                <td><span class="ltr">{{ $money($payment_cents) }}</span> {{ Currency::label() }}</td>
            </tr>
            @endif
            <tr><th>طريقة الدفع الأصلية</th><td>{{ $methodLabel($payment->payment_method) ?? $notRecorded }}</td></tr>
            <tr>
                <th>وقت سداد الدفعة</th>
                <td>
                    @if($payment->paid_at)
                        <span class="ltr">{{ BusinessDay::local($payment->paid_at)->format('Y-m-d H:i') }}</span>
                    @else
                        {{ $notRecorded }}
                    @endif
                </td>
            </tr>
            <tr class="amount">
                <th>مبلغ هذا الاسترداد</th>
                <td><span class="ltr">{{ $money($amount_cents) }}</span> {{ Currency::label() }}</td>
            </tr>
            <tr><th>نوع الاسترداد</th><td>{{ $is_full ? 'كامل' : 'جزئي' }}</td></tr>
            <tr>
                <th>إجمالي المسترد حتى هذا الاسترداد</th>
                <td><span class="ltr">{{ $money($refunded_until_cents) }}</span> {{ Currency::label() }}</td>
            </tr>
            <tr>
                <th>المتبقي من الدفعة بعده</th>
                <td><span class="ltr">{{ $money($remaining_after_cents) }}</span> {{ Currency::label() }}</td>
            </tr>
            {{-- Old refunds have no method or drawer: shown as not recorded, never the payment's method. --}}
            <tr><th>وسيلة الاسترداد</th><td>{{ $methodLabel($refund->refund_method) ?? $notRecorded.' (استرداد قديم)' }}</td></tr>
            <tr><th>من صندوق</th><td>{{ $refund->refunded_from_user_id ? ($refund->refundedFrom?->name ?? $notRecorded) : $notRecorded.' (استرداد قديم)' }}</td></tr>
            <tr><th>سجّل الاسترداد</th><td>{{ $refund->refundedBy?->name ?? $notRecorded }}</td></tr>
            <tr><th>وقت الاسترداد</th><td><span class="ltr">{{ BusinessDay::local($refund->refunded_at)->format('Y-m-d H:i') }}</span></td></tr>
            <tr><th>سبب الاسترداد</th><td>{{ $refund->reason }}</td></tr>
        </tbody>
    </table>
@endsection
