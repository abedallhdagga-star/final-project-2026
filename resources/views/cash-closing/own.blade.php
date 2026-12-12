@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('cash_closing.own.title') }}</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    $methodLabels = collect(['cash', 'card', 'transfer', 'unspecified'])->mapWithKeys(fn ($key) => [$key => __('cash_closing.methods.'.$key)])->all();
    $statusLabels = ['submitted' => __('cash_closing.status.submitted'), 'approved' => __('cash_closing.status.approved')];
    $m = fn ($amount) => \App\Support\Money::display(\App\Services\CashClosingService::toCents((string) $amount));
@endphp

    @include('cash-closing.partials.topbar', ['title' => __('cash_closing.own.title')])

    @if(! $drawer['configured'])
        <div class="alert-warn">{{ __('cash_closing.own.not_configured') }}</div>
    @else
        <div class="grid">
            <div class="card">
                <h3>{{ __('cash_closing.own.open_operations') }}</h3>
                <p class="audit-note">{{ __('cash_closing.own.counts_only') }}</p>
                <table>
                    <thead><tr><th>{{ __('cash_closing.own.method') }}</th><th class="num">{{ __('cash_closing.own.payments_received') }}</th><th class="num">{{ __('cash_closing.own.refunds_from_drawer') }}</th></tr></thead>
                    <tbody>
                        @foreach($methodLabels as $key => $label)
                            @continue($key === 'unspecified' && $drawer['payments'][$key] + $drawer['refunds'][$key] === 0)
                            <tr><td>{{ $label }}</td><td class="num">{{ $drawer['payments'][$key] }}</td><td class="num">{{ $drawer['refunds'][$key] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="audit-note">
                    {{ __('cash_closing.own.last_closed', ['date' => $drawer['last_closed'] ?? __('cash_closing.none')]) }} · {{ __('cash_closing.own.start_date', ['date' => $drawer['start_date']]) }}
                </div>
            </div>
            <div class="card">
                <h3>{{ __('cash_closing.own.close_title') }}</h3>
                <p class="audit-note">{{ __('cash_closing.own.close_help') }}</p>
                @include('cash-closing.partials.close-form', [
                    'action' => route('cash-closing.store'),
                    'date' => $drawer['next_date'],
                    'button' => __('cash_closing.own.close_button'),
                ])
            </div>
        </div>
    @endif

    <h3 class="section-title">{{ __('cash_closing.own.history') }}</h3>
    <table>
        <thead>
            <tr><th>{{ __('cash_closing.columns.business_date') }}</th><th class="num">{{ __('cash_closing.columns.expected') }}</th><th class="num">{{ __('cash_closing.columns.counted') }}</th><th class="num">{{ __('cash_closing.columns.difference') }}</th><th>{{ __('cash_closing.columns.status') }}</th><th></th></tr>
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
                    <td><a href="{{ route('cash-closings.show', $closing) }}">{{ __('cash_closing.details') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="6">{{ __('cash_closing.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $history])
</body>
</html>
