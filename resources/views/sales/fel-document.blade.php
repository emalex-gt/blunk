<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Factura FEL {{ $fel['series'] }}-{{ $fel['number'] }}</title>
    <style>@page { size: {{ $paperSize }}; margin: 12mm; }</style>
    @include('print.partials.document-styles')
    <style>
        .document-header { grid-template-columns: 170px minmax(0, 1fr) 210px; }
        .fel-box {
            border: 1px solid #0d62ab;
            border-radius: 6px;
            padding: 8px;
        }
        .fel-box strong { color: #0d62ab; font-size: 13px; }
        .uuid { font-size: 10px; overflow-wrap: anywhere; }
        .issuer { margin: 10px 0 14px; padding-bottom: 6px; border-bottom: 1px solid #0d62ab; }
        .buyer > div + div { border-left: 1px solid #0d62ab; }
        .lines th {
            padding: 8px 7px;
        }
        .lines td {
            border-left: 1px solid #0d62ab;
            border-right: 1px solid #0d62ab;
            padding: 8px 7px;
            vertical-align: top;
        }
        .lines tbody tr:last-child td { border-bottom: 1px solid #0d62ab; }
        .right { white-space: nowrap; }
        .summary { grid-template-columns: minmax(0, 1fr) 285px; }
        .summary table td { border-bottom: 1px solid #dbe2ea; padding: 6px; }
        .grand td {
            border-top: 2px solid #0d62ab;
            color: #0d62ab;
            font-size: 17px;
            font-weight: bold;
        }
        .bottom { display: grid; grid-template-columns: 34mm 1fr; gap: 20px; align-items: center; margin-top: 24px; padding-top: 12px; border-top: 1px solid #0d62ab; }
        .qr { height: 34mm; width: 34mm; image-rendering: pixelated; }
        .certifier { border: 1px solid #0d62ab; border-radius: 5px; padding: 9px 12px; }
        .payments { margin-top: 12px; }
        @if (blank($fel['qr_url']))
        @media print { body { display: none; } }
        @endif
    </style>
</head>
<body>
@php
    $formatQuantity = static function ($quantity): string {
        $value = rtrim(rtrim((string) ($quantity ?? '0'), '0'), '.');

        return $value === '' || $value === '-0' ? '0' : $value;
    };
    $paymentLabels = [
        'cash' => 'Efectivo',
        'card' => 'Tarjeta',
        'transfer' => 'Transferencia',
        'deposit' => 'Depósito',
        'check' => 'Cheque',
        'mercadopago' => 'MercadoPago',
    ];
    $paymentDetails = function ($payment) {
        $details = $payment->details ?? [];

        return collect(match ($payment->method) {
            'card' => ['Autorización' => $details['authorization'] ?? null],
            'transfer', 'deposit' => ['Banco' => $details['bank'] ?? null, 'Referencia' => $details['transfer_reference'] ?? null],
            'check' => ['Banco' => $details['bank'] ?? null, 'Cheque' => $details['check_number'] ?? null],
            'mercadopago' => ['Referencia' => $details['mercadopago_reference'] ?? null],
            default => [],
        })->filter();
    };
@endphp
<div class="toolbar no-print">
    <button type="button" onclick="window.close()">Cerrar</button>
    @if (filled($fel['qr_url']))
        @include('print.partials.pdf-download-button', ['target' => '.document-page', 'filename' => 'factura-fel-'.$fel['series'].'-'.$fel['number'].'.pdf', 'kind' => 'document', 'paper' => $paperSize, 'marginMm' => 12])
    @endif
    @include('print.partials.delivery-print-toggle', ['delivery' => $delivery])
    <button class="primary" type="button" data-fel-print disabled>Imprimir</button>
</div>
<main class="document-page" data-requires-fel-qr>
    @if ($historicalIdentityIncomplete ?? false)
        <p class="center">Identidad fiscal histórica incompleta o pendiente de revisión.</p>
    @endif
    @if (($fel['status'] ?? null) === 'cancelled')
        <section class="document-warning" style="margin-bottom: 12px; border-color: #b91c1c; color: #991b1b;">
            <strong>FACTURA FEL ANULADA</strong>
            <p>Fecha de anulación: {{ $fel['cancelled_at'] ?: '-' }}</p>
            @if (! empty($fel['cancellation_reason']))
                <p>Motivo: {{ $fel['cancellation_reason'] }}</p>
            @endif
        </section>
    @elseif (!empty($fel['cancellation_label']))
        <p><strong>{{ $fel['cancellation_label'] }}</strong></p>
    @endif
    <header class="document-header">
        <div>
            @include('print.partials.company-logo')
        </div>
        <div class="document-company center">
            <h1>{{ $company['name'] }}</h1>
            @if (! empty($company['establishment_name']))
                <p>{{ html_entity_decode($company['establishment_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8') }}</p>
            @endif
            <p>{{ $company['address'] ?: 'Dirección fiscal no disponible' }}</p>
            <p>{{ $company['municipality'] }} {{ $company['department'] }} {{ $company['postal_code'] ?? '' }} {{ $company['country'] ?? '' }}</p>
        </div>
        <div class="fel-box">
            <div class="center"><strong>FACTURA FEL</strong></div>
            <p><b>Serie:</b> {{ $fel['series'] ?: '-' }}</p>
            <p><b>Ref. interna:</b> {{ format_sale_number($sale) }}</p>
            <p><b>Número:</b> {{ $fel['number'] ?: '-' }}</p>
            <p><b>Autorización:</b></p>
            <p class="uuid">{{ $fel['uuid'] }}</p>
        </div>
    </header>
    <div class="issuer">
        <strong>NIT: {{ $company['tax_id'] }}</strong>
        @if (filled($company['establishment_code'] ?? null)) <span>Establecimiento: {{ $company['establishment_code'] }}</span> @endif
        <span style="float:right">Documento Tributario Electrónico</span>
    </div>
    <section class="document-info buyer">
        <div>
            <span class="label">Cliente</span>
            <p><strong>{{ $customer['name'] }}</strong></p>
            @if (filled($customer['address'] ?? null))
                <p><b>Dirección:</b> {{ $customer['address'] }}</p>
            @endif
        </div>
        <div>
            <span class="label">NIT</span>
            <p><strong>{{ $customer['tax_id'] }}</strong></p>
            <span class="label">Fecha</span>
            <p>{{ $createdAtLocal ?: '-' }}</p>
            <span class="label">Le atendió</span>
            <p>{{ $attendedBy }}</p>
        </div>
    </section>
    @include('print.partials.delivery-details', ['delivery' => $delivery])
    <table class="lines">
        <thead>
            <tr>
                <th style="width:10%">Cantidad</th>
                <th>Descripción</th>
                <th class="right" style="width:16%">P. unitario</th>
                <th class="right" style="width:16%">Descuento</th>
                <th class="right" style="width:16%">Total</th>
            </tr>
        </thead>
        <tbody>
        @foreach ($items as $item)
            <tr>
                <td class="center">{{ $formatQuantity($item->quantity) }}</td>
                <td>{{ $item->product_name }}@include('print.partials.product-identifiers', ['item' => $item, 'settings' => $settings])</td>
                <td class="right">{{ formatMoney($item->unit_price, 'GT') }}</td>
                <td class="right">{{ formatMoney($item->discount_amount ?? 0, 'GT') }}</td>
                <td class="right">{{ formatMoney($item->total, 'GT') }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <section class="document-summary summary">
        <div class="payments">
            <span class="label">Pagos</span>
            @foreach ($payments as $payment)
                <p>{{ $paymentLabels[$payment->method] ?? $payment->method }}: <strong>{{ formatMoney($payment->amount, 'GT') }}</strong></p>
                @foreach ($paymentDetails($payment) as $label => $value)
                    <p>{{ $label }}: {{ $value }}</p>
                @endforeach
            @endforeach
        </div>
        <table>
            <tr><td>IVA incluido</td><td class="right">{{ formatMoney($iva, 'GT') }}</td></tr>
            <tr class="grand"><td>Total</td><td class="right">{{ formatMoney($total, 'GT') }}</td></tr>
        </table>
    </section>
    @if (! empty($visibleFelPhrases))
        <section class="certifier" style="margin-top: 14px;">
            @foreach ($visibleFelPhrases as $phrase)
                <p><strong>{{ $phrase }}</strong></p>
            @endforeach
        </section>
    @endif
    <section class="bottom">
        @if (filled($fel['qr_url']))
            <img class="qr" data-fel-qr src="{{ $fel['qr_url'] }}" alt="Verificación SAT FEL">
        @else
            <p>{{ $fel['qr_unavailable_reason'] }}</p>
        @endif
        <div class="certifier">
            <div class="label">Datos del certificador</div>
            <p><strong>Certificador NIT {{ $fel['certifier_tax_id'] }}</strong></p>
            <p>{{ $fel['certifier_name'] }}</p>
            <p>Fecha de certificación: {{ $fel['certified_at'] ?: '-' }}</p>
            <p class="uuid">UUID: {{ $fel['uuid'] }}</p>
        </div>
    </section>
</main>
@if (filled($fel['qr_url']))
    @include('sales.partials.fel-print-guard')
@endif
</body>
</html>
