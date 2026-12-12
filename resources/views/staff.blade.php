@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('staff.title') }}</title>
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

    <div class="topbar">
        <h2>{{ __('staff.title') }}</h2>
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
        {{ __('staff.note.never_deleted') }}
        {{ __('staff.note.sessions') }}
    </div>

    <div class="grid">
        <div class="card">
            <h3>{{ __('staff.form.add_title') }}</h3>
            <form method="POST" action="{{ route('staff.store') }}" class="form-row">
                @csrf
                <label for="new-name">{{ __('staff.form.name') }}</label>
                <input id="new-name" type="text" name="name" dir="auto" value="{{ old('name') }}" required maxlength="255">
                <label for="new-email">{{ __('staff.form.email') }}</label>
                <input id="new-email" type="email" name="email" value="{{ old('email') }}" required maxlength="255" dir="ltr">
                <label for="new-role">{{ __('staff.form.role') }}</label>
                <select id="new-role" name="role" required>
                    <option value="cashier" @selected(old('role') === 'cashier')>{{ __('common.roles.cashier') }}</option>
                    <option value="admin" @selected(old('role') === 'admin')>{{ __('common.roles.admin') }}</option>
                </select>
                <label for="new-password">{{ __('staff.form.temporary_password', ['min' => \App\Services\StaffService::MIN_PASSWORD_LENGTH]) }}</label>
                <input id="new-password" type="password" name="password" required minlength="10" autocomplete="new-password">
                <label for="new-password-confirmation">{{ __('staff.form.confirm_password') }}</label>
                <input id="new-password-confirmation" type="password" name="password_confirmation" required minlength="10" autocomplete="new-password">
                <button type="submit">{{ __('staff.form.create') }}</button>
            </form>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ __('staff.table.name') }}</th>
                <th>{{ __('staff.table.email') }}</th>
                <th>{{ __('staff.table.role') }}</th>
                <th>{{ __('staff.table.status') }}</th>
                <th>{{ __('staff.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($staff as $account)
                @php $isMe = $account->id === auth()->id(); @endphp
                <tr @class(['row-muted' => ! $account->is_active])>
                    <td><bdi>{{ $account->name }}</bdi> @if($isMe)<span class="badge">{{ __('staff.table.you') }}</span>@endif</td>
                    <td><bdi dir="ltr">{{ $account->email }}</bdi></td>
                    <td>{{ $account->roleLabel() }}</td>
                    <td>
                        @if($account->is_active)
                            <span class="status-on">{{ __('staff.table.active') }}</span>
                            @if($account->must_change_password)
                                <div class="audit-note">{{ __('staff.table.must_change') }}</div>
                            @endif
                        @else
                            <span class="status-off">{{ __('staff.table.inactive') }}</span>
                            <div class="audit-note">
                                {{ __('staff.table.since', ['date' => $account->deactivated_at ? \App\Support\BusinessDay::local($account->deactivated_at)->format('Y-m-d H:i') : '']) }}
                                @if($account->deactivatedBy) {{ __('staff.table.by') }} <bdi>{{ $account->deactivatedBy->name }}</bdi> @endif
                            </div>
                        @endif
                    </td>
                    <td>
                        <details class="row-edit">
                            <summary>{{ __('common.actions.edit') }}</summary>
                            <form method="POST" action="{{ route('staff.update', $account) }}" class="form-row">
                                @csrf
                                @method('PUT')
                                <label>{{ __('staff.form.name') }}</label>
                                <input type="text" name="name" dir="auto" value="{{ $account->name }}" required maxlength="255">
                                <label>{{ __('staff.form.role') }}</label>
                                <select name="role" required>
                                    <option value="cashier" @selected($account->role === 'cashier')>{{ __('common.roles.cashier') }}</option>
                                    <option value="admin" @selected($account->role === 'admin')>{{ __('common.roles.admin') }}</option>
                                </select>
                                <button type="submit">{{ __('staff.form.save') }}</button>
                            </form>
                        </details>
                        <details class="row-edit">
                            <summary>{{ __('staff.form.new_password_title') }}</summary>
                            <form method="POST" action="{{ route('staff.password', $account) }}" class="form-row">
                                @csrf
                                <label>{{ __('staff.form.new_password') }}</label>
                                <input type="password" name="password" required minlength="10" autocomplete="new-password">
                                <label>{{ __('staff.form.confirm_password') }}</label>
                                <input type="password" name="password_confirmation" required minlength="10" autocomplete="new-password">
                                <button class="btn-warn" type="submit" onclick="return confirm(@js(__('staff.form.set_password_confirm')))">{{ __('staff.form.set_password') }}</button>
                            </form>
                        </details>
                        @unless($isMe)
                            <form class="inline-form" method="POST" action="{{ route('staff.status', $account) }}">
                                @csrf
                                <input type="hidden" name="active" value="{{ $account->is_active ? 0 : 1 }}">
                                @if($account->is_active)
                                    <button class="btn-danger" type="submit" onclick="return confirm(@js(__('staff.form.deactivate_confirm')))">{{ __('common.actions.deactivate') }}</button>
                                @else
                                    <button class="btn-success" type="submit">{{ __('staff.form.reactivate') }}</button>
                                @endif
                            </form>
                        @endunless
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
