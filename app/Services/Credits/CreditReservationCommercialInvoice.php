<?php

namespace App\Services\Credits;

use App\Models\SaleItem;
use Illuminate\Validation\ValidationException;

/** Builds checkout money without changing the original allocation. */
final class CreditReservationCommercialInvoice
{
    public const VERSION = 2;
    public const ORIGINAL_FIELDS = ['unit_price', 'gross', 'line_discount', 'general_discount', 'net'];
    private const DEFINITIVE_FIELDS = ['unit_price', 'gross', 'line_discount', 'original_general_discount', 'additional_general_discount', 'net'];

    public static function enabled(): bool
    {
        return (bool) config('credit-reservations.commercial_invoice_v2');
    }

    public function reservationTerms(array $plan, array $changes, bool $replaceGeneral = false): array
    {
        $original = array_intersect_key($plan, array_flip(self::ORIGINAL_FIELDS));
        $price = isset($changes['unit_price']) ? bcadd((string) $changes['unit_price'], '0', 2) : $original['unit_price'];
        $gross = bccomp($price, $original['unit_price'], 2) === 0 ? $original['gross'] : self::round(bcmul($price, $plan['quantity'], 8));
        $override = $changes['line_discount'] ?? null;
        $line = $override === null ? $original['line_discount'] : self::discount($override, $gross);
        $inheritedGeneral = $replaceGeneral ? '0.00' : $original['general_discount'];
        $net = bcsub(bcsub($gross, $line, 2), $inheritedGeneral, 2);
        if (bccomp($net, '0', 2) < 0 || ($override !== null && bccomp($line, '0', 2) > 0 && bccomp($line, $gross, 2) >= 0)) {
            throw ValidationException::withMessages(['items' => 'El precio definitivo no admite los descuentos de la línea. Ajusta el precio o sustituye el descuento de línea.']);
        }

        return [
            'commercial_contract_version' => self::VERSION,
            'original' => $original,
            'definitive' => [
                'unit_price' => $price, 'gross' => $gross, 'line_discount' => $line,
                'original_general_discount' => $inheritedGeneral, 'additional_general_discount' => '0.00',
                'unit_price_overridden' => isset($changes['unit_price']), 'line_discount_override' => $override, 'net' => $net,
            ],
        ];
    }

    /** @param list<array{key:string, terms:array}> $lines */
    public function settle(array $lines, ?array $general, ?array $replacement = null): array
    {
        $totals = ['gross' => '0.00', 'line_discount' => '0.00', 'original_general_discount' => '0.00', 'additional_general_discount' => '0.00', 'net' => '0.00'];
        if ($replacement !== null) {
            if ($replacement['type'] === 'percent' && bccomp($replacement['value'], '100', 2) >= 0) {
                throw ValidationException::withMessages(['reservation_general_discount.value' => 'El descuento general debe ser menor que el 100 %.']);
            }
            $reserved = array_filter($lines, fn ($line) => isset($line['plan']['original']));
            if ($reserved === []) {
                throw ValidationException::withMessages(['reservation_general_discount' => 'Selecciona líneas de reserva con snapshot comercial para cambiar su descuento general.']);
            }
            $totals['replacement_general_discount'] = '0.00';
            $shares = $this->allocateGeneral($reserved, $replacement, 'reservation_general_discount.value', 'sustituto');
            foreach ($shares as $index => $share) {
                $terms = &$lines[$index]['terms'];
                $terms['replacement_general_discount'] = $share;
                $terms['general_discount_override'] = $replacement;
                $terms['net'] = bcsub($terms['net'], $share, 2);
                unset($terms);
            }
        }

        $shares = $this->allocateGeneral($lines, $general, 'discount.value', 'adicional');
        foreach ($lines as $index => &$line) {
            $terms = &$line['terms'];
            $terms['additional_general_discount'] = $shares[$index];
            $terms['net'] = bcsub($terms['net'], $shares[$index], 2);
            if ($general !== null && bccomp($shares[$index], '0', 2) > 0) {
                $terms['additional_general_terms'] = $general;
            }
            foreach ($totals as $key => $value) {
                $totals[$key] = bcadd($value, $terms[$key] ?? '0.00', 2);
            }
            unset($terms);
        }
        unset($line);

        return ['lines' => array_column($lines, 'terms'), 'totals' => $totals];
    }

