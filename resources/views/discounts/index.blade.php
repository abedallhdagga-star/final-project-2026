@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('discounts.title') }}</title>
    <meta name="color-scheme" content="light">
    <style>
        @include('partials.styles')
        .form-row label { display: block; font-size: 13px; color: var(--text-muted); }
        .form-row input, .form-row select { display: block; width: 100%; max-width: 320px; box-sizing: border-box; }
        .status-on { color: var(--success); font-weight: bold; }
        .status-off { color: var(--danger); font-weight: bold; }
        .note { background: var(--surface-muted); border: 1px solid var(--border); padding: 10px 14px; border-radius: 10px; font-size: 13px; color: var(--text-muted); margin-bottom: 18px; }
    </style>
</head>
<body>
@php
    $typeOptions = \App\Models\Discount::typeLabels();
    $planLabel = fn ($plan) => __($plan->is_active ? 'discounts.form.plan_option' : 'discounts.form.plan_option_inactive', ['name' => $plan->name, 'price' => number_format((float) $plan->price, 2)]);
    $currency = \App\Support\Currency::label();
    // A recorded name isolated with <bdi>; a translated line whose values may
    // hold one: every value is escaped here (or is already safe HTML).
    $bdi = fn (string $name) => new \Illuminate\Support\HtmlString('<bdi>'.e($name).'</bdi>');
    $line = fn (string $key, array $values) => new \Illuminate\Support\HtmlString(__($key, array_map(
        fn ($value) => $value instanceof \Illuminate\Contracts\Support\Htmlable ? $value->toHtml() : e((string) $value),
        $values
    )));
