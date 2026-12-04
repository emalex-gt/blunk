<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <style>
        body { color: #172033; font: 14px system-ui, sans-serif; margin: 2rem auto; max-width: 76rem; padding: 0 1rem; }
        header { border-bottom: 2px solid #c2410c; padding-bottom: .75rem; }
        header img { max-height: 65px; max-width: 180px; object-fit: contain; }
        h1 { margin: .5rem 0; }
        main { margin-top: 1rem; }
        main p { margin: .35rem 0; }
        table { border-collapse: collapse; margin: 1rem 0; width: 100%; }
        th, td { border-bottom: 1px solid #d8dce2; padding: .45rem; text-align: left; vertical-align: top; }
        th { color: #334155; background: #f8fafc; }
        .amount { text-align: right; white-space: nowrap; }
        @media print { body { margin: 0; padding: 0; } button { display: none; } tr { break-inside: avoid; } }
    </style>
</head>
<body>
    <button type="button" onclick="window.print()">Imprimir</button>
    <header>
        @if($logoUrl)
            <img src="{{ $logoUrl }}" alt="{{ $business->name }}">
        @endif
        <p>{{ $business->name }}</p>
        <h1>@yield('title')</h1>
    </header>
    <main>@yield('content')</main>
</body>
</html>
