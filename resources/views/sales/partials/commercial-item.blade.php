@php
    $quantity = (string) ($item->quantity ?? '0');
    $quantity = str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
    $quantity = $quantity === '' || $quantity === '-0' ? '0' : $quantity;
    $unitPrice = formatMoney($item->unit_price, $country);
    $gross = $item->total_before_discount;
    $net = $item->total_after_discount ?? $item->total;
    $discount = $item->discount_amount;
    $discountSign = $discount === null ? 0 : bccomp((string) $discount, '0', 2);
    $discountText = $discount === null ? '—' : ($discountSign > 0 ? '-' : '').formatMoney($discount, $country);
    $showNet = $discountSign !== 0 || ($gross !== null && bccomp((string) $gross, (string) $net, 2) !== 0);
@endphp

@if (($presentation ?? 'document') === 'ticket')
    @php
        $formatAmount = static fn ($value) => number_format((float) $value, 2, '.', ',');
        $ticketGross = $gross ?? ($showNet ? null : $net);
    @endphp
    <tbody>
        <tr>
            @unless ($hasFractionalQuantities)
                <td class="sale-ticket-quantity"><span class="ticket-quantity">{{ $quantity }}</span></td>
            @endunless
            <td @if ($hasFractionalQuantities) colspan="{{ $columnCount }}" @endif class="sale-ticket-product">
                @include('print.partials.product-identifiers', ['presentation' => 'ticket'])
                <div class="item-name">{{ $item->product_name }}</div>
            </td>
            @if ($hasFractionalQuantities)
                </tr>
                <tr>
                    <td class="sale-ticket-quantity"><span class="ticket-quantity">{{ $quantity }}</span></td>
            @endif
            <td>{{ $formatAmount($item->unit_price) }}</td>
            @if ($showGross)
                <td>{{ $ticketGross === null ? '—' : $formatAmount($ticketGross) }}</td>
            @endif
            @if ($showDiscount)
                <td>{{ $formatAmount($discount ?? 0) }}</td>
            @endif
            <td><strong>{{ $formatAmount($net) }}</strong></td>
        </tr>
    </tbody>
@else
    <tr>
        <td class="right">{{ $quantity }}</td>
        <td>{{ $item->product_name }}@include('print.partials.product-identifiers')</td>
        <td class="right">{{ $unitPrice }}</td>
        <td class="right">{{ $gross === null ? '—' : formatMoney($gross, $country) }}</td>
        <td class="right">{{ $discountText }}</td>
        <td class="right"><strong>{{ formatMoney($net, $country) }}</strong></td>
    </tr>
@endif
