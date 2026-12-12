@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تفاصيل المشترك</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@use('App\Http\Controllers\ReportController')
@use('App\Models\Payment')
@use('App\Models\Subscription')
@use('App\Services\CashClosingService')
@use('App\Support\BusinessDay')
@use('App\Services\MemberProfileService')
@use('App\Support\Money')
@php
    // Times are stored in UTC and shown in the business time zone.
    $local = fn ($moment) => $moment === null ? null
        : BusinessDay::local($moment)->format('Y-m-d H:i');
    // A single stored decimal(10,2) amount, rounded to its cent (as elsewhere).
    $money = fn ($amount) => Money::display(CashClosingService::toCents((string) $amount));
    // A recorded name is isolated with <bdi> (Arabic or English data); the fallback is plain text.
    $actor = fn ($name) => $name === null ? 'غير مسجّل' : new \Illuminate\Support\HtmlString('<bdi>'.e($name).'</bdi>');
    $method = fn (?string $value) => $value === null ? 'غير مسجّل' : (ReportController::METHOD_LABELS[$value] ?? $value);
    $current = $summary['current'];
@endphp

    @include('cash-closing.partials.topbar', ['title' => 'تفاصيل المشترك'])

    <div style="margin-bottom: 18px;">
        <a class="btn-plain btn-link" href="{{ route('members.index') }}">العودة إلى البحث عن المشتركين</a>
    </div>

    @if($member->trashed())
        <div class="alert-warn">
            <span class="badge">محذوف</span>
            حُذف هذا المشترك في {{ $local($member->deleted_at) }}. الصفحة للقراءة فقط، وسجلاته المالية محفوظة كما هي.
        </div>
    @endif

    {{-- 1. Header --}}
    <div class="card" style="margin-bottom: 24px;">
        <h3>
            <bdi>{{ $member->name }}</bdi>
            <span class="badge" dir="ltr">{{ $member->membershipNumber() }}</span>
            @if($member->trashed())
                <span class="badge">محذوف</span>
            @endif
        </h3>
        <table style="margin-bottom: 0;">
            <tbody>
                <tr><th>رقم العضوية</th><td><bdi dir="ltr">{{ $member->membershipNumber() }}</bdi></td></tr>
                <tr><th>الجوال</th><td><bdi dir="ltr">{{ $member->phone }}</bdi></td></tr>
                @can('view-member-email')
                    <tr><th>البريد الإلكتروني</th><td><bdi dir="ltr">{{ $member->email ?? 'لا يوجد' }}</bdi></td></tr>
                @endcan
                <tr><th>الحالة</th><td><span class="{{ $member->isActive() ? 'text-success' : 'text-danger' }}">{{ $member->statusLabel() }}</span></td></tr>
                @if($member->trashed())
                    <tr><th>تاريخ الحذف</th><td>{{ $local($member->deleted_at) }}</td></tr>
                @endif
                <tr><th>تاريخ الإضافة</th><td>{{ $local($member->created_at) ?? 'غير مسجّل' }}</td></tr>
            </tbody>
        </table>
    </div>

    {{-- 2. Summary --}}
    <div class="stats" aria-label="ملخص المشترك">
        <div class="stat">
            <div class="label">الاشتراك الحالي</div>
            @if($current)
                <div class="value text"><bdi>{{ $current->plan?->name }}</bdi></div>
                <div class="hint">
                    {{ Subscription::STATUS_LABELS[$current->status] ?? $current->status }}
                    · من {{ $current->starts_at?->toDateString() }} إلى {{ $current->ends_at?->toDateString() }}
                    @if($summary['remaining_days'] !== null)
                        · المتبقي: {{ $summary['remaining_days'] }} يوم
                    @endif
                </div>
            @else
                <div class="value text">لا يوجد</div>
                <div class="hint">لا يوجد اشتراك نشط أو مجمّد أو بانتظار الدفع.</div>
            @endif
        </div>
        <div class="stat">
            <div class="label">المستحقات غير المسددة</div>
            <div class="value {{ $summary['unpaid_cents'] > 0 ? 'text-danger' : '' }}">{{ Money::display($summary['unpaid_cents']) }}</div>
            <div class="hint">
                {{ $summary['unpaid_count'] }} فاتورة غير مسددة
                @if($summary['unpaid_count'] > 0)
                    · تمنع إنشاء اشتراك جديد أو تجديد حتى تُسدَّد أو تُلغى.
                @endif
            </div>
        </div>
        <div class="stat">
            <div class="label">إجمالي المدفوع</div>
            <div class="value text-success">{{ Money::display($summary['paid_cents']) }}</div>
            <div class="hint">{{ $summary['paid_count'] }} فاتورة مدفوعة</div>
        </div>
        @if($summary['refunded_cents'] !== null)
            <div class="stat">
                <div class="label">إجمالي المسترد</div>
                <div class="value">{{ Money::display($summary['refunded_cents']) }}</div>
                <div class="hint">من الفواتير المدفوعة لهذا المشترك</div>
            </div>
        @endif
    </div>

    {{-- 3. Subscriptions --}}
    <h3 class="section-title">الاشتراكات</h3>
    <table>
        <thead>
            <tr>
                <th>الباقة</th>
                <th>الحالة</th>
                <th>تاريخ البداية</th>
                <th>تاريخ النهاية</th>
                <th>أيام التجميد</th>
                <th>أنشأه</th>
                <th>الإلغاء</th>
            </tr>
        </thead>
        <tbody>
            @forelse($subscriptions as $sub)
                <tr>
                    <td><bdi>{{ $sub->plan?->name }}</bdi></td>
                    <td>{{ Subscription::STATUS_LABELS[$sub->status] ?? $sub->status }}</td>
                    <td>{{ $sub->starts_at?->toDateString() }}</td>
                    <td>{{ $sub->ends_at?->toDateString() }}</td>
                    <td>{{ $sub->frozen_days_used }} من {{ $sub->plan?->max_freeze_days ?? 'غير محدد' }}</td>
                    <td>{{ $actor($sub->createdBy?->name) }}</td>
                    <td>
                        @if($sub->cancelled_at)
                            <div class="audit-note">في {{ $local($sub->cancelled_at) }} بواسطة {{ $actor($sub->cancelledBy?->name) }}<br>السبب: <bdi>{{ $sub->cancellation_reason }}</bdi></div>
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">لا توجد اشتراكات لهذا المشترك.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $subscriptions])

    {{-- 4 and 5. Invoices, payments and their refunds --}}
    <h3 class="section-title">الفواتير والمدفوعات والاستردادات</h3>
    <table>
        <thead>
            <tr>
                <th>الفاتورة</th>
                <th class="num">المبلغ</th>
                <th>المدة</th>
                <th>الحالة</th>
                <th>وسيلة الدفع</th>
                <th>الإصدار</th>
                <th>السداد</th>
                <th>الإلغاء والاستردادات</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $payment)
                <tr>
                    <td>
                        #{{ $payment->id }}
                        @if($payment->subscription?->plan)
                            <div class="audit-note"><bdi>{{ $payment->subscription->plan->name }}</bdi></div>
                        @endif
                        @if($payment->notes)
                            <div class="audit-note"><bdi>{{ $payment->notes }}</bdi></div>
                        @endif
                    </td>
                    <td class="num">{{ $money($payment->amount) }}</td>
                    {{-- The duration fixed on the invoice when it was issued, never the plan's current one. --}}
                    <td>{{ $payment->duration_days !== null ? $payment->duration_days.' يوم' : '-' }}</td>
                    <td>
                        <span class="{{ $payment->status === 'paid' ? 'text-success' : ($payment->status === 'unpaid' ? 'text-danger' : '') }}">
                            {{ Payment::STATUS_LABELS[$payment->status] ?? $payment->status }}
                        </span>
                    </td>
                    <td>{{ $payment->payment_method ? (ReportController::METHOD_LABELS[$payment->payment_method] ?? $payment->payment_method) : '-' }}</td>
                    <td>
                        {{ $local($payment->created_at) ?? 'غير مسجّل' }}
                        <div class="audit-note">أصدرها: {{ $actor($payment->createdBy?->name) }}</div>
                    </td>
                    <td>
                        @if($payment->paid_at)
                            {{ $local($payment->paid_at) }}
                            <div class="audit-note">سجّل السداد: {{ $actor($payment->paidBy?->name) }}</div>
                        @else
                            -
                        @endif
                        {{-- A paid invoice has a receipt, even an old one without a payment time. --}}
                        @if($payment->status === 'paid')
                            @can('view-payment-receipt')
                                <div class="audit-note"><a href="{{ route('receipts.payment', $payment) }}" target="_blank" rel="noopener">طباعة إيصال الدفع</a></div>
                            @endcan
                        @endif
                    </td>
                    <td>
                        @if($payment->cancelled_at)
                            <div class="audit-note">ملغاة في {{ $local($payment->cancelled_at) }} بواسطة {{ $actor($payment->cancelledBy?->name) }}<br>السبب: <bdi>{{ $payment->cancellation_reason }}</bdi></div>
                        @endif
                        @foreach($payment->refunds as $refund)
                            <div class="audit-note">
                                استرداد {{ $money($refund->amount) }} في {{ $local($refund->refunded_at) }} بواسطة {{ $actor($refund->refundedBy?->name) }}<br>
                                من صندوق: {{ $refund->refunded_from_user_id ? $actor($refund->refundedFrom?->name) : 'غير مسجّل' }}
                                · الوسيلة: {{ $method($refund->refund_method) }}<br>
                                السبب: <bdi>{{ $refund->reason }}</bdi>
                                @can('view-refund-receipt')
                                    <br><a href="{{ route('receipts.refund', $refund) }}" target="_blank" rel="noopener">طباعة إيصال الاسترداد</a>
                                @endcan
                            </div>
                        @endforeach
                        @if(! $payment->cancelled_at && $payment->refunds->isEmpty())
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">لا توجد فواتير لهذا المشترك.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $payments])

    {{-- 6. Timeline --}}
    <h3 class="section-title">سجل العمليات (الأحدث أولاً)</h3>
    <div class="note">
        يعرض فقط العمليات المسجّلة فعلاً: إنشاء الاشتراك، إصدار الفاتورة، السداد، إلغاء الفاتورة، إلغاء الاشتراك، والاسترداد.
        التعطيل والتفعيل والتعديل والتجميد لا يُحفظ لها سجل تاريخي، فلا تظهر هنا. «غير مسجّل» يعني أن المنفذ لم يُحفظ وقت العملية.
    </div>
    <table>
        <thead>
            <tr>
                <th>الوقت</th>
                <th>العملية</th>
                <th>التفاصيل</th>
                <th>المنفذ</th>
            </tr>
        </thead>
        <tbody>
            @forelse($timeline as $event)
                <tr>
                    <td>{{ $local($event->occurred_at) }}</td>
                    <td>{{ MemberProfileService::EVENT_LABELS[$event->event] ?? $event->event }}</td>
                    <td>
                        @if($event->payment_id)
                            فاتورة #{{ $event->payment_id }}
                        @endif
                        @if($event->plan_name)
                            <bdi>{{ $event->plan_name }}</bdi>
                        @endif
                        @if($event->amount !== null)
                            · {{ $money($event->amount) }}
                        @endif
                        @if($event->event === 'invoice_paid')
                            · {{ $event->method ? (ReportController::METHOD_LABELS[$event->method] ?? $event->method) : 'بدون طريقة دفع' }}
                        @endif
                        @if($event->event === 'refund')
                            · من صندوق: {{ $event->source_id ? $actor($event->source_name) : 'غير مسجّل' }}
                            · الوسيلة: {{ $method($event->method) }}
                        @endif
                        @if($event->reason)
                            <div class="audit-note">السبب: <bdi>{{ $event->reason }}</bdi></div>
                        @endif
                    </td>
                    <td>{{ $event->actor_id ? $actor($event->actor_name) : 'غير مسجّل' }}</td>
                </tr>
            @empty
                <tr><td colspan="4">لا توجد عمليات مسجّلة لهذا المشترك.</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $timeline])
</body>
</html>
