<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Impresión FEL pendiente</title>
</head>
<body>
    <main>
        <h1>Impresión FEL pendiente</h1>
        <p>{{ $reason ?? 'No se pudo generar el QR de verificación. El documento fiscal sigue disponible para reintentar la impresión.' }}</p>
        @isset($retryUrl)
            <a href="{{ $retryUrl }}">Reintentar impresión</a>
        @endisset
    </main>
</body>
</html>
