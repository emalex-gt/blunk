<?php

namespace Tests\Unit;

use App\Services\Credits\CreditReservationAllocation;
use App\Services\Credits\CreditReservationCommercialInvoice;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreditReservationCommercialInvoiceTest extends TestCase
{
    public function test_inheritance_preserves_cr_3092_and_both_cr_3093_partial_cents(): void
    {
        $commercial = new CreditReservationCommercialInvoice;
        $allocation = new CreditReservationAllocation;
        $single = [
            'quantity' => '1.0000', 'unit_price' => '58.45', 'gross' => '58.45',
            'line_discount' => '0.45', 'general_discount' => '0.00', 'net' => '58.00',
        ];
        $checkout = $commercial->reservationTerms($single, []);
        $this->assertSame('58.45', $checkout['definitive']['gross']);
        $this->assertSame('0.45', $checkout['definitive']['line_discount']);
        $this->assertSame('58.00', $checkout['definitive']['net']);

        $original = [
            'quantity' => '2.0000', 'gross' => '116.90', 'line_discount' => '0.45',
            'general_discount' => '0.00', 'net' => '116.45',
        ];
        $first = $allocation->allocate($original, '1.0000');
        $second = $allocation->allocate($original, '1.0000', [$first]);
        $this->assertSame('0.23', $first['line_discount']);
        $this->assertSame('0.22', $second['line_discount']);
        $this->assertSame('58.22', $commercial->reservationTerms($first + ['unit_price' => '58.45'], [])['definitive']['net']);
        $this->assertSame('58.23', $commercial->reservationTerms($second + ['unit_price' => '58.45'], [])['definitive']['net']);
    }

    public function test_ferrymas_and_percentage_replacement_do_not_change_the_original_allocation(): void
    {
        $service = new CreditReservationCommercialInvoice;
        $original = [
            'quantity' => '90.0000', 'unit_price' => '9.85', 'gross' => '886.50',
            'line_discount' => '5.00', 'general_discount' => '0.00', 'net' => '881.50',
        ];
        $fixed = $service->reservationTerms($original, [
            'unit_price' => '9.67', 'line_discount' => ['type' => 'fixed', 'value' => '0.56', 'reason' => 'Ferrymas'],
        ]);
        $this->assertSame('870.30', $fixed['definitive']['gross']);
        $this->assertSame('869.74', $fixed['definitive']['net']);
        $this->assertSame('881.50', $fixed['original']['net']);

        $percent = $service->reservationTerms($original, [
            'unit_price' => '10.00', 'line_discount' => ['type' => 'percent', 'value' => '10.00', 'reason' => 'Sustitución'],
        ]);
        $this->assertSame('90.00', $percent['definitive']['line_discount']);
        $this->assertSame('810.00', $percent['definitive']['net']);
        $this->assertSame('5.00', $percent['original']['line_discount']);
    }

    public function test_additional_general_retains_the_original_even_at_zero_and_distributes_cents_by_stable_key(): void
    {
        $service = new CreditReservationCommercialInvoice;
        $terms = ['gross' => '10.10', 'line_discount' => '0.00', 'original_general_discount' => '0.10', 'net' => '10.00'];
        $lines = [['key' => 'b', 'terms' => $terms], ['key' => 'a', 'terms' => $terms]];
        $zero = $service->settle($lines, ['type' => 'fixed', 'value' => '0.00', 'reason' => 'Cero explícito']);
        $this->assertSame('0.20', $zero['totals']['original_general_discount']);
        $this->assertSame('20.00', $zero['totals']['net']);
        $result = $service->settle($lines, ['type' => 'fixed', 'value' => '0.01', 'reason' => 'Residuo']);
        $this->assertSame('0.00', $result['lines'][0]['additional_general_discount']);
        $this->assertSame('0.01', $result['lines'][1]['additional_general_discount']);
        $this->assertSame('19.99', $result['totals']['net']);
    }

    public function test_v2_validator_preserves_legitimate_inherited_partial_rounding(): void
    {
        $snapshot = [
            'quantity' => '1.0000', 'unit_price' => '42.15', 'gross' => '42.15',
            'line_discount' => '0.00', 'general_discount' => '0.00', 'net' => '42.15',
        ];
        $allocator = new CreditReservationAllocation;
        $first = $allocator->allocate($snapshot, '0.5000');
        $second = $allocator->allocate($snapshot, '0.5000', [$first]) + ['unit_price' => $snapshot['unit_price']];
        $terms = (new CreditReservationCommercialInvoice)->reservationTerms($second, []);

        $this->assertSame('21.07', $terms['definitive']['gross']);
        $this->assertTrue(CreditReservationCommercialInvoice::validDefinitiveTerms(
            2, $terms['definitive'], $terms['original'], '0.5000',
        ));
    }

    public function test_lower_price_cannot_silently_drop_inherited_discounts(): void
    {
        $this->expectException(ValidationException::class);
        (new CreditReservationCommercialInvoice)->reservationTerms([
            'quantity' => '1.0000', 'unit_price' => '10.00', 'gross' => '10.00',
            'line_discount' => '5.00', 'general_discount' => '1.00', 'net' => '4.00',
        ], ['unit_price' => '4.00']);
    }
}
