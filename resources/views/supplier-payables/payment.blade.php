@extends('supplier-payables.layout')
@section('title', $payment->payment_number ? 'Comprobante de abono AP-'.$payment->payment_number : 'Comprobante de abono histórico')
@section('content')
    <p><strong>Proveedor</strong> {{ $payment->snapshot['supplier_name'] ?? $payment->supplier?->name }}</p>
    <p><strong>Sucursal</strong> {{ $payment->branch?->name ?? 'Desconocida' }}</p>
    <p><strong>Fecha</strong> {{ $payment->occurred_at->copy()->setTimezone(tenantTimezone($business))->format('d/m/Y H:i') }}</p>
    <p><strong>Registrado por</strong> {{ $payment->createdBy?->name ?? 'Usuario desconocido' }}</p>
    <p><strong>Método</strong> {{ $method }}</p>
    <p><strong>Importe</strong> {{ $business->currency }} {{ $money($payment->amount) }}</p>
    <p><strong>Estado</strong> {{ $payment->status === 'cancelled' ? 'Anulado' : 'Aplicado' }}</p>
    @if($payment->reference)<p><strong>Referencia</strong> {{ $payment->reference }}</p>@endif
    @if($payment->notes)<p><strong>Observaciones</strong> {{ $payment->notes }}</p>@endif
    @if($payment->cancellation_reason)<p><strong>Motivo de anulación</strong> {{ $payment->cancellation_reason }}</p>@endif
    @if(bccomp($payment->advance_amount, '0', 5) > 0)
        <p><strong>Anticipo registrado</strong> {{ $money($payment->advance_amount) }} · <strong>Disponible</strong> {{ $money($payment->advance_remaining) }}</p>
    @endif
    @if(bccomp($payment->unallocated_amount, '0', 5) > 0)
        <p><strong>Importe sin aplicar a compras</strong> {{ $money($payment->unallocated_amount) }}</p>
    @endif
    <h2>Aplicaciones visibles</h2>
    <table>
        <thead><tr><th>Compra</th><th>Origen</th><th class="amount">Importe</th><th>Estado</th></tr></thead>
        <tbody>
            @forelse($payment->allocations as $allocation)
                <tr>
                    <td>{{ format_purchase_number($allocation->charge?->purchase) }}</td>
                    <td>{{ $allocation->kind === 'advance' ? 'Anticipo' : 'Abono' }}</td>
                    <td class="amount">{{ $money($allocation->amount) }}</td>
                    <td>{{ $allocation->reversed_at ? 'Revertida' : 'Aplicada' }}</td>
                </tr>
            @empty
                <tr><td colspan="4">Sin aplicaciones visibles.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