    private function allocateGeneral(array $lines, ?array $discount, string $field, string $label): array
    {
        $eligible = '0.00';
        foreach ($lines as $line) {
            $eligible = bcadd($eligible, $line['terms']['net'], 2);
        }
        $amount = $discount === null ? '0.00' : self::discount($discount, $eligible);
        if (bccomp($amount, '0', 2) > 0 && bccomp($amount, $eligible, 2) >= 0) {
            throw ValidationException::withMessages([$field => "El descuento general {$label} debe ser menor que la base restante."]);
        }

        // Allocate integral cents; larger remainders win, with a durable
        // cart line key as the tie-breaker.
        $base = bcmul($eligible, '100', 0);
        $cents = bcmul($amount, '100', 0);
        $residue = $cents;
        $shares = [];
        $order = [];
        foreach ($lines as $index => $line) {
            $numerator = bcmul($cents, bcmul($line['terms']['net'], '100', 0), 0);
            $shares[$index] = $base === '0' ? '0' : bcdiv($numerator, $base, 0);
            $residue = bcsub($residue, $shares[$index], 0);
            $order[] = ['index' => $index, 'remainder' => $base === '0' ? '0' : bcmod($numerator, $base), 'key' => $line['key']];
        }
        usort($order, fn ($a, $b) => bccomp($b['remainder'], $a['remainder'], 0) ?: [$a['key'], $a['index']] <=> [$b['key'], $b['index']]);
        for ($i = 0; $i < (int) $residue; $i++) {
            $index = $order[$i]['index'];
            $shares[$index] = bcadd($shares[$index], '1', 0);
        }

        foreach ($shares as $index => $share) {
            $shares[$index] = bcdiv($share, '100', 2);
            if (bccomp($shares[$index], '0', 2) > 0 && bccomp($shares[$index], $lines[$index]['terms']['net'], 2) >= 0) {
                throw ValidationException::withMessages([$field => "El descuento general {$label} agota el importe elegible de una línea."]);
            }
        }

        return $shares;
    }

    public static function effectiveGeneralDiscount(array $terms): string
    {
        return bcadd(bcadd($terms['original_general_discount'], $terms['replacement_general_discount'] ?? '0.00', 2),
            $terms['additional_general_discount'], 2);
    }

    public static function assertMatchesSaleItem(array $line, SaleItem $item): void
    {
        $terms = $line['definitive'] ?? [];
        if (! self::validDefinitiveTerms($line['commercial_contract_version'] ?? null, $terms, $line['original'] ?? [], (string) $item->quantity)) {
            throw ValidationException::withMessages(['items' => 'El plan de facturación v2 contiene importes definitivos incompletos o inconsistentes.']);
        }
        $general = self::effectiveGeneralDiscount($terms);
        $values = [
            [$terms['unit_price'], $item->unit_price], [$terms['gross'], $item->total_before_discount],
            [$terms['line_discount'], $item->line_discount_amount], [$general, $item->general_discount_amount],
            [$terms['net'], $item->total_after_discount], [$terms['net'], $item->total],
            [bcadd($terms['line_discount'], $general, 2), $item->discount_amount],
        ];
        foreach ($values as [$expected, $actual]) {
            if ($actual === null || bccomp($expected, (string) $actual, 2) !== 0) {
                throw ValidationException::withMessages(['items' => 'El importe definitivo de la reserva no coincide con la línea de venta.']);
            }
        }
    }

