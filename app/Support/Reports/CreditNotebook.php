<?php

namespace App\Support\Reports;

use App\Models\CustomerAccountMovement;
use App\Services\PaymentConfirmationService;
use App\Support\CsvSpreadsheet;

class CreditNotebook
{
    public const HEADINGS = ['Fecha', 'Cantidad', 'Descripción', 'Precio', 'Total', 'Saldo'];

    public static function rows(CustomerAccountMovement $movement, string $timezone, string $country, array $confirmations = []): iterable
    {
        $sale = $movement->type === 'charge' ? $movement->sale : null;
        $date = ($sale?->created_at ?? $movement->created_at)->setTimezone($timezone)->format('d/m/Y H:i');
        $row = [
            'date' => $date, 'quantity' => null, 'description' => '', 'unit_price' => null,
            'total' => null, 'balance' => null, 'movement_id' => $movement->id,
        ];
        $description = trim((string) $movement->description);

        if ($sale) {
            $document = format_sale_number($sale);
            yield array_replace($row, ['kind' => 'heading', 'description' => "Productos al crédito · {$document}"]);
            foreach ($sale->items as $item) {
                $lineDescription = $item->product_name;
                $discounts = array_filter([
                    'por línea' => $item->line_discount_amount ?? $item->discount_amount,
                    'general' => $item->general_discount_amount,
                ], fn ($discount) => $discount !== null && bccomp($discount, '0', 2) !== 0);
                foreach ($discounts as $label => $discount) {
                    $lineDescription .= " · Descuento {$label}: {$discount}";
                }

                yield array_replace($row, [
                    'kind' => 'product', 'description' => $lineDescription, 'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price, 'total' => $item->total_after_discount ?? $item->total,
                ]);
            }

            $status = $sale->status === 'cancelled' ? 'Anulada' : match ($sale->payment_status) {
                'paid' => 'Pagada',
                'partial' => 'Pago parcial',
                'unpaid' => 'Pendiente',
                default => 'No disponible',
            };
            yield array_replace($row, [
                'kind' => 'sale', 'description' => self::description(["{$document} · Estado actual: {$status}",
                    $description === "Venta al crédito {$document}" ? null : $description, $movement->notes]),
                'total' => $sale->total, 'balance' => $movement->balance_after,
            ]);

            return;
        }

        if ($movement->type === 'payment') {
            $payment = $movement->payment;
            preg_match('/\bAB-\d+\b/u', $description, $number);
            $document = $payment?->payment_number ? format_credit_payment_number($payment) : ($number[0] ?? 'AB-—');
            yield array_replace($row, ['kind' => 'heading', 'description' => "Abono al crédito · {$document}"]);

            $method = (string) ($movement->payment_method ?: $payment?->payment_method);
            $methods = array_column(PaymentConfirmationService::methods($country, 'customer_payment'), 'label', 'id');
            $methodLabel = $method !== '' ? ($methods[PaymentConfirmationService::canonicalMethod($method)] ?? $method) : null;
            $reference = $movement->reference ?: $payment?->reference;
            $description = self::description([
                $methodLabel,
                $reference ? "Referencia: {$reference}" : null,
                in_array($description, ['Abono', $document, "Abono {$document}", "Abono al crédito {$document}"], true) ? null : $description,
                $movement->notes,
                $payment?->notes,
            ]);
            yield array_replace($row, [
                'kind' => 'movement', 'description' => $description, 'balance' => $movement->balance_after,
                'total' => self::signedAmount($movement), 'payment_id' => $payment?->id,
                'confirmations' => $confirmations,
            ]);

            return;
        }

        $label = match ($movement->type) {
            'manual_adjustment' => 'Ajuste de saldo',
            'manual_adjustment_reversal' => 'Compensación de ajuste',
            'cancellation' => 'Anulación',
            'charge' => 'Cargo',
            default => 'Movimiento',
        };
        $description = self::description([
            $label,
            $movement->payment ? format_credit_payment_number($movement->payment) : null,
            $movement->sale ? format_sale_number($movement->sale) : null,
            $movement->description,
            $movement->notes,
        ]);
        yield array_replace($row, [
            'kind' => 'movement', 'description' => $description, 'balance' => $movement->balance_after,
            'total' => self::signedAmount($movement),
        ]);
    }

    private static function description(array $parts): string
    {
        return implode(' · ', array_unique(array_filter($parts, fn ($part) => filled($part))));
    }

    private static function signedAmount(CustomerAccountMovement $movement): string
    {
        return $movement->direction === 'credit' ? bcsub('0', $movement->amount, 2) : $movement->amount;
    }

    public static function csvCells(array $row): array
    {
        $description = self::description([$row['description'], ...array_map(
            fn (array $confirmation) => 'Confirmación: '.self::confirmationStatus($confirmation['status']),
            $row['confirmations'] ?? [],
        )]);

        return [$row['date'], $row['quantity'], CsvSpreadsheet::safeCell($description),
            $row['unit_price'], $row['total'], $row['balance']];
    }

    public static function confirmationStatus(string $status): string
    {
        return match ($status) {
            'confirmed' => 'Confirmada',
            'observed' => 'Observada',
            'cancelled' => 'Anulada',
            default => 'Pendiente',
        };
    }
}
