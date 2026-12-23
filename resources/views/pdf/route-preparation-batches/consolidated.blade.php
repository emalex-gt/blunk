<!doctype html>
<html lang="es"><head><meta charset="utf-8">
<style>@page { margin: 30pt; } .observations { min-height: 15pt; }</style>
@include('pdf.route-preparation-batches.styles')
</head><body>
@forelse ($document['groups'] as $group)
    @php $batchInfo = $group['document_batch'] ?? $document['snapshot']['batch'] ?? []; @endphp
    <div @class(['next-page' => !$loop->first])>
        <h1>Preparación consolidada · {{ $group['batch_label'] ?? 'Lote #'.($batchInfo['id'] ?? '—') }}</h1>
        <p><strong>Vendedor:</strong> {{ $group['seller']['name'] ?? 'No disponible' }} · <strong>Ruta o zona:</strong> {{ data_get($batchInfo, 'zone.name') ?? '—' }}</p>
        <p><strong>Fecha de jornada:</strong> {{ data_get($batchInfo, 'work_day.work_date') ?? '—' }} · <strong>Preparación:</strong> {{ $group['prepared_at'] ?? $document['prepared_at'] ?? '—' }}</p>
        @if (data_get($batchInfo, 'branch.name'))<p><strong>Sucursal:</strong> {{ data_get($batchInfo, 'branch.name') }}</p>@endif
        <p>Entregó <span class="write-in">&nbsp;</span></p>
        @if ($document['legacy'])<p class="warning">Lote anterior al histórico documental. Este documento se reconstruye con datos actuales y puede diferir del original.</p>@endif
        <table>
            <thead>
                <tr>
                    <th scope="col" class="center" style="width: 6%">No.</th>
                    <th scope="col" style="width: 22%">Cliente</th>
                    <th scope="col" style="width: 13%">Teléfono</th>
                    <th scope="col" style="width: 29%">Dirección</th>
                    <th scope="col" style="width: 15%">Observación</th>
                    <th scope="col" class="right" style="width: 15%">Total</th>
                </tr>
                <tr><th colspan="6">{{ $group['seller']['name'] ?? 'Vendedor no disponible' }}</th></tr>
            </thead>
            <tbody>
                @foreach ($group['orders'] as $order)
                    <tr data-order="{{ $order['pre_sale_id'] ?? '' }}">
                        <td class="center">{{ $loop->iteration }}</td>
                        <td>{{ data_get($order, 'customer.commercial_name') ?: (data_get($order, 'customer.name') ?? '—') }}</td>
                        <td>{{ data_get($order, 'customer.phone') ?? '—' }}</td>
                        <td>{{ data_get($order, 'customer.address') ?? '—' }}@if (data_get($order, 'customer.address_reference'))<br>{{ data_get($order, 'customer.address_reference') }}@endif</td>
                        <td><div class="observations">{{ $order['notes'] ?? '' }}</div></td>
                        <td class="right">{{ isset($order['total_amount']) ? formatMoney($order['total_amount'], $document['country']) : '—' }}</td>
                    </tr>
                @endforeach
                <tr><th colspan="5" class="right">Total vendedor</th><td class="right"><strong>{{ $group['total'] === null ? '—' : formatMoney($group['total'], $document['country']) }}</strong></td></tr>
            </tbody>
        </table>
    </div>
@empty
    <h1>Preparación consolidada</h1><p>No hay pedidos registrados en este lote.</p>
    @if ($document['legacy'])<p class="warning">Lote anterior al histórico documental. Este documento se reconstruye con datos actuales y puede diferir del original.</p>@endif
@endforelse
</body></html>
