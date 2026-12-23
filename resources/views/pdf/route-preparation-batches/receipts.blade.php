<!doctype html>
<html lang="es"><head><meta charset="utf-8">
@include('pdf.route-preparation-batches.styles')
<style>
@page { size: 396pt 612pt; margin: 20pt; }
body { color: #000; }
.receipt-reference { font-size: 8px; text-align: right; }
.receipt-client { font-size: 11px; }
.receipt-details { margin-top: 0; }
.receipt-details td { border: 0; padding: 1pt 4pt 1pt 0; }
.receipt-products { margin-top: 2pt; }
.receipt-products th, .receipt-products td { border: 0.5pt solid #000; padding: 2pt 3pt; }
.receipt-order-context { font-weight: normal; font-size: 8px; }
</style>
</head><body>
@php
    $batchInfo = $document['snapshot']['batch'] ?? [];
@endphp
@forelse ($document['orders'] as $order)
    @php
        $receiptBatch = $order['document_batch'] ?? $batchInfo;
        $seller = data_get($order, 'seller.name') ?: 'No disponible';
        $customer = data_get($order, 'customer.commercial_name') ?: (data_get($order, 'customer.name') ?: 'No disponible');
    @endphp
    <div data-order="{{ $order['pre_sale_id'] ?? '' }}" @class(['next-page' => !$loop->first])>
        @if ($order['document_legacy'] ?? $document['legacy'])<p class="warning">Documento reconstruido con datos actuales; puede diferir del original.</p>@endif
        <table class="receipt-details">
            <tbody>
                <tr>
                    <td style="width: 60%"><strong>Cliente:</strong> <strong class="receipt-client">{{ $customer }}</strong></td>
                    <td style="width: 40%"><strong>Teléfono:</strong> {{ data_get($order, 'customer.phone') ?: 'No disponible' }}</td>
                </tr>
                <tr>
                    <td><strong>Dirección:</strong> {{ data_get($order, 'customer.address') ?: 'No disponible' }}</td>
                    <td><strong>Referencia:</strong> {{ data_get($order, 'customer.address_reference') ?: 'No disponible' }}</td>
                </tr>
                <tr>
                    <td><strong>Ruta:</strong> {{ data_get($receiptBatch, 'zone.name') ?: 'No disponible' }}</td>
                    <td class="receipt-reference">Lote #{{ $receiptBatch['id'] ?? '—' }} · Preventa #{{ $order['pre_sale_id'] ?? '—' }}</td>
                </tr>
                @if (filled($order['notes'] ?? null))
                    <tr>
                        <td colspan="2"><strong>Notas del pedido:</strong> {{ $order['notes'] }}</td>
                    </tr>
                @endif
            </tbody>
        </table>
        <table class="receipt-products">
            <thead>
                <tr>
                    <th scope="col" class="center" style="width: 12%">Cantidad</th>
                    <th scope="col" style="width: 30%">Nombre</th>
                    <th scope="col" style="width: 13%">Código</th>
                    <th scope="col" style="width: 11%">Marca</th>
                    <th scope="col" class="right" style="width: 16%">Precio</th>
                    <th scope="col" class="right" style="width: 18%">Subtotal</th>
                </tr>
                <tr><th colspan="6" class="receipt-order-context">Cliente: {{ $customer }} · Vendedor: {{ $seller }}</th></tr>
            </thead>
            <tbody>
                @foreach ($order['lines'] ?? [] as $line)
                    <tr>
                        <td class="center">{{ \App\Services\Routes\RoutePreparationDocuments::quantity($line['prepared_quantity'] ?? null) }}</td>
                        <td>{{ data_get($line, 'product.name') ?? 'No disponible' }}</td>
                        <td>{{ data_get($line, 'product.code') ?? 'No disponible' }}</td>
                        <td>{{ data_get($line, 'product.brand') ?? 'No disponible' }}</td>
                        <td class="right">{{ isset($line['unit_price']) ? formatMoney($line['unit_price'], $document['country']) : 'No disponible' }}</td>
                        <td class="right">{{ isset($line['line_total']) ? formatMoney($line['line_total'], $document['country']) : 'No disponible' }}</td>
                    </tr>
                @endforeach
                <tr><th colspan="5" class="right">Total</th><td class="right"><strong>{{ isset($order['total_amount']) ? formatMoney($order['total_amount'], $document['country']) : 'No disponible' }}</strong></td></tr>
            </tbody>
        </table>
    </div>
@empty
    <p>No hay pedidos registrados en este lote.</p>
    @if ($document['legacy'])<p class="warning">Documento reconstruido con datos actuales; puede diferir del original.</p>@endif
@endforelse
</body></html>
