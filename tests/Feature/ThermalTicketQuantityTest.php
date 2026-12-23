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
        $this->assertMatchesRegularExpression(
            '/\.sale-ticket-detail th\.sale-ticket-quantity,\s*\.sale-ticket-detail td\.sale-ticket-quantity\s*\{\s*text-align:\s*center;\s*\}/',
            $styles,
        );

        foreach ([
            ['0.032000', '0.032', '0.00'],
            ['0.000100', '0.0001', '0.00'],
            ['10.0000', '10', '0.00'],
            ['10.0000', '10', '0.10'],
            ['0.032000', '0.032', '0.10'],
        ] as [$quantity, $expected, $discount]) {
            $ticket = view('sales.partials.commercial-ticket', [
                'items' => [(object) [
                    'product_name' => 'Producto de prueba',
                    'quantity' => $quantity,
                    'unit_price' => '10.00',
                    'total_before_discount' => null,
                    'discount_amount' => $discount,
                    'total' => '0.32',
                ]],
                'settings' => null,
                'country' => 'GT',
            ])->render();

            $document = new \DOMDocument();
            $document->loadHTML('<!doctype html><meta charset="utf-8">'.$ticket, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            $heading = $xpath->query('//table[@data-sale-ticket-detail]/thead/tr/th[@class="sale-ticket-quantity"]');
            $this->assertCount(1, $heading);
            $this->assertSame('Cant.', trim($heading->item(0)->textContent));
            $cells = $xpath->query('//table[@data-sale-ticket-detail]/tbody/tr/td[@class="sale-ticket-quantity"]');
            $this->assertCount(1, $cells);
            $span = $xpath->query('./span[@class="ticket-quantity"]', $cells->item(0));
            $this->assertCount(1, $span);
            $this->assertSame($expected, trim($span->item(0)->textContent));
            $this->assertCount($discount === '0.00' ? 0 : 1, $xpath->query('//th[normalize-space(.)="Desc."]'));
            if ($discount !== '0.00') {
                $this->assertCount(1, $xpath->query('../td[normalize-space(.)="0.10" and not(@class="sale-ticket-quantity")]', $cells->item(0)));
            }
        }
    }
}
