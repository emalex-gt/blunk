<?php

namespace Tests\Feature;

use Tests\TestCase;

class ThermalTicketQuantityTest extends TestCase
{
    public function test_thermal_sale_tickets_keep_fractional_quantities_together(): void
    {
        foreach (['receipt-ticket', 'fel-ticket'] as $view) {
            $source = file_get_contents(resource_path("views/sales/{$view}.blade.php"));
            $this->assertStringContainsString("@include('sales.partials.commercial-ticket'", $source);
            $this->assertStringContainsString("@include('print.partials.ticket-styles')", $source);
        }

        $styles = view('print.partials.ticket-styles')->render();
        $this->assertSame(1, preg_match('/\.ticket-quantity\s*\{([^}]+)\}/', $styles, $quantityRule));
        $this->assertStringContainsString('overflow-wrap: normal !important;', $quantityRule[1]);
        $this->assertStringContainsString('white-space: nowrap;', $quantityRule[1]);
        $this->assertStringContainsString('word-break: normal;', $quantityRule[1]);

        foreach (['0.032000' => '0.032', '0.000100' => '0.0001', '10.0000' => '10'] as $quantity => $expected) {
            $ticket = view('sales.partials.commercial-ticket', [
                'items' => [(object) [
                    'product_name' => 'Producto de prueba',
                    'quantity' => $quantity,
                    'unit_price' => '10.00',
                    'total_before_discount' => null,
                    'discount_amount' => '0.00',
                    'total' => '0.32',
                ]],
                'settings' => null,
                'country' => 'GT',
            ])->render();

            $this->assertStringContainsString('<span class="ticket-quantity">'.$expected.'</span>', $ticket);
        }
    }
}
