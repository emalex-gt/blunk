<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>RECIBO GENERAL DE PRODUCTOS A CRÉDITO</title>
    @if($document)
        <style>@page { size: Letter; margin: 12mm; }</style>
        @include('print.partials.document-styles')
    @else
        @include('print.partials.ticket-styles')
    @endif
    <style>
        .credit-general-party { margin: 12px 0; }
        .credit-general-warning { padding: 8px; border: 1px solid #a16207; margin: 12px 0; overflow-wrap: anywhere; }
        .credit-general-total { margin: 12px 0; text-align: right; }
        .credit-general table { width: 100%; }
        .credit-general tr { break-inside: avoid; }
        .credit-general td { overflow-wrap: anywhere; }
    </style>
</head>
<body>
<div class="toolbar no-print">
    <button type="button" onclick="window.close()">Cerrar</button>
    @include('print.partials.pdf-download-button', [
        'target' => $document ? '.document-page' : '.ticket',
        'filename' => 'recibo-general-productos-credito.pdf',
        'kind' => $document ? 'document' : 'ticket',
        'paper' => 'letter',
        'widthMm' => 80,
        'marginMm' => $document ? 12 : 4,
    ])
    <button type="button" onclick="window.print()">Imprimir</button>
</div>
<main class="{{ $document ? 'document-page' : 'ticket' }} credit-general">
    <header class="{{ $document ? 'document-header' : 'center' }}">
        <div>
            @if($logoUrl)
                <img class="{{ $document ? 'document-logo' : 'logo' }}" src="{{ $logoUrl }}" alt="Logo">
            @endif
            <div><strong>{{ $business->name }}</strong></div>
            @if($branch)
                <div>Sucursal: {{ $branch->name }}</div>
                @if($branch->address)<div>{{ $branch->address }}</div>@endif
            @endif
        </div>
        <div class="{{ $document ? 'document-title' : 'title' }}">
            <div><strong>RECIBO GENERAL DE PRODUCTOS A CRÉDITO</strong></div>
            <div class="muted">{{ $generatedAt->format('d/m/Y H:i') }}</div>
        </div>
    </header>

    <div class="credit-general-party">
        <div><strong>Cliente:</strong> {{ $customer->name }}</div>
        @if($customer->doc_number)<div><strong>NIT:</strong> {{ $customer->doc_number }}</div>@endif
    </div>

    @include('credits.partials.general-receipt-lines')

    <div class="credit-general-total"><strong>Saldo a la fecha: {{ \App\Support\Credits::formatReceiptBalance($balance, $business->country) }}</strong></div>
    @if($unknownDiscounts)
        <div class="credit-general-warning">
            Descuento pendiente sin desglose verificable en {{ implode(', ', $unknownDiscounts) }}.
        </div>
    @endif
    <div class="{{ $document ? 'document-warning' : 'note center' }}">
        Este documento no es factura. Refleja los productos pendientes de facturar a la fecha y hora indicadas.
    </div>
</main>
<script>
    window.addEventListener('load', function () {
        setTimeout(function () { window.print(); }, 300);
    });
</script>
</body>
</html>
