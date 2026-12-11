@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تنبيهات الاشتراكات</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    use App\Models\Member;
    use App\Support\BusinessDay;

    $today = BusinessDay::today();
    // Days left counting today and the end date, like the member page
    // (MemberProfileService::remainingDays): ends today = 1.
    $daysLeft = fn ($sub) => (int) $today->diffInDays($sub->ends_at->copy()->startOfDay()) + 1;
    // Days since it ended: it expired on the day after ends_at.
    $daysSince = fn ($sub) => (int) $sub->ends_at->copy()->startOfDay()->diffInDays($today);
@endphp

    @include('cash-closing.partials.topbar', ['title' => 'تنبيهات الاشتراكات'])

    @if($filterErrors !== [])
        <div class="alert-error" role="alert">
            @foreach($filterErrors as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="note">
        الأيام محسوبة بتوقيت {{ BusinessDay::label() }} ({{ BusinessDay::timezone() }})، واليوم {{ $today->format('Y-m-d') }}.
        المشترك يحتفظ بالدخول طوال يوم انتهاء اشتراكه. هذه الصفحة للعرض فقط؛ التجديد يتم من لوحة التحكم.
    </div>

    <h3 class="section-title">اشتراكات تنتهي خلال {{ $days }} أيام</h3>
    <div class="card" style="margin-bottom: 18px;">
        <form method="GET" action="{{ route('subscription-alerts.index') }}" class="filters">
            <div>
                <label for="days">المدة</label>
                <select id="days" name="days">
                    @foreach($dayOptions as $option)
                        <option value="{{ $option }}" @selected($days === $option)>{{ $option }} أيام</option>
                    @endforeach
                </select>
            </div>
            <div>
                <button type="submit">عرض</button>
            </div>
        </form>
    </div>

    @if($endingSoon !== null)
        <table aria-label="اشتراكات تنتهي قريباً">
            <thead>
                <tr>
                    <th>رقم العضوية</th>
                    <th>المشترك</th>
                    <th>الجوال</th>
                    <th>الباقة</th>
                    <th>تاريخ الانتهاء</th>
                    <th>المتبقي</th>
                    <th>ملاحظات</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($endingSoon as $sub)
                    @php $left = $daysLeft($sub); @endphp
                    <tr>
                        <td dir="ltr" style="text-align: right;">{{ Member::formatMembershipNumber((int) $sub->member_id) }}</td>
                        <td>{{ $sub->member_name }}</td>
                        <td dir="ltr" style="text-align: right;">{{ $sub->member_phone }}</td>
                        <td>{{ $sub->plan?->name }}</td>
                        <td>{{ $sub->ends_at->format('Y-m-d') }}</td>
                        <td>{{ $left === 1 ? 'ينتهي اليوم' : $left.' أيام' }}</td>
                        <td>
                            @if($sub->member_status === Member::STATUS_INACTIVE)<span class="badge">معطّل</span>@endif
                            @if((int) $sub->later_count > 0)<span class="badge">لديه اشتراك لاحق</span>@endif
                            @if((int) $sub->pending_count > 0)<span class="badge">لديه اشتراك بانتظار الدفع</span>@endif
                            @if((int) $sub->unpaid_invoice_count > 0)<span class="badge">تجديد بانتظار الدفع</span>@endif
                        </td>
                        <td><a href="{{ route('members.show', $sub->member_id) }}">تفاصيل المشترك</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8">لا توجد اشتراكات تنتهي خلال {{ $days }} أيام.</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('partials.pagination', ['paginator' => $endingSoon])
    @endif

    <h3 class="section-title">اشتراكات انتهت خلال آخر {{ \App\Services\SubscriptionAlertService::ENDED_WINDOW_DAYS }} يوماً ولم تُجدَّد</h3>
    <div class="audit-note" style="margin-bottom: 10px;">
        يظهر آخر اشتراك منتهٍ لكل مشترك ليس لديه اشتراك ساري أو مجمّد. فاتورة التجديد غير المسددة أو الاشتراك بانتظار الدفع لا يُعدّان تجديداً.
    </div>

    @if($endedNotRenewed !== null)
        <table aria-label="اشتراكات انتهت ولم تجدد">
            <thead>
                <tr>
                    <th>رقم العضوية</th>
                    <th>المشترك</th>
                    <th>الجوال</th>
                    <th>الباقة</th>
                    <th>تاريخ الانتهاء</th>
                    <th>منذ</th>
                    <th>ملاحظات</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($endedNotRenewed as $sub)
                    <tr>
                        <td dir="ltr" style="text-align: right;">{{ Member::formatMembershipNumber((int) $sub->member_id) }}</td>
                        <td>{{ $sub->member_name }}</td>
                        <td dir="ltr" style="text-align: right;">{{ $sub->member_phone }}</td>
                        <td>{{ $sub->plan?->name }}</td>
                        <td>{{ $sub->ends_at->format('Y-m-d') }}</td>
                        <td>{{ $daysSince($sub) }} يوم</td>
                        <td>
                            @if($sub->status === 'active')<span class="badge">بانتظار التحديث التلقائي</span>@endif
                            @if($sub->member_status === Member::STATUS_INACTIVE)<span class="badge">معطّل</span>@endif
                            @if((int) $sub->pending_count > 0)<span class="badge">لديه اشتراك بانتظار الدفع</span>@endif
                            @if((int) $sub->unpaid_invoice_count > 0)<span class="badge">تجديد بانتظار الدفع</span>@endif
                        </td>
                        <td><a href="{{ route('members.show', $sub->member_id) }}">تفاصيل المشترك</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8">لا توجد اشتراكات انتهت خلال آخر {{ \App\Services\SubscriptionAlertService::ENDED_WINDOW_DAYS }} يوماً دون تجديد.</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('partials.pagination', ['paginator' => $endedNotRenewed])
    @endif
</body>
</html>
