<?php

namespace Tests\Feature;

use Tests\TestCase;

class SaleTicketProductPresentationTest extends TestCase
{
    public function test_ticket_identifiers_follow_the_enabled_settings_without_labels(): void
    {
        $codeOnly = $this->renderIdentifiers(showCode: true, showBarcode: false);
        $barcodeOnly = $this->renderIdentifiers(showCode: false, showBarcode: true);
        $both = $this->renderIdentifiers(showCode: true, showBarcode: true);
        $none = $this->renderIdentifiers(showCode: false, showBarcode: false);
        $missingBarcode = $this->renderIdentifiers(showCode: true, showBarcode: true, barcode: '');

        $this->assertStringContainsString('HARINA', $codeOnly);
        $this->assertStringNotContainsString('7501234567890', $codeOnly);
        $this->assertStringContainsString('7501234567890', $barcodeOnly);
        $this->assertStringNotContainsString('HARINA', $barcodeOnly);
        $this->assertStringNotContainsString('Código:', $both);
        $this->assertStringNotContainsString('Barras:', $both);
        $this->assertLessThan(strpos($both, '7501234567890'), strpos($both, 'HARINA'));
        $this->assertSame('', trim($none));
        $this->assertStringContainsString('HARINA', $missingBarcode);
        $this->assertStringNotContainsString('7501234567890', $missingBarcode);
    }

    public function test_sale_tickets_render_identifiers_before_the_full_product_name(): void
    {
        $this->withoutVite();

        $productName = 'Harina integral de trigo molida en piedra presentación familiar de 2 kg';
        $data = [
            'sale' => (object) ['id' => 1, 'status' => 'completed', 'total' => '8.50'],
            'business' => null,
            'company' => ['name' => 'Empresa de prueba', 'address' => '', 'tax_id' => '1234567'],
            'customer' => ['name' => 'Consumidor Final', 'tax_id' => 'CF'],
            'attendedBy' => 'Usuario de prueba',
            'createdAtLocal' => null,
            'delivery' => [],
            'payments' => [],
            'settings' => (object) ['show_product_code_on_receipts' => true, 'show_product_barcode_on_receipts' => true],
            'items' => [(object) [
                'product' => (object) ['code' => 'HARINA', 'barcode' => '7501234567890'],
                'product_name' => $productName,
                'quantity' => '1.0000',
                'unit_price' => '8.50',
                'total_before_discount' => '8.50',
                'discount_amount' => '0.00',
                'total' => '8.50',
            ]],
            'fel' => [
                'series' => 'A', 'number' => '1', 'uuid' => '851D92FD-166F-4CFE-925C-ADC0ABB4260D',
                'qr_url' => null, 'qr_unavailable_reason' => 'QR no disponible',
                'certifier_tax_id' => 'No disponible', 'certifier_name' => 'No disponible', 'certified_at' => null,
            ],
            'iva' => '0.91',
            'total' => '8.50',
        ];

        foreach (['sales.receipt-ticket', 'sales.fel-ticket'] as $view) {
            $document = new \DOMDocument();
            $document->loadHTML(view($view, $data)->render(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            $table = $xpath->query('//table[@data-sale-ticket-detail]')->item(0);
            $this->assertNotNull($table, $view);
            $this->assertCount(2, $xpath->query('.//*[@class="sale-ticket-quantity"]', $table), $view);
            $quantity = $xpath->query('./tbody/tr/td[@class="sale-ticket-quantity"]/span[@class="ticket-quantity"]', $table);
            $this->assertCount(1, $quantity, $view);
            $this->assertSame('1', trim($quantity->item(0)->textContent), $view);
            $this->assertCount(2, $xpath->query('./tbody/tr/td[normalize-space(.)="8.50" and not(@class="sale-ticket-quantity")]', $table), $view);
            $description = $xpath->query('//table[@data-sale-ticket-detail]/tbody/tr/td[@class="sale-ticket-product"]');
            $this->assertCount(1, $description, $view);
            $labels = $xpath->query('./div[contains(@class, "item-identifiers")]/div | ./div[@class="item-name"]', $description->item(0));

            $this->assertSame(
                ['HARINA', '7501234567890', $productName],
                array_map(static fn (\DOMNode $node): string => trim($node->textContent), iterator_to_array($labels)),
                $view,
            );
        }
    }

    private function renderIdentifiers(bool $showCode, bool $showBarcode, string $barcode = '7501234567890'): string
    {
        return view('print.partials.product-identifiers', [
            'item' => (object) [
                'product' => (object) ['code' => 'HARINA', 'barcode' => $barcode],
            ],
            'settings' => (object) [
                'show_product_code_on_receipts' => $showCode,
                'show_product_barcode_on_receipts' => $showBarcode,
            ],
            'presentation' => 'ticket',
        ])->render();
    }
}
