@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('alerts.title') }}</title>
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

    @include('cash-closing.partials.topbar', ['title' => __('alerts.title')])

    @if($filterErrors !== [])
        <div class="alert-error" role="alert">
            @foreach($filterErrors as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="note">
        {{ __('alerts.note_days', ['zone' => BusinessDay::label(), 'timezone' => BusinessDay::timezone(), 'today' => $today->format('Y-m-d')]) }}
        {{ __('alerts.note_access') }}
    </div>

    <h3 class="section-title">{{ __('alerts.ending_title', ['days' => $days]) }}</h3>
    <div class="card" style="margin-bottom: 18px;">
        <form method="GET" action="{{ route('subscription-alerts.index') }}" class="filters">
            <div>
                <label for="days">{{ __('alerts.period') }}</label>
                <select id="days" name="days">
                    @foreach($dayOptions as $option)
                        <option value="{{ $option }}" @selected($days === $option)>{{ __('alerts.days_option', ['days' => $option]) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <button type="submit">{{ __('alerts.show') }}</button>
            </div>
        </form>
    </div>

    @if($endingSoon !== null)
        <table aria-label="{{ __('alerts.ending_label') }}">
            <thead>
                <tr>
                    <th>{{ __('alerts.columns.number') }}</th>
                    <th>{{ __('alerts.columns.member') }}</th>
                    <th>{{ __('alerts.columns.phone') }}</th>
                    <th>{{ __('alerts.columns.plan') }}</th>
                    <th>{{ __('alerts.columns.ends_at') }}</th>
                    <th>{{ __('alerts.columns.remaining') }}</th>
                    <th>{{ __('alerts.columns.notes') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($endingSoon as $sub)
                    @php $left = $daysLeft($sub); @endphp
                    <tr>
                        <td><bdi dir="ltr">{{ Member::formatMembershipNumber((int) $sub->member_id) }}</bdi></td>
                        <td><bdi>{{ $sub->member_name }}</bdi></td>
                        <td><bdi dir="ltr">{{ $sub->member_phone }}</bdi></td>
                        <td><bdi>{{ $sub->plan?->name }}</bdi></td>
                        <td>{{ $sub->ends_at->format('Y-m-d') }}</td>
                        <td>{{ $left === 1 ? __('alerts.ends_today') : __('alerts.days_left', ['days' => $left]) }}</td>
                        <td>
                            @if($sub->member_status === Member::STATUS_INACTIVE)<span class="badge">{{ __('alerts.badges.inactive') }}</span>@endif
                            @if((int) $sub->later_count > 0)<span class="badge">{{ __('alerts.badges.later') }}</span>@endif
                            @if((int) $sub->pending_count > 0)<span class="badge">{{ __('alerts.badges.pending') }}</span>@endif
                            @if((int) $sub->unpaid_invoice_count > 0)<span class="badge">{{ __('alerts.badges.unpaid_renewal') }}</span>@endif
                        </td>
                        <td><a href="{{ route('members.show', $sub->member_id) }}">{{ __('alerts.member_details') }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8">{{ __('alerts.ending_empty', ['days' => $days]) }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('partials.pagination', ['paginator' => $endingSoon])
    @endif

    <h3 class="section-title">{{ __('alerts.ended_title', ['days' => \App\Services\SubscriptionAlertService::ENDED_WINDOW_DAYS]) }}</h3>
    <div class="audit-note" style="margin-bottom: 10px;">
        {{ __('alerts.ended_note') }}
    </div>

    @if($endedNotRenewed !== null)
        <table aria-label="{{ __('alerts.ended_label') }}">
            <thead>
                <tr>
                    <th>{{ __('alerts.columns.number') }}</th>
                    <th>{{ __('alerts.columns.member') }}</th>
                    <th>{{ __('alerts.columns.phone') }}</th>
                    <th>{{ __('alerts.columns.plan') }}</th>
                    <th>{{ __('alerts.columns.ends_at') }}</th>
                    <th>{{ __('alerts.columns.since') }}</th>
                    <th>{{ __('alerts.columns.notes') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($endedNotRenewed as $sub)
                    <tr>
                        <td><bdi dir="ltr">{{ Member::formatMembershipNumber((int) $sub->member_id) }}</bdi></td>
                        <td><bdi>{{ $sub->member_name }}</bdi></td>
                        <td><bdi dir="ltr">{{ $sub->member_phone }}</bdi></td>
                        <td><bdi>{{ $sub->plan?->name }}</bdi></td>
                        <td>{{ $sub->ends_at->format('Y-m-d') }}</td>
                        <td>{{ trans_choice('alerts.days_since', $daysSince($sub), ['days' => $daysSince($sub)]) }}</td>
                        <td>
                            @if($sub->status === 'active')<span class="badge">{{ __('alerts.badges.awaiting_expiry') }}</span>@endif
                            @if($sub->member_status === Member::STATUS_INACTIVE)<span class="badge">{{ __('alerts.badges.inactive') }}</span>@endif
                            @if((int) $sub->pending_count > 0)<span class="badge">{{ __('alerts.badges.pending') }}</span>@endif
                            @if((int) $sub->unpaid_invoice_count > 0)<span class="badge">{{ __('alerts.badges.unpaid_renewal') }}</span>@endif
                        </td>
                        <td><a href="{{ route('members.show', $sub->member_id) }}">{{ __('alerts.member_details') }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8">{{ __('alerts.ended_empty', ['days' => \App\Services\SubscriptionAlertService::ENDED_WINDOW_DAYS]) }}</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('partials.pagination', ['paginator' => $endedNotRenewed])
    @endif
</body>
</html>
