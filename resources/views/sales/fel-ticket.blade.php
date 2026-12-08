<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Factura FEL {{ $fel['series'] }}-{{ $fel['number'] }}</title>
    @include('print.partials.ticket-styles')
    <style>
        .section-title {
            font-weight: bold;
            margin: 5px 0;
            text-align: center;
        }
        .fel-name {
            font-size: 11px;
            font-weight: bold;
            margin: 4px 0;
            text-align: center;
            text-transform: uppercase;
        }
        .row {
            display: flex;
            justify-content: space-between;
            gap: 6px;
        }
        .money { white-space: nowrap; }
        .qr { display: block; height: 34mm; margin: 6px auto; width: 34mm; image-rendering: pixelated; }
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
        @include('print.partials.pdf-download-button', ['target' => '.ticket', 'filename' => 'factura-fel-'.$fel['series'].'-'.$fel['number'].'.pdf', 'kind' => 'ticket', 'widthMm' => 80, 'marginMm' => 4])
    @endif
    @include('print.partials.delivery-print-toggle', ['delivery' => $delivery])
    <button type="button" data-fel-print disabled>Imprimir</button>
</div>
<main class="ticket" data-requires-fel-qr>
    @if ($historicalIdentityIncomplete ?? false)
        <p class="center">Identidad fiscal histórica incompleta o pendiente de revisión.</p>
    @endif
    @if (($fel['status'] ?? null) === 'cancelled')
        <div class="center" style="margin-bottom: 8px; color: #b91c1c; font-weight: bold;">FACTURA FEL ANULADA</div>
        <div class="center">Fecha de anulación: {{ $fel['cancelled_at'] ?: '-' }}</div>
        @if (! empty($fel['cancellation_reason']))
            <div class="center">Motivo: {{ $fel['cancellation_reason'] }}</div>
        @endif
        <div class="separator"></div>
    @elseif (!empty($fel['cancellation_label']))
        <div class="center" style="margin-bottom: 8px; font-weight: bold;">{{ $fel['cancellation_label'] }}</div>
    @endif
    <header class="center">
        @include('print.partials.company-logo')
        <div class="fel-name">DOCUMENTO TRIBUTARIO ELECTRÓNICO</div>
        <div class="center"><strong>FACTURA ELECTRÓNICA FEL</strong></div>
        <p>Serie: {{ $fel['series'] ?: '-' }} &nbsp; No. {{ $fel['number'] ?: '-' }}</p>
        <p>Ref: {{ format_sale_number($sale) }}</p>
        <p>Autorización: {{ $fel['uuid'] }}</p>
    </header>

    <div class="separator"></div>
    <div class="section-title">INFORMACIÓN EMISOR</div>

    <div class="fel-name"><strong>{{ $company['name'] }}</strong></div>
    @if (! empty($company['establishment_name']))
        <div class="center">{{ html_entity_decode($company['establishment_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8') }}</div>
    @endif
    <div class="center">NIT: {{ $company['tax_id'] }}</div>
    @if (filled($company['establishment_code'] ?? null)) <div class="center">Establecimiento: {{ $company['establishment_code'] }}</div> @endif
    <div class="center">{{ $company['address'] ?: 'Dirección fiscal no disponible' }}</div>
    @if (! empty($company['municipality']) || ! empty($company['department']))
        <div class="center">{{ $company['municipality'] }} {{ $company['department'] }} {{ $company['postal_code'] ?? '' }} {{ $company['country'] ?? '' }}</div>
    @endif

    <div class="separator"></div>
    <div class="section-title">INFORMACIÓN COMPRADOR</div>
    <div class="center">{{ $createdAtLocal ?: '-' }}</div>
    <div class="center"><strong>NIT: {{ $customer['tax_id'] }}</strong></div>
    <div class="center"><strong>{{ $customer['name'] }}</strong></div>
    @if (filled($customer['address'] ?? null))
        <div class="center">Dirección: {{ $customer['address'] }}</div>
    @endif
    <div class="center">Le atendió: {{ $attendedBy }}</div>

    <div class="separator"></div>
    @include('print.partials.delivery-details', ['delivery' => $delivery])
    @if (collect([$delivery['address_reference'] ?? null, $delivery['phone'] ?? null])->contains(fn ($value) => filled(trim((string) $value))))
        <div class="separator delivery-details" data-delivery-details></div>
    @endif
    <table>
        <thead>
            <tr>
                <th class="ticket-quantity">Cant</th>
                <th>Descripción</th>
                <th class="money">Precio</th>
                <th class="money">Desc.</th>
                <th class="money">Total</th>
            </tr>
        </thead>
        <tbody>
        @foreach ($items as $item)
            <tr>
                <td class="ticket-quantity">{{ $formatQuantity($item->quantity) }}</td>
                <td class="break">
                    @include('print.partials.product-identifiers', ['item' => $item, 'settings' => $settings, 'presentation' => 'ticket'])
                    <div class="item-name">{{ $item->product_name }}</div>
                </td>
                <td class="money">{{ number_format((float) $item->unit_price, 2) }}</td>
                <td class="money">{{ number_format((float) ($item->discount_amount ?? 0), 2) }}</td>
                <td class="money">{{ number_format((float) $item->total, 2) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="separator"></div>
    <div class="row"><span>IVA</span><strong>{{ formatMoney($iva, 'GT') }}</strong></div>
    <div class="row total"><span>Total</span><span>{{ formatMoney($total, 'GT') }}</span></div>

    @if (! empty($visibleFelPhrases))
        <div class="separator"></div>
        @foreach ($visibleFelPhrases as $phrase)
            <div class="center"><strong>{{ $phrase }}</strong></div>
        @endforeach
    @endif

    <div class="separator"></div>
    @foreach ($payments as $payment)
        <div class="row">
            <span>{{ $paymentLabels[$payment->method] ?? $payment->method }}</span>
            <strong>{{ formatMoney($payment->amount, 'GT') }}</strong>
        </div>
        @foreach ($paymentDetails($payment) as $label => $value)
            <div class="row muted"><span>{{ $label }}</span><span>{{ $value }}</span></div>
        @endforeach
    @endforeach

    <div class="separator"></div>
    <div class="center">
        @if (filled($fel['qr_url']))
            <img class="qr" data-fel-qr src="{{ $fel['qr_url'] }}" alt="Verificación FEL">
        @else
            <p>{{ $fel['qr_unavailable_reason'] }}</p>
        @endif
        <strong>DATOS DEL GFACE</strong>
        <p>Certificador NIT {{ $fel['certifier_tax_id'] }}</p>
        <p>{{ $fel['certifier_name'] }}</p>
        <p>Fecha Hora Certificación: {{ $fel['certified_at'] ?: '-' }}</p>
    </div>
</main>
@if (filled($fel['qr_url']))
    @include('sales.partials.fel-print-guard')
@endif
</body>
</html>
