<?php

namespace Tests\Unit;

use App\Http\Controllers\SaleController;
use App\Support\CommercialMoney;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ValueError;

class CommercialMoneyTest extends TestCase
{
    #[DataProvider('frontendMultiplicationVectors')]
    #[DataProvider('boundaryVectors')]
    public function test_canonical_gross_matches_both_legacy_calculators(string $price, string $quantity, string $expected): void
    {
        $this->assertSame($expected, CommercialMoney::lineGross($price, $quantity));
        $this->assertLegacyParity($price, $quantity, $expected);
    }

    public static function frontendMultiplicationVectors(): array
    {
        // Multiplication vectors from tests/Frontend/money.test.cjs. The comma
        // case is normalized at the input boundary before entering PHP arithmetic.
        return [
            'fuel by volume' => ['31.50', '0.032', '1.01'],
            'whole quantity' => ['10', '1', '10.00'],
            ['10', '1.0001', '10.00'],
            ['10', '1.0004', '10.00'],
            ['10', '1.0005', '10.01'],
            ['10', '1.0006', '10.01'],
            ['10', '1.2345', '12.35'],
            ['10', '0.1005', '1.01'],
            ['10', '0.0005', '0.01'],
            ['1.005', '1', '1.01'],
            ['2.675', '1', '2.68'],
            ['99.99', '2.5000', '249.98'],
            ['0', '1.0005', '0.00'],
            'normalized decimal comma' => ['10.00', '1.0005', '10.01'],
            ['0.01', '0.5', '0.01'],
        ];
    }

    public static function boundaryVectors(): array
    {
        return [
            'zero quantity' => ['31.50', '0', '0.00'],
            'equivalent padded operands' => ['00031.50000000', '0000.0320', '1.01'],
            'under half cent at working scale' => ['0.00499999', '1', '0.00'],
            'exact half cent at working scale' => ['0.00500000', '1', '0.01'],
            'over half cent at working scale' => ['0.00500001', '1', '0.01'],
            'four-place price and quantity' => ['0.1234', '0.1250', '0.02'],
            'sale line limit' => ['99999999.99', '1', '99999999.99'],
            'quotation line limit' => ['9999999999.99', '1', '9999999999.99'],
            'last cent after rounding' => ['9999999999.99499999', '1', '9999999999.99'],
            'full-scale quantity below monetary limit' => ['0.00000001', '99999999999999.9999', '1000000.00'],
        ];
    }

    public function test_deterministic_price_and_quantity_matrix_matches_both_legacy_methods(): void
    {
        $prices = [
            '0', '0.00000001', '0.00499999', '0.00500000', '0.00500001', '0.01', '0.10', '0.335',
            '1', '1.005', '2.675', '10.00', '31.50', '42.15', '99.99', '9999.9999',
        ];
        $quantities = [
            '0', '0.0001', '0.0005', '0.001', '0.005', '0.0099', '0.0101', '0.032', '0.1', '0.125', '0.3333',
            '0.5', '0.9999', '1', '1.0001', '1.0005', '1.2345', '2.5000', '7', '99.9999', '1000',
        ];
        foreach ($prices as $price) {
            foreach ($quantities as $quantity) {
                $this->assertLegacyParity($price, $quantity, CommercialMoney::lineGross($price, $quantity));
            }
        }
    }

    public function test_adapting_existing_float_prices_preserves_the_original_decimal_conversion(): void
    {
        foreach ([0.0, 0.1234, 2.675, 31.50, 99999999.99] as $legacyPrice) {
            $quantity = '0.0320';
            $this->assertLegacyParity($legacyPrice, $quantity, CommercialMoney::lineGross((string) $legacyPrice, $quantity));
        }
    }

    public function test_rounding_each_line_preserves_the_difference_from_rounding_the_combined_quantity(): void
    {
        $line = CommercialMoney::lineGross('10', '1.0005');
        $combined = CommercialMoney::lineGross('10', '2.0010');

        $this->assertLegacyParity('10', '1.0005', $line);
        $this->assertLegacyParity('10', '2.0010', $combined);
        $this->assertSame('20.02', bcadd($line, $line, 2));
        $this->assertSame('20.01', $combined);
    }

