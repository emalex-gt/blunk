<table>
    <thead>
        <tr>
            <th>Producto</th>
            <th class="right">Cant.</th>
            @if($document)
                <th class="right">Precio unitario</th>
                <th class="right">Descuento</th>
            @endif
            <th class="right">Pendiente</th>
        </tr>
    </thead>
    <tbody>
        @forelse($lines as $line)
            <tr>
                <td>
                    {{ $line['name'] }}
                    <div class="muted">{{ $line['reference'] }} · Código: {{ $line['code'] ?: '—' }}</div>
                    @unless($document)
                        <div class="muted">Precio: {{ formatMoney($line['unit_price'], $business->country) }}</div>
                        <div class="muted">Descuento: {{ $line['discount'] === null ? '—' : formatMoney($line['discount'], $business->country) }}</div>
                    @endunless
                </td>
                <td class="right">{{ str_contains((string) $line['quantity'], '.') ? rtrim(rtrim((string) $line['quantity'], '0'), '.') : $line['quantity'] }}</td>
                @if($document)
                    <td class="right">{{ formatMoney($line['unit_price'], $business->country) }}</td>
                    <td class="right">{{ $line['discount'] === null ? '—' : formatMoney($line['discount'], $business->country) }}</td>
                @endif
                <td class="right">{{ formatMoney($line['amount'], $business->country) }}</td>
            </tr>
        @empty
            <tr><td colspan="{{ $document ? 5 : 3 }}">No hay productos pendientes de facturar.</td></tr>
        @endforelse
    </tbody>
</table>
