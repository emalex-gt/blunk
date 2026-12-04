<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $notebook ? 'Cuaderno de créditos' : 'Estado de cuenta' }} · {{ $customer->name }}</title>
    <style>
        body { font: 12px Arial, sans-serif; color: #111; margin: 20px; }
        h1 { font-size: 15px; margin: 0 0 5px; }
        p { margin: 4px 0; }
        table { width: 100%; margin-top: 8px; border-collapse: collapse; }
        thead { display: table-header-group; }
        th, td { padding: 3px 5px; border: 1px solid #bbb; text-align: left; vertical-align: top; }
        th { background: #eee; }
        .number { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .date { white-space: nowrap; }
        tr { break-inside: avoid; }
        .group { break-after: avoid; }
        @media print { .print-action { display: none; } body { margin: 0; } }
    </style>
</head>
<body>
    <button class="print-action" type="button" onclick="window.print()">Imprimir</button>
    <table>
        <thead>
            <tr><td colspan="6">
                <h1>{{ $notebook ? 'LISTA DE MOVIMIENTOS DEL CLIENTE' : 'ESTADO DE CUENTA DEL CLIENTE' }} {{ mb_strtoupper($customer->name) }}</h1>
                <p>{{ $documentScope }}</p>
                <p><strong>Saldo pendiente global actual</strong> {{ formatMoney($balance, $business->country) }}</p>
                <p>La columna Saldo muestra el saldo global acumulado. Los movimientos visibles corresponden a esta sucursal.</p>
            </td></tr>
            <tr>
                @foreach ($notebook ? \App\Support\Reports\CreditNotebook::HEADINGS : ['Fecha', 'Documento y descripción', 'Cargo', 'Abono', 'Saldo global', 'Usuario'] as $heading)
                    <th scope="col" @class(['number' => in_array($loop->index, $notebook ? [1, 3, 4, 5] : [2, 3, 4], true)])>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @if ($opening !== null)
                <tr><td colspan="{{ $notebook ? 5 : 4 }}"><strong>Saldo de arrastre</strong> · Último saldo global registrado en esta sucursal antes del bloque</td><td class="number">{{ formatMoney($opening, $business->country) }}</td>@unless ($notebook)<td></td>@endunless</tr>
            @endif
            @forelse ($rows as $row)
                @if (! $notebook)
                    <tr>
                        <td class="date">{{ $row->created_at->copy()->setTimezone($timezone)->format('d/m/Y H:i') }}</td>
                        <td>{{ $row->description }} @if ($row->notes)<br>{{ $row->notes }}@endif</td>
                        <td class="number">{{ $row->direction === 'debit' ? formatMoney($row->amount, $business->country) : '' }}</td>
                        <td class="number">{{ $row->direction === 'credit' ? formatMoney($row->amount, $business->country) : '' }}</td>
                        <td class="number">{{ formatMoney($row->balance_after, $business->country) }}</td>
                        <td>{{ $row->createdBy?->name ?? '—' }}</td>
                    </tr>
                @elseif ($row['kind'] === 'heading')
                    <tr class="group"><th colspan="6">{{ $row['description'] }} · {{ $row['date'] }}</th></tr>
                @else
                    <tr @style(['font-weight: bold' => $row['kind'] === 'sale'])>
                        <td class="date">{{ $row['date'] }}</td>
                        <td class="number">{{ $row['quantity'] === null ? '' : \App\Support\Inventory\ProductQuantityPolicy::signed($row['quantity']) }}</td>
                        <td>
                            {{ $row['description'] }}
                            @if ($row['payment_id'] ?? null)
                                @if ($canViewPayment)<a class="print-action" href="{{ route('credits.payments.show', $row['payment_id']) }}">Ver abono</a>@endif
                                @if ($canPrintPayment)<a class="print-action" href="{{ route('credits.payments.print', $row['payment_id']) }}">Reimprimir abono</a>@endif
                            @endif
                            @foreach ($row['confirmations'] ?? [] as $confirmation)
                                <span>Confirmación: {{ \App\Support\Reports\CreditNotebook::confirmationStatus($confirmation['status']) }}</span>
                                <a class="print-action" href="{{ route('payment-confirmations.show', $confirmation['id']) }}">Ver confirmación</a>
                            @endforeach
                        </td>
                        @foreach (['unit_price', 'total', 'balance'] as $field)
                            <td class="number">{{ $row[$field] === null ? '' : formatMoney($row[$field], $business->country) }}</td>
                        @endforeach
                    </tr>
                @endif
            @empty
                <tr><td colspan="6">No hay movimientos en este período.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
