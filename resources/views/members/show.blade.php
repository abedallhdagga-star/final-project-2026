@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('members.show.title') }}</title>
    <meta name="color-scheme" content="light">
    @include('cash-closing.partials.styles')
</head>
<body>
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
    $notRecorded = __('members.not_recorded');
    $actor = fn ($name) => $name === null ? $notRecorded : new \Illuminate\Support\HtmlString('<bdi>'.e($name).'</bdi>');
    $method = fn (?string $value) => $value === null ? $notRecorded : Payment::methodLabel($value);
    // A translated line whose values may hold an actor's <bdi>: every value
    // is escaped here (or is already safe HTML), the line itself comes from lang/.
    $line = fn (string $key, array $values) => new \Illuminate\Support\HtmlString(__($key, array_map(
        fn ($value) => $value instanceof \Illuminate\Contracts\Support\Htmlable ? $value->toHtml() : e((string) $value),
        $values
    )));
    $current = $summary['current'];
@endphp

    @include('cash-closing.partials.topbar', ['title' => __('members.show.title')])

    <div style="margin-bottom: 18px;">
        <a class="btn-plain btn-link" href="{{ route('members.index') }}">{{ __('members.show.back') }}</a>
    </div>

    @if($member->trashed())
        <div class="alert-warn">
            <span class="badge">{{ __('members.deleted_badge') }}</span>
            {{ __('members.show.deleted_notice', ['date' => $local($member->deleted_at)]) }}
        </div>
    @endif

    {{-- 1. Header --}}
    <div class="card" style="margin-bottom: 24px;">
        <h3>
            <bdi>{{ $member->name }}</bdi>
            <span class="badge" dir="ltr">{{ $member->membershipNumber() }}</span>
            @if($member->trashed())
                <span class="badge">{{ __('members.deleted_badge') }}</span>
            @endif
        </h3>
        <table style="margin-bottom: 0;">
            <tbody>
                <tr><th>{{ __('members.show.number') }}</th><td><bdi dir="ltr">{{ $member->membershipNumber() }}</bdi></td></tr>
                <tr><th>{{ __('members.show.phone') }}</th><td><bdi dir="ltr">{{ $member->phone }}</bdi></td></tr>
                @can('view-member-email')
                    <tr><th>{{ __('members.show.email') }}</th><td><bdi dir="ltr">{{ $member->email ?? __('members.show.no_email') }}</bdi></td></tr>
                @endcan
                <tr><th>{{ __('members.show.status') }}</th><td><span class="{{ $member->isActive() ? 'text-success' : 'text-danger' }}">{{ $member->statusLabel() }}</span></td></tr>
                @if($member->trashed())
                    <tr><th>{{ __('members.show.deleted_at') }}</th><td>{{ $local($member->deleted_at) }}</td></tr>
                @endif
                <tr><th>{{ __('members.show.created_at') }}</th><td>{{ $local($member->created_at) ?? $notRecorded }}</td></tr>
            </tbody>
        </table>
    </div>

    {{-- 2. Summary --}}
    <div class="stats" aria-label="{{ __('members.show.summary') }}">
        <div class="stat">
            <div class="label">{{ __('members.show.current') }}</div>
            @if($current)
                <div class="value text"><bdi>{{ $current->plan?->name }}</bdi></div>
                <div class="hint">
                    {{ Subscription::statusLabel($current->status) }}
                    · {{ __('members.show.current_period', ['from' => $current->starts_at?->toDateString(), 'to' => $current->ends_at?->toDateString()]) }}
                    @if($summary['remaining_days'] !== null)
                        · {{ trans_choice('members.show.remaining', $summary['remaining_days'], ['days' => $summary['remaining_days']]) }}
                    @endif
                </div>
            @else
                <div class="value text">{{ __('members.show.none') }}</div>
                <div class="hint">{{ __('members.show.no_current') }}</div>
            @endif
        </div>
        <div class="stat">
            <div class="label">{{ __('members.show.unpaid') }}</div>
            <div class="value {{ $summary['unpaid_cents'] > 0 ? 'text-danger' : '' }}">{{ Money::display($summary['unpaid_cents']) }}</div>
            <div class="hint">
                {{ __('members.show.unpaid_count', ['count' => $summary['unpaid_count']]) }}
                @if($summary['unpaid_count'] > 0)
                    · {{ __('members.show.unpaid_blocks') }}
                @endif
            </div>
        </div>
        <div class="stat">
            <div class="label">{{ __('members.show.paid') }}</div>
            <div class="value text-success">{{ Money::display($summary['paid_cents']) }}</div>
            <div class="hint">{{ __('members.show.paid_count', ['count' => $summary['paid_count']]) }}</div>
        </div>
        @if($summary['refunded_cents'] !== null)
            <div class="stat">
                <div class="label">{{ __('members.show.refunded') }}</div>
                <div class="value">{{ Money::display($summary['refunded_cents']) }}</div>
                <div class="hint">{{ __('members.show.refunded_hint') }}</div>
            </div>
        @endif
    </div>

    {{-- 3. Subscriptions --}}
    <h3 class="section-title">{{ __('members.show.subscriptions') }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ __('members.show.subscription_columns.plan') }}</th>
                <th>{{ __('members.show.subscription_columns.status') }}</th>
                <th>{{ __('members.show.subscription_columns.starts_at') }}</th>
                <th>{{ __('members.show.subscription_columns.ends_at') }}</th>
                <th>{{ __('members.show.subscription_columns.frozen_days') }}</th>
                <th>{{ __('members.show.subscription_columns.created_by') }}</th>
                <th>{{ __('members.show.subscription_columns.cancellation') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($subscriptions as $sub)
                <tr>
                    <td><bdi>{{ $sub->plan?->name }}</bdi></td>
                    <td>{{ Subscription::statusLabel($sub->status) }}</td>
                    <td>{{ $sub->starts_at?->toDateString() }}</td>
                    <td>{{ $sub->ends_at?->toDateString() }}</td>
                    <td>{{ __('members.show.frozen_days', ['used' => $sub->frozen_days_used, 'max' => $sub->plan?->max_freeze_days ?? __('members.show.not_set')]) }}</td>
                    <td>{{ $actor($sub->createdBy?->name) }}</td>
                    <td>
                        @if($sub->cancelled_at)
                            <div class="audit-note">{{ $line('members.show.cancelled_on', ['date' => $local($sub->cancelled_at), 'actor' => $actor($sub->cancelledBy?->name)]) }}<br>{{ __('members.show.reason') }} <bdi>{{ $sub->cancellation_reason }}</bdi></div>
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">{{ __('members.show.no_subscriptions') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $subscriptions])

    {{-- 4 and 5. Invoices, payments and their refunds --}}
    <h3 class="section-title">{{ __('members.show.invoices') }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ __('members.show.invoice_columns.invoice') }}</th>
                <th class="num">{{ __('members.show.invoice_columns.amount') }}</th>
                <th>{{ __('members.show.invoice_columns.duration') }}</th>
                <th>{{ __('members.show.invoice_columns.status') }}</th>
                <th>{{ __('members.show.invoice_columns.method') }}</th>
                <th>{{ __('members.show.invoice_columns.issued') }}</th>
                <th>{{ __('members.show.invoice_columns.paid') }}</th>
                <th>{{ __('members.show.invoice_columns.cancellation_refunds') }}</th>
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
                    <td>{{ $payment->duration_days !== null ? trans_choice('members.show.days', $payment->duration_days, ['days' => $payment->duration_days]) : '-' }}</td>
                    <td>
                        <span class="{{ $payment->status === 'paid' ? 'text-success' : ($payment->status === 'unpaid' ? 'text-danger' : '') }}">
                            {{ Payment::statusLabel($payment->status) }}
                        </span>
                    </td>
                    <td>{{ $payment->payment_method ? Payment::methodLabel($payment->payment_method) : '-' }}</td>
                    <td>
                        {{ $local($payment->created_at) ?? $notRecorded }}
                        <div class="audit-note">{{ $line('members.show.issued_by', ['actor' => $actor($payment->createdBy?->name)]) }}</div>
                    </td>
                    <td>
                        @if($payment->paid_at)
                            {{ $local($payment->paid_at) }}
                            <div class="audit-note">{{ $line('members.show.paid_by', ['actor' => $actor($payment->paidBy?->name)]) }}</div>
                        @else
                            -
                        @endif
                        {{-- A paid invoice has a receipt, even an old one without a payment time. --}}
                        @if($payment->status === 'paid')
                            @can('view-payment-receipt')
                                <div class="audit-note"><a href="{{ route('receipts.payment', $payment) }}" target="_blank" rel="noopener">{{ __('payments.table.payment_receipt') }}</a></div>
                            @endcan
                        @endif
                    </td>
                    <td>
                        @if($payment->cancelled_at)
                            <div class="audit-note">{{ $line('members.show.invoice_cancelled', ['date' => $local($payment->cancelled_at), 'actor' => $actor($payment->cancelledBy?->name)]) }}<br>{{ __('members.show.reason') }} <bdi>{{ $payment->cancellation_reason }}</bdi></div>
                        @endif
                        @foreach($payment->refunds as $refund)
                            <div class="audit-note">
                                {{ $line('members.show.refund', ['amount' => $money($refund->amount), 'date' => $local($refund->refunded_at), 'actor' => $actor($refund->refundedBy?->name)]) }}<br>
                                {{ $line('members.show.refund_from', ['actor' => $refund->refunded_from_user_id ? $actor($refund->refundedFrom?->name) : $notRecorded]) }}
                                {{ __('members.show.refund_method', ['method' => $method($refund->refund_method)]) }}<br>
                                {{ __('members.show.reason') }} <bdi>{{ $refund->reason }}</bdi>
                                @can('view-refund-receipt')
                                    <br><a href="{{ route('receipts.refund', $refund) }}" target="_blank" rel="noopener">{{ __('payments.table.refund_receipt') }}</a>
                                @endcan
                            </div>
                        @endforeach
                        @if(! $payment->cancelled_at && $payment->refunds->isEmpty())
                            -
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">{{ __('members.show.no_invoices') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $payments])

    {{-- 6. Timeline --}}
    <h3 class="section-title">{{ __('members.show.timeline') }}</h3>
    <div class="note">
        {{ __('members.show.timeline_note_recorded') }}
        {{ __('members.show.timeline_note_missing') }}
    </div>
    <table>
        <thead>
            <tr>
                <th>{{ __('members.show.timeline_columns.time') }}</th>
                <th>{{ __('members.show.timeline_columns.event') }}</th>
                <th>{{ __('members.show.timeline_columns.details') }}</th>
                <th>{{ __('members.show.timeline_columns.actor') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($timeline as $event)
                <tr>
                    <td>{{ $local($event->occurred_at) }}</td>
                    <td>{{ MemberProfileService::eventLabel($event->event) }}</td>
                    <td>
                        @if($event->payment_id)
                            {{ __('members.show.timeline_invoice', ['id' => $event->payment_id]) }}
                        @endif
                        @if($event->plan_name)
                            <bdi>{{ $event->plan_name }}</bdi>
                        @endif
                        @if($event->amount !== null)
                            · {{ $money($event->amount) }}
                        @endif
                        @if($event->event === 'invoice_paid')
                            · {{ Payment::methodLabel($event->method) }}
                        @endif
                        @if($event->event === 'refund')
                            {{ $line('members.show.timeline_from', ['actor' => $event->source_id ? $actor($event->source_name) : $notRecorded]) }}
                            {{ __('members.show.refund_method', ['method' => $method($event->method)]) }}
                        @endif
                        @if($event->reason)
                            <div class="audit-note">{{ __('members.show.reason') }} <bdi>{{ $event->reason }}</bdi></div>
                        @endif
                    </td>
                    <td>{{ $event->actor_id ? $actor($event->actor_name) : $notRecorded }}</td>
                </tr>
            @empty
                <tr><td colspan="4">{{ __('members.show.no_events') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $timeline])
</body>
</html>