    #[DataProvider('legacyCompatibilityOperands')]
    public function test_ordinary_adapter_preserves_legacy_results_and_float_type(float|string $price, string $quantity): void
    {
        $this->assertSame($this->originalQuotationLineAmount($price, $quantity), CommercialMoney::lineGrossForLegacy($price, $quantity));
    }

    public static function legacyCompatibilityOperands(): array
    {
        return [
            'resolved list price' => [31.50, '0.032'],
            'padded decimals' => ['00031.50000000', '0000.0320'],
            'price precision outside the new contract' => ['1.235000001', '1'],
            'quantity precision outside the new contract' => ['10', '1.00050'],
            'BCMath decimal without integer part' => ['.5', '0.1'],
            'POS column limit' => ['99999999.99', '1'],
            'quotation column limit' => ['9999999999.99', '1'],
            'operand exceeds new price range' => ['10000000000', '0.5'],
            'rounded amount exceeds new limit' => ['5000000000', '2'],
            'rounded amount carries beyond new limit' => ['9999999999.995', '1'],
        ];
    }

    #[DataProvider('scientificPrices')]
    public function test_ordinary_adapter_preserves_bcmath_rejection_of_scientific_notation(float|string $price): void
    {
        try {
            $this->originalQuotationLineAmount($price, '1');
            $this->fail('The legacy cast should produce an operand rejected by BCMath.');
        } catch (ValueError $exception) {
            $this->expectExceptionObject($exception);
        }

        CommercialMoney::lineGrossForLegacy($price, '1');
    }

    public static function scientificPrices(): array
    {
        return [['1e-5'], [0.00001]];
    }

    #[DataProvider('invalidOperands')]
    public function test_rejects_operands_outside_the_decimal_contract(mixed $price, mixed $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);
        CommercialMoney::lineGross($price, $quantity);
    }

    public static function invalidOperands(): array
    {
        return [
            'numeric float' => [31.50, '1'],
            'numeric integer' => ['31.50', 1],
            'negative price' => ['-0.01', '1'],
            'negative quantity' => ['1', '-1'],
            'comma without normalization' => ['10', '1,0005'],
            'scientific notation' => ['1.0E-5', '1'],
            'quantity precision' => ['1', '1.00001'],
            'price precision' => ['0.000000001', '1'],
            'quantity range' => ['1', '100000000000000'],
            'price range' => ['10000000000', '0'],
            'whitespace' => [' 1', '1'],
            'empty input' => ['', '1'],
        ];
    }

    #[DataProvider('overflowOperands')]
    public function test_rejects_amounts_that_do_not_fit_after_rounding(string $price, string $quantity): void
    {
        $this->expectException(OverflowException::class);
        CommercialMoney::lineGross($price, $quantity);
    }

    public static function overflowOperands(): array
    {
        return [
            'rounding carries into the next digit' => ['9999999999.995', '1'],
            'product exceeds the contract' => ['5000000000', '2'],
            'far beyond scaled integer capacity' => ['9999999999.99', '99999999999999.9999'],
        ];
    }

    private function assertLegacyParity(float|string $price, string $quantity, string $expected): void
    {
        $controller = new ReflectionClass(SaleController::class);
        $pos = $controller->getMethod('quantityLineAmount')->invoke($controller->newInstanceWithoutConstructor(), $price, $quantity);
        $quotation = $this->originalQuotationLineAmount($price, $quantity);
        foreach (['sale' => $pos, 'quotation' => $quotation] as $source => $legacy) {
            $this->assertIsFloat($legacy);
            $this->assertSame($expected, number_format($legacy, 2, '.', ''), "{$source}: {$price} × {$quantity}");
        }
        $this->assertSame($quotation, CommercialMoney::lineGrossForLegacy($price, $quantity));
    }

    // Frozen from QuotationController before COM-04. This must not call CommercialMoney.
    private function originalQuotationLineAmount(float|string $unitPrice, string $quantity): float
    {
        $amount = bcmul((string) $unitPrice, $quantity, 8);

        return (float) bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }
}