@endphp

    <div class="topbar">
        <h2>{{ __('discounts.title') }}</h2>
        <div class="user-box">
            <span><bdi>{{ auth()->user()->name }}</bdi></span>
            <span class="badge">{{ __('common.roles.'.auth()->user()->role) }}</span>
            <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">{{ __('common.nav.dashboard') }}</a>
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

    <div class="note">
        {{ __('discounts.note.catalogue') }}
        {{ __('discounts.note.used') }}
        <strong>{{ __('discounts.note.receipt_warning') }}</strong> {{ __('discounts.note.receipt_notes') }}
        {{ __('discounts.note.limits') }}
        {{ __('discounts.note.dates') }}
    </div>

    <div class="grid">
        <div class="card">
            <h3>{{ __('discounts.form.add_title') }}</h3>
            <form method="POST" action="{{ route('discounts.store') }}" class="form-row">
                @csrf
                <label for="new-name">{{ __('discounts.form.name') }}</label>
                <input id="new-name" type="text" name="name" dir="auto" value="{{ old('name') }}" required maxlength="100">
                <label for="new-type">{{ __('discounts.form.type') }}</label>
                <select id="new-type" name="type" required>
                    @foreach($typeOptions as $value => $label)
                        <option value="{{ $value }}" @selected(old('type', 'percent') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <label for="new-percent">{{ __('discounts.form.percent_new') }}</label>
                <input id="new-percent" type="number" name="percent" value="{{ old('percent') }}" min="0.01" max="99.99" step="0.01" dir="ltr">
                <label for="new-fixed">{{ __('discounts.form.fixed_new', ['currency' => $currency]) }}</label>
                <input id="new-fixed" type="number" name="fixed_amount" value="{{ old('fixed_amount') }}" min="0.01" max="99999999.99" step="0.01" dir="ltr">
                <label for="new-plan">{{ __('discounts.form.plan') }}</label>
                <select id="new-plan" name="plan_id">
                    <option value="">{{ __('discounts.form.all_plans') }}</option>
                    @foreach($plans as $plan)
                        <option value="{{ $plan->id }}" @selected((string) old('plan_id') === (string) $plan->id)>{{ $planLabel($plan) }}</option>
                    @endforeach
                </select>
                <label for="new-from">{{ __('discounts.form.from_optional') }}</label>
                <input id="new-from" type="date" name="valid_from" value="{{ old('valid_from') }}">
                <label for="new-until">{{ __('discounts.form.until_optional') }}</label>
                <input id="new-until" type="date" name="valid_until" value="{{ old('valid_until') }}" min="{{ $today }}">
                <label for="new-notes">{{ __('discounts.form.notes_optional') }}</label>
                <textarea id="new-notes" name="notes" dir="auto" maxlength="500" rows="2">{{ old('notes') }}</textarea>
                <button type="submit">{{ __('discounts.form.add') }}</button>
            </form>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ __('discounts.table.number') }}</th>
                <th>{{ __('discounts.table.name') }}</th>
                <th>{{ __('discounts.table.type') }}</th>
                <th>{{ __('discounts.table.value') }}</th>
                <th>{{ __('discounts.table.plan') }}</th>
                <th>{{ __('discounts.table.validity') }}</th>
                <th>{{ __('discounts.table.status_today') }}</th>
                <th>{{ __('discounts.table.log') }}</th>
                <th>{{ __('discounts.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse($discounts as $discount)
                @php $availability = $discount->availability($today); @endphp
                <tr @class(['row-muted' => $availability !== 'available'])>
                    <td>#{{ $discount->id }}</td>
                    <td>
                        <bdi>{{ $discount->name }}</bdi>
                        @if($discount->is_used)<span class="badge">{{ __('discounts.table.used') }}</span>@endif
                        @if(filled($discount->notes))
                            <div class="audit-note"><bdi>{{ $discount->notes }}</bdi></div>
                        @endif
                    </td>
                    <td>{{ $discount->typeLabel() }}</td>
                    <td><span dir="ltr">{{ $discount->valueLabel() }}</span></td>
                    <td>
                        @if($discount->plan)
                            <bdi>{{ $discount->plan->name }}</bdi>
                            @unless($discount->plan->is_active)<span class="badge">{{ __('discounts.table.plan_inactive') }}</span>@endunless
                        @else
                            {{ __('discounts.table.all_plans') }}
                        @endif
                    </td>
                    <td>
                        {{ __('discounts.table.from', ['date' => $discount->valid_from?->format('Y-m-d') ?? __('discounts.table.open')]) }}<br>
                        {{ __('discounts.table.until', ['date' => $discount->valid_until?->format('Y-m-d') ?? __('discounts.table.open')]) }}
                    </td>
                    <td>
                        <span class="{{ $availability === 'available' ? 'status-on' : 'status-off' }}">{{ $discount->availabilityLabel($today) }}</span>
                    </td>
                    <td>
                        <div class="audit-note">{{ $line('discounts.table.created', ['actor' => $discount->createdBy ? $bdi($discount->createdBy->name) : __('common.not_recorded'), 'date' => \App\Support\BusinessDay::local($discount->created_at)->format('Y-m-d H:i')]) }}</div>
                        @if($discount->updatedBy && $discount->updated_at && ! $discount->updated_at->equalTo($discount->created_at))
                            <div class="audit-note">{{ $line('discounts.table.updated', ['actor' => $bdi($discount->updatedBy->name), 'date' => \App\Support\BusinessDay::local($discount->updated_at)->format('Y-m-d H:i')]) }}</div>
                        @endif
                    </td>
                    <td>
                        <details class="row-edit">
                            <summary>{{ __('common.actions.edit') }}</summary>
                            <form method="POST" action="{{ route('discounts.update', $discount) }}" class="form-row">
                                @csrf
                                @method('PUT')
                                <label>{{ __('discounts.form.name') }}</label>
                                <input type="text" name="name" dir="auto" value="{{ $discount->name }}" required maxlength="100">
                                @if($discount->is_used)
                                    {{-- A used discount keeps its type, value and plan: the fields are shown
                                         disabled and the stored values are sent unchanged. --}}
                                    <div class="audit-note">{{ __('discounts.form.used_locked') }}</div>
                                    <input type="hidden" name="type" value="{{ $discount->type }}">
                                    <input type="hidden" name="percent" value="{{ $discount->type === 'percent' ? \App\Support\Percent::format((int) $discount->percent_bp) : '' }}">
                                    <input type="hidden" name="fixed_amount" value="{{ $discount->type === 'fixed' ? $discount->fixed_amount : '' }}">
                                    <input type="hidden" name="plan_id" value="{{ $discount->plan_id }}">
                                @endif
                                <label>{{ __('discounts.form.type') }}</label>
                                <select name="type" required @disabled($discount->is_used)>
                                    @foreach($typeOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($discount->type === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                <label>{{ __('discounts.form.percent') }}</label>
                                <input type="number" name="percent" value="{{ $discount->type === 'percent' ? \App\Support\Percent::format((int) $discount->percent_bp) : '' }}" min="0.01" max="99.99" step="0.01" dir="ltr" @disabled($discount->is_used)>
                                <label>{{ __('discounts.form.fixed', ['currency' => $currency]) }}</label>
                                <input type="number" name="fixed_amount" value="{{ $discount->type === 'fixed' ? $discount->fixed_amount : '' }}" min="0.01" max="99999999.99" step="0.01" dir="ltr" @disabled($discount->is_used)>
                                <label>{{ __('discounts.form.plan') }}</label>
                                <select name="plan_id" @disabled($discount->is_used)>
                                    <option value="">{{ __('discounts.form.all_plans') }}</option>
                                    @foreach($plans as $plan)
                                        <option value="{{ $plan->id }}" @selected($discount->plan_id === $plan->id)>{{ $planLabel($plan) }}</option>
                                    @endforeach
                                </select>
                                <label>{{ __('discounts.form.from') }}</label>
                                <input type="date" name="valid_from" value="{{ $discount->valid_from?->format('Y-m-d') }}">
                                <label>{{ __('discounts.form.until') }}</label>
                                <input type="date" name="valid_until" value="{{ $discount->valid_until?->format('Y-m-d') }}">
                                <label>{{ __('discounts.form.notes') }}</label>
                                <textarea name="notes" dir="auto" maxlength="500" rows="2">{{ $discount->notes }}</textarea>
                                <button type="submit">{{ __('discounts.form.save') }}</button>
                            </form>
                        </details>
                        <form class="inline-form" method="POST" action="{{ route('discounts.status', $discount) }}">
                            @csrf
                            <input type="hidden" name="is_active" value="{{ $discount->is_active ? 0 : 1 }}">
                            @if($discount->is_active)
                                <button class="btn-warn" type="submit">{{ __('common.actions.deactivate') }}</button>
                            @else
                                <button class="btn-success" type="submit">{{ __('common.actions.activate') }}</button>
                            @endif
                        </form>
                        @unless($discount->is_used)
                        <form class="inline-form" method="POST" action="{{ route('discounts.destroy', $discount) }}">
                            @csrf
                            @method('DELETE')
                            <button class="btn-danger" type="submit" onclick="return confirm(@js(__('discounts.table.delete_confirm')))">{{ __('common.actions.delete') }}</button>
                        </form>
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="9">{{ __('discounts.table.empty') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
