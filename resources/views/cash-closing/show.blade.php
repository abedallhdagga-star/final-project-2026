@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('cash_closing.show.title', ['date' => $closing->business_date->format('Y-m-d')]) }}</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
@php
    use App\Services\CashClosingService;
    use App\Support\BusinessDay;
    use App\Support\Money;
    $methodLabels = collect(['cash', 'card', 'transfer', 'unspecified'])->mapWithKeys(fn ($key) => [$key => __('cash_closing.methods.'.$key)])->all();
    $cents = fn ($amount) => CashClosingService::toCents((string) $amount);
    $m = fn ($amount) => Money::display($cents($amount));
    $local = fn ($moment) => BusinessDay::local($moment)->format('Y-m-d H:i');
    $adjustmentsCents = $closing->adjustments->sum(fn ($a) => $cents($a->amount));
    $adjusted = CashClosingService::adjustedDifferenceCents($closing, $adjustmentsCents);
@endphp

    @include('cash-closing.partials.topbar', ['title' => __('cash_closing.show.heading', ['date' => $closing->business_date->format('Y-m-d')])])

    <div class="note">
        {{ __('cash_closing.show.owner') }} <bdi>{{ $closing->user->name }}</bdi> · {{ __('cash_closing.show.closed_by') }} <bdi>{{ $closing->closedBy->name }}</bdi> {{ __('cash_closing.show.closed_at', ['date' => $local($closing->closed_at), 'zone' => BusinessDay::label()]) }}
        · {{ __('cash_closing.show.status', ['status' => __($closing->isApproved() ? 'cash_closing.status.approved' : 'cash_closing.status.submitted')]) }}
        @if($closing->isApproved()) · {{ __('cash_closing.show.approved_by') }} <bdi>{{ $closing->approvedBy?->name }}</bdi> {{ __('cash_closing.show.approved_at', ['date' => $local($closing->approved_at)]) }} @endif
        @if($closing->notes)<br>{{ __('cash_closing.show.notes') }} <bdi>{{ $closing->notes }}</bdi>@endif
    </div>

    <div class="stats">
        <div class="stat"><div class="label">{{ __('cash_closing.show.expected') }}</div><div class="value">{{ $m($closing->expected_cash) }}</div><div class="hint">{{ __('cash_closing.show.expected_hint') }}</div></div>
        <div class="stat"><div class="label">{{ __('cash_closing.show.counted') }}</div><div class="value">{{ $m($closing->counted_cash) }}</div></div>
        <div class="stat"><div class="label">{{ __('cash_closing.show.difference') }}</div><div class="value {{ $cents($closing->cash_difference) < 0 ? 'text-danger' : '' }}">{{ $m($closing->cash_difference) }}</div></div>
        @if($closing->adjustments->isNotEmpty())
            <div class="stat"><div class="label">{{ __('cash_closing.show.difference_adjusted') }}</div><div class="value {{ $adjusted < 0 ? 'text-danger' : '' }}">{{ Money::display($adjusted) }}</div></div>
        @endif
    </div>

    <h3 class="section-title">{{ __('cash_closing.show.by_method') }}</h3>
    <table>
        <thead><tr><th>{{ __('cash_closing.show.method') }}</th><th class="num">{{ __('cash_closing.show.received') }}</th><th class="num">{{ __('cash_closing.show.refunded') }}</th><th class="num">{{ __('cash_closing.show.net') }}</th></tr></thead>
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

    <h3 class="section-title">{{ $closing->late_count ? __('cash_closing.show.operations_late', ['payments' => $closing->payments_count, 'refunds' => $closing->refunds_count, 'late' => $closing->late_count]) : __('cash_closing.show.operations', ['payments' => $closing->payments_count, 'refunds' => $closing->refunds_count]) }}</h3>
    <table>
        <thead><tr><th>{{ __('cash_closing.show.type') }}</th><th>{{ __('cash_closing.show.member') }}</th><th>{{ __('cash_closing.show.method') }}</th><th class="num">{{ __('cash_closing.show.amount') }}</th><th>{{ __('cash_closing.show.time', ['zone' => BusinessDay::label()]) }}</th><th>{{ __('cash_closing.show.notes_column') }}</th></tr></thead>
        <tbody>
            @forelse($closing->items as $item)
                <tr>
                    <td>{{ $item->kind === 'payment' ? __('cash_closing.show.payment', ['id' => $item->payment_id]) : __('cash_closing.show.refund', ['id' => $item->refund_id]) }}</td>
                    <td><bdi>{{ $item->kind === 'payment' ? $item->payment?->member?->name : $item->refund?->payment?->member?->name }}</bdi></td>
                    <td>{{ $methodLabels[CashClosingService::methodKey($item->method)] }}</td>
                    <td class="num">{{ $item->kind === 'refund' ? '-' : '' }}{{ $m($item->amount) }}</td>
                    <td>{{ $local($item->occurred_at) }}</td>
                    <td>
                        @if($item->is_late)<span class="badge">{{ __('cash_closing.show.late') }}</span>@endif
                        @if($item->kind === 'refund')<div class="audit-note">{{ __('cash_closing.show.refunded_by') }} <bdi>{{ $item->refund?->refundedBy?->name }}</bdi></div>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6">{{ __('cash_closing.show.no_items') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3 class="section-title">{{ __('cash_closing.show.adjustments') }}</h3>
    <table>
        <thead><tr><th class="num">{{ __('cash_closing.show.amount') }}</th><th>{{ __('cash_closing.show.reason') }}</th><th>{{ __('cash_closing.show.added_by') }}</th><th>{{ __('cash_closing.show.time', ['zone' => BusinessDay::label()]) }}</th></tr></thead>
        <tbody>
            @forelse($closing->adjustments as $adjustment)
                <tr>
                    <td class="num">{{ $m($adjustment->amount) }}</td>
                    <td><bdi>{{ $adjustment->reason }}</bdi></td>
                    <td><bdi>{{ $adjustment->createdBy->name }}</bdi></td>
                    <td>{{ $local($adjustment->created_at) }}</td>
                </tr>
            @empty
                <tr><td colspan="4">{{ __('cash_closing.show.no_adjustments') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    @can('approve-cash-closing')
        <div class="grid">
            @unless($closing->isApproved())
                <div class="card">
                    <h3>{{ __('cash_closing.show.approve_title') }}</h3>
                    @if($selfApprovalBlocked)
                        <p class="audit-note">{{ __('cash_closing.show.self_approval_blocked') }}</p>
                    @else
                        <form method="POST" action="{{ route('cash-closings.approve', $closing) }}"
                              onsubmit="return confirm(@js(__('cash_closing.show.approve_confirm')));">
                            @csrf
                            <button class="btn-success" type="submit">{{ __('cash_closing.show.approve') }}</button>
                        </form>
                    @endif
                </div>
            @endunless
            <div class="card">
                <h3>{{ __('cash_closing.show.adjustment_title') }}</h3>
                <p class="audit-note">{{ __('cash_closing.show.adjustment_help') }}</p>
                <form method="POST" action="{{ route('cash-closings.adjustments.store', $closing) }}" class="plan-form"
                      onsubmit="return confirm(@js(__('cash_closing.show.adjustment_confirm')));">
                    @csrf
                    <label>{{ __('cash_closing.show.adjustment_amount') }}<input type="number" name="amount" step="0.01" required></label>
                    <label>{{ __('cash_closing.show.adjustment_reason') }}<textarea name="reason" dir="auto" required maxlength="500" rows="2"></textarea></label>
                    <button class="btn-warn" type="submit">{{ __('cash_closing.show.adjustment_submit') }}</button>
                </form>
            </div>
        </div>
    @endcan
</body>
</html>
