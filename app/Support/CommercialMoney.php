<?php

namespace App\Support;

use InvalidArgumentException;
use OverflowException;

final class CommercialMoney
{
    private const WORK_SCALE = 8;

    private const MAX_GROSS = '9999999999.99';

    /**
     * Accepts unsigned decimal strings with an integer part and an optional dot fraction.
     * Unit price allows 10 integer digits and 8 fractional digits, quantity 14 and 4.
     * Leading zeros and zero operands are accepted. Returns fixed-scale money as text.
     *
     * @throws InvalidArgumentException for invalid operands
     * @throws OverflowException if the rounded result exceeds numeric(12,2)
     */
    public static function lineGross(mixed $unitPrice, mixed $quantity): string
    {
        if (! is_string($unitPrice) || ! preg_match('/\A0*[0-9]{1,10}(?:\.[0-9]{1,8})?\z/', $unitPrice)) {
            throw new InvalidArgumentException('Unit price must be an unsigned decimal string with at most 10 integer and 8 fractional digits.');
        }

        if (! is_string($quantity) || ! preg_match('/\A0*[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', $quantity)) {
            throw new InvalidArgumentException('Quantity must be an unsigned decimal string with at most 14 integer and 4 fractional digits.');
        }

        $gross = self::roundedGross($unitPrice, $quantity);

        if (bccomp($gross, self::MAX_GROSS, 2) > 0) {
            throw new OverflowException('The rounded line gross exceeds numeric(12,2).');
        }

        return $gross;
    }

    public static function lineGrossForLegacy(float|string $unitPrice, string $quantity): float
    {
        $decimalPrice = (string) $unitPrice;

        try {
            return (float) self::lineGross($decimalPrice, $quantity);
        } catch (InvalidArgumentException|OverflowException) {
            // Only bypass the new contract's bounds. BCMath still decides which
            // operands it accepts and existing consumers own storage validation.
            return (float) self::roundedGross($decimalPrice, $quantity);
        }
    }

    private static function roundedGross(string $unitPrice, string $quantity): string
    {
        $amount = bcmul($unitPrice, $quantity, self::WORK_SCALE);

        return bcdiv(bcadd($amount, '0.005', self::WORK_SCALE), '1', 2);
    }
}
