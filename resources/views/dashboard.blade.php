@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('dashboard.title') }} </title>
    <meta name="color-scheme" content="light">
    <style>
        @include('partials.styles')
    </style>
</head>
<body>

    <div class="topbar">
        <h2>{{ __('dashboard.heading') }}</h2>
        <div class="user-box">
            <span><bdi>{{ auth()->user()->name }}</bdi></span>
            <span class="badge">{{ __('common.roles.'.auth()->user()->role) }}</span>
            @can('view-members')
                <a class="btn-plain topbar-link" href="{{ route('members.index') }}">{{ __('common.nav.members_search') }}</a>
            @endcan
            @can('view-reports')
                <a class="btn-plain topbar-link" href="{{ route('reports.index') }}">{{ __('common.nav.reports') }}</a>
            @endcan
            @can('manage-staff')
                <a class="btn-plain topbar-link" href="{{ route('staff.index') }}">{{ __('common.nav.staff') }}</a>
            @endcan
            @can('manage-discounts')
                <a class="btn-plain topbar-link" href="{{ route('discounts.index') }}">{{ __('common.nav.discounts') }}</a>
            @endcan
            @can('close-own-cash')
                <a class="btn-plain topbar-link" href="{{ route('cash-closing.own') }}">{{ __('common.nav.my_cash_closing') }}</a>
            @endcan
            @can('view-subscription-alerts')
                <a class="btn-plain topbar-link" href="{{ route('subscription-alerts.index') }}">{{ __('common.nav.subscription_alerts') }}</a>
            @endcan
            @can('view-cash-closings')
                <a class="btn-plain topbar-link" href="{{ route('cash-closings.index') }}">{{ __('common.nav.cash_closings_log') }}</a>
            @endcan
            <a class="btn-plain topbar-link" href="{{ route('account.password.edit') }}">{{ __('common.nav.password') }}</a>
            @include('partials.locale-switch')
            <form class="inline-form" method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn-plain" type="submit">{{ __('common.nav.logout') }}</button>
            </form>
        </div>
    </div>

    @if(session('success'))
        <div class="alert-success">{{ session('success') }}</div>
    @endif

    @if($errors->any())
        <div class="alert-error">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="stats" aria-label="{{ __('dashboard.summary') }}">
        <div class="stat">
            <div class="label">{{ __('dashboard.stats.members') }}</div>
            <div class="value">{{ $stats['members'] }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('dashboard.stats.active') }}</div>
            <div class="value">{{ $stats['subscriptions_by_status']['active'] ?? 0 }}</div>
            <div class="hint">{{ __('dashboard.stats.active_hint', ['total' => $stats['subscriptions'], 'frozen' => $stats['subscriptions_by_status']['frozen'] ?? 0, 'pending' => $stats['subscriptions_by_status']['pending'] ?? 0]) }}</div>
        </div>
        @can('view-subscription-alerts')
        <div class="stat">
            <div class="label">{{ __('dashboard.stats.ending_soon', ['days' => $endingSoon['days']]) }}</div>
            <div class="value {{ $endingSoon['count'] > 0 ? 'text-danger' : '' }}">{{ $endingSoon['count'] }}</div>
            <div class="hint"><a href="{{ route('subscription-alerts.index') }}">{{ __('dashboard.stats.alerts') }}</a></div>
        </div>
        @endcan
        <div class="stat">
            <div class="label">{{ __('dashboard.stats.unpaid') }}</div>
            <div class="value text-danger">{{ number_format($stats['unpaid_amount'], 2) }}</div>
            <div class="hint">{{ __('dashboard.stats.unpaid_hint', ['count' => $stats['unpaid_count']]) }}</div>
        </div>
        <div class="stat">
            <div class="label">{{ __('dashboard.stats.paid') }}</div>
            <div class="value text-success">{{ number_format($stats['paid_amount'], 2) }}</div>
            <div class="hint">{{ __('dashboard.stats.paid_hint', ['count' => $stats['paid_count']]) }}</div>
        </div>
        @can('view-reports')
        <div class="stat">
            <div class="label">{{ __('dashboard.stats.net') }}</div>
            <div class="value {{ $stats['net_cents'] < 0 ? 'text-danger' : 'text-success' }}">{{ \App\Support\Money::display($stats['net_cents']) }}</div>
            <div class="hint">{{ __('dashboard.stats.net_hint', ['refunded' => \App\Support\Money::display($stats['refunded_cents'])]) }} · <a href="{{ route('reports.index') }}">{{ __('dashboard.stats.reports') }}</a></div>
        </div>
        @endcan
    </div>

    <div class="grid">
        @can('create-member')
        <div class="card">
            <h3>{{ __('members.form.add_title') }}</h3>
            <form method="POST" action="{{ route('members.store') }}">
                @csrf
                <div><input type="text" name="name" dir="auto" value="{{ old('name') }}" placeholder="{{ __('members.form.name') }}" required></div>
                <div><input type="text" name="phone" value="{{ old('phone') }}" placeholder="{{ __('members.form.phone') }}" required></div>
                <div><input type="email" name="email" value="{{ old('email') }}" placeholder="{{ __('members.form.email') }}"></div>
                <button type="submit">{{ __('members.form.add') }}</button>
            </form>
        </div>
        @endcan

        @can('create-subscription')
        <div class="card">
            <h3>{{ __('subscriptions.form.title') }}</h3>
            <form method="POST" action="{{ route('subscriptions.store') }}">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div>
                    <select name="member_id" required>
                        <option value="">{{ __('subscriptions.form.member') }}</option>
                        @foreach($memberOptions as $member)
                            <option value="{{ $member->id }}" @selected(old('member_id') == $member->id)>
                                {{ $member->name }} ({{ $member->phone }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <select name="plan_id" required>
                        <option value="">{{ __('subscriptions.form.plan') }}</option>
                        @foreach($plans as $plan)
                            <option value="{{ $plan->id }}" @selected(old('plan_id') == $plan->id)>
                                {{ trans_choice('subscriptions.form.plan_option', $plan->duration_days, ['name' => $plan->name, 'price' => $plan->price, 'days' => $plan->duration_days]) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @can('apply-discount')
                @if($discountOptions->isNotEmpty())
                <div>
                    <select name="discount_id">
                        <option value="">{{ __('subscriptions.form.no_discount') }}</option>
                        @foreach($discountOptions as $discount)
                            <option value="{{ $discount->id }}" @selected(old('discount_id') == $discount->id)>
                                {{ $discount->name }} - {{ $discount->valueLabel() }} ({{ $discount->plan_name ?? __('subscriptions.form.all_plans') }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <input type="text" name="discount_note" dir="auto" value="{{ old('discount_note') }}" placeholder="{{ __('subscriptions.form.discount_note') }}" maxlength="500">
                </div>
                @endif
                @endcan
                <div>
                    <label>
                        <input type="checkbox" name="pay_now" value="1" @checked(old('pay_now'))>
                        {{ __('subscriptions.form.pay_now') }}
                    </label>
                </div>
                <div>
                    <select name="payment_method">
                        <option value="cash">{{ \App\Models\Payment::methodLabel('cash') }}</option>
                        <option value="card">{{ \App\Models\Payment::methodLabel('card') }}</option>
                        <option value="transfer">{{ \App\Models\Payment::methodLabel('transfer') }}</option>
                    </select>
                </div>
                <button type="submit">{{ __('subscriptions.form.submit') }}</button>
            </form>
        </div>
        @endcan

        @can('manage-plans')
        <div class="card">
            <h3>{{ __('plans.form.add_title') }}</h3>
            <form class="plan-form" method="POST" action="{{ route('plans.store') }}">
                @csrf
                <div><label>{{ __('plans.form.name') }}<input type="text" name="name" dir="auto" value="{{ old('name') }}" placeholder="{{ __('plans.form.name') }}" required maxlength="255"></label></div>
                <div><label>{{ __('plans.form.price') }}<input type="number" name="price" value="{{ old('price') }}" placeholder="{{ __('plans.form.price') }}" required min="0.01" step="0.01"></label></div>
                <div><label>{{ __('plans.form.duration_days') }}<input type="number" name="duration_days" value="{{ old('duration_days') }}" placeholder="{{ __('plans.form.duration_days') }}" required min="1" max="3650"></label></div>
                <div><label>{{ __('plans.form.max_freeze_days') }}<input type="number" name="max_freeze_days" value="{{ old('max_freeze_days', 0) }}" placeholder="{{ __('plans.form.max_freeze_days') }}" required min="0" max="365"></label></div>
                <div><label>{{ __('plans.form.description') }}<textarea name="description" dir="auto" placeholder="{{ __('plans.form.description') }}" maxlength="1000" rows="2">{{ old('description') }}</textarea></label></div>
                <button type="submit">{{ __('plans.form.add') }}</button>
            </form>
        </div>
        @endcan
    </div>

    <h3>{{ __('plans.table.title') }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ __('plans.table.plan') }}</th>
                <th>{{ __('plans.table.description') }}</th>
                <th>{{ __('plans.table.price') }}</th>
                <th>{{ __('plans.table.duration') }}</th>
                <th>{{ __('plans.table.freeze_days') }}</th>
                <th>{{ __('plans.table.status') }}</th>
                @can('manage-plans')
                <th>{{ __('common.actions.actions') }}</th>
                @endcan
            </tr>
        </thead>
        <tbody>
            @forelse($visiblePlans as $plan)
                <tr @class(['row-muted' => ! $plan->is_active])>
                    <td><bdi>{{ $plan->name }}</bdi></td>
                    <td><bdi>{{ $plan->description }}</bdi></td>
                    <td>{{ number_format((float) $plan->price, 2) }}</td>
                    <td>{{ trans_choice('plans.table.days', $plan->duration_days, ['days' => $plan->duration_days]) }}</td>
                    <td>{{ $plan->max_freeze_days }}</td>
                    <td>
                        <span class="{{ $plan->is_active ? 'text-success' : 'text-danger' }}">{{ $plan->statusLabel() }}</span>
                    </td>
                    @can('manage-plans')
                    <td>
                        <details class="row-edit">
                            <summary>{{ __('common.actions.edit') }}</summary>
                            <form class="plan-form" method="POST" action="{{ route('plans.update', $plan) }}">
                                @csrf
                                @method('PUT')
                                <div><label>{{ __('plans.form.name') }}<input type="text" name="name" dir="auto" value="{{ $plan->name }}" placeholder="{{ __('plans.form.name') }}" required maxlength="255"></div>
                                <div><label>{{ __('plans.form.price') }}<input type="number" name="price" value="{{ $plan->price }}" placeholder="{{ __('plans.form.price') }}" required min="0.01" step="0.01"></div>
                                <div><label>{{ __('plans.form.duration_days') }}<input type="number" name="duration_days" value="{{ $plan->duration_days }}" placeholder="{{ __('plans.form.duration_days') }}" required min="1" max="3650"></div>
                                <div><label>{{ __('plans.form.max_freeze_days') }}<input type="number" name="max_freeze_days" value="{{ $plan->max_freeze_days }}" placeholder="{{ __('plans.form.max_freeze_days') }}" required min="0" max="365"></div>
                                <div><label>{{ __('plans.form.description') }}<textarea name="description" dir="auto" placeholder="{{ __('plans.form.description') }}" maxlength="1000" rows="2">{{ $plan->description }}</textarea></label></div>
                                <button type="submit">{{ __('common.actions.save') }}</button>
                            </form>
                        </details>

                        @if($plan->is_active)
                            <form class="inline-form" method="POST" action="{{ route('plans.status', $plan) }}"
                                  onsubmit="return confirm(@js(__('plans.confirm.deactivate')));">
                                @csrf
                                <input type="hidden" name="is_active" value="0">
                                <button class="btn-warn" type="submit">{{ __('common.actions.deactivate') }}</button>
                            </form>
                        @else
                            <form class="inline-form" method="POST" action="{{ route('plans.status', $plan) }}">
                                @csrf
                                <input type="hidden" name="is_active" value="1">
                                <button class="btn-success" type="submit">{{ __('common.actions.activate') }}</button>
                            </form>
                        @endif

                        <form class="inline-form" method="POST" action="{{ route('plans.destroy', $plan) }}"
                              onsubmit="return confirm(@js(__('plans.confirm.delete')));">
                            @csrf
                            @method('DELETE')
                            <button class="btn-danger" type="submit">{{ __('common.actions.delete') }}</button>
                        </form>
                    </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="7">{{ __('plans.table.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3>{{ __('members.table.title') }}</h3>
    @can('view-members')
        <p><a href="{{ route('members.index') }}">{{ __('members.table.search_link') }}</a></p>
    @endcan
    <table>
        <thead>
            <tr>
                <th>{{ __('members.table.name') }}</th>
                <th>{{ __('members.table.phone') }}</th>
                <th>{{ __('members.table.status') }}</th>
                <th>{{ __('members.table.unpaid') }}</th>
                @canany(['manage-members', 'change-member-status'])
                <th>{{ __('common.actions.actions') }}</th>
                @endcanany
            </tr>
        </thead>
        <tbody>
            @forelse($members as $member)
                <tr>
                    <td>
                        @can('view-members')
                            <a href="{{ route('members.show', $member) }}"><bdi>{{ $member->name }}</bdi></a>
                        @else
                            <bdi>{{ $member->name }}</bdi>
                        @endcan
                    </td>
                    <td><bdi dir="ltr">{{ $member->phone }}</bdi></td>
                    <td>
                        <span class="{{ $member->isActive() ? 'text-success' : 'text-danger' }}">{{ $member->statusLabel() }}</span>
                    </td>
                    <td>
                        @if((float) $member->unpaid_amount > 0)
                            <span class="text-danger">{{ __('members.table.unpaid_blocks', ['amount' => number_format((float) $member->unpaid_amount, 2)]) }}</span>
                        @else
                            <span class="text-success">{{ __('members.table.no_dues') }}</span>
                        @endif
                    </td>
                    @canany(['manage-members', 'change-member-status'])
                    <td>
                        @can('manage-members')
                        <details class="row-edit">
                            <summary>{{ __('common.actions.edit') }}</summary>
                            <form method="POST" action="{{ route('members.update', $member) }}">
                                @csrf
                                @method('PUT')
                                <div><input type="text" name="name" dir="auto" value="{{ $member->name }}" placeholder="{{ __('members.form.name') }}" required maxlength="255"></div>
                                <div><input type="text" name="phone" value="{{ $member->phone }}" placeholder="{{ __('members.form.phone') }}" required maxlength="30"></div>
                                <div><input type="email" name="email" value="{{ $member->email }}" placeholder="{{ __('members.form.email') }}" maxlength="255"></div>
                                <button type="submit">{{ __('common.actions.save') }}</button>
                            </form>
                        </details>
                        @endcan

                        @can('change-member-status')
                        @if($member->isActive())
                            <form class="inline-form" method="POST" action="{{ route('members.status', $member) }}"
                                  onsubmit="return confirm(@js(__('members.confirm.deactivate')));">
                                @csrf
                                <input type="hidden" name="status" value="inactive">
                                <button class="btn-warn" type="submit">{{ __('common.actions.deactivate') }}</button>
                            </form>
                        @else
                            <form class="inline-form" method="POST" action="{{ route('members.status', $member) }}">
                                @csrf
                                <input type="hidden" name="status" value="active">
                                <button class="btn-success" type="submit">{{ __('common.actions.activate') }}</button>
                            </form>
                        @endif
                        @endcan

                        @can('manage-members')
                        <form class="inline-form" method="POST" action="{{ route('members.destroy', $member) }}"
                              onsubmit="return confirm(@js(__('members.confirm.delete')));">
                            @csrf
                            @method('DELETE')
                            <button class="btn-danger" type="submit">{{ __('common.actions.delete') }}</button>
                        </form>
                        @endcan
                    </td>
                    @endcanany
                </tr>
            @empty
                <tr><td colspan="6">{{ __('members.table.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $members])

    <h3>{{ __('subscriptions.table.title') }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ __('subscriptions.table.member') }}</th>
                <th>{{ __('subscriptions.table.plan') }}</th>
                <th>{{ __('subscriptions.table.starts_at') }}</th>
                <th>{{ __('subscriptions.table.ends_at') }}</th>
                <th>{{ __('subscriptions.table.status') }}</th>
                <th>{{ __('subscriptions.table.frozen_days') }}</th>
                <th>{{ __('common.actions.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($subscriptions as $sub)
                <tr>
                    <td><bdi>{{ $sub->member->name }}</bdi>@if($sub->member->trashed()) <span class="badge">{{ __('members.deleted_badge') }}</span>@endif</td>
                    <td>
                        <bdi>{{ $sub->plan->name }}</bdi>
                        @if($sub->createdBy)
                            <div class="audit-note">{{ __('subscriptions.table.created_by') }} <bdi>{{ $sub->createdBy->name }}</bdi></div>
                        @endif
                    </td>
                    <td>{{ $sub->starts_at?->toDateString() }}</td>
                    <td>{{ $sub->ends_at?->toDateString() }}</td>
                    <td>
                        {{ \App\Models\Subscription::statusLabel($sub->status) }}
                        @if($sub->status === 'cancelled' && $sub->cancelled_at)
                            <div class="audit-note">{{ __('subscriptions.table.cancelled', ['date' => $sub->cancelled_at->format('Y-m-d H:i')]) }} <bdi>{{ $sub->cancelledBy?->name }}</bdi><br>{{ __('subscriptions.table.reason') }} <bdi>{{ $sub->cancellation_reason }}</bdi></div>
                        @endif
                    </td>
                    <td>{{ $sub->frozen_days_used }} / {{ $sub->plan->max_freeze_days }}</td>
                    <td>
                        @can('renew-subscription')
                        @if($sub->status !== 'cancelled')
                        <form class="inline-form" method="POST" action="{{ route('subscriptions.renew', $sub) }}">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            @can('apply-discount')
                            @php
                                $renewDiscounts = $discountOptions->filter(fn ($d) => $d->plan_id === null || (int) $d->plan_id === (int) $sub->plan_id);
                            @endphp
                            @if($renewDiscounts->isNotEmpty())
                            <select name="discount_id" aria-label="{{ __('subscriptions.table.renew_discount') }}">
                                <option value="">{{ __('subscriptions.form.no_discount') }}</option>
                                @foreach($renewDiscounts as $discount)
                                    <option value="{{ $discount->id }}">{{ $discount->name }} - {{ $discount->valueLabel() }}</option>
                                @endforeach
                            </select>
                            @endif
                            @endcan
                            <button type="submit">{{ __('subscriptions.table.renew') }}</button>
                        </form>
                        @endif
                        @endcan

                        @can('freeze-subscription')
                        @if($sub->status === 'active')
                            <form class="inline-form" method="POST" action="{{ route('subscriptions.freeze', $sub) }}">
                                @csrf
                                <button class="btn-warn" type="submit">{{ __('subscriptions.table.freeze') }}</button>
                            </form>
                        @endif

                        @if($sub->status === 'frozen')
                            <form class="inline-form" method="POST" action="{{ route('subscriptions.unfreeze', $sub) }}">
                                @csrf
                                <button class="btn-success" type="submit">{{ __('subscriptions.table.unfreeze') }}</button>
                            </form>
                        @endif
                        @endcan

                        @can('cancel-subscription')
                        @if(in_array($sub->status, ['active', 'frozen', 'pending'], true))
                        <details class="row-edit">
                            <summary>{{ __('subscriptions.table.cancel') }}</summary>
                            <form method="POST" action="{{ route('subscriptions.cancel', $sub) }}"
                                  onsubmit="return confirm(@js(__('subscriptions.table.cancel_confirm')));">
                                @csrf
                                <label>{{ __('subscriptions.table.cancel_reason') }}<textarea name="reason" dir="auto" required maxlength="500" rows="2"></textarea></label>
                                <button class="btn-danger" type="submit">{{ __('subscriptions.table.cancel_submit') }}</button>
                            </form>
                        </details>
                        @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">{{ __('subscriptions.table.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $subscriptions])

    <h3>{{ __('payments.table.title') }}</h3>
    <table>
        <thead>
            <tr>
                <th>{{ __('payments.table.member') }}</th>
                <th>{{ __('payments.table.amount') }}</th>
                <th>{{ __('payments.table.status') }}</th>
                <th>{{ __('payments.table.description') }}</th>
                <th>{{ __('payments.table.record') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($payments as $payment)
                <tr>
                    <td><bdi>{{ $payment->member->name }}</bdi>@if($payment->member->trashed()) <span class="badge">{{ __('members.deleted_badge') }}</span>@endif</td>
                    <td>
                        {{ $payment->amount }}
                        @if($payment->refunds->isNotEmpty())
                            <div class="audit-note">{{ __('payments.table.refunded') }} {{ \App\Services\RefundService::refundedAmount($payment) }}</div>
                        @endif
                    </td>
                    <td>
                        <span class="{{ $payment->status === 'paid' ? 'text-success' : 'text-danger' }}">
                            {{ \App\Models\Payment::statusLabel($payment->status) }}
                        </span>
                        @if($payment->status === 'cancelled' && $payment->cancelled_at)
                            <div class="audit-note">{{ __('payments.table.cancelled', ['date' => $payment->cancelled_at->format('Y-m-d H:i')]) }} <bdi>{{ $payment->cancelledBy?->name }}</bdi><br>{{ __('payments.table.reason') }} <bdi>{{ $payment->cancellation_reason }}</bdi></div>
                        @endif
                        @foreach($payment->refunds as $refund)
                            <div class="audit-note">{{ __('payments.table.refund', ['amount' => $refund->amount, 'date' => $refund->refunded_at->format('Y-m-d H:i')]) }} <bdi>{{ $refund->refundedBy?->name }}</bdi><br>
                                @if($refund->refunded_from_user_id)
                                    {{ __('payments.table.refund_from') }} <bdi>{{ $refund->refundedFrom?->name }}</bdi> {{ __('payments.table.refund_method', ['method' => \App\Models\Payment::methodLabel($refund->refund_method)]) }}<br>
                                @else
                                    {{ __('payments.table.refund_legacy') }}<br>
                                @endif
                                {{ __('payments.table.reason') }} <bdi>{{ $refund->reason }}</bdi>
                                @can('view-refund-receipt')
                                    <br><a href="{{ route('receipts.refund', $refund) }}" target="_blank" rel="noopener">{{ __('payments.table.refund_receipt') }}</a>
                                @endcan</div>
                        @endforeach
                    </td>
                    <td>
                        <bdi>{{ $payment->notes }}</bdi>
                        @if($payment->createdBy)
                            <div class="audit-note">{{ __('payments.table.issued_by') }} <bdi>{{ $payment->createdBy->name }}</bdi></div>
                        @endif
                        @if($payment->paidBy)
                            <div class="audit-note">{{ __('payments.table.paid_by') }} <bdi>{{ $payment->paidBy->name }}</bdi>@if($payment->paid_at) {{ __('payments.table.paid_at', ['date' => $payment->paid_at->format('Y-m-d H:i')]) }}@endif</div>
                        @endif
                        @if($payment->status === 'paid' && auth()->user()->can('view-payment-receipt') && (! $payment->member->trashed() || auth()->user()->can('view-deleted-members')))
                            <div class="audit-note"><a href="{{ route('receipts.payment', $payment) }}" target="_blank" rel="noopener">{{ __('payments.table.payment_receipt') }}</a></div>
                        @endif
                    </td>
                    <td>
                        @if($payment->status === 'unpaid')
                            {{-- A frozen subscription's invoice can't be paid (SubscriptionService::recordPayment refuses it). --}}
                            @if($payment->subscription?->status === 'frozen')
                                <div class="audit-note">{{ __('payments.table.frozen_note') }}</div>
                            @else
                            @can('record-payment')
                            <form class="inline-form" method="POST" action="{{ route('payments.pay', $payment) }}">
                                @csrf
                                <select name="payment_method">
                                    <option value="cash">{{ \App\Models\Payment::methodLabel('cash') }}</option>
                                    <option value="card">{{ \App\Models\Payment::methodLabel('card') }}</option>
                                    <option value="transfer">{{ \App\Models\Payment::methodLabel('transfer') }}</option>
                                </select>
                                <button class="btn-success" type="submit">{{ __('payments.table.pay') }}</button>
                            </form>
                            @else
                                {{ __('payments.table.unpaid') }}
                            @endcan
                            @endif

                            @can('cancel-invoice')
                            <details class="row-edit">
                                <summary>{{ __('payments.table.cancel') }}</summary>
                                <form method="POST" action="{{ route('payments.cancel', $payment) }}"
                                      onsubmit="return confirm(@js(__($payment->subscription?->status === 'pending' ? 'payments.table.cancel_confirm_pending' : 'payments.table.cancel_confirm')));">
                                    @csrf
                                    <label>{{ __('payments.table.cancel_reason') }}<textarea name="reason" dir="auto" required maxlength="500" rows="2"></textarea></label>
                                    <button class="btn-danger" type="submit">{{ __('payments.table.cancel_submit') }}</button>
                                </form>
                            </details>
                            @endcan
                        @elseif($payment->status === 'paid')
                            {{ __('payments.table.paid', ['date' => $payment->paid_at ? \App\Support\BusinessDay::dateOf($payment->paid_at) : '']) }}

                            @can('refund-payment')
                            <details class="row-edit">
                                <summary>{{ __('payments.refund_form.title') }}</summary>
                                <form method="POST" action="{{ route('payments.refunds.store', $payment) }}"
                                      onsubmit="return confirm(@js(__('payments.refund_form.confirm')));">
                                    @csrf
                                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <label>{{ __('payments.refund_form.amount', ['max' => number_format((float) $payment->amount - (float) \App\Services\RefundService::refundedAmount($payment), 2, '.', '')]) }}<input type="number" name="amount" step="0.01" min="0.01" required></label>
                                    <label>{{ __('payments.refund_form.source') }}
                                        <select name="refunded_from_user_id" required>
                                            @php $defaultSource = $refundSources->contains('id', $payment->paid_by) ? $payment->paid_by : auth()->id(); @endphp
                                            @foreach($refundSources as $source)
                                                <option value="{{ $source->id }}" @selected($source->id === $defaultSource)>{{ $source->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>{{ __('payments.refund_form.method') }}
                                        <select name="refund_method" required>
                                            @foreach(['cash', 'card', 'transfer'] as $value)
                                                <option value="{{ $value }}" @selected($value === ($payment->payment_method ?? 'cash'))>{{ \App\Models\Payment::methodLabel($value) }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>{{ __('payments.refund_form.reason') }}<textarea name="reason" dir="auto" required maxlength="500" rows="2"></textarea></label>
                                    <button class="btn-danger" type="submit">{{ __('payments.refund_form.submit') }}</button>
                                </form>
                            </details>
                            @endcan
                        @elseif($payment->status === 'cancelled')
                            {{ __('payments.table.cancelled_short') }}
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">{{ __('payments.table.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @include('partials.pagination', ['paginator' => $payments])

</body>
</html>