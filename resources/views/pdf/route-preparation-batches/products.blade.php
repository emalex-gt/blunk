<!doctype html>
<html lang="es"><head><meta charset="utf-8">
<style>@page { margin: 30pt; }</style>
@include('pdf.route-preparation-batches.styles')
</head><body>
@forelse ($document['groups'] as $group)
    @php $batchInfo = $group['document_batch'] ?? $document['snapshot']['batch'] ?? []; @endphp
    <div @class(['next-page' => !$loop->first])>
        <h1>Productos preparados · {{ $group['batch_label'] ?? 'Lote #'.($batchInfo['id'] ?? '—') }}</h1>
        <p>{{ data_get($batchInfo, 'business.name') ?? '—' }}</p>
        <p><strong>Zona o ruta:</strong> {{ data_get($batchInfo, 'zone.name') ?? '—' }} · <strong>Sucursal:</strong> {{ data_get($batchInfo, 'branch.name') ?? '—' }}</p>
        <p><strong>Vendedor:</strong> {{ $group['seller']['name'] ?? 'No disponible' }}</p>
        @if ($group['order_dates'])
            <p><strong>Fecha del pedido:</strong> {{ implode(' · ', $group['order_dates']) }}</p>
        @else
            <p><strong>Fecha de jornada:</strong> {{ data_get($batchInfo, 'work_day.work_date') ?? 'No disponible' }}</p>
            <p><strong>Fecha de preparación:</strong> {{ $group['prepared_at'] ?? $document['prepared_at'] ?? 'No disponible' }}</p>
        @endif
        <p><strong>Clientes distintos identificados:</strong> {{ $group['client_count'] }}@if ($group['unknown_clients']) · {{ $group['unknown_clients'] }} pedidos sin ID de cliente @endif</p>
        <p><strong>Ubicación:</strong> {{ $group['locations'] ? implode(' · ', $group['locations']) : 'No disponible' }}</p>
        <p>Sacó ruta <span class="write-in">&nbsp;</span> &nbsp; Revisó <span class="write-in">&nbsp;</span></p>
        @if ($document['legacy'])<p class="warning">Lote anterior al histórico documental. Este documento se reconstruye con datos actuales y puede diferir del original.</p>@endif
        <table>
            <thead>
                <tr>
                    <th scope="col" style="width: 47%">Nombre</th>
                    <th scope="col" style="width: 16%">Código</th>
                    <th scope="col" class="center" style="width: 11%">Cantidad</th>
                    <th scope="col" class="center" style="width: 9%">Revisado</th>
                    <th scope="col" class="center" style="width: 17%">Producto pendiente</th>
                </tr>
                <tr><th colspan="5">{{ $group['seller']['name'] ?? 'Vendedor no disponible' }}</th></tr>
            </thead>
            <tbody>
                @forelse ($group['products'] as $row)
                    <tr><td>{{ $row['product']['name'] ?? '—' }}</td><td>{{ $row['product']['code'] ?? '—' }}</td><td class="center">{{ \App\Services\Routes\RoutePreparationDocuments::quantity($row['quantity']) }}</td><td class="center"></td><td class="center"></td></tr>
                @empty
                    <tr><td colspan="5">No hay líneas de productos preparadas registradas.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@empty
    <h1>Productos preparados</h1><p>No hay pedidos registrados en este lote.</p>
    @if ($document['legacy'])<p class="warning">Lote anterior al histórico documental. Este documento se reconstruye con datos actuales y puede diferir del original.</p>@endif
@endforelse
</body></html>
