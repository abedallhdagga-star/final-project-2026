@use('App\Support\Locale')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title')</title>
    <meta name="color-scheme" content="light">
    <style>
        body { font-family: Tahoma, Arial, sans-serif; margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #fbfcfe; color: #1e293b; padding: 16px; box-sizing: border-box; }
        .card { max-width: 460px; text-align: center; background: #fff; padding: 32px; border-radius: 12px; border: 1px solid #e8edf3; }
        .code { font-size: 40px; font-weight: bold; color: #3b82f6; margin: 0; }
        p { color: #64748b; line-height: 1.7; }
        a { color: #2563eb; }
    </style>
</head>
<body>
    <div class="card">
        <p class="code">@yield('code')</p>
        <h2>@yield('title')</h2>
        <p>@yield('message')</p>
        <a href="{{ url('/') }}">{{ __('errors.back_to_dashboard') }}</a>
    </div>
</body>
</html>
