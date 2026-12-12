@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('auth.password.title') }}</title>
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
        <h2>{{ __('auth.password.title') }}</h2>
        <div class="user-box">
            <span><bdi>{{ auth()->user()->name }}</bdi></span>
            <span class="badge">{{ __('common.roles.'.auth()->user()->role) }}</span>
            @unless($mustChange)
                <a class="btn-plain topbar-link" href="{{ route('dashboard') }}">{{ __('common.nav.dashboard') }}</a>
            @endunless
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

    @if($mustChange)
        <div class="alert-error">{{ __('auth.password.must_change') }}</div>
    @endif

    <div class="card" style="max-width: 420px">
        <form method="POST" action="{{ route('account.password.update') }}" class="form-row">
            @csrf
            @method('PUT')
            <label for="current_password">{{ __('auth.password.current') }}</label>
            <input id="current_password" type="password" name="current_password" required autocomplete="current-password">
            <label for="password">{{ __('auth.password.new', ['min' => \App\Services\StaffService::MIN_PASSWORD_LENGTH]) }}</label>
            <input id="password" type="password" name="password" required minlength="10" autocomplete="new-password">
            <label for="password_confirmation">{{ __('auth.password.confirm') }}</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required minlength="10" autocomplete="new-password">
            <button type="submit">{{ __('auth.password.submit') }}</button>
        </form>
        <div class="audit-note">{{ __('auth.password.sessions_note') }}</div>
    </div>
</body>
</html>
