<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ format_credit_payment_number($payment) }} - Recibo de abono</title>
    @include('print.partials.ticket-styles')
</head>
<body>
    <div class="toolbar no-print">
        <button type="button" onclick="window.close()">Cerrar</button>
        @include('print.partials.pdf-download-button', ['target' => '.ticket', 'filename' => 'abono-'.format_credit_payment_number($payment).'.pdf', 'kind' => 'ticket', 'widthMm' => 80, 'marginMm' => 4])
        <button type="button" onclick="window.print()">Imprimir</button>
    </div>
    <main class="ticket">
    <div class="center">
        @if($logoUrl)<img class="logo" src="{{ $logoUrl }}" alt="Logo">@endif
        <div><strong>{{ $business->name }}</strong></div>
        @if($branch)<div class="muted">{{ $branch->name }}</div>@endif
        <h2>RECIBO DE ABONO</h2>
        <div><strong>{{ format_credit_payment_number($payment) }}</strong></div>
        <div class="muted">{{ $payment->created_at?->timezone(tenantTimezone($business))->format('d/m/Y H:i') }}</div>
    </div>
    <div class="line"></div>
    <div><strong>Cliente:</strong> {{ $payment->customer->name }}</div>
    <div><strong>NIT:</strong> {{ $payment->customer->doc_number }}</div>
    <div><strong>Método:</strong> {{ $paymentMethodLabel }}</div>
    @if($payment->reference)<div><strong>Referencia:</strong> {{ $payment->reference }}</div>@endif
    <div class="line"></div>
    <table>
        @if($unapplied)
        <tr><td><strong>{{ $payment->status === 'pending_application' ? 'Pendiente de aplicación' : 'Cheque no aplicado' }}</strong></td><td class="right">{{ formatMoney($payment->amount, $business->country) }}</td></tr>
        @else
        <tr><td>Saldo anterior</td><td class="right">{{ formatMoney($previousBalance, $business->country) }}</td></tr>
        <tr><td><strong>Abono recibido</strong></td><td class="right"><strong>{{ formatMoney($payment->amount, $business->country) }}</strong></td></tr>
        <tr><td>Nuevo saldo</td><td class="right">{{ formatMoney($newBalance, $business->country) }}</td></tr>
        @endif
    </table>
    @if($unapplied && $payment->cancellation_reason)<div>Motivo: {{ $payment->cancellation_reason }}</div>@endif
    <div class="line"></div>
    <div class="center muted">Registrado por {{ $payment->createdBy?->name ?: '-' }}</div>
    </main>
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body>
</html>
