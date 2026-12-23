@php
    $hasFractionalQuantities = false;
    $showDiscount = false;
    foreach ($items as $item) {
        $hasFractionalQuantities = $hasFractionalQuantities || preg_match('/\.\d*[1-9]/', (string) $item->quantity) === 1;
        $showDiscount = $showDiscount || bccomp((string) ($item->discount_amount ?? '0'), '0', 2) === 1;
        if ($hasFractionalQuantities && $showDiscount) {
            break;
        }
    }
    $showGross = $hasFractionalQuantities && $showDiscount;
    $columnCount = 3 + (int) !$hasFractionalQuantities + (int) $showGross + (int) $showDiscount;
@endphp

<table class="sale-ticket-detail" data-sale-ticket-detail>
    <thead>
        <tr>
            <th scope="col" class="sale-ticket-quantity">Cant.</th>
            @unless ($hasFractionalQuantities)
                <th scope="col" class="sale-ticket-name">Nombre</th>
            @endunless
            <th scope="col">P.Unit.</th>
            @if ($showGross)
                <th scope="col">Bruto</th>
            @endif
            @if ($showDiscount)
                <th scope="col">Desc.</th>
            @endif
            <th scope="col">Total</th>
        </tr>
    </thead>
    @forelse ($items as $item)
        @include('sales.partials.commercial-item', ['presentation' => 'ticket'])
    @empty
        <tbody>
            <tr><td colspan="{{ $columnCount }}" class="sale-ticket-product">Sin artículos</td></tr>
        </tbody>
    @endforelse
</table>
