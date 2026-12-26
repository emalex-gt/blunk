<?php

namespace App\Services\Fel;

final class FelFiscalTotal
{
    public static function matchesCertified(mixed $submitted, mixed $certified): bool
    {
        $submitted = self::decimal($submitted);
        $certified = self::decimal($certified);
        if ($submitted === null || $certified === null) {
            return false;
        }

        if (strlen(explode('.', $submitted, 2)[1] ?? '') <= 2) {
            return bccomp($submitted, self::cents($certified), 2) === 0;
        }

        return $submitted === $certified;
    }

    public static function exact(mixed $left, mixed $right): bool
    {
        return ($left = self::decimal($left)) !== null && $left === self::decimal($right);
    }

    public static function cents(mixed $value): ?string
    {
        $decimal = self::decimal($value);

        // All FEL totals here are non-negative. Add half a cent and truncate.
        return $decimal === null ? null : bcadd(bcadd($decimal, '0.005', 3), '0', 2);
    }

    private static function decimal(mixed $value): ?string
    {
        // Frozen NUC payloads can contain JSON numbers. Use their decimal serialization.
        if (is_float($value) && is_finite($value)) {
            $value = json_encode($value);
        }
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^\d+(?:\.\d+)?$/D', (string) $value)) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', (string) $value, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = rtrim($fraction, '0');

        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }
}
