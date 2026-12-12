@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('cash_closing.index.title') }}</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    $statusLabels = ['submitted' => __('cash_closing.status.submitted'), 'approved' => __('cash_closing.status.approved')];
    $m = fn ($amount) => \App\Support\Money::display(\App\Services\CashClosingService::toCents((string) $amount));
@endphp

    @include('cash-closing.partials.topbar', ['title' => __('cash_closing.index.title')])

    @if(! $configured)
        <div class="alert-warn">{{ __('cash_closing.index.not_configured') }}</div>
    @else
        <div class="note">{{ __('cash_closing.index.start_date', ['date' => $startDate]) }}</div>
    @endif

    <h3 class="section-title">{{ __('cash_closing.index.drawers') }}</h3>
    <table>
        <thead>
            <tr><th>{{ __('cash_closing.index.staff') }}</th><th>{{ __('cash_closing.index.status') }}</th><th class="num">{{ __('cash_closing.index.open_count') }}</th><th>{{ __('cash_closing.index.last_closed') }}</th><th>{{ __('cash_closing.index.close_for') }}</th></tr>
        </thead>
        <tbody>
            @foreach($staff as $row)
                <tr class="{{ $row['user']->is_active ? '' : 'row-muted' }}">
                    <td><bdi>{{ $row['user']->name }}</bdi> <span class="badge">{{ $row['user']->roleLabel() }}</span></td>
                    <td>{{ __($row['user']->is_active ? 'cash_closing.index.active' : 'cash_closing.index.inactive') }}</td>
                    <td class="num">{{ $row['open_count'] }}</td>
                    <td>{{ $row['last_closed'] ?? __('cash_closing.none') }}</td>
                    <td>
                        @if($configured)
                            @can('close-cash-for-others')
                            <details class="row-edit">
                                <summary>{{ __('cash_closing.index.close') }}</summary>
                                @include('cash-closing.partials.close-form', [
                                    'action' => route('cash-closings.store-for', $row['user']),
                                    'date' => $row['next_date'],
                                    'button' => __('cash_closing.index.close_button_for', ['name' => $row['user']->name]),
                                ])
                            </details>
                            @endcan
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h3 class="section-title">{{ __('cash_closing.index.closings') }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ __('cash_closing.columns.business_date') }}</th><th>{{ __('cash_closing.index.owner') }}</th><th>{{ __('cash_closing.index.closed_by') }}</th>
                <th class="num">{{ __('cash_closing.columns.expected') }}</th><th class="num">{{ __('cash_closing.columns.counted') }}</th><th class="num">{{ __('cash_closing.index.difference_adjusted') }}</th>
                <th>{{ __('cash_closing.columns.status') }}</th><th></th>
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
                    <td><a href="{{ route('cash-closings.show', $closing) }}">{{ __('cash_closing.details') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="8">{{ __('cash_closing.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $closings])
</body>
</html>
