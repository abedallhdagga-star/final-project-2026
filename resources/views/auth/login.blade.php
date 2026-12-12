@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('auth.login.title') }}</title>
    <meta name="color-scheme" content="light">
    <style>
        body { font-family: Tahoma, Arial, sans-serif; margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #fbfcfe; color: #1e293b; line-height: 1.6; padding: 16px; box-sizing: border-box; }
        .card { width: 100%; max-width: 380px; background: #fff; padding: 28px; border-radius: 12px; border: 1px solid #e8edf3; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
        h2 { margin: 0 0 20px; font-size: 22px; }
        label { display: block; font-size: 14px; color: #64748b; margin-top: 12px; }
        input[type="email"], input[type="password"] { width: 100%; box-sizing: border-box; font-family: inherit; font-size: 14px; padding: 9px 12px; margin-top: 4px; border-radius: 8px; border: 1px solid #d6dee8; }
        input:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px #eff6ff; }
        .remember { display: flex; align-items: center; gap: 6px; color: #1e293b; }
        button { width: 100%; margin-top: 18px; font-family: inherit; font-size: 15px; padding: 10px; border-radius: 8px; border: none; background: #3b82f6; color: #fff; cursor: pointer; }
        button:hover { background: #2563eb; }
        .locale-switch { display: flex; justify-content: flex-end; margin: -8px 0 8px; }
        .locale-switch button { width: auto; margin: 0; padding: 5px 14px; font-size: 14px; background: #fff; color: #1e293b; border: 1px solid #d6dee8; }
        .locale-switch button:hover { background: #f5f8fc; }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; padding: 10px 12px; border-radius: 10px; margin-bottom: 12px; font-size: 14px; }
    </style>
</head>
<body>
    <div class="card">
        @include('partials.locale-switch', ['class' => 'locale-switch'])
        <h2>{{ __('auth.login.heading') }}</h2>

        @if($errors->any())
            <div class="alert-error">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('login.store') }}">
            @csrf
            <label for="email">{{ __('auth.login.email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">

            <label for="password">{{ __('auth.login.password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">

            <label class="remember">
                <input type="checkbox" name="remember" value="1"> {{ __('auth.login.remember') }}
            </label>

            <button type="submit">{{ __('auth.login.submit') }}</button>
        </form>
    </div>
</body>
</html>
