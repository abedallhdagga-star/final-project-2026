{{--
    Printable receipt page: A4 (default) or an 80mm thermal roll. No site
    menu; the toolbar (print, size, back) is hidden when printing. Printing
    is the browser's own dialog, opened only by the "طباعة" button.
--}}
@use('App\Support\Locale')
@use('App\Support\BusinessDay')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ Locale::dir() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light">
    <title>@yield('title')</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Tahoma, Arial, sans-serif; margin: 0; background: #eef1f5; color: #111; line-height: 1.6; }
        .toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: center; padding: 12px; background: #fff; border-bottom: 1px solid #d0d5dd; }
        .toolbar a, .toolbar button { font-family: inherit; font-size: 14px; padding: 6px 14px; border-radius: 8px; border: 1px solid #98a2b3; background: #fff; color: #111; text-decoration: none; cursor: pointer; }
        .toolbar button.primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
        .toolbar a.current { background: #e0e7ff; border-color: #6366f1; }
        .receipt { background: #fff; margin: 24px auto; }
        .receipt header { text-align: center; border-bottom: 2px solid #111; padding-bottom: 8px; margin-bottom: 10px; }
        .receipt .business { font-size: 1.35em; font-weight: bold; }
        .receipt .kind { font-size: 1.15em; font-weight: bold; margin-top: 2px; }
        .receipt .number { font-size: 1.05em; }
        .receipt table { width: 100%; border-collapse: collapse; }
        .receipt th, .receipt td { text-align: start; vertical-align: top; padding: 4px 0; border-bottom: 1px dashed #c4c4c4; }
        .receipt th { font-weight: normal; color: #444; width: 42%; padding-inline-end: 8px; }
        .receipt td { font-weight: bold; }
        .receipt .amount td { font-size: 1.2em; }
        .receipt .notice { border: 1px solid #111; padding: 6px 8px; margin: 10px 0; font-size: 0.95em; }
        .receipt footer { margin-top: 12px; font-size: 0.85em; color: #333; text-align: center; }
        .ltr { direction: ltr; unicode-bidi: isolate; display: inline-block; }
        .badge { display: inline-block; border: 1px solid #111; border-radius: 6px; padding: 0 6px; font-size: 0.85em; font-weight: normal; }

        /* A4: the margin is inside the page, so the browser prints no URL or date header. */
        .format-a4 .receipt { width: 210mm; min-height: 148mm; padding: 15mm; font-size: 15px; box-shadow: 0 1px 4px rgba(0, 0, 0, 0.12); }

        /* 80mm thermal roll: about 72mm printable, one column, small type.
           The page length comes from the printer driver's paper setting. */
        .format-thermal .receipt { width: 72mm; padding: 3mm 2mm; font-size: 11.5px; box-shadow: 0 1px 4px rgba(0, 0, 0, 0.12); }
        .format-thermal .receipt th, .format-thermal .receipt td { display: block; width: auto; padding: 0; border: 0; }
        .format-thermal .receipt tr { display: block; padding: 3px 0; border-bottom: 1px dashed #777; }
        .format-thermal .receipt .business { font-size: 1.25em; }

        @media print {
            .no-print { display: none !important; }
            body { background: #fff; }
            .receipt { margin: 0 !important; box-shadow: none !important; }
            .format-a4 .receipt { width: auto; min-height: 0; }
        }
        @page { margin: 0; }
        @if($format === 'a4')
            @page { size: A4; margin: 0; }
        @endif
    </style>
</head>
<body class="format-{{ $format }}">
    <nav class="toolbar no-print" aria-label="أدوات الإيصال">
        <button type="button" class="primary" onclick="window.print()">طباعة</button>
        <a href="{{ request()->fullUrlWithQuery(['format' => 'a4']) }}" @class(['current' => $format === 'a4'])>ورق A4</a>
        <a href="{{ request()->fullUrlWithQuery(['format' => 'thermal']) }}" @class(['current' => $format === 'thermal'])>طابعة حرارية 80mm</a>
        @yield('back')
        <a href="{{ route('dashboard') }}">لوحة التحكم</a>
    </nav>

    <main class="receipt">
        <header>
            @if(filled(config('app.receipt_business_name')))
                <div class="business"><bdi>{{ config('app.receipt_business_name') }}</bdi></div>
            @endif
            <div class="kind">@yield('kind')</div>
            <div class="number">رقم الإيصال: <span class="ltr">@yield('number')</span></div>
        </header>

        @yield('content')

        <footer>
            الأوقات بتوقيت {{ BusinessDay::label() }}.
            طُبع في <span class="ltr">{{ BusinessDay::local(now())->format('Y-m-d H:i') }}</span>.
            هذا الإيصال نسخة من سجل محفوظ، وليس فاتورة ضريبية.
        </footer>
    </main>
</body>
</html>