    public static function validDefinitiveTerms(mixed $version, mixed $terms, array $original, string $quantity): bool
    {
        if ($version !== self::VERSION || ! is_array($terms)
            || ! preg_match('/\A\d+(?:\.\d{1,4})?\z/', $quantity) || bccomp($quantity, '0', 4) <= 0) {
            return false;
        }
        foreach (self::DEFINITIVE_FIELDS as $field) {
            if (! self::isMoney($terms[$field] ?? null)) {
                return false;
            }
        }
        foreach (self::ORIGINAL_FIELDS as $field) {
            if (! self::isMoney($original[$field] ?? null)) {
                return false;
            }
        }

        $changedPrice = bccomp($terms['unit_price'], $original['unit_price'], 2) !== 0;
        // An inherited partial can differ by one cent from quantity × price.
        $gross = $changedPrice ? self::round(bcmul($terms['unit_price'], $quantity, 8)) : $original['gross'];
        $replacement = $terms['general_discount_override'] ?? null;
        if ($replacement !== null && (! is_array($replacement)
            || ! in_array($replacement['type'] ?? null, ['percent', 'fixed'], true)
            || ! self::isMoney($replacement['value'] ?? null)
            || ! is_string($replacement['reason'] ?? null) || trim($replacement['reason']) === ''
            || ($replacement['type'] === 'percent' && bccomp($replacement['value'], '100', 2) >= 0)
            || ! self::isMoney($terms['replacement_general_discount'] ?? null)
            || (bccomp($replacement['value'], '0', 2) === 0 && bccomp($terms['replacement_general_discount'], '0', 2) !== 0))) {
            return false;
        }
        if ($replacement === null && array_key_exists('replacement_general_discount', $terms)) {
            return false;
        }
        $general = self::effectiveGeneralDiscount($terms);
        $override = $terms['line_discount_override'] ?? null;
        if ($override !== null && (! is_array($override)
            || ! in_array($override['type'] ?? null, ['percent', 'fixed'], true)
            || ! self::isMoney($override['value'] ?? null)
            || ($override['type'] === 'percent' && bccomp($override['value'], '100', 2) > 0))) {
            return false;
        }
        $lineDiscount = $override === null ? $original['line_discount'] : self::discount($override, $gross);

        return (! $changedPrice || (($terms['unit_price_overridden'] ?? null) === true && bccomp($terms['unit_price'], '0', 2) > 0))
            && bccomp($original['gross'], bcadd(bcadd($original['line_discount'], $original['general_discount'], 2), $original['net'], 2), 2) === 0
            && bccomp($terms['gross'], $gross, 2) === 0
            && bccomp($terms['line_discount'], $lineDiscount, 2) === 0
            && ($override === null || bccomp($lineDiscount, '0', 2) === 0 || bccomp($lineDiscount, $gross, 2) < 0)
            && bccomp($terms['original_general_discount'], $replacement === null ? $original['general_discount'] : '0.00', 2) === 0
            && bccomp($terms['gross'], bcadd(bcadd($terms['line_discount'], $general, 2), $terms['net'], 2), 2) === 0;
    }

    public static function assertOriginal(array $line, array $expected): void
    {
        foreach (self::ORIGINAL_FIELDS as $field) {
            $value = $line['original'][$field] ?? null;
            if (! self::isMoney($value) || ! self::isMoney($expected[$field] ?? null) || bccomp($value, $expected[$field], 2) !== 0) {
                throw ValidationException::withMessages(['items' => 'La asignación original de la reserva cambió o está incompleta.']);
            }
        }
    }

    private static function isMoney(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\d+(?:\.\d{1,2})?\z/', $value) === 1;
    }

    private static function discount(array $discount, string $base): string
    {
        if ($discount['type'] === 'percent' && bccomp((string) $discount['value'], '100', 2) > 0) {
            throw ValidationException::withMessages(['items' => 'El porcentaje de descuento no puede superar el 100 %.']);
        }

        return $discount['type'] === 'percent'
            ? self::round(bcdiv(bcmul($base, (string) $discount['value'], 8), '100', 8))
            : bcadd((string) $discount['value'], '0', 2);
    }

    private static function round(string $amount): string
    {
        return bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }
}
