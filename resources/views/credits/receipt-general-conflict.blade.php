<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Recibo general no emitido</title>
    @include('print.partials.document-styles')
</head>
<body>
    <main class="document-page">
        <h1>Recibo general no emitido</h1>
        <p>Los saldos o las cantidades pendientes no concilian en {{ implode(', ', $references) }}.</p>
        <p>Solicita al administrador que revise esos recibos antes de imprimir el comprobante.</p>
    </main>
</body>
</html>
