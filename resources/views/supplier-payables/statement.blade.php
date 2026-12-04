@extends('supplier-payables.layout')
@section('title', 'Estado de cuenta de proveedor')
@section('content')
    <p><strong>Proveedor</strong> {{ $supplier->name }}</p>
    <p><strong>Saldo contable global actual</strong> {{ $business->currency }} {{ $money($balance) }}</p>
    <p>El detalle muestra los movimientos de tus sucursales autorizadas incluidos en el filtro.</p>
    @if(isset($filters['date_from']) || isset($filters['date_to']))
        <p><strong>Período</strong> {{ $filters['date_from'] ?? 'Inicio' }} – {{ $filters['date_to'] ?? 'Hoy' }}</p>
    @endif
    <table>
        <thead><tr><th>Fecha</th><th>Sucursal</th><th>Movimiento</th><th>Documento</th><th class="amount">Importe</th><th class="amount">Saldo global</th><th>Motivo</th></tr></thead>
        <tbody>
            @forelse($movements as $movement)
                <tr>
                    <td>{{ $movement->occurred_at->copy()->setTimezone(tenantTimezone($business))->format('d/m/Y H:i') }}</td>
                    <td>{{ $movement->branch?->name ?? 'Desconocida' }}</td>
                    <td>{{ match ($movement->type) {
                        'charge' => 'Compra a crédito',
                        'payment' => 'Abono',
                        'adjustment' => 'Ajuste',
                        'adjustment_reversal' => 'Reversión de ajuste',
                        'charge_cancellation' => 'Anulación de compra',
                        'payment_cancellation' => 'Anulación de abono',
                        default => $movement->type,
                    } }}</td>
                    <td>{{ $movement->purchase ? format_purchase_number($movement->purchase) : ($movement->payment?->payment_number ? 'AP-'.$movement->payment->payment_number : '—') }}</td>
                    <td class="amount">{{ $money($movement->amount) }}</td>
                    <td class="amount">{{ $movement->balance_after === null ? '—' : $money($movement->balance_after) }}</td>
                    <td>{{ $movement->reason }}</td>
                </tr>
            @empty
                <tr><td colspan="7">Sin movimientos para los filtros seleccionados.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
