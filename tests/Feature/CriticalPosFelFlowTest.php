<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Branch;
use App\Models\BranchProductPrice;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\Category;
use App\Models\CreditCustomerTransfer;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Customer;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditPayment;
use App\Models\CustomerCreditPaymentAllocation;
use App\Models\CustomerTaxLookup;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\FelReconciliationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\OperationIdempotencyKey;
use App\Models\ProductBranchStock;
use App\Models\ProductPrice;
use App\Models\Purchase;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\TenantFelPhrase;
use App\Models\TenantFelSetting;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Services\Fel\FelPrintIdentity;
use App\Services\Fel\FelProviderRejectedException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use App\Services\Fel\Providers\Digifact\DigifactNucJsonBuilder;
use App\Services\BranchAccessService;
use App\Services\Credits\CreditReservationInvoicePlanService;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Support\BranchInventory;
use App\Support\BusinessLogo;
use App\Support\Credits;
use App\Support\GuatemalaLocations;
use App\Support\FelPhraseRenderer;
use App\Support\FelVerificationQr;
use App\Support\GuatemalaPostalCodes;
use App\Support\IdempotencyService;
use App\Support\ManualPricePolicy;
use App\Support\Permissions;
use App\Support\StockAvailability;
use Endroid\QrCode\QrCodeInterface;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\WriterInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\Support\DigifactRecoveryEvidence;
use Tests\TestCase;

class CriticalPosFelFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(
            'pgsql',
            DB::connection()->getDriverName(),
            'Critical POS/FEL feature tests must run on PostgreSQL. Copy .env.testing.example to .env.testing and use composer test:pgsql.'
        );

        Permissions::syncDefaults();
    }

    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } finally {
            parent::tearDown();
        }
    }

    public function test_pos_sale_basic_flow_creates_lines_payment_and_deducts_integer_stock(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: 2, total: 200));

        $response->assertRedirect(route('sales.create'));
        $response->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->firstOrFail();
        $line = SaleItem::query()->where('sale_id', $sale->id)->firstOrFail();
        $payment = SalePayment::query()->where('sale_id', $sale->id)->firstOrFail();

        $this->assertSame('2.0000', $line->quantity);
        $this->assertSame('200.00', (string) $sale->total);
        $this->assertSame('cash', $payment->method);
        $this->assertSame('200.00', (string) $payment->amount);
        $this->assertSame(8.0, (float) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
    }

    public function test_pos_sale_rejects_decimal_quantities(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $payload = $this->salePayload($product, quantity: '1.5', total: 150);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload);

        $response->assertRedirect(route('sales.create'));
        $response->assertSessionHasErrors(['items.0.quantity']);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_sale_persists_decimal_quantity_and_exact_stock_for_a_decimal_product(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: '1.2500', total: 52.69))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $line = SaleItem::query()->where('sale_id', $sale->id)->sole();

        $this->assertSame('1.2500', $line->quantity);
        $this->assertSame('52.69', (string) $sale->total);
        $this->assertSame('8.7500', (string) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
        $this->assertDatabaseHas('stock_movements', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity' => '-1.2500',
        ]);
    }

    public function test_pos_reprices_a_fuel_sized_quantity_by_volume_and_requires_the_rounded_total(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 31.50);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: '0.032', total: 1.00))
            ->assertRedirect(route('sales.create'))->assertSessionHasErrors('payments');
        $this->assertDatabaseMissing('sales', ['business_id' => $business->id]);
        $this->assertDatabaseMissing('stock_movements', ['business_id' => $business->id, 'product_id' => $product->id, 'type' => 'sale']);

        $payload = $this->salePayload($product, quantity: '0.032', total: 1.01);
        $payload['payments'] = [['method' => 'cash', 'amount' => '0.50'], ['method' => 'card', 'amount' => '0.51']];
        $this->post(route('sales.store'), $payload)->assertRedirect(route('sales.create'))->assertSessionHasNoErrors();
        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $line = $sale->items()->sole();
        $this->assertSame('1.01', $sale->total);
        $this->assertSame('0.0320', $line->quantity);
        $this->assertSame('31.50', $line->unit_price);
        $this->assertSame('1.01', $line->total);
        $this->assertSame(['card' => '0.51', 'cash' => '0.50'], $sale->payments()->orderBy('method')->pluck('amount', 'method')->all());
        $this->assertDatabaseHas('cash_movements', ['business_id' => $business->id, 'type' => 'sale_cash', 'amount' => '0.50', 'reference_id' => $sale->id]);
        $this->assertDatabaseHas('stock_movements', ['business_id' => $business->id, 'product_id' => $product->id, 'type' => 'sale', 'quantity' => '-0.0320']);
    }

    public function test_fractional_quantity_linked_to_an_integer_credit_reservation_is_rejected_before_commercial_effects(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 2))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $this->openCashRegister($business, $user);

        $payload = $this->salePayload($product, quantity: '1.5', total: 150, customer: $line->receipt()->firstOrFail()->customer()->firstOrFail()->only(['id', 'name', 'doc_type', 'doc_number', 'country']), itemOverrides: [
            'credit_line_id' => $line->id,
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors(['items' => 'Este producto solo permite cantidades enteras.']);

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertSame('2.0000', $line->fresh()->qty_pending);
    }

    public function test_payment_confirmation_appears_after_fel_finalization_and_not_at_certification(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $business->tenantSetting->update(['payment_confirmations_enabled' => true, 'payment_confirmation_methods' => ['sale' => ['cash']]]);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);
        $certify = $this->successfulIntentCertification('UUID-ADMIN-CHECK');
        $this->mockRealIntentPayload(function () use ($certify) {
            $this->assertDatabaseCount('payment_confirmations', 0);
            $this->assertDatabaseMissing('fiscal_document_intents', ['status' => FiscalDocumentIntent::FINALIZED]);

            return $certify();
        });

        $payload = $this->salePayload($product, 1, 100, 'invoice', [
            'name' => 'Consumidor Final', 'doc_type' => 'CF', 'doc_number' => 'CF',
            'country' => 'GT', 'consumidor_final' => true,
        ]);
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $sale = Sale::query()->findOrFail($intent->finalized_sale_id);
        $this->assertDatabaseCount('payment_confirmations', 1);
        $this->assertDatabaseHas('payment_confirmations', [
            'operation_type' => 'sale', 'operation_id' => $sale->id, 'component_id' => $sale->payments()->sole()->id,
            'payment_method' => 'cash', 'amount' => 100,
        ]);
    }

    public function test_direct_fel_sale_preserves_a_decimal_quantity_in_the_payload_snapshot_sale_and_stock(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-DECIMAL-FEL'));

        $payload = $this->salePayload($product, quantity: '1.1250', total: 47.42, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $line = SaleItem::query()->where('sale_id', $sale->id)->sole();

        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->assertSame('1.125', data_get($intent->operation_payload, 'items.0.quantity'));
        $this->assertIsFloat(data_get($intent->fiscal_payload, 'Items.0.Qty'));
        $this->assertSame(1.125, data_get($intent->fiscal_payload, 'Items.0.Qty'));
        $this->assertSame('1.1250', $line->quantity);
        $this->assertSame('8.8750', (string) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
        $this->assertDatabaseHas('stock_movements', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity' => '-1.1250',
        ]);
        $this->assertDatabaseHas('sale_payments', ['sale_id' => $sale->id, 'amount' => 47.42]);
        $this->assertDatabaseHas('stock_reservations', ['source_id' => $intent->id, 'quantity' => '1.1250', 'status' => 'consumed']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ferrymasLineDiscountCases')]
    public function test_ferrymas_pos_line_discount_preserves_manual_price_and_fel_totals(
        ?array $generalDiscount,
        array $expected,
    ): void {
        Http::preventStrayRequests();
        [$business, $user] = $this->tenant(
            modules: ['pos', 'cash_register', 'discounts', 'fel_gt'],
            role: 'owner',
            allowManualPrice: true,
            allowInvoices: true,
        );
        TenantSetting::query()->where('business_id', $business->id)->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_PRICE_DISCOUNT,
            'manual_price_max_discount_percent' => 50,
        ]);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $this->openCashRegister($business, $user);
        $buyerName = 'Comprador sintético';
        $buyerNit = '57289085';
        $buyer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => $buyerName,
            'doc_type' => 'NIT',
            'doc_number' => $buyerNit,
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
            'tax_lookup_payload' => ['NIT' => $buyerNit, 'NOMBRE' => $buyerName],
        ]);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-FERRYMAS-LINE-DISCOUNT'));

        $iron = $this->product($business, name: 'HIERRO GR.40 7/32', stock: 100, salePrice: 9.85);
        // The remaining product, buyer and reasons are synthetic.
        $synthetic = $this->product($business, name: 'Complemento sintético', salePrice: 15296.21);
        $synthetic->update(['allow_decimal_quantity' => true]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $iron,
                quantity: 90,
                total: (float) $expected['invoice_total'],
                documentType: 'invoice',
                customer: [
                    'id' => $buyer->id,
                    'name' => $buyer->name,
                    'doc_type' => $buyer->doc_type,
                    'doc_number' => $buyer->doc_number,
                    'country' => $buyer->country,
                ],
                items: [
                    [
                        'product' => $iron,
                        'quantity' => 90,
                        'price_source' => 'manual',
                        'manual_price' => true,
                        'unit_price' => 9.67,
                        'line_discount_amount' => 0.56,
                        'line_discount_reason' => 'Ajuste de prueba',
                    ],
                    ['product' => $synthetic, 'quantity' => '1.2500'],
                ],
                discount: $generalDiscount,
            ))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $lines = $sale->items()->get()->keyBy('product_id');
        $line = $lines->get($iron->id);

        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->assertNull($sale->quotation_id);
        $this->assertSame('19990.56', $sale->subtotal_before_discount);
        $this->assertSame($expected['invoice_total'], $sale->total);
        $this->assertSame($expected['invoice_total'], (string) $sale->payments()->sole()->amount);
        $this->assertSame('90.0000', $line->quantity);
        $this->assertSame('9.85', $line->original_price);
        $this->assertSame('9.67', $line->unit_price);
        $this->assertTrue($line->manual_price);
        $this->assertSame('870.30', $line->total_before_discount);
        $this->assertSame('0.56', $line->line_discount_amount);
        $this->assertSame($expected['iron_general_discount'], $line->general_discount_amount);
        $this->assertSame($expected['iron_total'], $line->total_after_discount);
        $this->assertSame($expected['synthetic_general_discount'], $lines->get($synthetic->id)->general_discount_amount);

        $fiscalItems = collect($intent->fiscal_payload['Items'])->keyBy('Description');
        $fiscalLine = $fiscalItems->get($iron->name);
        $this->assertEquals(90, $fiscalLine['Qty']);
        $this->assertSame(9.67, $fiscalLine['Price']);
        $this->assertEquals($expected['iron_discount'], data_get($fiscalLine, 'Discounts.Discount.0.Amount'));
        $this->assertSame($expected['iron_taxable'], data_get($fiscalLine, 'Taxes.Tax.0.TaxableAmount'));
        $this->assertSame($expected['iron_vat'], data_get($fiscalLine, 'Taxes.Tax.0.Amount'));
        $this->assertEquals((float) $expected['iron_total'], data_get($fiscalLine, 'Totals.TotalItem'));
        $this->assertSame(1.25, $fiscalItems->get($synthetic->name)['Qty']);
        $this->assertEquals((float) $expected['invoice_total'], data_get($intent->fiscal_payload, 'Totals.GrandTotal.InvoiceTotal'));
        $this->assertSame($expected['invoice_vat'], data_get($intent->fiscal_payload, 'Totals.TotalTaxes.TotalTax.0.Amount'));
    }

    public static function ferrymasLineDiscountCases(): array
    {
        return [
            'known line and sale totals' => [null, [
                'invoice_total' => '19990.00',
                'invoice_vat' => 2141.79,
                'iron_general_discount' => '0.00',
                'iron_discount' => 0.56,
                'iron_total' => '869.74',
                'iron_taxable' => 776.5536,
                'iron_vat' => 93.1864,
                'synthetic_general_discount' => '0.00',
            ]],
            'with a synthetic general discount' => [['type' => 'fixed', 'value' => 10, 'reason' => 'Ajuste general de prueba'], [
                'invoice_total' => '19980.00',
                'invoice_vat' => 2140.71,
                'iron_general_discount' => '0.44',
                'iron_discount' => 1,
                'iron_total' => '869.30',
                'iron_taxable' => 776.1607,
                'iron_vat' => 93.1393,
                'synthetic_general_discount' => '9.56',
            ]],
        ];
    }

    public function test_direct_fel_sale_rejects_fractional_quantities_for_integer_products_and_precision_above_four_decimals(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        foreach (['1.25', '1.00001'] as $quantity) {
            $this->actingAs($user)
                ->from(route('sales.create'))
                ->post(route('sales.store'), $this->salePayload($product, quantity: $quantity, total: 100, documentType: 'invoice', customer: [
                    'name' => 'Consumidor Final',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ]))
                ->assertRedirect(route('sales.create'))
                ->assertSessionHasErrors('items.0.quantity');
        }

        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_decimal_fel_idempotency_canonicalizes_equivalent_quantities_and_rejects_a_different_quantity(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-DECIMAL-IDEMPOTENCY'));

        $payload = $this->salePayload($product, quantity: '1.0', total: 42.15, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ]);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $equivalent = $payload;
        $equivalent['items'][0]['quantity'] = '1.0000';
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $equivalent)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $different = $payload;
        $different['items'][0]['quantity'] = '1.125';
        $different['payments'][0]['amount'] = 47.42;
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $different)
            ->assertStatus(409);

        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame('9.0000', (string) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
    }

    public function test_certified_decimal_fel_intent_keeps_its_hold_when_local_finalization_fails(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $this->mockRealIntentPayload(function () use ($session): array {
            $session->update(['status' => 'closed']);

            return [
                'request_payload' => [],
                'response_payload' => ['RESPONSE' => [['UUID' => 'UUID-DECIMAL-FINALIZATION', 'Serie' => 'A', 'Numero' => '1']]],
                'identifiers' => ['uuid' => 'UUID-DECIMAL-FINALIZATION', 'series' => 'A', 'number' => '1', 'certification_date' => now()],
                'issued_at' => now(),
            ];
        });

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: '1.1250', total: 112.50, documentType: 'invoice', customer: [
                'name' => 'Consumidor Final',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'country' => 'GT',
                'consumidor_final' => true,
            ]))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('document_type');

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $intent->status);
        $this->assertNotNull($intent->last_finalization_error);
        $this->assertSame('1.125', data_get($intent->operation_payload, 'items.0.quantity'));
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_items', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('stock_reservations', ['source_id' => $intent->id, 'quantity' => '1.1250', 'status' => 'active']);
    }

    public function test_finalized_fel_sale_can_be_verified_before_a_local_pos_draft_is_restored(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->assertTrue(Permissions::userHas($user, Permissions::POS_SELL));
        $this->assertFalse(Permissions::userHas($user, Permissions::FEL_DOCUMENTS_VIEW));
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $this->setConfirmedFelBranchLocation($business);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-DRAFT-RECOVERY'));

        $payload = $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $branch = BranchInventory::defaultBranchForBusiness($business);

        $statusUrl = route('operation-drafts.pos-sale-status', [
            'idempotency_key' => $payload['idempotency_key'],
            'branch_id' => $branch->id,
        ]);
        $this->travelTo(now()->startOfSecond());
        $recovery = $this->actingAs($user)->getJson($statusUrl)
            ->assertOk()
            ->assertJsonPath('status', 'finalized')
            ->assertJsonPath('sale_id', $sale->id)
            ->assertJsonPath('document_type', 'invoice')
            ->assertJsonPath('sale_url', route('sales.show', $sale))
            ->assertJsonPath('document_url', URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id]));
        $this->get(route('sales.fel-document', $sale))->assertForbidden();
        $this->get($recovery->json('document_url'))->assertOk()->assertSee('UUID-DRAFT-RECOVERY');

        $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => 'outdated-assets'])
            ->get(route('sales.create'))
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location');

        $this->flushHeaders();

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pos-sale-status', [
                'idempotency_key' => $payload['idempotency_key'],
                'branch_id' => $branch->id,
            ]))
            ->assertOk()
            ->assertJsonPath('status', 'finalized')
            ->assertJsonPath('sale_id', $sale->id);

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertDatabaseCount('sale_items', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertSame(9.0, (float) ProductBranchStock::query()
            ->where('branch_id', $branch->id)->where('product_id', $product->id)->value('stock'));
        app(DigifactInvoiceService::class)->shouldHaveReceived('certifyIntent')->once();

        $other = User::factory()->create(['business_id' => $business->id, 'is_active' => true, 'all_branches_access' => true]);
        Permissions::assignRole($other, 'cashier');
        $this->actingAs($other)->getJson($statusUrl)->assertOk()->assertExactJson(['status' => 'not_found']);

        $otherBranch = Branch::create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'OTHER', 'is_active' => true]);
        $this->actingAs($user)->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $otherBranch->id, 'idempotency_key' => $payload['idempotency_key'],
        ]))->assertForbidden();
        [, $foreignUser] = $this->tenant(modules: ['pos', 'fel_gt']);
        $this->actingAs($foreignUser)->getJson($statusUrl)->assertNotFound();

        $this->actingAs($user);
        $record = OperationIdempotencyKey::query()->where('idempotency_key', $payload['idempotency_key'])->sole();
        $record->update(['idempotency_key' => 'mismatched-intent-key']);
        $this->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $branch->id, 'idempotency_key' => $record->idempotency_key,
        ]))->assertOk()->assertExactJson(['status' => 'unresolved']);
        $record->update(['idempotency_key' => $payload['idempotency_key']]);
        $sale->update(['created_by' => $other->id]);
        $this->getJson($statusUrl)->assertOk()->assertExactJson(['status' => 'unresolved']);
    }

    public function test_unresolved_fel_intent_is_not_reported_as_a_completed_pos_sale(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $intent = $this->unknownFiscalIntent($business, $user);
        $key = $intent->idempotency_key;

        OperationIdempotencyKey::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => $key,
            'request_hash' => hash('sha256', $key),
            'status' => 'completed',
            'result_type' => 'fiscal_document_intent',
            'result_id' => $intent->id,
            'completed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pos-sale-status', [
                'idempotency_key' => $key,
                'branch_id' => $branch->id,
            ]))
            ->assertOk()
            ->assertJsonPath('status', 'fiscal_unknown')
            ->assertJsonPath('fiscal_intent_id', $intent->id)
            ->assertJsonPath('can_accept_provisional', true)
            ->assertJsonPath('provisional_accepted', false)
            ->assertJsonMissingPath('sale_id');
    }

    public function test_unknown_fel_invoice_cannot_be_duplicated_with_a_new_idempotency_key_after_local_draft_loss(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('buildIntentPayload')->once()->andReturn([
            'Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')],
        ]);
        $digifact->shouldReceive('certifyIntent')->once()->andThrow(new FelException('Timeout de certificación simulado.'));
        $this->app->instance(DigifactInvoiceService::class, $digifact);
        $this->app->forgetInstance(FiscalDocumentIntentService::class);

        $payload = $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ]);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'));

        $intent = FiscalDocumentIntent::query()->sole();
        $this->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $intent->branch_id, 'idempotency_key' => $payload['idempotency_key'],
        ]))->assertOk()
            ->assertJsonPath('status', 'fiscal_unknown')
            ->assertJsonPath('safe_to_edit', false)
            ->assertJsonMissingPath('sale_id')
            ->assertJsonMissingPath('document_url');

        // Pending intents created before this migration have no persisted fingerprint.
        $intent->update(['operation_fingerprint' => null]);

        $replayedAsNewOperation = [...$payload, 'idempotency_key' => 'lost-local-draft-'.uniqid()];
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $replayedAsNewOperation)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors(['document_type', 'fiscal_intent_id']);

        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_items', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('stock_reservations', 1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unresolvedPosFiscalStatuses')]
    public function test_every_unresolved_fel_status_blocks_the_same_invoice_with_a_new_key(string $status): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->mockPosFiscalStatus($status);

        $payload = $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ]);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'));

        $this->assertPosFiscalStatus($status, FiscalDocumentIntent::query()->sole());
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), [
            ...$payload,
            'idempotency_key' => $status.'-lost-draft-'.uniqid(),
        ])
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors(['document_type', 'fiscal_intent_id']);

        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_reservations', 1);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public static function unresolvedPosFiscalStatuses(): array
    {
        return [
            'pending' => [FiscalDocumentIntent::PENDING],
            'unknown' => [FiscalDocumentIntent::UNKNOWN],
            'certified' => [FiscalDocumentIntent::CERTIFIED],
            'retryable' => [FiscalDocumentIntent::RETRYABLE],
        ];
    }

    public static function creditSnapshotFiscalStatuses(): array
    {
        return self::unresolvedPosFiscalStatuses() + ['rejected' => [FiscalDocumentIntent::REJECTED]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jsonFelCheckoutStatuses')]
    public function test_json_checkout_distinguishes_fel_outcomes_and_replays_without_a_second_dispatch(string $status): void
    {
        config(['pos.json_checkout' => true]);
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $this->openCashRegister($business, $user);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->mockPosFiscalStatus($status);
        $payload = $this->salePayload($product, 1, 100, 'invoice', [
            'name' => 'Consumidor Final', 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT', 'consumidor_final' => true,
        ]);
        $payload['branch_id'] = BranchInventory::defaultBranchForBusiness($business)->id;
        $payload['items'][0]['unit_price'] = 100;
        $payload['checkout_context'] = ['business_id' => $business->id, 'user_id' => $user->id];
        $payload['checkout_expected_total'] = '100.00';
        $headers = ['X-POS-Checkout' => '1', 'X-POS-Checkout-Sealed' => '1'];
        $this->actingAs($user)->postJson(route('sales.checkout.prepare'), $payload, $headers)->assertNoContent();
        $first = $this->actingAs($user)->postJson(route('sales.store'), $payload, $headers);
        $replay = $this->postJson(route('sales.store'), $payload, $headers);
        $intent = FiscalDocumentIntent::query()->sole();
        $this->assertSame($status, $intent->status);
        $statusUrl = route('operation-drafts.pos-sale-status', [
            'branch_id' => $intent->branch_id, 'idempotency_key' => $payload['idempotency_key'],
        ]);
        if ($status === FiscalDocumentIntent::FINALIZED) {
            $sale = Sale::query()->sole();
            $first->assertOk()->assertJsonPath('status', 'finalized')->assertJsonPath('sale_id', $sale->id)
                ->assertJsonPath('replayed', false);
            $replay->assertOk()->assertJsonPath('status', 'finalized')->assertJsonPath('sale_id', $sale->id)
                ->assertJsonPath('replayed', true);
            $this->assertStringContainsString('signature=', $first->json('print_url'));
            $this->assertDatabaseCount('electronic_documents', 1);
        } else {
            $httpStatus = $status === FiscalDocumentIntent::REJECTED ? 422 : 202;
            foreach ([$first, $replay] as $response) {
                $response->assertStatus($httpStatus)->assertJsonPath('status', 'fiscal_'.$status)->assertJsonMissingPath('print_url');
                if ($status === FiscalDocumentIntent::REJECTED) {
                    $response->assertJsonPath('safe_to_edit', true);
                }
            }
            $this->getJson($statusUrl)->assertOk()->assertJsonPath('status', 'fiscal_'.$status)
                ->assertJsonPath('safe_to_edit', $status === FiscalDocumentIntent::REJECTED)->assertJsonMissingPath('sale_id');
            $this->assertDatabaseCount('sales', 0);
            $this->assertDatabaseCount('electronic_documents', 0);
        }
        $effects = $status === FiscalDocumentIntent::FINALIZED ? 1 : 0;
        $this->assertDatabaseCount('stock_movements', $effects);
        $this->assertDatabaseCount('sale_payments', $effects);
        $this->assertDatabaseCount('cash_movements', $effects);
        if ($status === FiscalDocumentIntent::CERTIFIED) {
            $invoice = app(DigifactInvoiceService::class);
            $invoice->shouldReceive('extractCertificationIdentifiers')->once()
                ->andReturn(['uuid' => 'FEL-WAITING-LOCAL-FINALIZATION', 'series' => 'A', 'number' => '1']);
            $this->app->instance(FiscalDocumentIntentService::class, new FiscalDocumentIntentService(
                $invoice, Mockery::mock(DigifactReconciliationService::class),
            ));
            $admin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);
            $this->actingAs($user)->post(route('super-admin.fel-incidents.intents.finalize', $intent))->assertForbidden();
            $this->actingAs($admin)->post(route('super-admin.fel-incidents.intents.finalize', $intent))->assertSessionHas('success');
            $this->actingAs($user)->getJson($statusUrl)->assertOk()->assertJsonPath('status', 'finalized');
            $this->assertDatabaseCount('sales', 1);
            $this->assertDatabaseCount('stock_movements', 1);
            $this->assertDatabaseCount('cash_movements', 1);
        }
    }

    public static function jsonFelCheckoutStatuses(): array
    {
        $statuses = self::creditSnapshotFiscalStatuses();
        unset($statuses['retryable']);

        return $statuses + ['finalized' => [FiscalDocumentIntent::FINALIZED]];
    }

    public function test_pending_and_certified_fel_intents_remain_unresolved_for_pos_draft_recovery(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);

        foreach ([FiscalDocumentIntent::PENDING, FiscalDocumentIntent::CERTIFIED, FiscalDocumentIntent::RETRYABLE, FiscalDocumentIntent::REJECTED] as $intentStatus) {
            $intent = $this->unknownFiscalIntent($business, $user);
            $intent->update(['status' => $intentStatus]);
            $key = $intent->idempotency_key;

            OperationIdempotencyKey::query()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'operation_type' => 'pos_sale',
                'idempotency_key' => $key,
                'request_hash' => hash('sha256', $key),
                'status' => 'completed',
                'result_type' => 'fiscal_document_intent',
                'result_id' => $intent->id,
                'completed_at' => now(),
                'expires_at' => now()->addDay(),
            ]);

            $this->actingAs($user)
                ->getJson(route('operation-drafts.pos-sale-status', [
                    'idempotency_key' => $key,
                    'branch_id' => $branch->id,
                ]))
                ->assertOk()
                ->assertJsonPath('status', 'fiscal_'.$intentStatus)
                ->assertJsonPath('fiscal_intent_id', $intent->id)
                ->assertJsonPath('safe_to_edit', false)
                ->assertJsonMissingPath('sale_id');
        }
    }

    public function test_pos_fel_independent_sales_continue_with_multiple_pending_operations(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $branch = $this->setConfirmedFelBranchLocation($business);
        $this->openCashRegister($business, $user);
        $this->actingAs($user);
        Http::fake();
        $dispatches = 0;
        $this->mockRealIntentPayload(function () use (&$dispatches) {
            $dispatches++;
            throw new \RuntimeException('Timeout de certificación simulado');
        });
        $pending = [];
        foreach ([25, 45] as $amount) {
            $product = $this->product($business, name: "Pendiente $amount", stock: 10, salePrice: $amount);
            $payload = $this->salePayload($product, quantity: 1, total: $amount, documentType: 'invoice', customer: [
                'name' => 'Consumidor Final', 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT', 'consumidor_final' => true,
            ]);
            $response = $this->from(route('sales.create'))->post(route('sales.store'), $payload);
            $intent = FiscalDocumentIntent::query()->where('idempotency_key', $payload['idempotency_key'])->sole();
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
            $response->assertRedirect(route('sales.create'))->assertSessionHasNoErrors()
                ->assertSessionHas('warning')->assertSessionHas('fiscal_intent_id', $intent->id);
            $pending[] = $payload;
        }
        $this->assertSame(2, $dispatches);
        $this->assertDatabaseCount('fiscal_document_intents', 2);
        $ordinary = $this->product($business, name: 'Venta independiente', stock: 10, salePrice: 80);
        $sale = $this->salePayload($ordinary, quantity: 1, total: 80);
        $this->post(route('sales.store'), $sale)->assertSessionHasNoErrors();
        $this->post(route('sales.store'), $sale)->assertSessionHasNoErrors();
        foreach (array_reverse($pending) as $payload) {
            $key = $payload['idempotency_key'];
            $intent = FiscalDocumentIntent::query()->where('idempotency_key', $key)->sole();
            $this->getJson(route('operation-drafts.pos-sale-status', ['idempotency_key' => $key, 'branch_id' => $branch->id]))
                ->assertOk()->assertJsonPath('status', 'fiscal_unknown')->assertJsonPath('fiscal_intent_id', $intent->id)
                ->assertJsonPath('safe_to_edit', false);
            $this->post(route('sales.store'), $payload)->assertRedirect(route('sales.create'))->assertSessionHasNoErrors()
                ->assertSessionHas('warning')->assertSessionHas('fiscal_intent_id', $intent->id);
        }
        $this->assertSame(2, $dispatches);
        $this->assertDatabaseCount('fiscal_document_intents', 2);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertSame('80.00', Sale::query()->sole()->total);
        Http::assertNothingSent();
    }

    public function test_pos_fel_missing_issuer_rolls_back_before_dispatch_and_returns_the_original_error(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business)->update(['issuer_name' => null]);
        $branch = $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        Http::fake();
        $this->mockRealIntentPayload(fn () => $this->fail('La validación local no debe enviar una certificación.'));
        $payload = $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final', 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT', 'consumidor_final' => true,
        ]);
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertSessionHasErrors(['document_type' => TenantFelSetting::MISSING_ISSUER_NAME]);
        $record = OperationIdempotencyKey::query()->where('idempotency_key', $payload['idempotency_key'])->sole();
        $this->assertSame(IdempotencyService::STATUS_FAILED, $record->status);
        $this->assertSame(IdempotencyService::FAILURE_KIND_VALIDATION, $record->response_payload['failure_kind']);
        $this->assertNull($record->result_id);
        $this->assertNull($record->result_type);
        $this->assertSame(TenantFelSetting::MISSING_ISSUER_NAME, $record->last_error);
        $url = route('operation-drafts.pos-sale-status', ['idempotency_key' => $payload['idempotency_key'], 'branch_id' => $branch->id]);
        for ($i = 0; $i < 2; $i++) {
            $this->getJson($url)->assertOk()->assertExactJson([
                'status' => 'failed', 'safe_to_edit' => true, 'message' => TenantFelSetting::MISSING_ISSUER_NAME,
            ]);
        }
        foreach (['sales', 'sale_items', 'sale_payments', 'stock_movements', 'cash_movements', 'fiscal_document_intents'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Http::assertNothingSent();
    }

    public function test_pos_fel_historical_failure_requires_exact_local_error_and_no_fiscal_evidence(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $key = 'historical-issuer-'.uniqid();
        $record = OperationIdempotencyKey::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'operation_type' => 'pos_sale', 'idempotency_key' => $key, 'request_hash' => hash('sha256', $key),
            'status' => 'failed', 'last_error' => TenantFelSetting::MISSING_ISSUER_NAME, 'expires_at' => now()->addDay(),
        ]);
        $url = route('operation-drafts.pos-sale-status', ['idempotency_key' => $key, 'branch_id' => $branch->id]);
        $this->actingAs($user)->getJson($url)->assertOk()->assertExactJson([
            'status' => 'failed', 'safe_to_edit' => true, 'message' => TenantFelSetting::MISSING_ISSUER_NAME,
        ]);
        $this->assertNull($record->fresh()->response_payload);
        foreach (['Timeout', TenantFelSetting::MISSING_ISSUER_NAME.' Timeout'] as $error) {
            $record->update(['last_error' => $error]);
            $this->getJson($url)->assertOk()->assertExactJson(['status' => 'unresolved']);
        }
        $record->update(['last_error' => TenantFelSetting::MISSING_ISSUER_NAME, 'response_payload' => ['status' => 'unknown']]);
        $this->getJson($url)->assertOk()->assertExactJson(['status' => 'unresolved']);
        $record->update(['response_payload' => null]);
        $intent = $this->unknownFiscalIntent($business, $user);
        $intent->update(['idempotency_key' => $key]);
        $this->getJson($url)->assertOk()->assertExactJson(['status' => 'unresolved']);
    }

    public function test_only_marked_validation_failures_without_a_fiscal_intent_are_recoverable_pos_drafts(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos']);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $validationKey = 'draft-validation-'.uniqid();
        $technicalKey = 'draft-technical-'.uniqid();

        OperationIdempotencyKey::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => $validationKey,
            'request_hash' => hash('sha256', $validationKey),
            'status' => IdempotencyService::STATUS_FAILED,
            'response_payload' => ['failure_kind' => IdempotencyService::FAILURE_KIND_VALIDATION],
            'expires_at' => now()->addDay(),
        ]);
        OperationIdempotencyKey::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => $technicalKey,
            'request_hash' => hash('sha256', $technicalKey),
            'status' => IdempotencyService::STATUS_FAILED,
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pos-sale-status', ['idempotency_key' => $validationKey, 'branch_id' => $branch->id]))
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pos-sale-status', ['idempotency_key' => 'new-'.$validationKey, 'branch_id' => $branch->id]))
            ->assertOk()
            ->assertJsonPath('status', 'not_found');

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pos-sale-status', ['idempotency_key' => $technicalKey, 'branch_id' => $branch->id]))
            ->assertOk()
            ->assertJsonPath('status', 'unresolved');
    }

    public function test_existing_fiscal_intent_blocks_recovery_for_the_same_business_key_even_when_created_by_another_user_or_branch(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt', 'branches']);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $otherBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal de la intención',
            'code' => 'INTENT-'.uniqid(),
            'is_active' => true,
        ]);
        $key = 'draft-intent-global-'.uniqid();
        $otherUser = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);

        OperationIdempotencyKey::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => $key,
            'request_hash' => hash('sha256', $key),
            'status' => IdempotencyService::STATUS_FAILED,
            'response_payload' => ['failure_kind' => IdempotencyService::FAILURE_KIND_VALIDATION],
            'expires_at' => now()->addDay(),
        ]);
        $intent = $this->unknownFiscalIntent($business, $otherUser);
        $intent->update(['idempotency_key' => $key, 'branch_id' => $otherBranch->id]);

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pos-sale-status', ['idempotency_key' => $key, 'branch_id' => $branch->id]))
            ->assertOk()
            ->assertJsonPath('status', 'unresolved');
    }

    public function test_pos_can_detect_its_own_unresolved_fiscal_operation_after_local_draft_loss(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], allowInvoices: true);
        $this->unknownFiscalIntent($business, $user);

        $this->actingAs($user)
            ->getJson(route('operation-drafts.pending-pos-fiscal-operations'))
            ->assertOk()
            ->assertJsonPath('has_pending_fiscal_operation', true);

        $otherUser = User::factory()->create([
            'business_id' => $business->id,
            'is_active' => true,
            'all_branches_access' => true,
        ]);
        Permissions::assignRole($otherUser, 'cashier');

        $this->actingAs($otherUser)
            ->getJson(route('operation-drafts.pending-pos-fiscal-operations'))
            ->assertOk()
            ->assertJsonPath('has_pending_fiscal_operation', false);
    }

    public function test_pos_recovery_keeps_unresolved_fiscal_drafts_blocked_from_resubmission(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString("!['not_found', 'finalized', 'fiscal_rejected', 'failed'].includes(activeDraftRecoveryStatus.status)", $source);
        $this->assertStringContainsString('La operación anterior requiere verificación fiscal antes de confirmar una nueva venta.', $source);
        $this->assertStringContainsString("activeDraftRecoveryStatus?.status === 'verification_unavailable'", $source);
        $this->assertStringContainsString('|| fiscalDraftRecoveryBlocked', $source);
        $this->assertStringNotContainsString('hasPendingFiscalOperation', $source);
        $this->assertStringNotContainsString('pending-pos-fiscal-operations', $source);
        $this->assertStringNotContainsString('Hay una operación FEL anterior en verificación.', $source);
    }

    public function test_pos_draft_recovery_status_does_not_expose_another_users_operation(): void
    {
        [$business, $owner] = $this->tenant(modules: ['pos']);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $otherUser = User::factory()->create([
            'business_id' => $business->id,
            'is_active' => true,
            'all_branches_access' => true,
        ]);
        Permissions::assignRole($otherUser, 'cashier');
        $key = 'draft-private-'.uniqid();

        OperationIdempotencyKey::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $owner->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => $key,
            'request_hash' => hash('sha256', $key),
            'status' => 'completed',
            'result_type' => 'sale',
            'result_id' => 999999,
            'completed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($otherUser)
            ->getJson(route('operation-drafts.pos-sale-status', [
                'idempotency_key' => $key,
                'branch_id' => $branch->id,
            ]))
            ->assertOk()
            ->assertJsonPath('status', 'not_found')
            ->assertJsonMissingPath('sale_id');
    }

    public function test_cf_invoice_at_or_above_2500_is_blocked_before_digifact_certification(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 2500);
        $this->openCashRegister($business, $user);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('certifySale')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 2500,
                documentType: 'invoice',
                customer: [
                    'name' => 'Consumidor Final',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
            ));

        $response->assertRedirect(route('sales.create'));
        $response->assertSessionHasErrors(['document_type']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
    }

    public function test_fel_invoice_is_blocked_when_tenant_switch_is_disabled_even_if_module_is_enabled(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $this->felSettings($business, enabled: false);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('certifySale')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'name' => 'Consumidor Final',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
            ));

        $response->assertSessionHasErrors([
            'document_type' => 'La facturación electrónica FEL no está habilitada.',
        ]);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_fel_invoice_is_blocked_when_module_is_disabled_even_if_tenant_switch_is_enabled(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register'], allowInvoices: true);
        $this->felSettings($business, enabled: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('certifySale')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $response = $this
            ->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'name' => 'Consumidor Final',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
            ));

        $response->assertSessionHasErrors([
            'document_type' => 'La facturación electrónica FEL no está habilitada.',
        ]);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_general_discount_is_distributed_proportionally_with_last_line_rounding(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'discounts'], role: 'owner');
        $productA = $this->product($business, name: 'Line A', stock: 10, salePrice: 1000);
        $productB = $this->product($business, name: 'Line B', stock: 10, salePrice: 1500);
        $this->openCashRegister($business, $user);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $productA,
                quantity: 2,
                total: 3000,
                items: [
                    ['product' => $productA, 'quantity' => 2],
                    ['product' => $productB, 'quantity' => 1],
                ],
                discount: [
                    'type' => 'fixed',
                    'value' => 500,
                    'reason' => 'Autorizado por administración',
                ],
            ));

        $response->assertRedirect(route('sales.create'));
        $response->assertSessionHasNoErrors();

        $sale = Sale::query()->firstOrFail();
        $lines = SaleItem::query()->where('sale_id', $sale->id)->orderBy('id')->get();

        $this->assertSame('3500.00', (string) $sale->subtotal_before_discount);
        $this->assertSame('500.00', (string) $sale->discount_amount);
        $this->assertSame('3000.00', (string) $sale->total);
        $this->assertSame('285.71', (string) $lines[0]->discount_amount);
        $this->assertSame('214.29', (string) $lines[1]->discount_amount);
        $this->assertSame('500.00', number_format($lines->sum(fn (SaleItem $line) => (float) $line->discount_amount), 2, '.', ''));
    }

    public function test_fixed_line_discount_is_persisted_separately_without_changing_the_unit_price(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'discounts'], role: 'owner');
        $product = $this->product($business, name: 'Line discount', stock: 10, salePrice: 42.15);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 7,
            total: 295.00,
            items: [[
                'product' => $product,
                'quantity' => 7,
                'line_discount_amount' => 0.05,
                'line_discount_reason' => 'Ajuste de centavos',
            ]],
        ))->assertSessionHasNoErrors();

        $line = SaleItem::query()->sole();
        $this->assertSame('42.15', (string) $line->unit_price);
        $this->assertSame('295.05', (string) $line->total_before_discount);
        $this->assertSame('0.05', (string) $line->line_discount_amount);
        $this->assertSame('0.00', (string) $line->general_discount_amount);
        $this->assertSame('0.05', (string) $line->discount_amount);
        $this->assertSame('295.00', (string) $line->total_after_discount);
        $this->assertSame('295.00', (string) $line->sale->total);

        $this->actingAs($user)
            ->get(route('sales.receipt', $line->sale))
            ->assertOk()
            ->assertSee('Desc.')
            ->assertSee('0.05')
            ->assertSee('295.00')
            ->assertDontSee('294.95');
    }

    public function test_decimal_sale_applies_line_and_general_discounts_without_reapplying_them(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'discounts'], role: 'owner');
        $product = $this->product($business, name: 'Decimal discount', stock: 10, salePrice: 100);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: '1.25',
            total: 110,
            items: [[
                'product' => $product,
                'quantity' => '1.25',
                'line_discount_amount' => 5,
                'line_discount_reason' => 'Promoción decimal',
            ]],
            discount: ['type' => 'fixed', 'value' => 10, 'reason' => 'Descuento general'],
        ))->assertSessionHasNoErrors();

        $line = SaleItem::query()->sole();
        $this->assertSame('125.00', (string) $line->total_before_discount);
        $this->assertSame('5.00', (string) $line->line_discount_amount);
        $this->assertSame('10.00', (string) $line->general_discount_amount);
        $this->assertSame('110.00', (string) $line->total_after_discount);
        $this->assertSame('110.00', (string) $line->sale->total);
    }

    public function test_zero_line_discount_is_treated_as_absent(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'discounts'], role: 'owner');
        $product = $this->product($business, name: 'No line discount', stock: 10, salePrice: 42.15);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 1,
            total: 42.15,
            items: [[
                'product' => $product,
                'quantity' => 1,
                'line_discount_amount' => 0,
            ]],
        ))->assertSessionHasNoErrors();

        $line = SaleItem::query()->sole();
        $this->assertSame('0.00', (string) $line->line_discount_amount);
        $this->assertSame('0.00', (string) $line->discount_amount);
        $this->assertSame('42.15', (string) $line->total);
    }

    public function test_line_discount_requires_the_existing_sales_discount_permission(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'discounts'], role: 'cashier');
        $product = $this->product($business, name: 'Permission discount', stock: 10, salePrice: 42.15);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 1,
            total: 42.10,
            items: [[
                'product' => $product,
                'quantity' => 1,
                'line_discount_amount' => 0.05,
                'line_discount_reason' => 'No autorizado',
            ]],
        ))->assertForbidden();

        $this->assertSame(0, Sale::query()->where('business_id', $business->id)->count());
    }

    public function test_general_discount_is_distributed_over_line_subtotals_after_fixed_line_discounts(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'discounts'], role: 'owner');
        $productA = $this->product($business, name: 'Discount A', stock: 10, salePrice: 100);
        $productB = $this->product($business, name: 'Discount B', stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $productA,
            quantity: 1,
            total: 180,
            items: [
                ['product' => $productA, 'quantity' => 1, 'line_discount_amount' => 10, 'line_discount_reason' => 'Promoción'],
                ['product' => $productB, 'quantity' => 1],
            ],
            discount: ['type' => 'fixed', 'value' => 10, 'reason' => 'Ajuste general'],
        ))->assertSessionHasNoErrors();

        $lines = SaleItem::query()->orderBy('id')->get();
        $this->assertSame('4.74', (string) $lines[0]->general_discount_amount);
        $this->assertSame('5.26', (string) $lines[1]->general_discount_amount);
        $this->assertSame('20.00', number_format($lines->sum(fn (SaleItem $line) => (float) $line->discount_amount), 2, '.', ''));
        $this->assertSame('180.00', (string) $lines->first()->sale->total);

        $this->actingAs($user)
            ->get(route('sales.receipt', $lines->first()->sale))
            ->assertOk()
            ->assertViewIs('sales.receipt-ticket')
            ->assertSee('Desc.')
            ->assertSee('14.74')
            ->assertSee('5.26')
            ->assertSee('180.00')
            ->assertDontSee('170.00');

        TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => 'document']);

        $this->actingAs($user)
            ->get(route('sales.receipt', $lines->first()->sale))
            ->assertOk()
            ->assertViewIs('sales.receipt-document')
            ->assertSee('Descuento')
            ->assertSee('14.74')
            ->assertSee('5.26')
            ->assertSee('180.00')
            ->assertDontSee('170.00');
    }

    public function test_sale_print_prices_use_the_stored_line_amounts_and_preserve_fractional_quantities(): void
    {
        $render = static function (array $amounts, string $presentation): string {
            $item = new SaleItem($amounts + ['product_name' => 'Producto de prueba']);
            $item->setRelation('product', null);

            if ($presentation === 'ticket') {
                return view('sales.partials.commercial-ticket', [
                    'items' => [$item], 'settings' => null, 'country' => 'GT',
                ])->render();
            }

            return view('sales.partials.commercial-item', [
                'item' => $item, 'settings' => null, 'country' => 'GT', 'presentation' => $presentation,
            ])->render();
        };

        $discounted = [
            'quantity' => '0.032000', 'unit_price' => '10.00', 'total_before_discount' => '0.32',
            'line_discount_amount' => '0.06', 'general_discount_amount' => '0.04', 'discount_amount' => '0.10',
            'total_after_discount' => '0.22', 'total' => '0.22',
        ];
        $ticket = $render($discounted, 'ticket');
        $this->assertSame([['Producto de prueba', ['0.032', '10.00', '0.32', '0.10', '0.22']]], $this->saleTicketRows($ticket));
        $document = $render($discounted, 'document');
        foreach (['0.032', 'Q 10.00', 'Q 0.32', '-Q 0.10', 'Q 0.22'] as $value) {
            $this->assertStringContainsString($value, $document);
        }

        foreach ([
            ['10.0000', '99999999.99', '999999999.90', '99,999,999.99', '999,999,999.90'],
            ['0.0001', '12345.00', '1.23', '12,345.00', '1.23'],
        ] as [$quantity, $unitPrice, $gross, $formattedUnitPrice, $formattedGross]) {
            $ticket = $render([
                'quantity' => $quantity, 'unit_price' => $unitPrice, 'total_before_discount' => $gross,
                'discount_amount' => '0.00', 'total_after_discount' => $gross, 'total' => $gross,
            ], 'ticket');
            $fractional = $quantity === '0.0001';
            $this->assertSame(
                [['Producto de prueba', [$fractional ? $quantity : '10', $formattedUnitPrice, $formattedGross]]],
                $this->saleTicketRows($ticket, showDiscount: false, hasFractionalQuantities: $fractional),
            );
        }

        $historical = $render([
            'quantity' => '100.0000', 'unit_price' => '3.00', 'discount_amount' => '5.00', 'total' => '295.00',
        ], 'ticket');
        $this->assertSame(
            [['Producto de prueba', ['100', '3.00', '5.00', '295.00']]],
            $this->saleTicketRows($historical, hasFractionalQuantities: false),
        );
        $historicalFractional = $render([
            'quantity' => '100.0001', 'unit_price' => '3.00', 'discount_amount' => '5.00', 'total' => '295.00',
        ], 'ticket');
        $this->assertSame([['Producto de prueba', ['100.0001', '3.00', '—', '5.00', '295.00']]], $this->saleTicketRows($historicalFractional));

        $withoutDiscount = new SaleItem([
            'product_name' => 'Cemento', 'quantity' => '3', 'unit_price' => '85.00',
            'total_before_discount' => '255.00', 'discount_amount' => '0.00', 'total' => '255.00',
        ]);
        $withDistributedDiscount = new SaleItem(array_replace($discounted, [
            'product_name' => 'Harina', 'line_discount_amount' => '0.00', 'general_discount_amount' => '0.10',
        ]));
        $withoutDiscount->setRelation('product', null);
        $withDistributedDiscount->setRelation('product', null);
        $mixed = view('sales.partials.commercial-ticket', [
            'items' => [$withoutDiscount, $withDistributedDiscount], 'settings' => null, 'country' => 'GT',
        ])->render();
        $this->assertSame([
            ['Cemento', ['3', '85.00', '255.00', '0.00', '255.00']],
            ['Harina', ['0.032', '10.00', '0.32', '0.10', '0.22']],
        ], $this->saleTicketRows($mixed));
    }

    public function test_sale_print_integer_tickets_keep_code_barcode_and_name_in_order(): void
    {
        $settings = (new TenantSetting)->forceFill(['show_product_code_on_receipts' => true, 'show_product_barcode_on_receipts' => true]);
        $items = [];
        foreach ([
            ['Martillo', 'COD-001', '7501234567890'],
            ['Destornillador', null, '7501234567891'],
            ['Clavos', null, null],
        ] as [$name, $code, $barcode]) {
            $item = new SaleItem([
                'product_name' => $name, 'quantity' => '2.0000', 'unit_price' => '25.50',
                'total_before_discount' => '51.00', 'total' => '51.00', 'discount_amount' => '0.00',
            ]);
            $item->setRelation('product', (new Product)->forceFill(['code' => $code, 'barcode' => $barcode]));
            $items[] = $item;
        }

        $ticket = view('sales.partials.commercial-ticket', compact('items', 'settings') + ['country' => 'GT'])->render();
        $this->assertSame([
            ['COD-001 7501234567890 Martillo', ['2', '25.50', '51.00']],
            ['7501234567891 Destornillador', ['2', '25.50', '51.00']],
            ['Clavos', ['2', '25.50', '51.00']],
        ], $this->saleTicketRows($ticket, showDiscount: false, hasFractionalQuantities: false));
    }

    private function saleTicketRows(string $html, bool $showDiscount = true, bool $hasFractionalQuantities = true): array
    {
        $document = new \DOMDocument();
        $document->loadHTML(
            str_contains($html, '<!doctype html>') ? $html : '<!doctype html><meta charset="utf-8">'.$html,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );
        $xpath = new \DOMXPath($document);
        $tables = $xpath->query('//table[@data-sale-ticket-detail]');
        $this->assertCount(1, $tables);
        $table = $tables->item(0);
        $text = static fn (\DOMNode $element): string => $xpath->evaluate('normalize-space(.)', $element);
        $headers = $xpath->query('./thead/tr/th[@scope="col"]', $table);
        $this->assertCount(1, $xpath->query('./thead/tr', $table));
        $expectedHeaders = [
            'Cant.', ...($hasFractionalQuantities ? [] : ['Nombre']), 'P.Unit.',
            ...($showDiscount ? ($hasFractionalQuantities ? ['Bruto', 'Desc.'] : ['Desc.']) : []),
            'Total',
        ];
        $this->assertSame($expectedHeaders, array_map($text, iterator_to_array($headers)));
        $columnCount = count($expectedHeaders);

        $rows = [];
        foreach ($xpath->query('./tbody', $table) as $group) {
            $this->assertCount($hasFractionalQuantities ? 2 : 1, $xpath->query('./tr', $group));
            $description = $xpath->query($hasFractionalQuantities ? './tr[1]/td[@colspan="'.$columnCount.'"]' : './tr[1]/td[2]', $group);
            $this->assertCount(1, $description);
            $labels = $xpath->query('./div[contains(@class, "item-identifiers")]/div | ./div[@class="item-name"]', $description->item(0));
            $amounts = $xpath->query($hasFractionalQuantities ? './tr[2]/td' : './tr[1]/td[position() != 2]', $group);
            $this->assertCount($columnCount - (int) !$hasFractionalQuantities, $amounts);
            $rows[] = [implode(' ', array_map($text, iterator_to_array($labels))), array_map($text, iterator_to_array($amounts))];
        }

        return $rows;
    }

    public function test_historical_general_discount_uses_the_sale_header_when_line_breakdown_is_zero(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos'], role: 'owner');
        $sale = $this->invoiceSale($business);
        $sale->update([
            'subtotal_before_discount' => 100,
            'discount_amount' => 10,
            'discount_reason' => 'Descuento histórico',
            'total' => 90,
        ]);
        $sale->items()->update([
            'discount_amount' => 10,
            'line_discount_amount' => 0,
            'general_discount_amount' => 0,
            'total_before_discount' => 100,
            'total_after_discount' => 90,
            'total' => 90,
        ]);

        $this->actingAs($user)
            ->get(route('sales.receipt', $sale))
            ->assertOk()
            ->assertSee('Desc.')
            ->assertSee('10.00')
            ->assertSee('90.00');
    }

    public function test_administration_cannot_disable_both_sale_document_types(): void
    {
        [$business] = $this->tenant(modules: ['pos']);
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $response = $this->actingAs($superAdmin)->put(route('super-admin.tenants.update', $business), [
            'name' => $business->name,
            'country' => 'GT',
            'is_active' => true,
            'use_product_images' => true,
            'max_users' => 10,
            'receipt_format' => 'ticket',
            'allow_receipts' => false,
            'allow_invoices' => false,
            'modules' => ['pos'],
        ]);

        $response->assertSessionHasErrors(['allow_receipts']);
    }

    public function test_tenant_fel_settings_page_does_not_expose_legacy_establishment_fields(): void
    {
        [$business] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt']);
        $this->felSettings($business);
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->get(route('super-admin.tenants.edit', $business))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuperAdmin/Tenants/Form')
                ->missing('felSettings.establishment_code')
                ->missing('felSettings.establishment_name')
                ->missing('felSettings.establishment_address')
                ->missing('felSettings.establishment_postal_code')
                ->missing('felSettings.establishment_municipality')
                ->missing('felSettings.establishment_department')
                ->missing('felSettings.establishment_country')
            );
    }

    public function test_super_admin_branch_page_exposes_fel_establishment_fields(): void
    {
        [$business] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt']);
        $this->felSettings($business);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'fel_establishment_code' => '1',
            'fel_establishment_name' => 'Sucursal Principal FEL',
            'fel_address' => 'Ciudad',
            'fel_postal_code' => '01001',
            'fel_municipality' => 'Guatemala',
            'fel_department' => 'Guatemala',
            'fel_country' => 'GT',
        ]);
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->get(route('super-admin.tenants.branches', $business))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuperAdmin/Tenants/Branches')
                ->where('branches.0.fel_establishment_code', '1')
                ->where('branches.0.fel_establishment_name', 'Sucursal Principal FEL')
                ->where('branches.0.fel_address', 'Ciudad')
                ->where('branches.0.fel_postal_code', '01001')
            );
    }

    public function test_only_receipt_enabled_uses_receipt_when_request_has_no_document_type(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 1, total: 100);
        unset($payload['document_type']);
        $payload['customer'] = [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ];

        $this->actingAs($user)
            ->post(route('sales.store'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame('receipt', Sale::query()->firstOrFail()->document_type);
    }

    public function test_only_invoice_enabled_uses_invoice_when_fel_is_ready_and_request_has_no_document_type(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowReceipts: false,
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 1, total: 100);
        unset($payload['document_type']);
        $payload['customer'] = [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'consumidor_final' => true,
        ];

        $this->mockResilientIntentCertification('UUID-TEST');

        $this->actingAs($user)
            ->post(route('sales.store'), $payload)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('fiscal_document_intents', ['business_id' => $business->id, 'status' => 'finalized']);
        $this->assertSame('invoice', Sale::query()->firstOrFail()->document_type);
    }

    public function test_gt_nit_lookup_revalidates_existing_customer_without_lookup_marker(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente antiguo',
            'doc_type' => 'NIT',
            'doc_number' => '5728-9085',
            'country' => 'GT',
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
        ]);
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'name' => 'Cliente Digifact',
            'provider' => 'digifact',
            'raw_response' => ['nit' => '57289085'],
            'last_lookup_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson(route('customers.gt.nit-lookup', ['nit' => '57289085']))
            ->assertOk()
            ->assertJsonPath('customer.name', 'Cliente Digifact')
            ->assertJsonPath('customer.doc_number', '57289085')
            ->assertJsonPath('customer.name_locked', true)
            ->assertJsonPath('customer.tax_lookup_verified_at', fn ($value) => filled($value));

        $customer = Customer::query()->where('business_id', $business->id)->where('doc_number', '57289085')->firstOrFail();
        $this->assertSame('Cliente Digifact', $customer->name);
        $this->assertTrue($customer->name_locked);
        $this->assertNotNull($customer->tax_lookup_verified_at);
        $this->assertSame(1, Customer::query()
            ->where('business_id', $business->id)
            ->whereRaw("UPPER(REPLACE(REPLACE(doc_number, '-', ''), ' ', '')) = ?", ['57289085'])
            ->count());
    }

    public function test_gt_nit_lookup_returns_specific_error_for_existing_unverified_customer_when_provider_fails(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente viejo',
            'doc_type' => 'NIT',
            'doc_number' => '998877',
            'country' => 'GT',
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
        ]);

        $this->actingAs($user)
            ->getJson(route('customers.gt.nit-lookup', ['nit' => '998877']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Este cliente existe, pero su NIT aún no ha sido validado fiscalmente. Valídalo nuevamente para emitir factura FEL.');
    }

    public function test_typed_guatemala_identity_lookup_dispatches_nit_and_returns_the_normalized_customer(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'name' => 'Cliente NIT Digifact',
            'provider' => 'digifact',
            'raw_response' => ['nit' => '57289085'],
            'last_lookup_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'NIT', 'doc_number' => '5728-9085']))
            ->assertOk()
            ->assertJsonPath('doc_type', 'NIT')
            ->assertJsonPath('doc_number', '57289085')
            ->assertJsonPath('name', 'Cliente NIT Digifact')
            ->assertJsonPath('customer.doc_type', 'NIT')
            ->assertJsonPath('customer.doc_number', '57289085')
            ->assertJsonPath('customer.name_locked', true)
            ->assertJsonPath('customer.tax_lookup_verified_at', fn ($value) => filled($value));
    }

    public function test_typed_guatemala_identity_lookup_dispatches_cui_without_inventing_customer_address_data(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        $settings = $this->felSettings($business);
        $settings->update([
            'token' => 'cached-token',
            'token_expires_at' => now()->addHour(),
        ]);

        Http::fake(['*' => Http::response([
            'RESPONSE' => [[
                'PAIS' => 'GT',
                'CUI' => '2249256361307',
                'NOMBRE' => 'EMANUEL ALEJANDRO LÓPEZ LÓPEZ',
                'STATUS' => 'A',
            ]],
        ])]);

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'CUI', 'doc_number' => '2249-2563-61307']))
            ->assertOk()
            ->assertJsonPath('doc_type', 'CUI')
            ->assertJsonPath('doc_number', '2249256361307')
            ->assertJsonPath('name', 'EMANUEL ALEJANDRO LÓPEZ LÓPEZ')
            ->assertJsonPath('customer.id', fn ($value) => filled($value))
            ->assertJsonPath('customer.doc_type', 'CUI')
            ->assertJsonPath('customer.doc_number', '2249256361307')
            ->assertJsonPath('customer.name_locked', true)
            ->assertJsonPath('customer.tax_lookup_verified_at', fn ($value) => filled($value))
            ->assertJsonPath('customer.address', null)
            ->assertJsonPath('customer.department', null)
            ->assertJsonPath('customer.municipality', null);

        $customer = Customer::query()->where('business_id', $business->id)->where('doc_type', 'CUI')->sole();
        $this->assertSame('2249256361307', $customer->doc_number);
        $this->assertSame('EMANUEL ALEJANDRO LÓPEZ LÓPEZ', $customer->name);
        $this->assertTrue($customer->name_locked);
        $this->assertNotNull($customer->tax_lookup_verified_at);
        $this->assertNotNull($customer->tax_lookup_payload);
    }

    public function test_typed_guatemala_identity_lookup_upgrades_an_existing_unverified_cui_customer_without_duplication(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        $settings = $this->felSettings($business);
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Nombre sin verificar',
            'commercial_name' => 'Comercial preservado',
            'doc_type' => 'CUI',
            'doc_number' => '2249256361307',
            'country' => 'GT',
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
        ]);
        Http::fake(['*' => Http::response(['RESPONSE' => [[
            'PAIS' => 'GT', 'CUI' => '2249256361307', 'NOMBRE' => 'NOMBRE VERIFICADO', 'STATUS' => 'A',
        ]]])]);

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'CUI', 'doc_number' => '2249-2563-61307']))
            ->assertOk()
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonPath('customer.name', 'NOMBRE VERIFICADO')
            ->assertJsonPath('customer.name_locked', true);

        $customer->refresh();
        $this->assertSame('Comercial preservado', $customer->commercial_name);
        $this->assertNotNull($customer->tax_lookup_verified_at);
        $this->assertSame(1, Customer::query()->where('business_id', $business->id)->where('doc_type', 'CUI')->count());
    }

    public function test_typed_guatemala_identity_lookup_rejects_an_unknown_document_type(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'DPI', 'doc_number' => '2249256361307']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.doc_type.0', 'El tipo de documento debe ser NIT o CUI.');
    }

    public function test_typed_guatemala_identity_lookup_rejects_an_invalid_cui_before_remote_lookup(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        Http::fake();

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'CUI', 'doc_number' => '224925636130']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.doc_number.0', 'El CUI/DPI debe tener 13 dígitos.');

        Http::assertNothingSent();
    }

    public function test_typed_guatemala_identity_lookup_never_infers_or_falls_back_between_nit_and_cui(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner');
        $identity = '2249256361307';

        CustomerTaxLookup::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'doc_type' => 'NIT',
            'doc_number' => $identity,
            'name' => 'Identidad NIT',
            'provider' => 'digifact',
            'raw_response' => ['nit' => $identity],
            'last_lookup_at' => now(),
        ]);
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'doc_type' => 'CUI',
            'doc_number' => $identity,
            'name' => 'Identidad CUI',
            'provider' => 'digifact',
            'raw_response' => ['CUI' => $identity, 'STATUS' => 'A'],
            'last_lookup_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'NIT', 'doc_number' => $identity]))
            ->assertOk()
            ->assertJsonPath('doc_type', 'NIT')
            ->assertJsonPath('name', 'Identidad NIT');

        $this->actingAs($user)
            ->getJson(route('customers.gt.identity-lookup', ['doc_type' => 'CUI', 'doc_number' => $identity]))
            ->assertOk()
            ->assertJsonPath('doc_type', 'CUI')
            ->assertJsonPath('name', 'Identidad CUI');
    }

    public function test_fel_invoice_accepts_verified_customer_with_normalized_nit_match(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente Validado',
            'doc_type' => 'NIT',
            'doc_number' => '5728-9085',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);

        $this->mockResilientIntentCertification('UUID-NIT');

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'id' => $customer->id,
                    'name' => 'Cliente Validado',
                    'doc_type' => 'NIT',
                    'doc_number' => '57289085',
                    'country' => 'GT',
                    'name_locked' => true,
                    'tax_lookup_verified_at' => now()->toDateTimeString(),
                ],
            ))
            ->assertSessionHasNoErrors();

        $this->assertSame('invoice', Sale::query()->where('business_id', $business->id)->firstOrFail()->document_type);
    }

    public function test_fel_invoice_without_customer_location_keeps_customer_and_sale_snapshot_empty_for_branch_fallback(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $this->mockResilientIntentCertification('UUID-CF-NO-LOCATION');

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'name' => 'Cliente CF sin ubicación',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
            ))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $this->assertNull($sale->customer_department);
        $this->assertNull($sale->customer_municipality);
        $this->assertNull($sale->customer->department);
        $this->assertNull($sale->customer->municipality);
    }

    public function test_fel_invoice_with_a_partial_submitted_location_preserves_the_customer_pair_and_snapshots_it_as_a_pair(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente CF con ubicación',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'is_final_consumer' => true,
            'department' => 'Quiché',
            'municipality' => 'Chichicastenango',
        ]);
        $this->mockResilientIntentCertification('UUID-CF-PARTIAL-LOCATION');

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'id' => $customer->id,
                    'name' => 'Cliente CF con ubicación',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                    'department' => 'Guatemala',
                    'municipality' => '',
                ],
            ))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $this->assertSame('Quiché', $customer->fresh()->department);
        $this->assertSame('Chichicastenango', $customer->fresh()->municipality);
        $this->assertSame('Quiché', $sale->customer_department);
        $this->assertSame('Chichicastenango', $sale->customer_municipality);
    }

    public function test_fel_invoice_blocks_existing_unverified_customer_with_clear_message(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        Http::preventStrayRequests();
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente sin validación',
            'doc_type' => 'NIT',
            'doc_number' => '1234-5678',
            'country' => 'GT',
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
        ]);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('certifySale', 'certifyIntent')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'id' => $customer->id,
                    'name' => 'Cliente sin validación',
                    'doc_type' => 'NIT',
                    'doc_number' => '12345678',
                    'country' => 'GT',
                ],
            ))
            ->assertSessionHasErrors([
                'doc_number' => 'No se pudo validar el NIT. Verifica el número e inténtalo nuevamente.',
            ]);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_receipt_sale_rejects_existing_unverified_nit_customer(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente comprobante',
            'doc_type' => 'NIT',
            'doc_number' => '12345678',
            'country' => 'GT',
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                customer: [
                    'id' => $customer->id,
                    'name' => 'Cliente comprobante',
                    'doc_type' => 'NIT',
                    'doc_number' => '12345678',
                    'country' => 'GT',
                ],
            ))
            ->assertSessionHasErrors('customer.doc_number');

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_credit_reservation_validates_an_existing_customers_nit_and_reuses_verified_identity(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits', 'fel_gt'], enableCredits: true);
        $this->felSettings($business)->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente reserva',
            'doc_type' => 'NIT',
            'doc_number' => '12345678',
            'country' => 'GT',
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*Shared*' => Http::sequence()
                ->push(['Mensaje' => 'Servicio no disponible'], 503)
                ->push(['REQUEST_DATA' => [['Codigo' => 0, 'Mensaje' => 'No encontrado']], 'RESPONSE' => []])
                ->push([
                    'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]],
                    'RESPONSE' => [['NIT' => '12345678', 'NOMBRE' => 'CLIENTE VALIDADO']],
                ]),
        ]);
        $payload = $this->creditPayload($product, 1);
        $payload['customer'] = [
            'id' => $customer->id,
            'name' => 'Cliente reserva',
            'doc_type' => 'NIT',
            'doc_number' => '12345678',
            'address' => 'Ciudad',
            'phone' => '5555-5555',
        ];

        $this->actingAs($user);
        foreach (['unavailable', 'inconclusive'] as $attempt) {
            $this->post(route('credits.receipts.store'), array_replace($payload, [
                'idempotency_key' => $payload['idempotency_key'].'-'.$attempt,
            ]))->assertSessionHasErrors('customer.doc_number');

            $this->assertDatabaseCount('credit_receipts', 0);
            $this->assertDatabaseCount('credit_receipt_lines', 0);
            $this->assertDatabaseCount('stock_movements', 0);
            $this->assertNull($customer->fresh()->tax_lookup_verified_at);
        }
        Http::assertSentCount(2);

        $this->post(route('credits.receipts.store'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('credit_receipts', [
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'customer_name' => 'CLIENTE VALIDADO',
            'customer_doc_number' => '12345678',
        ]);
        $customer->refresh();
        $this->assertNotNull($customer->tax_lookup_verified_at);
        $this->assertTrue($customer->name_locked);
        $this->assertNotEmpty($customer->tax_lookup_payload);

        CustomerTaxLookup::query()->where('business_id', $business->id)
            ->where('country', 'GT')->where('doc_type', 'NIT')->where('doc_number', $customer->doc_number)->delete();
        $this->post(route('credits.receipts.store'), array_replace($payload, [
            'idempotency_key' => $payload['idempotency_key'].'-verified',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(2, CreditReceipt::query()->where('customer_id', $customer->id)->count());
        Http::assertSentCount(3);
    }

    public function test_credit_reservation_persists_a_general_discount_snapshot(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 58.45);
        $payload = $this->creditPayload($product, 1);
        $payload['discount'] = [
            'type' => 'fixed',
            'value' => 0.45,
            'reason' => 'Promoción de reserva',
        ];

        $response = $this->actingAs($user)
            ->post(route('credits.receipts.store'), $payload)
            ->assertRedirect();
        $response->assertSessionHasNoErrors();

        $receipt = CreditReceipt::query()->sole();
        $line = CreditReceiptLine::query()->sole();

        $this->assertSame(1, $receipt->snapshot_version);
        $this->assertSame('fixed', $receipt->discount_type);
        $this->assertSame('0.45', (string) $receipt->discount_amount);
        $this->assertSame('58.00', (string) $receipt->total);
        $this->assertSame('58.45', (string) $line->subtotal_before_discount);
        $this->assertSame('0.00', (string) $line->line_discount_amount);
        $this->assertSame('0.45', (string) $line->general_discount_amount);
        $this->assertSame('58.00', (string) $line->total_after_discount);
    }

    public function test_pos_credit_reservation_submission_preserves_existing_discounts(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $creditPayload = Str::before(
            Str::after($source, "router.post(route('credits.receipts.store'), {"),
            '}, {',
        );

        $this->assertStringNotContainsString('El crédito no admite descuentos.', $source);
        $this->assertStringContainsString('line_discount_amount: lineDiscountAmount(item),', $creditPayload);
        $this->assertStringContainsString('line_discount_reason: item.line_discount_reason?.trim() || null,', $creditPayload);
        $this->assertStringContainsString('discount: discount ? {', $creditPayload);
        $this->assertStringContainsString('type: discount.type,', $creditPayload);
        $this->assertStringContainsString('value: Number(discount.value),', $creditPayload);
        $this->assertStringContainsString('reason: discount.reason.trim() || null,', $creditPayload);
        $this->assertStringContainsString('discountError(discount, discountEligibleSubtotal)', $source);
        $this->assertStringContainsString('discountError(nextDiscount, discountEligibleSubtotal)', $source);
    }

    public function test_credit_invoice_read_contract_keeps_discounted_reservations_separate(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', enableCredits: true);
        $productA = $this->product($business, stock: 10, salePrice: 100);
        $productB = $this->product($business, stock: 10, salePrice: 200);

        $reservationA = $this->creditPayload($productA, 1);
        $reservationA['items'][0]['line_discount_amount'] = 10;
        $reservationA['items'][0]['line_discount_reason'] = 'Promoción A';
        $reservationA['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General A'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationA)->assertSessionHasNoErrors();

        $reservationB = $this->creditPayload($productB, 1);
        $reservationB['items'][0]['line_discount_amount'] = 20;
        $reservationB['items'][0]['line_discount_reason'] = 'Promoción B';
        $reservationB['discount'] = ['type' => 'fixed', 'value' => 15, 'reason' => 'General B'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationB)->assertSessionHasNoErrors();

        $lines = CreditReceiptLine::query()->orderBy('id')->get();

        $this->actingAs($user)
            ->getJson('/credits/invoice-lines?line_ids[]='.$lines[0]->id.'&line_ids[]='.$lines[1]->id)
            ->assertOk()
            ->assertJsonPath('data.customer_id', $lines[0]->receipt->customer_id)
            ->assertJsonPath('data.lines.0.credit_receipt_id', $lines[0]->credit_receipt_id)
            ->assertJsonPath('data.lines.0.quantity.original', '1.0000')
            ->assertJsonPath('data.lines.0.commercial.original.gross', '100.00')
            ->assertJsonPath('data.lines.0.commercial.original.line_discount', '10.00')
            ->assertJsonPath('data.lines.0.commercial.original.general_discount', '5.00')
            ->assertJsonPath('data.lines.0.commercial.pending.net', '85.00')
            ->assertJsonPath('data.lines.1.commercial.original.gross', '200.00')
            ->assertJsonPath('data.lines.1.commercial.original.line_discount', '20.00')
            ->assertJsonPath('data.lines.1.commercial.original.general_discount', '15.00')
            ->assertJsonPath('data.lines.1.commercial.pending.net', '165.00');
    }

    public function test_credit_invoice_preview_is_decimal_exact_and_does_not_modify_the_reservation(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '1.0005';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();

        $this->actingAs($user)
            ->postJson('/credits/invoice-preview', ['line_id' => $line->id, 'quantity' => '0.5000'])
            ->assertOk()
            ->assertJsonPath('data.credit_line_id', $line->id)
            ->assertJsonPath('data.commercial.quantity', '0.5')
            ->assertJsonPath('data.commercial.gross', '21.07')
            ->assertJsonPath('data.commercial.net', '21.07');

        $this->assertSame('1.0005', (string) $line->fresh()->qty_pending);
        $this->assertSame(0, $line->invoices()->count());
    }

    public function test_credit_invoice_read_contract_uses_only_active_monetary_assignments(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['line_discount_amount'] = 10;
        $reservation['items'][0]['line_discount_reason'] = 'Promoción';
        $reservation['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $sale = $this->invoiceSale($business);

        CreditReceiptLineInvoice::query()->create([
            'business_id' => $business->id,
            'credit_receipt_line_id' => $line->id,
            'sale_id' => $sale->id,
            'quantity' => '0.5000',
            'amount' => 42.50,
            'subtotal_before_discount' => 50,
            'line_discount_amount' => 5,
            'general_discount_amount' => 2.50,
            'total_after_discount' => 42.50,
        ]);
        CreditReceiptLineInvoice::query()->create([
            'business_id' => $business->id,
            'credit_receipt_line_id' => $line->id,
            'sale_id' => $sale->id,
            'quantity' => '0.2500',
            'amount' => 21.25,
            'subtotal_before_discount' => 25,
            'line_discount_amount' => 2.50,
            'general_discount_amount' => 1.25,
            'total_after_discount' => 21.25,
            'reversed_at' => now(),
        ]);
        $line->update(['qty_invoiced' => '0.5000', 'qty_pending' => '0.5000', 'status' => 'partially_invoiced']);

        $this->actingAs($user)
            ->getJson('/credits/invoice-lines?line_ids[]='.$line->id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.commercial.monetary_allocation_state', 'complete')
            ->assertJsonPath('data.lines.0.commercial.pending.gross', '50.00')
            ->assertJsonPath('data.lines.0.commercial.pending.line_discount', '5.00')
            ->assertJsonPath('data.lines.0.commercial.pending.general_discount', '2.50')
            ->assertJsonPath('data.lines.0.commercial.pending.net', '42.50');
    }

    public function test_credit_invoice_read_contract_marks_historical_reservations_without_inventing_discounts(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['credits', 'pos'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $line = $this->creditReservation($business, BranchInventory::defaultBranch($business->id), $product, 2);
        $sale = $this->invoiceSale($business);
        CreditReceiptLineInvoice::query()->create([
            'business_id' => $business->id,
            'credit_receipt_line_id' => $line->id,
            'sale_id' => $sale->id,
            'quantity' => 1,
            'amount' => 100,
        ]);
        $line->update(['qty_invoiced' => 1, 'qty_pending' => 1, 'status' => 'partially_invoiced']);

        $this->actingAs($user)
            ->getJson('/credits/invoice-lines?line_ids[]='.$line->id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.snapshot_version', null)
            ->assertJsonPath('data.lines.0.commercial.monetary_allocation_state', 'historical')
            ->assertJsonPath('data.lines.0.commercial.original', null)
            ->assertJsonPath('data.lines.0.commercial.pending', null);

        ProductPrice::query()->where('product_id', $product->id)->update(['price' => '120.00']);
        $preview = [
            'reservation_invoice_version' => 2,
            'customer_id' => $line->receipt()->firstOrFail()->customer_id,
            'items' => [[
                'product_id' => $product->id, 'credit_line_id' => $line->id,
                'quantity' => 1, 'price_source' => 'credit_reservation',
            ]],
        ];
        $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.lines.0.plan.commercial_mode', 'historical')
            ->assertJsonMissingPath('data.lines.0.plan.original')
            ->assertJsonPath('data.totals.net', '100.00');
        $preview['items'][0]['reservation_commercial'] = ['unit_price' => '105.00'];
        $this->postJson(route('credits.invoice-preview'), $preview)->assertUnprocessable()
            ->assertJsonValidationErrors('items');
    }

    public function test_credit_invoice_read_contract_rejects_lines_outside_the_active_tenant_and_branch(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $line = $this->creditReservation($business, BranchInventory::defaultBranch($business->id), $product, 1);
        [$otherBusiness, $otherUser] = $this->tenant(modules: ['credits'], role: 'owner', enableCredits: true);

        $this->actingAs($otherUser)
            ->getJson('/credits/invoice-lines?line_ids[]='.$line->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('line_ids');

        $this->actingAs($otherUser)
            ->postJson('/credits/invoice-preview', ['line_id' => $line->id, 'quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('line_id');

        $otherBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal no activa',
            'code' => 'NOACTIVA',
            'is_active' => true,
        ]);
        $line->receipt->update(['branch_id' => $otherBranch->id]);
        $line->update(['branch_id' => $otherBranch->id]);

        $this->actingAs($user)
            ->getJson('/credits/invoice-lines?line_ids[]='.$line->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('line_ids');
    }

    public function test_pos_uses_the_credit_invoice_read_contract_and_blocks_new_snapshots_temporarily(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString("route('credits.invoice-lines')", $source);
        $this->assertStringContainsString("route('credits.invoice-preview')", $source);
        $this->assertStringContainsString('creditInvoiceContractStatus', $source);
        $this->assertStringContainsString('creditInvoicePreviews', $source);
        $this->assertStringContainsString("creditInvoiceContractStatus === 'ready'", $source);
        $this->assertStringContainsString('creditInvoiceContractsLoadedFor === creditInvoiceContractRequestKey', $source);
        $this->assertStringContainsString('hasNewCreditReservationSnapshot && creditInvoiceTotals === null', $source);
        $this->assertMatchesRegularExpression('/if \(snapshotCommercialUnavailable \|\| checkoutNeedsReview\) \{[^}]+return;/s', $source);
    }

    public function test_pos_v2_preview_is_scoped_to_the_current_cart_request_and_cancels_superseded_work(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $this->assertStringContainsString('businessId, activeBranchId, fiscalCustomerPayload(data.customer), creditInvoiceContractRequestKey, reservationPreviewBody', $source);
        $this->assertStringContainsString('reservationPreviewState?.scope === reservationPreviewScope', $source);
        $this->assertStringContainsString('reservationPreviewSequence.current === requestId', $source);
        $this->assertStringContainsString('controller.abort();', $source);
        $this->assertStringContainsString('reservation_preview_fingerprint: reservationPreview.fingerprint', $source);
        $this->assertStringContainsString('reservationPreview?.fingerprint !== checkoutFingerprint', $source);
    }

    public function test_pos_v2_draft_preserves_explicit_terms_and_blocks_downgrade_when_disabled(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => false]);
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business);
        $branch = BranchInventory::defaultBranch($business->id);
        $line = $this->creditReservation($business, $branch, $product, 2);
        $this->actingAs($user)->postJson(route('operation-drafts.store'), [
            'type' => 'pos_sale', 'branch_id' => $branch->id,
            'payload' => [
                'reservation_invoice_version' => 2,
                'cart' => [[
                    'product_id' => $product->id, 'credit_line_id' => $line->id, 'quantity' => '1',
                    'reservation_commercial' => [
                        'unit_price' => '97.50',
                        'line_discount' => ['type' => 'fixed', 'value' => '0.00', 'reason' => 'Quitar descuento'],
                    ],
                ]],
            ],
        ])->assertCreated()
            ->assertJsonPath('draft.payload.reservation_invoice_version', 2)
            ->assertJsonPath('draft.payload.cart.0.reservation_commercial.line_discount.value', '0.00')
            ->assertJsonPath('draft.payload.cart.0.reservation_commercial.unit_price', '97.50');
        $this->get(route('sales.create'))->assertInertia(fn (Assert $page) => $page->where('reservation_commercial_v2', false));

        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $draft = Str::before(Str::after($source, 'function buildDraft()'), 'function preparePosDraftRestore');
        $restore = Str::before(Str::after($source, 'function preparePosDraftRestore'), 'function restorePosDraft');
        $this->assertStringContainsString('reservation_invoice_version: 2 as const', $draft);
        $this->assertStringContainsString('reservation_commercial: item.reservation_commercial', $draft);
        $this->assertStringContainsString('reservation_commercial: item.reservation_commercial', $restore);
        $this->assertStringContainsString('setRestoredReservationV2(draftUsesV2)', $restore);
        $this->assertStringContainsString('setClassicReservationCheckout(lineIds.length > 0 && !draftUsesV2)', $restore);
        $this->assertStringContainsString('setCreditInvoiceContractRefresh((version) => version + 1)', $restore);
        $this->assertStringContainsString('<details key={creditInvoiceContractRefresh}', $source);
        $this->assertStringContainsString("const reservationV2Blocked = reservationContract === 'blocked';", $source);
        $this->assertStringContainsString("if (!creditInvoiceContractsVerified || reservationContract !== 'classic')", $source);
        $this->assertStringNotContainsString('reservation_preview_fingerprint:', $draft);
    }

    public function test_credit_reservation_invoice_plan_keeps_multiple_reservation_snapshots_separate(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits', 'discounts'], role: 'owner', enableCredits: true);
        $branch = BranchInventory::defaultBranch($business->id);
        $productA = $this->product($business, stock: 10, salePrice: 100);
        $productB = $this->product($business, stock: 10, salePrice: 200);

        $reservationA = $this->creditPayload($productA, 1);
        $reservationA['items'][0]['line_discount_amount'] = 10;
        $reservationA['items'][0]['line_discount_reason'] = 'Promoción A';
        $reservationA['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General A'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationA)->assertSessionHasNoErrors();

        $reservationB = $this->creditPayload($productB, 1);
        $reservationB['items'][0]['line_discount_amount'] = 20;
        $reservationB['items'][0]['line_discount_reason'] = 'Promoción B';
        $reservationB['discount'] = ['type' => 'fixed', 'value' => 15, 'reason' => 'General B'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationB)->assertSessionHasNoErrors();

        $lines = CreditReceiptLine::query()->orderBy('id')->get();
        $plan = app(CreditReservationInvoicePlanService::class)->prepare($business->id, $branch->id, [
            ['credit_line_id' => $lines[0]->id, 'quantity' => '1.0000', 'unit_price' => '0.01'],
            ['credit_line_id' => $lines[1]->id, 'quantity' => '1.0000', 'total' => '0.01'],
        ]);

        $this->assertSame('snapshot', $plan['lines'][0]['commercial_mode']);
        $this->assertSame((int) $lines[0]->credit_receipt_id, $plan['lines'][0]['credit_receipt_id']);
        $this->assertSame('100.00', $plan['lines'][0]['gross']);
        $this->assertSame('10.00', $plan['lines'][0]['line_discount']);
        $this->assertSame('5.00', $plan['lines'][0]['general_discount']);
        $this->assertSame('85.00', $plan['lines'][0]['net']);
        $this->assertSame((int) $lines[1]->credit_receipt_id, $plan['lines'][1]['credit_receipt_id']);
        $this->assertSame('165.00', $plan['lines'][1]['net']);
        $this->assertSame('300.00', $plan['totals']['gross']);
        $this->assertSame('30.00', $plan['totals']['line_discount']);
        $this->assertSame('20.00', $plan['totals']['general_discount']);
        $this->assertSame('250.00', $plan['totals']['net']);
        $this->assertSame('250.00', bcsub($plan['totals']['gross'], bcadd($plan['totals']['line_discount'], $plan['totals']['general_discount'], 2), 2));
        $this->assertSame(0, CreditReceiptLineInvoice::query()->count());
    }

    public function test_credit_reservation_invoice_plan_is_decimal_exact_and_rejects_unavailable_snapshot_quantities(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], role: 'owner', enableCredits: true);
        $branch = BranchInventory::defaultBranch($business->id);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '1.0005';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();

        $plan = app(CreditReservationInvoicePlanService::class)->prepare($business->id, $branch->id, [
            ['credit_line_id' => $line->id, 'quantity' => '0.5000'],
        ]);
        $this->assertSame('0.5', $plan['lines'][0]['quantity']);
        $this->assertSame('21.07', $plan['lines'][0]['gross']);
        $this->assertSame('21.07', $plan['lines'][0]['net']);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CreditReservationInvoicePlanService::class)->prepare($business->id, $branch->id, [
            ['credit_line_id' => $line->id, 'quantity' => '1.0006'],
        ]);
    }

    public function test_credit_reservation_invoice_plan_keeps_historical_lines_explicit_and_rejects_incomplete_snapshots(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], role: 'owner', enableCredits: true);
        $branch = BranchInventory::defaultBranch($business->id);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $historical = $this->creditReservation($business, $branch, $product, 1);

        $historicalPlan = app(CreditReservationInvoicePlanService::class)->prepare($business->id, $branch->id, [
            ['credit_line_id' => $historical->id, 'quantity' => '1'],
        ]);
        $this->assertSame('historical', $historicalPlan['lines'][0]['commercial_mode']);
        $this->assertNull($historicalPlan['lines'][0]['gross']);
        $this->assertNull($historicalPlan['totals']);

        $snapshot = $this->creditPayload($product, 1);
        $this->actingAs($user)->post(route('credits.receipts.store'), $snapshot)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->orderByDesc('id')->firstOrFail();
        $sale = $this->invoiceSale($business);
        CreditReceiptLineInvoice::query()->create([
            'business_id' => $business->id,
            'credit_receipt_line_id' => $line->id,
            'sale_id' => $sale->id,
            'quantity' => '0.5000',
            'amount' => 50,
        ]);
        $line->update(['qty_invoiced' => '0.5000', 'qty_pending' => '0.5000', 'status' => 'partially_invoiced']);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CreditReservationInvoicePlanService::class)->prepare($business->id, $branch->id, [
            ['credit_line_id' => $line->id, 'quantity' => '0.5000'],
        ]);
    }

    public function test_credit_reservation_invoice_plan_uses_only_active_assignments_and_rejects_other_tenants_or_branches(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits', 'discounts'], role: 'owner', enableCredits: true);
        $branch = BranchInventory::defaultBranch($business->id);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['line_discount_amount'] = 10;
        $reservation['items'][0]['line_discount_reason'] = 'Promoción';
        $reservation['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $sale = $this->invoiceSale($business);
        CreditReceiptLineInvoice::query()->create([
            'business_id' => $business->id,
            'credit_receipt_line_id' => $line->id,
            'sale_id' => $sale->id,
            'quantity' => '0.5000',
            'amount' => 42.50,
            'subtotal_before_discount' => 50,
            'line_discount_amount' => 5,
            'general_discount_amount' => 2.50,
            'total_after_discount' => 42.50,
        ]);
        $line->update(['qty_invoiced' => '0.5000', 'qty_pending' => '0.5000', 'status' => 'partially_invoiced']);

        $plan = app(CreditReservationInvoicePlanService::class)->prepare($business->id, $branch->id, [
            ['credit_line_id' => $line->id, 'quantity' => '0.5'],
        ]);
        $this->assertSame('50.00', $plan['lines'][0]['gross']);
        $this->assertSame('5.00', $plan['lines'][0]['line_discount']);
        $this->assertSame('2.50', $plan['lines'][0]['general_discount']);
        $this->assertSame('42.50', $plan['lines'][0]['net']);

        [$otherBusiness] = $this->tenant(modules: ['credits'], role: 'owner', enableCredits: true);
        try {
            app(CreditReservationInvoicePlanService::class)->prepare($otherBusiness->id, BranchInventory::defaultBranch($otherBusiness->id)->id, [
                ['credit_line_id' => $line->id, 'quantity' => '0.5'],
            ]);
            $this->fail('A line from another tenant must not be available to the invoice plan.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('lines', $exception->errors());
        }

        $otherBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Otra sucursal',
            'code' => 'OTRA-'.uniqid(),
            'is_active' => true,
        ]);
        try {
            app(CreditReservationInvoicePlanService::class)->prepare($business->id, $otherBranch->id, [
                ['credit_line_id' => $line->id, 'quantity' => '0.5'],
            ]);
            $this->fail('A line from another branch must not be available to the invoice plan.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('lines', $exception->errors());
        }
    }

    public function test_recent_fel_nit_flow_files_do_not_contain_mojibake_markers(): void
    {
        $files = [
            app_path('Support/GuatemalaNitCustomerResolver.php'),
            app_path('Http/Controllers/CustomerController.php'),
            app_path('Http/Controllers/SaleController.php'),
            resource_path('js/Pages/Sales/POS.tsx'),
            base_path('tests/Feature/CriticalPosFelFlowTest.php'),
        ];

        foreach ($files as $file) {
            $source = file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression(
                '/[\x{00C2}\x{00C3}\x{00E2}\x{00EF}\x{FFFD}]/u',
                $source,
                "Mojibake marker found in {$file}",
            );
        }
    }

    public function test_fel_invoice_rejects_changed_nit_even_when_request_sends_lookup_flag(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente Validado',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('certifySale')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'id' => $customer->id,
                    'name' => 'Cliente Validado',
                    'doc_type' => 'NIT',
                    'doc_number' => '57289086',
                    'country' => 'GT',
                    'name_locked' => true,
                    'tax_lookup_verified_at' => now()->toDateTimeString(),
                ],
            ))
            ->assertSessionHasErrors([
                'customer.doc_number' => 'El NIT fue modificado después de la validación. Valídalo nuevamente.',
            ]);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_receipt_disabled_is_not_exposed_as_available_pos_document_type(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'fel_gt'],
            allowReceipts: false,
            allowInvoices: true,
        );
        $this->felSettings($business);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('available_document_types', ['invoice'])
                ->where('credit_available', false)
            );
    }

    public function test_pos_exposes_only_invoice_and_credit_when_receipt_is_disabled(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'fel_gt', 'credits'],
            allowReceipts: false,
            allowInvoices: true,
            enableCredits: true,
        );
        $this->felSettings($business);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('available_document_types', ['invoice'])
                ->where('credit_available', true)
            );
    }

    public function test_only_invoice_enabled_exposes_one_pos_document_type(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'fel_gt'],
            allowReceipts: false,
            allowInvoices: true,
        );
        $this->felSettings($business);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('available_document_types', ['invoice'])
                ->where('credit_available', false)
            );
    }

    public function test_only_credit_enabled_exposes_credit_without_sale_document_types(): void
    {
        [, $user] = $this->tenant(
            modules: ['pos', 'credits'],
            allowReceipts: false,
            allowInvoices: false,
            enableCredits: true,
        );

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('available_document_types', [])
                ->where('credit_available', true)
            );
    }

    public function test_invoice_disabled_rejects_invoice_request(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice'))
            ->assertSessionHasErrors([
                'document_type' => 'El tipo de documento seleccionado no está habilitado.',
            ]);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_receipt_disabled_rejects_receipt_request(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowReceipts: false,
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100))
            ->assertSessionHasErrors([
                'document_type' => 'El tipo de documento seleccionado no está habilitado.',
            ]);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_credit_receipt_creation_is_rejected_without_credit_create_permission(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'credits'],
            role: 'reports',
            enableCredits: true,
        );
        $product = $this->product($business);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 1))
            ->assertForbidden();
    }

    public function test_invoice_request_is_rejected_when_fel_is_not_configured(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $product = $this->product($business);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice'))
            ->assertSessionHasErrors(['document_type']);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_both_document_types_enabled_respects_requested_receipt(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, documentType: 'receipt'))
            ->assertSessionHasNoErrors();

        $this->assertSame('receipt', Sale::query()->firstOrFail()->document_type);
    }

    public function test_manual_price_is_rejected_when_tenant_setting_is_disabled(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'owner', allowManualPrice: false);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $response = $this
            ->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 50,
                itemOverrides: [
                    'manual_price' => true,
                    'price_source' => 'manual',
                    'unit_price' => 50,
                ],
            ));

        $response->assertForbidden();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_manual_price_requires_permission_even_when_tenant_setting_is_enabled(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'cashier', allowManualPrice: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $response = $this
            ->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                itemOverrides: [
                    'manual_price' => true,
                    'price_source' => 'manual',
                    'unit_price' => 100,
                ],
            ));

        $response->assertForbidden();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_direct_permission_allows_manual_price_with_required_margin(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'cashier', allowManualPrice: true);
        TenantSetting::query()->where('business_id', $business->id)->update([
            'manual_price_min_margin_percent' => 20,
        ]);
        Permissions::assignDirectPermissions($user, [Permissions::POS_MANUAL_PRICE]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 55,
                itemOverrides: [
                    'manual_price' => true,
                    'price_source' => 'manual',
                    'unit_price' => 55,
                ],
            ))
            ->assertSessionHasErrors(['items']);

        $this->assertDatabaseCount('sales', 0);

        $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 60,
                itemOverrides: [
                    'manual_price' => true,
                    'price_source' => 'manual',
                    'unit_price' => 60,
                ],
            ))
            ->assertSessionHasNoErrors();

        $this->assertSame('60.00', (string) SaleItem::query()->firstOrFail()->unit_price);
    }

    public function test_manual_price_error_does_not_expose_cost_or_margin(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'cashier', allowManualPrice: true);
        TenantSetting::query()->where('business_id', $business->id)->update([
            'manual_price_min_margin_percent' => 20,
        ]);
        Permissions::assignDirectPermissions($user, [Permissions::POS_MANUAL_PRICE]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 55,
                itemOverrides: [
                    'manual_price' => true,
                    'price_source' => 'manual',
                    'unit_price' => 55,
                ],
            ));

        $response->assertSessionHasErrors(['items' => 'Este precio no está permitido.']);
        $this->assertStringNotContainsString('costo', mb_strtolower(session('errors')->first('items')));
        $this->assertStringNotContainsString('margen', mb_strtolower(session('errors')->first('items')));
    }

    public function test_manual_price_policy_enforces_the_cost_floor_and_fixed_discount_steps(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'cashier', allowManualPrice: true);
        $settings = TenantSetting::query()->where('business_id', $business->id)->firstOrFail();
        $settings->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_COST_MARKUP,
            'manual_price_min_markup_percent' => 15,
            'manual_price_min_margin_percent' => 15,
        ]);
        Permissions::assignDirectPermissions($user, [Permissions::POS_MANUAL_PRICE]);
        $product = $this->product($business, stock: 10, salePrice: 200);
        $product->update(['cost_price' => 100]);
        $this->openCashRegister($business, $user);

        $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 114.99, itemOverrides: [
                'manual_price' => true,
                'price_source' => 'manual',
                'unit_price' => 114.99,
            ]))
            ->assertSessionHasErrors(['items']);

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame([2.0, 5.0, 10.0, 15.0, 20.0, 25.0], ManualPricePolicy::percentageSteps($settings->refresh()));
        $this->assertSame(120.0, ManualPricePolicy::calculateFromPercentage($settings->refresh(), $product->refresh(), 40, 200));

        try {
            ManualPricePolicy::calculateFromPercentage($settings->refresh(), $product->refresh(), 43, 200);
            $this->fail('A percentage discount below the cost floor must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame(ManualPricePolicy::INVALID_PRICE_MESSAGE, $exception->errors()['items'][0]);
        }

        $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 115, itemOverrides: [
                'manual_price' => true,
                'price_source' => 'manual',
                'unit_price' => 115,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('115.00', (string) SaleItem::query()->firstOrFail()->unit_price);
    }

    public function test_manual_price_percentage_discount_honors_the_configured_maximum(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'cashier', allowManualPrice: true);
        $settings = TenantSetting::query()->where('business_id', $business->id)->firstOrFail();
        $settings->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_PRICE_DISCOUNT,
            'manual_price_max_discount_percent' => 15,
        ]);
        Permissions::assignDirectPermissions($user, [Permissions::POS_MANUAL_PRICE]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $product->update(['cost_price' => 1]);
        $this->openCashRegister($business, $user);

        $this->assertSame([2.0, 5.0, 10.0, 15.0, 20.0, 25.0], ManualPricePolicy::percentageSteps($settings->refresh()));
        $this->assertSame(85.0, ManualPricePolicy::calculateFromPercentage($settings->refresh(), $product->refresh(), 15, 100));

        try {
            ManualPricePolicy::calculateFromPercentage($settings->refresh(), $product->refresh(), 20, 100);
            $this->fail('A percentage discount above the configured maximum must be rejected.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame('El descuento máximo permitido es 15%.', $exception->errors()['items'][0]);
        }

        $this
            ->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 85, itemOverrides: [
                'manual_price' => true,
                'price_source' => 'manual',
                'unit_price' => 85,
            ]))
            ->assertSessionHasNoErrors();

        $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 80, itemOverrides: [
                'manual_price' => true,
                'price_source' => 'manual',
                'unit_price' => 80,
            ]))
            ->assertSessionHasErrors(['items']);

        $this->assertSame('85.00', (string) SaleItem::query()->firstOrFail()->unit_price);
    }

    public function test_manual_price_percentage_controls_are_available_regardless_of_the_configured_mode(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'cashier', allowManualPrice: true);
        TenantSetting::query()->where('business_id', $business->id)->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_NONE,
            'manual_price_min_markup_percent' => 15,
            'manual_price_min_margin_percent' => 15,
        ]);
        Permissions::assignDirectPermissions($user, [Permissions::POS_MANUAL_PRICE]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 70, itemOverrides: [
                'manual_price' => true,
                'price_source' => 'manual',
                'unit_price' => 70,
            ]))
            ->assertSessionHasNoErrors();

        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $this->assertStringContainsString('const showPercentageControls = canUseManualPrice && !editReservation;', $source);
        $this->assertStringContainsString('Descuentos rápidos hasta 25 %. Otros sujetos al precio mínimo permitido', $source);
        $this->assertStringContainsString('priceFromManualPercentage', $source);
    }

    public function test_manual_percentage_calculation_discounts_the_original_price_and_respects_cost(): void
    {
        [$business] = $this->tenant(modules: ['pos'], role: 'owner', allowManualPrice: true);
        $settings = TenantSetting::query()->where('business_id', $business->id)->firstOrFail();
        $product = $this->product($business, stock: 10, salePrice: 200);
        $product->update(['cost_price' => 100]);

        $settings->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_COST_MARKUP,
            'manual_price_min_markup_percent' => 15,
            'manual_price_min_margin_percent' => 15,
        ]);

        $this->assertSame(120.0, ManualPricePolicy::calculateFromPercentage($settings->refresh(), $product->refresh(), 40));

        $settings->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_PRICE_DISCOUNT,
            'manual_price_max_discount_percent' => 10,
        ]);

        $this->assertSame(180.0, ManualPricePolicy::calculateFromPercentage($settings->refresh(), $product->refresh(), 10, 200));
    }

    public function test_role_permission_and_super_admin_bypass_permission_checks(): void
    {
        [$business, $user] = $this->tenant(role: 'cashier');
        $role = Role::query()->where('key', 'cashier')->whereNull('business_id')->firstOrFail();
        $permission = Permission::query()->where('key', Permissions::SALES_DISCOUNT_APPLY)->firstOrFail();

        $this->assertFalse(Permissions::userHas($user, Permissions::SALES_DISCOUNT_APPLY));

        $role->permissions()->attach($permission->id);
        $user->refresh()->load('roles.permissions');

        $this->assertTrue(Permissions::userHas($user, Permissions::SALES_DISCOUNT_APPLY));

        $superAdmin = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'super_admin',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $this->assertTrue(Permissions::userHas($superAdmin, Permissions::SUPER_ADMIN_ROLES_MANAGE));
    }

    public function test_tenant_user_cannot_create_roles_but_can_assign_existing_roles_to_users(): void
    {
        [$business, $owner] = $this->tenant(role: 'owner');

        $this->actingAs($owner)
            ->post(route('super-admin.security.roles.store'), [
                'key' => 'tenant_created',
                'name' => 'Tenant Created',
                'permissions' => [],
            ])
            ->assertForbidden();

        $response = $this->actingAs($owner)
            ->post(route('users.store'), [
                'name' => 'Nuevo Cajero',
                'email' => 'cashier-'.uniqid().'@test.test',
                'role' => 'cashier',
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

        $response->assertRedirect();
        $user = User::query()->where('business_id', $business->id)->where('email', 'like', 'cashier-%')->firstOrFail();

        $this->assertTrue($user->roles()->where('key', 'cashier')->exists());
    }

    public function test_super_admin_can_manage_security_roles_permissions_and_assignments(): void
    {
        [$business] = $this->tenant(role: 'cashier');
        $superAdmin = User::factory()->create([
            'business_id' => null,
            'role' => 'super_admin',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $permissionKey = 'custom.audit.'.uniqid();
        $roleKey = 'custom_role_'.uniqid();

        $this->actingAs($superAdmin)
            ->get(route('super-admin.security.roles'))
            ->assertOk();

        $this->actingAs($superAdmin)
            ->post(route('super-admin.security.permissions.store'), [
                'key' => $permissionKey,
                'name' => 'Permiso auditoria',
                'group' => 'Auditoria',
                'description' => 'Permiso temporal de prueba.',
            ])
            ->assertRedirect();

        $permission = Permission::query()->where('key', $permissionKey)->firstOrFail();

        $this->actingAs($superAdmin)
            ->post(route('super-admin.security.roles.store'), [
                'scope' => 'tenant',
                'business_id' => $business->id,
                'key' => $roleKey,
                'name' => 'Rol Auditoria',
                'is_active' => true,
                'permissions' => [$permissionKey],
            ])
            ->assertRedirect();

        $role = Role::query()->where('key', $roleKey)->where('business_id', $business->id)->firstOrFail();
        $this->assertTrue($role->permissions()->where('key', $permissionKey)->exists());

        $tenantUser = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_active' => true,
            'is_super_admin' => false,
        ]);

        $this->actingAs($superAdmin)
            ->put(route('super-admin.security.assignments.update', $tenantUser), [
                'role_ids' => [$role->id],
                'permission_ids' => [],
            ])
            ->assertRedirect();

        $this->assertTrue($tenantUser->fresh()->roles()->whereKey($role->id)->exists());
        $this->assertTrue(Permissions::userHas($tenantUser->fresh(), $permissionKey));

        $this->actingAs($superAdmin)
            ->delete(route('super-admin.security.roles.destroy', $role))
            ->assertStatus(422);
    }

    public function test_tenant_user_permissions_are_action_specific(): void
    {
        [$business, $user] = $this->tenant(role: 'cashier');
        $user->roles()->detach();
        Permissions::assignDirectPermissions($user, [Permissions::USERS_VIEW]);

        $this->actingAs($user)
            ->post(route('users.store'), [
                'name' => 'Sin permiso',
                'email' => 'blocked-'.uniqid().'@test.test',
                'role' => 'cashier',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertForbidden();

        Permissions::assignDirectPermissions($user, [
            Permissions::USERS_VIEW,
            Permissions::USERS_CREATE,
            Permissions::USERS_ASSIGN_ROLES,
        ]);

        $this->actingAs($user)
            ->post(route('users.store'), [
                'name' => 'Permitido',
                'email' => 'allowed-'.uniqid().'@test.test',
                'role' => 'cashier',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'business_id' => $business->id,
            'name' => 'Permitido',
            'role' => 'cashier',
        ]);
    }

    public function test_user_without_rbac_assignment_does_not_receive_legacy_role_permissions(): void
    {
        [, $user] = $this->tenant(role: 'owner');

        $this->assertTrue(Permissions::userHas($user, Permissions::POS_SELL));

        $user->roles()->detach();
        $user->directPermissions()->detach();

        $this->assertFalse(Permissions::userHas($user->fresh(), Permissions::POS_SELL));
    }

    public function test_default_price_list_is_used_and_stored_when_multiple_price_lists_exist(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();
        $other = PriceType::create([
            'business_id' => $business->id,
            'name' => 'Mayorista',
            'is_default' => false,
            'is_active' => true,
        ]);

        ProductPrice::query()->updateOrCreate(
            ['business_id' => $business->id, 'product_id' => $product->id, 'price_type_id' => $default->id],
            ['price' => 123, 'is_active' => true],
        );
        ProductPrice::query()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'price_type_id' => $other->id,
            'price' => 999,
            'is_active' => true,
        ]);

        $this->openCashRegister($business, $user);

        $response = $this
            ->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 123));

        $response->assertRedirect(route('sales.create'));
        $response->assertSessionHasNoErrors();

        $line = SaleItem::query()->firstOrFail();

        $this->assertSame($default->id, $line->price_type_id);
        $this->assertSame('123.00', (string) $line->unit_price);
        $this->assertSame('price_list', $line->price_source);
    }

    public function test_branch_pricing_uses_active_branch_price_in_pos(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'cash_register', 'branches'],
            role: 'owner',
            pricingScope: 'branch',
        );
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $product = $this->product($business, stock: 10, salePrice: 80);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();
        $branchA = BranchInventory::defaultBranch($business->id);
        $branchB = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);

        BranchProductPrice::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'price_type_id' => $default->id,
            'price' => 100,
            'is_active' => true,
        ]);
        BranchProductPrice::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'price_type_id' => $default->id,
            'price' => 150,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branchA->id])
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->assertJsonPath('products.0.sale_price', '100');

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branchB->id])
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->assertJsonPath('products.0.sale_price', '150');
    }

    public function test_pos_index_does_not_send_full_product_catalog(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);

        for ($i = 0; $i < 120; $i++) {
            $this->product($business, name: 'Producto '.$i, stock: 1, salePrice: 10);
        }

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('products', [])
            );
    }

    public function test_pos_product_search_is_limited_tenant_scoped_and_includes_zero_stock(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);
        [$otherBusiness] = $this->tenant(modules: ['pos']);

        for ($i = 0; $i < 35; $i++) {
            $this->product($business, name: 'Bomba '.$i, stock: $i === 0 ? 0 : 5, salePrice: 25);
        }
        $otherProduct = $this->product($otherBusiness, name: 'Bomba Tenant Ajeno', stock: 5, salePrice: 999);

        $response = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => 'Bomba']))
            ->assertOk();

        $products = $response->json('products');

        $this->assertCount(30, $products);
        $this->assertNotContains($otherProduct->id, array_column($products, 'id'));
        $this->assertTrue(collect($products)->contains(fn (array $product) => (float) $product['available_stock'] === 0.0));
    }

    public function test_pos_product_search_supports_category_filter_without_text_and_combined_with_text(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);
        [$otherBusiness] = $this->tenant(modules: ['pos']);
        $screws = Category::query()->create(['business_id' => $business->id, 'name' => 'Tornillos']);
        $tools = Category::query()->create(['business_id' => $business->id, 'name' => 'Herramientas']);
        $otherTenantCategory = Category::query()->create(['business_id' => $otherBusiness->id, 'name' => 'Tornillos']);

        Product::query()->create($this->productRecord($business, ['name' => 'Tornillo galvanizado', 'code' => 'TOR-001', 'category_id' => $screws->id]));
        Product::query()->create($this->productRecord($business, ['name' => 'Tornillo negro', 'code' => 'TOR-002', 'category_id' => $screws->id]));
        Product::query()->create($this->productRecord($business, ['name' => 'Martillo', 'code' => 'MAR-001', 'category_id' => $tools->id]));
        $otherTenantProduct = Product::query()->create($this->productRecord($otherBusiness, ['name' => 'Tornillo ajeno', 'code' => 'TOR-999', 'category_id' => $otherTenantCategory->id]));

        $categoryResponse = $this->actingAs($user)
            ->get(route('sales.products.search', ['category_id' => $screws->id]))
            ->assertOk();

        $this->assertCount(2, $categoryResponse->json('products'));
        $this->assertNotContains($otherTenantProduct->id, array_column($categoryResponse->json('products'), 'id'));

        $combinedResponse = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => 'galvanizado', 'category_id' => $screws->id]))
            ->assertOk();

        $this->assertCount(1, $combinedResponse->json('products'));
        $this->assertSame('Tornillo galvanizado', $combinedResponse->json('products.0.name'));
    }

    public function test_pos_product_search_does_not_leak_other_tenant_product_by_name_code_or_barcode(): void
    {
        [$businessA, $userA] = $this->tenant(modules: ['pos']);
        [$businessB, $userB] = $this->tenant(modules: ['pos']);

        $myjProduct = Product::query()->create($this->productRecord($businessA, [
            'name' => 'Producto MyJ',
            'code' => 'MYJ-CODE',
            'barcode' => 'MYJ-BAR',
        ]));
        $ferrymasProduct = Product::query()->create($this->productRecord($businessB, [
            'name' => 'BOMBA FERRYMAS SECRETA',
            'code' => 'FERRY-CODE-001',
            'barcode' => 'FERRY-BAR-001',
        ]));

        foreach (['BOMBA FERRYMAS SECRETA', 'FERRY-CODE-001', 'FERRY-BAR-001'] as $term) {
            $response = $this->actingAs($userA)
                ->get(route('sales.products.search', ['q' => $term]))
                ->assertOk();

            $this->assertNotContains($ferrymasProduct->id, array_column($response->json('products'), 'id'));
            $this->assertNotContains($ferrymasProduct->id, array_column($response->json('exact_barcode_matches'), 'id'));
            $this->assertNotContains($ferrymasProduct->id, array_column($response->json('exact_code_matches'), 'id'));
        }

        $this->actingAs($userA)
            ->get(route('sales.products.search', ['q' => 'MYJ-CODE']))
            ->assertOk()
            ->assertJsonPath('products.0.id', $myjProduct->id);

        $this->actingAs($userB)
            ->get(route('sales.products.search', ['q' => 'FERRY-CODE-001']))
            ->assertOk()
            ->assertJsonPath('products.0.id', $ferrymasProduct->id);
    }

    public function test_pos_product_search_prevents_orwhere_tenant_leakage(): void
    {
        [, $userA] = $this->tenant(modules: ['pos']);
        [$businessB] = $this->tenant(modules: ['pos']);
        $ferrymasProduct = Product::query()->create($this->productRecord($businessB, [
            'name' => 'Tornillo Ferrymas',
            'code' => 'OR-LEAK-CODE',
            'barcode' => 'OR-LEAK-BAR',
        ]));

        $response = $this->actingAs($userA)
            ->get(route('sales.products.search', ['q' => 'OR-LEAK']))
            ->assertOk();

        $this->assertSame([], $response->json('products'));
        $this->assertNotContains($ferrymasProduct->id, array_column($response->json('products'), 'id'));
    }

    public function test_pos_product_search_rejects_category_from_another_tenant(): void
    {
        [$businessA, $userA] = $this->tenant(modules: ['pos']);
        [$businessB] = $this->tenant(modules: ['pos']);
        $categoryB = Category::query()->create(['business_id' => $businessB->id, 'name' => 'Categoria Ferrymas']);
        $productB = Product::query()->create($this->productRecord($businessB, [
            'name' => 'Producto categoria ajena',
            'code' => 'CAT-LEAK',
            'category_id' => $categoryB->id,
        ]));
        $productA = Product::query()->create($this->productRecord($businessA, [
            'name' => 'Producto propio',
            'code' => 'CAT-OWN',
        ]));

        $response = $this->actingAs($userA)
            ->get(route('sales.products.search', ['category_id' => $categoryB->id]))
            ->assertOk();

        $this->assertSame([], $response->json('products'));
        $this->assertNotContains($productB->id, array_column($response->json('products'), 'id'));
        $this->assertNotContains($productA->id, array_column($response->json('products'), 'id'));
    }

    public function test_pos_product_search_fetch_by_ids_is_tenant_scoped(): void
    {
        [$businessA, $userA] = $this->tenant(modules: ['pos']);
        [$businessB] = $this->tenant(modules: ['pos']);
        $productA = Product::query()->create($this->productRecord($businessA, ['name' => 'Producto A', 'code' => 'ID-A']));
        $productB = Product::query()->create($this->productRecord($businessB, ['name' => 'Producto B', 'code' => 'ID-B']));

        $response = $this->actingAs($userA)
            ->get(route('sales.products.search', ['ids' => "{$productA->id},{$productB->id}"]))
            ->assertOk();

        $this->assertContains($productA->id, array_column($response->json('products'), 'id'));
        $this->assertNotContains($productB->id, array_column($response->json('products'), 'id'));
    }

    public function test_pos_product_search_uses_only_current_tenant_price_and_stock(): void
    {
        [$businessA, $userA] = $this->tenant(modules: ['pos', 'branches']);
        [$businessB] = $this->tenant(modules: ['pos', 'branches']);
        TenantSetting::query()->whereIn('business_id', [$businessA->id, $businessB->id])->update([
            'pricing_scope' => 'branch',
        ]);
        $branchA = BranchInventory::defaultBranch($businessA->id);
        $branchB = BranchInventory::defaultBranch($businessB->id);
        $productA = $this->product($businessA, name: 'Producto aislado', stock: 3, salePrice: 10);
        $productB = $this->product($businessB, name: 'Producto aislado Ferrymas', stock: 99, salePrice: 999);
        $priceTypeA = PriceType::query()->where('business_id', $businessA->id)->where('is_default', true)->firstOrFail();
        $priceTypeB = PriceType::query()->where('business_id', $businessB->id)->where('is_default', true)->firstOrFail();

        BranchProductPrice::query()->create([
            'business_id' => $businessA->id,
            'branch_id' => $branchA->id,
            'product_id' => $productA->id,
            'price_type_id' => $priceTypeA->id,
            'price' => 10,
            'is_active' => true,
        ]);
        BranchProductPrice::query()->create([
            'business_id' => $businessB->id,
            'branch_id' => $branchB->id,
            'product_id' => $productB->id,
            'price_type_id' => $priceTypeB->id,
            'price' => 999,
            'is_active' => true,
        ]);

        $this->actingAs($userA)
            ->withSession(['active_branch_id' => $branchB->id])
            ->get(route('sales.products.search', ['q' => $productA->code]))
            ->assertOk()
            ->assertJsonPath('products.0.id', $productA->id)
            ->assertJsonPath('products.0.sale_price', '10')
            ->assertJsonPath('products.0.stock', '3');
    }

    public function test_pos_product_search_returns_duplicate_exact_code_matches(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);

        Product::query()->create($this->productRecord($business, ['name' => 'Duplicado A', 'code' => 'DUP-001', 'barcode' => null]));
        Product::query()->create($this->productRecord($business, ['name' => 'Duplicado B', 'code' => 'DUP-001', 'barcode' => null]));

        $response = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => 'DUP-001']))
            ->assertOk();

        $this->assertCount(2, $response->json('products'));
    }

    public function test_pos_product_search_returns_exact_barcode_matches_separately_and_tenant_scoped(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);
        [$otherBusiness] = $this->tenant(modules: ['pos']);
        $product = Product::query()->create($this->productRecord($business, ['name' => 'Producto barcode', 'code' => 'CODE-A', 'barcode' => 'BAR-EXACT-001']));
        $otherProduct = Product::query()->create($this->productRecord($otherBusiness, ['name' => 'Producto ajeno', 'code' => 'CODE-B', 'barcode' => 'BAR-EXACT-001']));

        $response = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => 'BAR-EXACT-001']))
            ->assertOk();

        $this->assertSame($product->id, $response->json('exact_barcode_matches.0.id'));
        $this->assertNotContains($otherProduct->id, array_column($response->json('exact_barcode_matches'), 'id'));
    }

    public function test_pos_product_search_returns_multiple_exact_barcode_matches_when_duplicates_exist(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);

        Product::query()->create($this->productRecord($business, ['name' => 'Barcode A', 'code' => 'BAR-CODE-A', 'barcode' => 'DUP-BAR-POS']));
        Product::query()->create($this->productRecord($business, ['name' => 'Barcode B', 'code' => 'BAR-CODE-B', 'barcode' => 'DUP-BAR-POS']));

        $response = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => 'DUP-BAR-POS']))
            ->assertOk();

        $this->assertCount(2, $response->json('exact_barcode_matches'));
    }

    public function test_pos_enter_flow_only_clears_after_exact_match(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('exactBarcodeMatches = payload.exact_barcode_matches ?? [];', $source);
        $this->assertStringContainsString('const exactMatches = exactBarcodeMatches.length > 0 ? exactBarcodeMatches : exactCodeMatches;', $source);
        $this->assertStringContainsString('const product = exactMatches[0];', $source);
        $this->assertStringNotContainsString('const product = exactMatches[0] ?? results[0]', $source);
        $this->assertStringContainsString('function clearAfterSuccessfulExactEnterAdd()', $source);
        $this->assertStringNotContainsString('function clearAndFocusSearch()', $source);
        $this->assertStringContainsString('onClick={() => handleProductResultClick(product)}', $source);
        $this->assertStringContainsString("setDuplicateProductSelectionMode('exact-enter');", $source);
        $this->assertStringContainsString('const productsByIdRef = useRef(productsById);', $source);
        $this->assertStringContainsString('}, [activeBranchId, draftKey, fetchPosProducts, incomingSourceKey, quotation_edit_source]);', $source);
        $this->assertStringContainsString('restoreDraftWithProducts = (_productMap = productsByIdRef.current)', $source);
        $this->assertDoesNotMatchRegularExpression('/\}, \[[^\]\r\n]*draftKey[^\]\r\n]*\bproductsById\b[^\]\r\n]*\]\);/', $source);
        $this->assertStringContainsString('Selecciona un producto de los resultados.', $source);
    }

    public function test_pos_cart_items_use_two_row_layout_and_latest_item_ordering(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('className="space-y-2 border-b border-slate-100 py-2 last:border-b-0"', $source);
        $this->assertStringContainsString('className="line-clamp-2 break-words font-semibold leading-4 text-slate-900"', $source);
        $this->assertStringContainsString("'grid grid-cols-1 items-start gap-2 sm:grid-cols-[auto_minmax(0,1fr)_auto]'", $source);
        $this->assertStringContainsString('title="Eliminar producto"', $source);
        $this->assertStringContainsString('aria-label="Eliminar producto"', $source);
        $addProduct = Str::before(Str::after($source, 'function addProduct('), 'function removeProduct(');
        $this->assertStringContainsString("{ ...item, quantity: addQuantity(validPhysicalQuantity(item.quantity), '1') ?? item.quantity }", $addProduct);
        $this->assertStringContainsString('cartLineId(item) === cartLineId(existing)', $addProduct);
        $this->assertMatchesRegularExpression('/:\s*\[buildCartItem\(.*?\), \.\.\.items\];/s', $addProduct);
        $this->assertStringNotContainsString('2xl:grid-cols-[minmax(0,1fr)_144px_170px_112px_32px]', $source);
    }

    public function test_pos_customer_summary_can_collapse_and_expand_without_removing_customer_controls(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('const [customerEditing, setCustomerEditing] = useState(false);', $source);
        $this->assertStringContainsString('Cliente: {customerTypeLabel}', $source);
        $this->assertStringContainsString('Editar cliente', $source);
        $this->assertStringContainsString('Listo', $source);
        $this->assertStringContainsString('setCustomerEditing(true);', $source);
        $this->assertStringContainsString('setCustomerEditing(false);', $source);
        $this->assertStringContainsString('Consumidor Final', $source);
        $this->assertStringContainsString('Consultar {guatemalaDocumentLabel}', $source);
    }

    public function test_pos_guatemala_customer_lookup_uses_the_explicit_typed_identity_contract(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString("route('customers.gt.identity-lookup')", $source);
        $this->assertStringContainsString('doc_type=${encodeURIComponent(docType)}', $source);
        $this->assertStringContainsString('doc_number=${encodeURIComponent(docNumber)}', $source);
        $this->assertStringContainsString("docType === 'CUI' && !/^\\d{13}$/.test(docNumber)", $source);
        $this->assertStringContainsString("!['NIT', 'CUI'].includes(docType)", $source);
        $this->assertStringContainsString("doc_type: 'CUI'", $source);
        $this->assertStringContainsString("name: result.customer?.name || result.name || ''", $source);
        $this->assertStringContainsString('name_locked: Boolean(result.customer?.name_locked ?? result.name)', $source);
        $this->assertStringContainsString('address: result.customer?.address || result.address || data.customer.address', $source);
        $this->assertStringContainsString('address_reference: result.customer?.address_reference || data.customer.address_reference', $source);
        $this->assertStringContainsString('department: result.customer?.department || data.customer.department', $source);
        $this->assertStringContainsString('municipality: result.customer?.municipality || data.customer.municipality', $source);
        $this->assertStringContainsString('Consultar {guatemalaDocumentLabel}', $source);
        $this->assertStringNotContainsString("route('customers.gt.nit-lookup')", $source);
        $this->assertStringNotContainsString('invoiceCuiDisabled', $source);
    }

    public function test_pos_renews_only_a_failed_operation_key_after_a_meaningful_mutation(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('failed_submission?: boolean;', $source);
        $this->assertStringContainsString('const [failedSubmission, setFailedSubmission] = useState(false);', $source);
        $this->assertStringContainsString('const latestSubmitSucceededRef = useRef(false);', $source);
        $this->assertStringContainsString('const latestSubmitFailureHandledRef = useRef(false);', $source);
        $this->assertStringContainsString('function renewOperationKeyAfterFailedMutation()', $source);
        $renew = Str::before(Str::after($source, 'function renewOperationKeyAfterFailedMutation()'), 'function handleOperationSubmitError');
        $this->assertMatchesRegularExpression('/!failedSubmission\s*\|\| processing\s*\|\| creditProcessing\s*\|\| saleSubmitLockedRef\.current/', $renew);
        $this->assertMatchesRegularExpression('/return;.*setIdempotencyKey\(makeOperationKey\(\)\);.*setFailedSubmission\(false\);/s', $renew);
        $this->assertStringContainsString('failed_submission: failedSubmission,', $source);
        $this->assertStringContainsString('setFailedSubmission(Boolean(draft.failed_submission));', $source);
        $this->assertStringContainsString('function handleOperationSubmitError(errors: Record<string, string>, fallback: string)', $source);
        $this->assertStringContainsString('function beginOperationSubmit()', $source);
        $this->assertStringContainsString('function finalizeOperationSubmit()', $source);
        $this->assertStringContainsString("errors.idempotency_key", $source);
        $this->assertStringContainsString("const fiscalIntentRejected = errors.fiscal_intent_status === 'rejected';", $source);
        $this->assertStringContainsString('if (fiscalIntentRejected || idempotencyError ===', $source);
        $this->assertStringContainsString('La venta cambió después del intento anterior. Intenta confirmar nuevamente.', $source);
        $this->assertStringContainsString("handleOperationSubmitError(errors as Record<string, string>, 'No se pudo registrar el crédito.')", $source);
        $checkoutErrors = Str::before(Str::after($source, 'const handleCheckoutErrors ='), 'const finishCheckout =');
        $this->assertStringContainsString("handleOperationSubmitError(errors, 'No se pudo completar la venta. Revisa los datos.')", $checkoutErrors);
        $this->assertMatchesRegularExpression('/onError: \(errors\) => \{[^}]*handleCheckoutErrors\(errors as Record<string, string>\);/s', $source);
        $json = Str::before(Str::after($source, 'void persistPosCheckout('), 'useEffect(() =>');
        $this->assertMatchesRegularExpression('/response\.status === 422 && result\?\.safe_to_edit === true.*?persistV2Submission\(false\);.*?handleCheckoutErrors\(fieldErrors, true\);/s', $json);
        $this->assertStringNotContainsString('setIdempotencyKey(makeOperationKey())', $json);
        $this->assertStringContainsString('function updateManualPrice(lineId: string, value: string)', $source);
        $this->assertStringContainsString('function updateQuantity(lineId: string, quantity: number | string)', $source);
        $this->assertStringContainsString('function selectCustomer(customer: Customer)', $source);
        $this->assertStringContainsString('function updatePayment(index: number, field: keyof PaymentLine, value: string)', $source);
        $this->assertStringContainsString('function applyDiscount()', $source);
        $this->assertStringContainsString('unit_price: Number(item.unit_price),', $source);
    }

    public function test_pos_customer_search_keeps_generic_and_named_cf_customers_distinct(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'customers'], role: 'owner');
        $generic = Customer::getOrCreateGenericFinalConsumer($business->id);
        $named = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Alex Lopez',
            'contact_name' => 'Alexandra Lopez',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'phone' => '5555-1010',
            'address' => 'Zona 1',
            'country' => 'GT',
            'is_final_consumer' => true,
        ]);

        $this->actingAs($user)
            ->getJson(route('customers.search', ['search' => 'Alex']))
            ->assertOk()
            ->assertJsonPath('customers.0.id', $named->id)
            ->assertJsonPath('customers.0.doc_type', 'CF')
            ->assertJsonPath('customers.0.doc_number', 'CF');

        $this->actingAs($user)
            ->getJson(route('customers.search', ['search' => '5555-1010']))
            ->assertOk()
            ->assertJsonPath('customers.0.id', $named->id);

        $this->actingAs($user)
            ->getJson(route('customers.search', ['search' => 'Consumidor Final']))
            ->assertOk()
            ->assertJsonPath('customers.0.id', $generic->id);
    }

    public function test_pos_named_cf_selection_preserves_customer_and_fiscal_snapshot(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Alex Lopez',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'phone' => '5555-1010',
            'address' => 'Zona 1',
            'country' => 'GT',
            'is_final_consumer' => true,
        ]);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'phone' => $customer->phone,
                'address' => $customer->address,
                'country' => 'GT',
                'consumidor_final' => true,
            ]))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->sole();

        $this->assertSame($customer->id, $sale->customer_id);
        $this->assertSame('Alex Lopez', $sale->customer_name);
        $this->assertSame('CF', $sale->customer_doc_type);
        $this->assertSame('CF', $sale->customer_doc_number);
    }

    public function test_pos_named_cf_search_is_not_suppressed_or_sent_to_external_identity_lookup(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('isPristineGenericFinalConsumer', $source);
        $this->assertStringNotContainsString('!customerSearchTerm || data.customer.consumidor_final || data.customer.id', $source);
        $this->assertStringContainsString('if (!docNumber || country !== \'GT\' || ![\'NIT\', \'CUI\'].includes(docType))', $source);
        $this->assertStringContainsString('id: customer.id,', $source);
        $this->assertStringContainsString('address_reference: customer.address_reference ?? \'\'', $source);
        $this->assertStringContainsString("doc_type: customer.doc_type ?? (country === 'AR' ? 'DNI' : 'NIT')", $source);
        $this->assertStringContainsString("doc_type: country === 'GT' && consumidorFinal ? 'CF' : docType", $source);
        $this->assertStringContainsString("? { ...payload, doc_type: 'CF', doc_number: 'CF', consumidor_final: true }", $source);
        $this->assertStringContainsString('clearCustomerTypeErrors();', $source);
    }

    public function test_pos_recent_products_are_scoped_and_rehydrated_without_stale_payloads(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('const recentProductsKey = useMemo(', $source);
        $this->assertStringContainsString("pos_recent_products:\${businessId ?? 'unknown'}:\${userId ?? 'unknown'}:\${activeBranchId ?? 'default'}", $source);
        $this->assertStringContainsString('setRecentProductIds(uniqueRecentProductIds', $source);
        $this->assertStringContainsString('localStorage.removeItem(unsafeRecentProductsKey);', $source);
        $this->assertStringContainsString('void fetchPosProducts({ ids: missingIds, limit: 30 })', $source);
        $this->assertStringContainsString('.map((id) => productsById.get(id))', $source);
        $this->assertStringContainsString('String(product.business_id) === String(businessId)', $source);
        $this->assertStringContainsString('product.id,', $source);
        $this->assertStringNotContainsString("const recentProductsKey = 'pos_recent_products';", $source);
        $this->assertStringNotContainsString('productsById.get(product.id) ?? product', $source);
        $this->assertStringNotContainsString('setRecentProducts(loadJson<Product[]>(recentProductsKey', $source);
    }

    public function test_pos_product_search_includes_reserved_stock_and_respects_credit_reservation_setting(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true, reserveStockOnCreditReservations: true);
        $product = $this->product($business, stock: 5, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 2))
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->assertJsonPath('products.0.reserved_stock', '2')
            ->assertJsonPath('products.0.available_stock', '3');

        TenantSetting::query()->where('business_id', $business->id)->update([
            'reserve_stock_on_credit_reservations' => false,
        ]);

        $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->assertJsonPath('products.0.reserved_stock', '0')
            ->assertJsonPath('products.0.available_stock', '5');
    }

    public function test_pos_product_search_hides_other_branch_availability_when_setting_is_disabled(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'branches']);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $otherBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $otherBranch->id, 'product_id' => $product->id],
            ['stock' => 12],
        );

        $payload = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->json('products.0');

        $this->assertArrayNotHasKey('other_branch_availability', $payload);
    }

    public function test_pos_product_search_includes_tenant_scoped_other_branch_availability_when_enabled(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'branches', 'credits'],
            enableCredits: true,
            showOtherBranchesStockInPos: true,
            reserveStockOnCreditReservations: true,
        );
        $product = $this->product($business, stock: 5, salePrice: 100);
        $otherBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $otherBranch->id, 'product_id' => $product->id],
            ['stock' => 12],
        );
        $this->creditReservation($business, $otherBranch, $product, 4);

        [$otherBusiness] = $this->tenant(modules: ['pos', 'branches'], showOtherBranchesStockInPos: true);
        $foreignBranch = Branch::query()->create([
            'business_id' => $otherBusiness->id,
            'name' => 'Sucursal Ajena',
            'code' => 'X',
            'is_active' => true,
        ]);
        ProductBranchStock::query()->create([
            'business_id' => $otherBusiness->id,
            'branch_id' => $foreignBranch->id,
            'product_id' => $product->id,
            'stock' => 99,
        ]);

        $availability = $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->json('products.0.other_branch_availability');

        $this->assertCount(1, $availability);
        $this->assertSame($otherBranch->id, $availability[0]['branch_id']);
        $this->assertSame('Sucursal B', $availability[0]['branch_name']);
        $this->assertSame(12, (int) $availability[0]['physical_stock']);
        $this->assertSame(4, (int) $availability[0]['reserved_total']);
        $this->assertSame(8, (int) $availability[0]['available_stock']);
        $this->assertNotContains('Sucursal Ajena', collect($availability)->pluck('branch_name')->all());
    }

    public function test_credit_sales_and_credit_reservations_are_controlled_by_separate_settings(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'credits'],
            enableCredits: false,
            enableCreditReservations: true,
        );
        $product = $this->product($business, stock: 5, salePrice: 100);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('credit_available', true)
                ->where('credit_sales_available', false));

        $payload = $this->salePayload($product, quantity: 1, total: 100);
        $payload['payment_condition'] = 'credit';

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload)
            ->assertSessionHasErrors([
                'payment_condition' => 'Las ventas al crédito no están habilitadas para este negocio.',
            ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 1))
            ->assertSessionHasNoErrors();

        TenantSetting::query()->where('business_id', $business->id)->update([
            'enable_credit_sales' => true,
            'enable_credit_reservations' => false,
        ]);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('credit_available', false)
                ->where('credit_sales_available', true));

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 1))
            ->assertSessionHasErrors([
                'document_type' => 'Las reservas de crédito no están habilitadas para este negocio.',
            ]);
    }

    public function test_backend_rejects_sale_when_submitted_branch_differs_from_active_branch(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'cash_register', 'branches'],
            role: 'owner',
        );
        $product = $this->product($business, stock: 10, salePrice: 100);
        $branchA = BranchInventory::defaultBranch($business->id);
        $branchB = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 1, total: 100);
        $payload['branch_id'] = $branchB->id;

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branchA->id])
            ->post(route('sales.store'), $payload)
            ->assertSessionHasErrors([
                'branch_id' => 'La sucursal de la venta no coincide con la sucursal activa.',
            ]);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_backend_rejects_sale_when_submitted_branch_belongs_to_another_business(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'cash_register', 'branches'],
            role: 'owner',
        );
        [, $otherUser] = $this->tenant(
            modules: ['pos', 'branches'],
            role: 'owner',
        );
        $otherBranch = BranchInventory::defaultBranch((int) $otherUser->business_id);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 1, total: 100);
        $payload['branch_id'] = $otherBranch->id;

        $this->actingAs($user)
            ->post(route('sales.store'), $payload)
            ->assertSessionHasErrors([
                'branch_id' => 'La sucursal de la venta no coincide con la sucursal activa.',
            ]);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_backend_rejects_credit_receipt_when_submitted_branch_differs_from_active_branch(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'credits', 'branches'],
            role: 'owner',
            enableCredits: true,
        );
        $product = $this->product($business, stock: 10, salePrice: 100);
        $branchA = BranchInventory::defaultBranch($business->id);
        $branchB = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $payload = $this->creditPayload($product, 1);
        $payload['branch_id'] = $branchB->id;

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branchA->id])
            ->post(route('credits.receipts.store'), $payload)
            ->assertSessionHasErrors([
                'branch_id' => 'La sucursal de la venta no coincide con la sucursal activa.',
            ]);

        $this->assertDatabaseCount('credit_receipts', 0);
    }

    public function test_backend_rejects_credit_receipt_when_submitted_branch_belongs_to_another_business(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'credits', 'branches'],
            role: 'owner',
            enableCredits: true,
        );
        [, $otherUser] = $this->tenant(
            modules: ['pos', 'branches'],
            role: 'owner',
        );
        $otherBranch = BranchInventory::defaultBranch((int) $otherUser->business_id);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->creditPayload($product, 1);
        $payload['branch_id'] = $otherBranch->id;

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $payload)
            ->assertSessionHasErrors([
                'branch_id' => 'La sucursal de la venta no coincide con la sucursal activa.',
            ]);

        $this->assertDatabaseCount('credit_receipts', 0);
    }

    public function test_product_edit_in_branch_pricing_syncs_global_and_active_branch_without_changing_other_branch_price(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['inventory', 'branches'],
            role: 'owner',
            pricingScope: 'branch',
        );
        $product = $this->product($business, stock: 10, salePrice: 80);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();
        $branchA = BranchInventory::defaultBranch($business->id);
        $branchB = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);

        ProductPrice::query()->where('business_id', $business->id)->where('product_id', $product->id)->where('price_type_id', $default->id)->update(['price' => 80]);
        BranchProductPrice::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'price_type_id' => $default->id,
            'price' => 150,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branchA->id])
            ->put(route('products.update', $product), [
                'name' => $product->name,
                'code' => $product->code,
                'barcode' => $product->barcode,
                'cost_price' => (string) $product->cost_price,
                'sale_price' => 120,
                'stock' => 10,
                'min_stock' => 0,
                'location' => $product->location,
                'is_active' => true,
                'category_name' => null,
                'prices' => [],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('120.00', (string) ProductPrice::query()->where('business_id', $business->id)->where('product_id', $product->id)->where('price_type_id', $default->id)->firstOrFail()->price);
        $this->assertSame('120.00', (string) BranchProductPrice::query()->where('business_id', $business->id)->where('branch_id', $branchA->id)->where('product_id', $product->id)->where('price_type_id', $default->id)->firstOrFail()->price);
        $this->assertSame('150.00', (string) BranchProductPrice::query()->where('business_id', $business->id)->where('branch_id', $branchB->id)->where('product_id', $product->id)->where('price_type_id', $default->id)->firstOrFail()->price);
    }

    public function test_product_edit_sale_price_overwrites_stale_default_product_price_used_by_pos(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory', 'pos'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 10);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();

        ProductPrice::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->where('price_type_id', $default->id)
            ->update(['price' => 8]);

        $this->actingAs($user)
            ->put(route('products.update', $product), [
                'name' => $product->name,
                'code' => $product->code,
                'barcode' => '713200110010',
                'cost_price' => (string) $product->cost_price,
                'sale_price' => 10,
                'stock' => 10,
                'min_stock' => 0,
                'location' => $product->location,
                'is_active' => true,
                'category_name' => null,
                'prices' => [
                    $default->id => 8,
                ],
            ])
            ->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('10.00', (string) $product->sale_price);
        $this->assertSame('10.00', (string) ProductPrice::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->where('price_type_id', $default->id)
            ->firstOrFail()
            ->price);

        $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => '713200110010']))
            ->assertOk()
            ->assertJsonPath('products.0.sale_price', '10');
    }

    public function test_pos_cart_does_not_label_price_list_prices_as_manual(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertMatchesRegularExpression(
            "/item\.manual_price\s*\|\|\s*item\.reservation_commercial\?\.unit_price\s*!==\s*undefined\s*\?\s*'Editar precio manual'\s*:\s*'Cambiar precio'/",
            $source,
        );
    }

    public function test_pos_v2_cart_keeps_reservation_breakdown_in_closed_details(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $compact = Str::before(Str::after($source, '{compactReservation && ('), '</details>');
        $collapsed = Str::before($compact, '<details');
        $details = Str::after($compact, '<details');

        $this->assertStringContainsString("reservationChanges || 'Sin cambios'", $collapsed);
        $this->assertStringContainsString('priceEdited || lineDiscountEdited', $collapsed);
        $this->assertStringContainsString("'Precio editado'", $source);
        $this->assertStringContainsString('Desc. línea ${reservationMoneyLabel(definitive.line_discount)}', $source);
        $this->assertStringContainsString("'Desc. general aplicado'", $source);
        $this->assertStringContainsString('flex flex-wrap items-center justify-between', $source);
        $this->assertMatchesRegularExpression('/<details\b(?![^>]*\sopen(?:\s|=|>))[^>]*>\s*<summary\b/', $compact);
        foreach ([
            'Precio heredado', 'Descuento de línea heredado', 'Descuento general heredado',
            'Precio definitivo', 'Descuento de línea definitivo', 'Descuento general adicional',
            'Importe original consumido', 'Saldo original pendiente',
        ] as $label) {
            $this->assertStringNotContainsString("'".$label."'", $collapsed);
            $this->assertStringContainsString("'".$label."'", $details);
        }
        $this->assertStringContainsString('Ver detalle', $details);
        $this->assertStringContainsString('Ocultar detalle', $details);
    }

    public function test_pos_v2_checkout_keeps_restored_split_payments_when_opened_again(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $open = Str::before(Str::after($source, 'function openCheckout('), 'function saveQuotation(');
        $restore = Str::before(Str::after($source, 'function applyPosDraftRestore('), 'function restorePosDraft(');

        $this->assertMatchesRegularExpression('/if \(!useReservationV2\) \{\s*setSplitPayment\(false\);\s*setPayments\(/', $open);
        $this->assertStringContainsString('setSplitPayment(Boolean(draft.split_payment));', $restore);
        $this->assertStringContainsString("reference: payment.reference ?? '',", $restore);
        $this->assertStringContainsString('details: { ...emptyPaymentDetails(), ...(payment.details ?? {}) },', $restore);
        $this->assertStringContainsString('if (!showCheckoutModal || splitPayment || (useReservationV2 && !reservationPreview))', $source);
        $this->assertStringContainsString("paymentCondition === 'paid' && !paymentIsBalanced", $source);
    }

    public function test_pos_v2_ambiguous_submission_keeps_its_key_when_status_is_not_found(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $verify = Str::before(Str::after($source, 'const verifyOperationOutcome = () => {'), 'const posTrace');
        $draftStatus = Str::before(Str::after($source, 'async function posSaleStatusForDraft('), 'function hasVerifiableDraftOperation(');

        $this->assertStringContainsString('if (useReservationV2 && !json_checkout && !operation) persistV2Submission(true, json_checkout);', $source);
        $this->assertStringContainsString("const inertiaInvoice = !json_checkout && effectiveDocumentType === 'invoice';", $source);
        $this->assertStringContainsString('if (useReservationV2) draft.pending_v2_submission = true;', $source);
        $this->assertMatchesRegularExpression('/void persistPosCheckout\(.*?persistV2Submission\(true, json_checkout\);\s*return sendFrozenPosCheckout\(original,/s', $source);
        $this->assertStringContainsString('if (useReservationV2 || json_checkout)', $verify);
        $this->assertStringNotContainsString('effectiveDocumentType', $verify);
        $this->assertStringContainsString('consultFelStatus(idempotencyKey, submittedBranchId)', $verify);
        $this->assertStringContainsString("pending && status.status === 'not_found' ? { status: 'unresolved' }", $source);
        $this->assertStringContainsString('safePosRecoveryStatus(status, hasPendingPosSubmission(draft), Boolean(draft.pending_json_checkout))', $draftStatus);
        $this->assertStringContainsString('draft.pending_v2_submission || draft.pending_json_checkout', $source);
        $this->assertStringContainsString('return unresolvedV2SubmissionStatus(status, pending);', $source);
        $this->assertStringContainsString("pendingV2 && ['failed', 'fiscal_rejected'].includes(status.status)", $source);
        $this->assertStringContainsString("status.status === 'fiscal_rejected' && status.safe_to_edit !== true", $source);
        $jsonFailure = Str::before(Str::after($source, '}).catch((failure: unknown) => {'), '}).finally(');
        $this->assertStringContainsString('verifyOperationOutcome();', $jsonFailure);
        $this->assertStringNotContainsString('persistV2Submission(false)', $jsonFailure);
        $this->assertStringNotContainsString("post(route('sales.store')", $jsonFailure);
    }

    public function test_pos_conventional_checkout_keeps_storage_optional_without_pending_json_evidence(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $submit = Str::after($source, 'function submitSale()');
        $guard = Str::before($submit, 'if (fiscalDraftRecoveryBlocked || draftVerificationUnavailable)');
        $dispatch = Str::after($submit, "tracePosSale('post_started');");
        $conventional = Str::before($dispatch, 'let popup:');

        $this->assertMatchesRegularExpression('/if \(frozenCheckoutPending \|\| pendingJsonCheckoutRef\.current \|\| pendingV2SubmissionKeyRef\.current === idempotencyKey\) return;\s*try \{/', $guard);
        $this->assertMatchesRegularExpression('/if \(localStorage\.getItem\(checkoutStorageKey\) !== null\) \{\s*setFrozenCheckoutPending\(true\);\s*return;\s*\}/', $guard);
        $this->assertMatchesRegularExpression('/catch \{\s*if \(json_checkout\) \{\s*showError\([^\n]*\);\s*return;\s*\}\s*\}\s*$/', $guard);
        $this->assertStringContainsString('if (!json_checkout)', $conventional);
        $this->assertStringContainsString("post(route('sales.store')", $conventional);
        $this->assertMatchesRegularExpression('/return;\s*\}\s*$/', $conventional);
        $this->assertStringNotContainsString('persistPosCheckout', $conventional);
        $this->assertStringNotContainsString('navigator.locks', $conventional);
        $this->assertStringNotContainsString('crypto.subtle', $conventional);
        $this->assertMatchesRegularExpression('/persistPosCheckout\(.*?\.then\(\(original\) => \{.*?return sendFrozenPosCheckout\(original,/s', $dispatch);
    }

    public function test_pos_recovery_loads_the_frozen_payload_and_never_uses_the_current_cart(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $recovery = Str::before(Str::after($source, 'async function recoverOriginalPosCheckout()'), 'function normalizedDraftBranchId(');
        $sender = Str::before(Str::after($source, 'async function sendFrozenPosCheckout('), 'function cleanPaymentDetails(');
        $storage = file_get_contents(resource_path('js/lib/posCheckoutStorage.ts'));

        $this->assertStringContainsString('readPosCheckout(checkoutStorageKey, checkoutIdentity)', $recovery);
        $this->assertMatchesRegularExpression("/status\.status === 'not_found'.*?sendFrozenPosCheckout\(original,/s", $recovery);
        $this->assertStringContainsString("status.status === 'fiscal_rejected' && status.safe_to_edit === true", $recovery);
        $this->assertStringNotContainsString('makeOperationKey()', $recovery);
        $this->assertStringNotContainsString('buildDraft()', $recovery);
        $this->assertStringContainsString('body: envelope.body', $sender);
        $this->assertStringContainsString('...posCsrfHeaders()', $sender);
        $this->assertStringContainsString("if (prepared.status !== 204)", $sender);
        $this->assertStringNotContainsString('posCsrfHeaders', $storage);
        $this->assertMatchesRegularExpression('/localStorage\.setItem\(storageKey, serialized\);\s*if \(localStorage\.getItem\(storageKey\) !== serialized\) throw/', $storage);
        $this->assertStringContainsString('await digestBody(envelope.body) !== envelope.digest', $storage);
    }

    public function test_cannot_create_product_with_duplicate_code_in_same_business(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, ['name' => 'Bomba A', 'code' => '33100 4X700']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Bomba duplicada',
                'code' => '33100 4X700',
            ]))
            ->assertSessionHasErrors(['code' => 'Ya existe un producto con este código.']);
    }

    public function test_can_create_duplicate_product_code_when_tenant_allows_it(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        TenantSetting::query()->where('business_id', $business->id)->update([
            'allow_duplicate_product_codes' => true,
        ]);
        Product::create($this->productRecord($business, ['name' => 'Bomba A', 'code' => 'DUP-CODE-001', 'barcode' => 'BAR-A']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Bomba B',
                'code' => 'DUP-CODE-001',
                'barcode' => 'BAR-B',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Product::query()
            ->where('business_id', $business->id)
            ->where('code', 'DUP-CODE-001')
            ->count());
    }

    public function test_product_index_payload_includes_barcode(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, [
            'name' => 'Producto con barras',
            'code' => 'CODE-BAR-001',
            'barcode' => 'BAR-PAYLOAD-001',
        ]));

        $this->actingAs($user)
            ->get(route('products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Index')
                ->where('products.data.0.barcode', 'BAR-PAYLOAD-001')
            );
    }

    public function test_product_search_finds_by_barcode(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, [
            'name' => 'Producto por barras',
            'code' => 'SEARCH-CODE-001',
            'barcode' => 'SEARCH-BAR-001',
        ]));
        Product::create($this->productRecord($business, [
            'name' => 'Producto oculto',
            'code' => 'OTHER-CODE-001',
            'barcode' => 'OTHER-BAR-001',
        ]));

        $this->actingAs($user)
            ->get(route('products.index', ['search' => 'SEARCH-BAR-001']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.barcode', 'SEARCH-BAR-001')
            );
    }

    public function test_missing_product_name_returns_readable_spanish_message(): void
    {
        [, $user] = $this->tenant(modules: ['inventory'], role: 'owner');

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => '',
                'code' => 'NO-NAME-001',
            ]))
            ->assertSessionHasErrors(['name' => 'El nombre es obligatorio.']);
    }

    public function test_cannot_create_product_without_code_and_barcode(): void
    {
        [, $user] = $this->tenant(modules: ['inventory'], role: 'owner');

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto sin identificador',
                'code' => '',
                'barcode' => '',
            ]))
            ->assertSessionHasErrors(['code' => 'Debes ingresar código o código de barras.']);
    }

    public function test_can_create_product_with_only_code(): void
    {
        [, $user] = $this->tenant(modules: ['inventory'], role: 'owner');

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto solo codigo',
                'code' => 'ONLY-CODE-001',
                'barcode' => '',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('products', ['name' => 'Producto solo codigo', 'code' => 'ONLY-CODE-001', 'barcode' => null]);
    }

    public function test_can_create_product_with_only_barcode(): void
    {
        [, $user] = $this->tenant(modules: ['inventory'], role: 'owner');

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto solo barras',
                'code' => '',
                'barcode' => 'ONLY-BAR-001',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('products', ['name' => 'Producto solo barras', 'code' => null, 'barcode' => 'ONLY-BAR-001']);
    }

    public function test_cannot_create_product_with_duplicate_barcode_in_same_business(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, ['name' => 'Producto A', 'barcode' => 'BRC-001']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto B',
                'barcode' => 'BRC-001',
            ]))
            ->assertSessionHasErrors(['barcode' => 'Ya existe un producto con este código de barras.']);
    }

    public function test_can_create_duplicate_product_barcode_when_tenant_allows_it(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        TenantSetting::query()->where('business_id', $business->id)->update([
            'allow_duplicate_product_barcodes' => true,
        ]);
        Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'CODE-A', 'barcode' => 'DUP-BAR-001']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto B',
                'code' => 'CODE-B',
                'barcode' => 'DUP-BAR-001',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Product::query()
            ->where('business_id', $business->id)
            ->where('barcode', 'DUP-BAR-001')
            ->count());
    }

    public function test_product_identity_check_returns_hard_error_for_duplicate_code(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'ABC 123', 'barcode' => 'BAR-ABC']));

        $response = $this->actingAs($user)
            ->getJson(route('products.check-identity', ['code' => '  abc   123  ']))
            ->assertOk()
            ->assertJsonPath('errors.code', 'Ya existe un producto con este código.')
            ->assertJsonPath('matches.0.id', $product->id)
            ->assertJsonPath('matches.0.name', 'Producto A')
            ->assertJsonPath('matches.0.code', 'ABC 123')
            ->assertJsonPath('matches.0.barcode', 'BAR-ABC');

        $this->assertArrayNotHasKey('barcode', $response->json('errors'));
    }

    public function test_product_identity_check_returns_hard_error_for_duplicate_barcode(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'CODE-A', 'barcode' => 'BAR 001']));

        $response = $this->actingAs($user)
            ->getJson(route('products.check-identity', ['barcode' => '  bar   001  ']))
            ->assertOk()
            ->assertJsonPath('errors.barcode', 'Ya existe un producto con este código de barras.')
            ->assertJsonPath('matches.0.id', $product->id);

        $this->assertArrayNotHasKey('code', $response->json('errors'));
    }

    public function test_product_identity_check_warns_for_duplicate_code_when_tenant_allows_it(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        TenantSetting::query()->where('business_id', $business->id)->update([
            'allow_duplicate_product_codes' => true,
        ]);
        $product = Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'DUP-CODE-WARN', 'barcode' => 'BAR-WARN-A']));

        $response = $this->actingAs($user)
            ->getJson(route('products.check-identity', ['code' => 'DUP-CODE-WARN']))
            ->assertOk()
            ->assertJsonPath('warnings.code', 'Ya existe otro producto con este código. Revisa las coincidencias antes de guardar.')
            ->assertJsonPath('matches.0.id', $product->id);

        $this->assertSame([], $response->json('errors'));
    }

    public function test_product_identity_check_warns_for_duplicate_barcode_when_tenant_allows_it(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        TenantSetting::query()->where('business_id', $business->id)->update([
            'allow_duplicate_product_barcodes' => true,
        ]);
        $product = Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'CODE-WARN-A', 'barcode' => 'DUP-BAR-WARN']));

        $response = $this->actingAs($user)
            ->getJson(route('products.check-identity', ['barcode' => 'DUP-BAR-WARN']))
            ->assertOk()
            ->assertJsonPath('warnings.barcode', 'Ya existe otro producto con este código de barras. Revisa las coincidencias antes de guardar.')
            ->assertJsonPath('matches.0.id', $product->id);

        $this->assertSame([], $response->json('errors'));
    }

    public function test_code_matching_existing_barcode_warns_but_does_not_block_save(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'CODE-A', 'barcode' => '789']));

        $this->actingAs($user)
            ->getJson(route('products.check-identity', ['code' => '789']))
            ->assertOk()
            ->assertJsonPath('warnings.code', 'El código ingresado coincide con el código de barras de otro producto. Revisa si ya existe.')
            ->assertJsonPath('matches.0.id', $product->id);

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto posible coincidencia',
                'code' => '789',
                'barcode' => 'NEW-BAR-789',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('products', [
            'business_id' => $business->id,
            'name' => 'Producto posible coincidencia',
            'code' => '789',
            'barcode' => 'NEW-BAR-789',
        ]);
    }

    public function test_barcode_matching_existing_code_warns_but_does_not_block_save(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = Product::create($this->productRecord($business, ['name' => 'Producto A', 'code' => 'ABC123', 'barcode' => 'BAR-A']));

        $this->actingAs($user)
            ->getJson(route('products.check-identity', ['barcode' => 'ABC123']))
            ->assertOk()
            ->assertJsonPath('warnings.barcode', 'El código de barras ingresado coincide con el código de otro producto. Revisa si ya existe.')
            ->assertJsonPath('matches.0.id', $product->id);

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto posible barras',
                'code' => 'NEW-CODE-ABC',
                'barcode' => 'ABC123',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('products', [
            'business_id' => $business->id,
            'name' => 'Producto posible barras',
            'code' => 'NEW-CODE-ABC',
            'barcode' => 'ABC123',
        ]);
    }

    public function test_product_identity_check_ignores_current_product_on_update(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = Product::create($this->productRecord($business, ['name' => 'Producto editable', 'code' => 'SELF-001', 'barcode' => 'SELF-BAR']));

        $response = $this->actingAs($user)
            ->getJson(route('products.check-identity', [
                'code' => 'SELF-001',
                'barcode' => 'SELF-BAR',
                'ignore_product_id' => $product->id,
            ]))
            ->assertOk();

        $this->assertSame([], $response->json('errors'));
        $this->assertSame([], $response->json('warnings'));
        $this->assertSame([], $response->json('matches'));
    }

    public function test_product_identity_check_does_not_return_matches_from_another_business(): void
    {
        [$businessA] = $this->tenant(modules: ['inventory'], role: 'owner');
        [, $userB] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($businessA, [
            'name' => 'Producto negocio A',
            'code' => 'TENANT-A-CODE',
            'barcode' => 'TENANT-A-BAR',
        ]));

        $response = $this->actingAs($userB)
            ->getJson(route('products.check-identity', [
                'code' => 'TENANT-A-CODE',
                'barcode' => 'TENANT-A-BAR',
            ]))
            ->assertOk();

        $this->assertSame([], $response->json('errors'));
        $this->assertSame([], $response->json('warnings'));
        $this->assertSame([], $response->json('matches'));
    }

    public function test_product_identity_check_other_business_cross_field_matches_do_not_warn(): void
    {
        [$businessA] = $this->tenant(modules: ['inventory'], role: 'owner');
        [, $userB] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($businessA, [
            'name' => 'Producto negocio A',
            'code' => 'OTHER-CODE',
            'barcode' => 'OTHER-BAR',
        ]));

        $response = $this->actingAs($userB)
            ->getJson(route('products.check-identity', [
                'code' => 'OTHER-BAR',
                'barcode' => 'OTHER-CODE',
            ]))
            ->assertOk();

        $this->assertSame([], $response->json('errors'));
        $this->assertSame([], $response->json('warnings'));
        $this->assertSame([], $response->json('matches'));
    }

    public function test_product_identity_check_ignore_product_id_from_another_business_does_not_hide_current_duplicate(): void
    {
        [$businessA] = $this->tenant(modules: ['inventory'], role: 'owner');
        [$businessB, $userB] = $this->tenant(modules: ['inventory'], role: 'owner');
        $otherBusinessProduct = Product::create($this->productRecord($businessA, [
            'name' => 'Producto negocio A',
            'code' => 'SHARED-CODE',
        ]));
        $currentBusinessProduct = Product::create($this->productRecord($businessB, [
            'name' => 'Producto negocio B',
            'code' => 'SHARED-CODE',
        ]));

        $this->actingAs($userB)
            ->getJson(route('products.check-identity', [
                'code' => 'SHARED-CODE',
                'ignore_product_id' => $otherBusinessProduct->id,
            ]))
            ->assertOk()
            ->assertJsonPath('errors.code', 'Ya existe un producto con este código.')
            ->assertJsonPath('matches.0.id', $currentBusinessProduct->id);
    }

    public function test_can_create_same_product_code_in_different_business(): void
    {
        [$businessA] = $this->tenant(modules: ['inventory'], role: 'owner');
        [, $userB] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($businessA, ['name' => 'Producto A', 'code' => 'DUP-001', 'barcode' => 'BAR-001']));

        $this->actingAs($userB)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto B',
                'code' => 'DUP-001',
                'barcode' => 'BAR-001',
            ]))
            ->assertSessionHasNoErrors();
    }

    public function test_product_creation_replays_the_same_operation_without_duplicate_stock_effects(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $payload = $this->productFormPayload([
            'code' => 'PRODUCT-IDEMPOTENCY-001',
            'stock' => 5,
            'idempotency_key' => 'f9f2fce0-5be3-4f31-a59d-f31984bb98d9',
        ]);

        $firstResponse = $this->actingAs($user)
            ->post(route('products.store'), $payload)
            ->assertSessionHasNoErrors();

        $product = Product::query()
            ->where('business_id', $business->id)
            ->where('code', 'PRODUCT-IDEMPOTENCY-001')
            ->firstOrFail();

        $firstResponse
            ->assertRedirect(route('products.index', ['created_product_id' => $product->id]))
            ->assertSessionHas('created_product_id', $product->id);

        foreach (range(1, 4) as $attempt) {
            $this->actingAs($user)
                ->post(route('products.store'), $payload)
                ->assertRedirect(route('products.index', ['created_product_id' => $product->id]))
                ->assertSessionHas('created_product_id', $product->id);
        }

        $this->assertSame(1, Product::query()->where('business_id', $business->id)->where('code', 'PRODUCT-IDEMPOTENCY-001')->count());
        $this->assertSame(1, StockMovement::query()->where('business_id', $business->id)->where('product_id', $product->id)->where('type', 'initial')->count());
        $this->assertDatabaseHas('operation_idempotency_keys', [
            'business_id' => $business->id,
            'operation_type' => 'product_create',
            'idempotency_key' => $payload['idempotency_key'],
            'status' => 'completed',
            'result_type' => 'product',
            'result_id' => $product->id,
        ]);

        Product::create($this->productRecord($business, ['name' => 'Otro producto', 'code' => 'PRODUCT-IDEMPOTENCY-OTHER']));
        $this->actingAs($user)
            ->get(route('products.index', ['created_product_id' => $product->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.created_product_id', $product->id)
                ->has('products.data', 1)
                ->where('products.data.0.id', $product->id)
            );
    }

    public function test_product_creation_rejects_a_reused_key_with_a_different_payload_and_isolated_per_tenant(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $key = 'e0f4542d-0c56-4a5a-9f13-792db8f3c06a';
        $payload = $this->productFormPayload([
            'code' => 'PRODUCT-IDEMPOTENCY-002',
            'idempotency_key' => $key,
        ]);

        $this->actingAs($user)->post(route('products.store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)
            ->post(route('products.store'), [...$payload, 'name' => 'Producto alterado'])
            ->assertStatus(409);

        [$otherBusiness, $otherUser] = $this->tenant(modules: ['inventory'], role: 'owner');
        $this->actingAs($otherUser)
            ->post(route('products.store'), [...$payload, 'code' => 'PRODUCT-IDEMPOTENCY-003'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Product::query()->where('business_id', $business->id)->where('code', 'PRODUCT-IDEMPOTENCY-002')->count());
        $this->assertSame(1, Product::query()->where('business_id', $otherBusiness->id)->where('code', 'PRODUCT-IDEMPOTENCY-003')->count());
    }

    public function test_can_update_product_without_failing_against_itself(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = Product::create($this->productRecord($business, ['name' => 'Producto editable', 'code' => 'SELF-001', 'barcode' => 'SELF-BAR']));

        $this->actingAs($user)
            ->put(route('products.update', $product), $this->productFormPayload([
                'name' => 'Producto editable actualizado',
                'code' => 'SELF-001',
                'barcode' => 'SELF-BAR',
            ]))
            ->assertSessionHasNoErrors();
    }

    public function test_can_create_same_product_name_with_different_code(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, ['name' => 'BOMBA DE INYECCION KIA BONGO', 'code' => '33100 4X700']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'BOMBA DE INYECCION KIA BONGO',
                'code' => '33100 4X701',
            ]))
            ->assertSessionHasNoErrors();
    }

    public function test_duplicate_product_code_with_extra_spaces_is_blocked(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, ['name' => 'Bomba A', 'code' => '33100 4X700']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Bomba duplicada espacios',
                'code' => '  33100   4X700  ',
            ]))
            ->assertSessionHasErrors(['code' => 'Ya existe un producto con este código.']);
    }

    public function test_duplicate_product_barcode_with_extra_spaces_is_blocked(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        Product::create($this->productRecord($business, ['name' => 'Producto A', 'barcode' => 'BAR 001']));

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'name' => 'Producto barras duplicado',
                'code' => 'DIFFERENT-CODE',
                'barcode' => '  BAR   001  ',
            ]))
            ->assertSessionHasErrors(['barcode' => 'Ya existe un producto con este código de barras.']);
    }

    public function test_price_list_mass_update_in_branch_pricing_saves_branch_price_only(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['inventory', 'branches'],
            role: 'owner',
            pricingScope: 'branch',
        );
        $product = $this->product($business, stock: 10, salePrice: 80);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();
        $branch = BranchInventory::defaultBranch($business->id);

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branch->id])
            ->patch(route('price-lists.prices.update', $default), [
                'prices' => [
                    ['product_id' => $product->id, 'price' => 175],
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('80.00', (string) ProductPrice::query()->where('business_id', $business->id)->where('product_id', $product->id)->where('price_type_id', $default->id)->firstOrFail()->price);
        $this->assertSame('175.00', (string) BranchProductPrice::query()->where('business_id', $business->id)->where('branch_id', $branch->id)->where('product_id', $product->id)->where('price_type_id', $default->id)->firstOrFail()->price);
    }

    public function test_product_sale_prices_reject_more_than_two_decimals(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $this->product($business, stock: 10, salePrice: 80);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();

        $this->actingAs($user)
            ->post(route('products.store'), $this->productFormPayload([
                'sale_price' => '100.123',
                'prices' => [$default->id => '99.999'],
            ]))
            ->assertSessionHasErrors(['sale_price', 'prices.'.$default->id]);
    }

    public function test_price_list_update_rejects_more_than_two_decimals(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 80);
        $default = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();

        $this->actingAs($user)
            ->patch(route('price-lists.prices.update', $default), [
                'prices' => [
                    ['product_id' => $product->id, 'price' => '175.123'],
                ],
            ])
            ->assertSessionHasErrors(['prices.0.price']);
    }

    public function test_sale_rejects_unit_price_with_more_than_two_decimals(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                itemOverrides: ['unit_price' => '100.123'],
            ))
            ->assertSessionHasErrors(['items.0.unit_price']);
    }

    public function test_sale_rejects_discount_with_more_than_two_decimals(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                discount: [
                    'type' => 'fixed',
                    'value' => '0.255',
                    'reason' => 'Prueba',
                ],
            ))
            ->assertSessionHasErrors(['discount.value']);
    }

    public function test_sales_receive_business_correlatives_per_business(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100))->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100))->assertSessionHasNoErrors();

        [$otherBusiness, $otherUser] = $this->tenant(modules: ['pos', 'cash_register']);
        $otherProduct = $this->product($otherBusiness, stock: 10, salePrice: 100);
        $this->openCashRegister($otherBusiness, $otherUser);

        $this->actingAs($otherUser)->post(route('sales.store'), $this->salePayload($otherProduct, quantity: 1, total: 100))->assertSessionHasNoErrors();

        $this->assertSame([1, 2], Sale::query()->where('business_id', $business->id)->orderBy('id')->pluck('business_number')->all());
        $this->assertSame(1, Sale::query()->where('business_id', $otherBusiness->id)->value('business_number'));
        $this->assertSame('V-1', format_sale_number(Sale::query()->where('business_id', $business->id)->orderBy('id')->first()));
    }

    public function test_purchase_counter_is_separate_from_sale_counter(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'purchases'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100))
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->post(route('purchases.store'), [
                'idempotency_key' => 'test-purchase-counter',
                'supplier' => ['name' => 'Proveedor test'],
                'payment_method' => 'cash',
                'paid_from_cash' => false,
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_cost' => 50,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->firstOrFail();
        $purchase = Purchase::query()->where('business_id', $business->id)->firstOrFail();

        $this->assertSame(1, $sale->business_number);
        $this->assertSame(1, $purchase->business_number);
        $this->assertSame('C-1', format_purchase_number($purchase));
    }

    public function test_branch_switch_permission_controls_active_branch_switching(): void
    {
        [$business, $user] = $this->tenant(modules: ['branches'], role: 'cashier');
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $main = BranchInventory::defaultBranch($business->id);
        $other = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $user->forceFill(['current_branch_id' => $main->id])->save();
        $user->branchAccesses()->create(['business_id' => $business->id, 'branch_id' => $main->id]);

        $this->actingAs($user)
            ->post(route('branches.active'), ['branch_id' => $other->id])
            ->assertForbidden();

        Permissions::assignDirectPermissions($user->refresh(), [Permissions::BRANCHES_SWITCH]);
        $user->branchAccesses()->create(['business_id' => $business->id, 'branch_id' => $other->id]);

        $this->actingAs($user)
            ->post(route('branches.active'), ['branch_id' => $other->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($other->id, session('active_branch_id'));
    }

    public function test_product_cardex_only_shows_active_branch_movements(): void
    {
        [$business, $user] = $this->tenant(modules: ['branches', 'inventory'], role: 'owner');
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $main = BranchInventory::defaultBranch($business->id);
        $other = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $user->forceFill(['current_branch_id' => $main->id])->save();
        $product = $this->product($business, stock: 10, salePrice: 100);

        StockMovement::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'product_id' => $product->id,
            'type' => 'manual',
            'quantity' => 1,
            'note' => 'Movimiento branch A',
            'created_by' => $user->id,
        ]);
        StockMovement::query()->create([
            'business_id' => $business->id,
            'branch_id' => $other->id,
            'product_id' => $product->id,
            'type' => 'manual',
            'quantity' => 1,
            'note' => 'Movimiento branch B',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('products.stock-history', $product))
            ->assertOk()
            ->assertSee('Movimiento branch A')
            ->assertDontSee('Movimiento branch B');

        $this->actingAs($user)
            ->post(route('branches.active'), ['branch_id' => $other->id])
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->get(route('products.stock-history', $product))
            ->assertOk()
            ->assertSee('Movimiento branch B')
            ->assertDontSee('Movimiento branch A');
    }

    public function test_transfer_validates_available_stock_after_reservations(): void
    {
        [$business, $user] = $this->tenant(modules: ['branches', 'inventory', 'credits'], role: 'owner', enableCredits: true);
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $main = BranchInventory::defaultBranch($business->id);
        $other = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $user->forceFill(['current_branch_id' => $main->id])->save();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente',
            'doc_type' => 'NIT',
            'doc_number' => '123',
        ]);
        $receipt = CreditReceipt::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_type' => 'NIT',
            'customer_doc_number' => '123',
            'receipt_number' => 1,
            'status' => 'pending',
            'subtotal' => 300,
            'total' => 300,
            'pending_total' => 300,
        ]);
        CreditReceiptLine::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'credit_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 3,
            'qty_reserved' => 3,
            'qty_pending' => 3,
            'unit_price' => 100,
            'line_total' => 300,
            'pending_total' => 300,
            'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->from(route('inventory.transfers.create'))
            ->post(route('inventory.transfers.store'), [
                'idempotency_key' => 'test-transfer-reserved-block',
                'from_branch_id' => $main->id,
                'to_branch_id' => $other->id,
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 3,
                ]],
            ])
            ->assertSessionHasErrors(['items' => 'No hay suficiente stock disponible para trasladar.']);
    }

    public function test_pos_cf_customer_with_details_does_not_merge_by_name_or_commercial_name(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $customer = [
            'name' => 'Cliente Mostrador',
            'commercial_name' => 'Tienda Repetida',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'address' => 'Mercado',
            'country' => 'GT',
            'consumidor_final' => true,
        ];

        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($user)
                ->post(route('sales.store'), $this->salePayload(
                    $product,
                    quantity: 1,
                    total: 100,
                    documentType: 'receipt',
                    customer: $customer,
                ))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(2, Customer::query()
            ->where('business_id', $business->id)
            ->where('commercial_name', 'Tienda Repetida')
            ->count());
    }

    public function test_purchase_payment_method_controls_cash_register_usage(): void
    {
        [$business, $user] = $this->tenant(modules: ['purchases', 'cash_register'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('purchases.store'), [
                'idempotency_key' => 'test-purchase-bank-transfer',
                'supplier' => ['name' => 'Proveedor test'],
                'payment_method' => 'bank_transfer',
                'paid_from_cash' => true,
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_cost' => 50,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $purchase = Purchase::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('bank_transfer', $purchase->payment_method);
        $this->assertFalse((bool) $purchase->paid_from_cash);
        $this->assertDatabaseMissing('cash_movements', ['type' => 'purchase_cash', 'reference_id' => $purchase->id]);
    }

    public function test_purchase_cash_from_register_requires_open_cash_register(): void
    {
        [$business, $user] = $this->tenant(modules: ['purchases', 'cash_register'], role: 'owner');
        $product = $this->product($business, stock: 10, salePrice: 100);

        $this->actingAs($user)
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'idempotency_key' => 'test-purchase-cash-no-register',
                'supplier' => ['name' => 'Proveedor test'],
                'payment_method' => 'cash',
                'paid_from_cash' => true,
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_cost' => 50,
                ]],
            ])
            ->assertSessionHasErrors('cash_register');
    }

    public function test_fel_print_uses_internal_receipt_format_without_fetching_digifact_document(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner');
        $this->felSettings($business);
        config(['cloudinary.cloud_url' => 'cloudinary://test-key:test-secret@example-cloud']);
        $business->update(['logo_url' => 'https://res.cloudinary.com/example-cloud/image/upload/v123/blunk/logo.png']);

        $sale = Sale::create([
            'business_id' => $business->id,
            'customer_name' => 'Consumidor Final',
            'customer_doc_type' => 'CF',
            'customer_doc_number' => 'CF',
            'customer_address' => 'Dirección FEL 7',
            'customer_municipality' => 'Mixco',
            'customer_department' => 'Guatemala',
            'customer_address_reference' => 'Referencia FEL',
            'customer_phone' => '5555-0102',
            'subtotal_before_discount' => 200,
            'discount_amount' => 20,
            'discount_reason' => 'Descuentos de prueba',
            'total' => 180,
            'payment_method' => 'cash',
            'document_type' => 'invoice',
            'status' => 'completed',
            'certification_status' => 'certified',
            'fel_uuid' => '851D92FD-166F-4CFE-925C-ADC0ABB4260D',
            'fel_series' => '851D92FD',
            'fel_number' => '376392958',
            'fel_certified_at' => now(),
            'created_by' => $user->id,
        ]);

        $document = ElectronicDocument::create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
            'environment' => 'test', 'document_type' => 'invoice', 'status' => 'certified', 'uuid' => $sale->fel_uuid,
            'request_payload' => ['Seller' => ['TaxID' => '5888492', 'Name' => 'Emisor histórico', 'BranchInfo' => ['Name' => 'Comercio histórico']], 'Buyer' => ['TaxID' => 'CF']],
        ]);
        $sale->update(['electronic_document_id' => $document->id]);

        $product = $this->product($business, name: 'Descuento FEL', stock: 10, salePrice: 100);
        SaleItem::create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 2,
            'unit_price' => 100,
            'unit_cost' => 50,
            'total_before_discount' => 200,
            'line_discount_amount' => 10,
            'general_discount_amount' => 10,
            'discount_amount' => 20,
            'total_after_discount' => 180,
            'total' => 180,
        ]);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldNotReceive('getDocumentContent');
        $this->app->instance(DigifactInvoiceService::class, $digifact);
        $satUrl = 'https://felpub.c.sat.gob.gt/verificador-web/publico/vistas/verificacionDte.jsf'
            .'?tipo=autorizacion|numero=851D92FD-166F-4CFE-925C-ADC0ABB4260D|emisor=5888492|receptor=CF|monto=180.00';
        $writer = Mockery::mock(WriterInterface::class);
        $writer->shouldReceive('write')->twice()
            ->with(Mockery::on(fn (QrCodeInterface $qr) => $qr->getData() === $satUrl
                && $qr->getSize() >= 400 && $qr->getMargin() >= 40))
            ->andReturnUsing(fn (QrCodeInterface $qr) => (new PngWriter)->write($qr));
        $this->app->instance(FelVerificationQr::class, new FelVerificationQr($writer));
        Http::fake();

        TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => 'document']);

        $this->actingAs($user)
            ->get(route('sales.fel-document', $sale))
            ->assertOk()
            ->assertViewIs('sales.fel-document')
            ->assertViewHas('company', fn ($company) => $company['name'] === 'Comercio histórico' && $company['establishment_name'] === 'Emisor histórico')
            ->assertSee('Documento Tributario Electrónico')
            ->assertSee('Dirección FEL 7, Mixco, Guatemala')
            ->assertDontSee('Municipio:')
            ->assertDontSee('Departamento:')
            ->assertSee('Le atendió')
            ->assertSee('Imprimir Datos de Entrega')
            ->assertSee('Descuento')
            ->assertSee('20.00')
            ->assertSee('180.00')
            ->assertDontSee('160.00')
            ->assertSee('851D92FD-166F-4CFE-925C-ADC0ABB4260D')
            ->assertSee('data:image/png;base64,', false)
            ->assertSee('/c_limit,w_1000,h_500/v123/blunk/logo.png', false)
            ->assertSee('data-download-pdf')
            ->assertDontSee('QRService/api/QR', false);

        TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => 'ticket']);

        $this->actingAs($user)
            ->get(route('sales.fel-document', $sale))
            ->assertOk()
            ->assertViewIs('sales.fel-ticket')
            ->assertSee('FACTURA ELECTRÓNICA FEL')
            ->assertSee('Dirección FEL 7, Mixco, Guatemala')
            ->assertDontSee('Municipio:')
            ->assertDontSee('Departamento:')
            ->assertSee('Le atendió')
            ->assertSee('Imprimir Datos de Entrega')
            ->assertSee('Desc.')
            ->assertSee('20.00')
            ->assertSee('180.00')
            ->assertDontSee('160.00')
            ->assertSee('data:image/png;base64,', false)
            ->assertSee('/c_limit,w_600,h_300/v123/blunk/logo.png', false)
            ->assertSee('data-original-src="https://res.cloudinary.com/example-cloud/image/upload/v123/blunk/logo.png"', false)
            ->assertSee('data-download-pdf');
        Http::assertNothingSent();
    }

    public function test_fel_issuer_name_is_editable_only_by_super_admin_for_the_selected_tenant(): void
    {
        [$business, $owner] = $this->tenant(modules: ['pos', 'fel_gt'], role: 'owner');
        [$other] = $this->tenant(modules: ['pos', 'fel_gt']);
        $settings = $this->felSettings($business);
        $otherSettings = $this->felSettings($other);
        $admin = User::factory()->create(['is_super_admin' => true, 'role' => 'super_admin']);
        $url = route('super-admin.tenants.update', $business);
        $data = ['name' => $business->name, 'country' => 'GT', 'is_active' => true, 'max_users' => 10,
            'receipt_format' => 'ticket', 'allow_receipts' => true, 'modules' => ['pos', 'fel_gt'],
            'fel_issuer_name' => 'Razón fiscal verificada'];
        $this->actingAs($owner)->put($url, $data)->assertForbidden();
        $this->actingAs($admin)->put($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Razón fiscal verificada', $settings->fresh()->issuer_name);
        $this->assertSame($otherSettings->issuer_name, $otherSettings->fresh()->issuer_name);
        $this->get(route('super-admin.tenants.edit', $business))->assertInertia(
            fn (Assert $page) => $page->where('felSettings.issuer_name', 'Razón fiscal verificada')
        );
    }

    public function test_fel_new_payload_requires_an_explicit_issuer_name(): void
    {
        [$business] = $this->tenant(modules: ['pos', 'fel_gt']);
        $settings = $this->felSettings($business);
        $settings->update(['issuer_name' => null]);
        $sale = Sale::create(['business_id' => $business->id, 'total' => 88, 'payment_method' => 'cash', 'document_type' => 'invoice']);
        Http::fake();
        try {
            app(DigifactInvoiceService::class)->buildIntentPayload($sale, (string) Str::uuid());
            $this->fail('Se aceptó un payload nuevo sin razón social.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('razón social del emisor', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_fel_certified_identity_and_historical_qr_survive_changes_to_issuer_and_branch(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(modules: ['pos', 'fel_gt'], role: 'owner');
        $settings = $this->felSettings($business);
        $settings->update(['issuer_tax_id' => '116806982']);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $invoice = app(DigifactInvoiceService::class);
        Http::fake();
        $records = [];
        foreach ([
            ['851D92FD-166F-4CFE-925C-ADC0ABB4260D', 'Ferrymas', 'Ferrymas Histórico &amp; Centro', 'Dirección histórica', '1'],
            ['951D92FD-166F-4CFE-925C-ADC0ABB4260D', 'CORPORACIÓN FERRYMAS, SOCIEDAD ANÓNIMA', 'FERRYMAS C&R', 'Dirección nueva', '2'],
        ] as [$uuid, $name, $trade, $address, $code]) {
            $settings->update(['issuer_name' => $name]);
            $branch->update(['fel_establishment_name' => $trade, 'fel_address' => $address, 'fel_establishment_code' => $code]);
            $sale = Sale::create(['business_id' => $business->id, 'total' => 88, 'payment_method' => 'cash',
                'branch_id' => $branch->id,
                'document_type' => 'invoice', 'status' => 'completed', 'fel_internal_reference' => (string) Str::uuid()]);
            $payload = ['Header' => ['DocType' => 'FACT'], 'Seller' => [
                'TaxID' => '116806982', 'Name' => $name, 'BranchInfo' => ['Name' => $trade, 'Code' => $code],
            ], 'Buyer' => ['TaxID' => 'CF'], 'Totals' => ['GrandTotal' => ['InvoiceTotal' => 88]]];
            $document = ElectronicDocument::create(['business_id' => $business->id, 'sale_id' => $sale->id,
                'status' => 'pending', 'provider' => 'digifact', 'environment' => 'test', 'document_type' => 'invoice',
                'request_payload' => $payload, 'internal_reference' => $sale->fel_internal_reference]);
            $sale->update(['electronic_document_id' => $document->id]);
            $escapedTrade = htmlspecialchars($trade, ENT_XML1, 'UTF-8');
            $xml = <<<XML
                <GTDocumento><SAT><DTE><DatosDTE><DatosEmision><DatosGenerales Tipo="FACT"/>
                <Emisor NITEmisor="116806982" NombreEmisor="$name" NombreComercial="$escapedTrade" CodigoEstablecimiento="$code">
                <DireccionEmisor><Direccion>$address</Direccion><CodigoPostal>01001</CodigoPostal><Municipio>Mixco</Municipio><Departamento>Guatemala</Departamento><Pais>GT</Pais></DireccionEmisor>
                </Emisor><Receptor IDReceptor="CF"/><Frases><Frase TipoFrase="1" CodigoEscenario="2"/></Frases>
                <Totales><GranTotal>88.00</GranTotal></Totales></DatosEmision><Certificacion>
                <NumeroAutorizacion>$uuid</NumeroAutorizacion><NITCertificador>1234567</NITCertificador>
                <NombreCertificador>Certificador de prueba</NombreCertificador></Certificacion></DatosDTE></DTE></SAT></GTDocumento>
                XML;
            $result = $invoice->applyReconciledResponse($sale->fresh(), ['GUID' => $uuid, 'ResponseDATA1' => base64_encode($xml)]);
            $this->assertSame('certified_xml', $result->fiscal_identity['sources']['address']);
            $this->assertSame('Certificador de prueba', $result->fiscal_identity['certifier_name']);
            $this->assertEquals($payload, $result->request_payload);
            $records[] = $sale;
        }
        $settings->update(['issuer_tax_id' => '5888492', 'issuer_name' => 'Nombre actual']);
        $writer = Mockery::mock(WriterInterface::class);
        $writer->shouldReceive('write')->twice()
            ->with(Mockery::on(fn (QrCodeInterface $qr) => str_contains($qr->getData(), '|emisor=116806982|')))
            ->andReturnUsing(fn (QrCodeInterface $qr) => (new PngWriter)->write($qr));
        $this->app->instance(FelVerificationQr::class, new FelVerificationQr($writer));
        $this->actingAs($user)->get(route('sales.fel-document', $records[0]))->assertOk()
            ->assertViewHas('company', fn ($company) => $company['name'] === 'FERRYMAS' && $company['establishment_name'] === 'Ferrymas Histórico & Centro')
            ->assertSee('Ferrymas Histórico & Centro')
            ->assertSee('Dirección histórica')->assertDontSee('Dirección nueva');
        TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => 'document']);
        $this->get(route('sales.fel-document', $records[1]))->assertOk()
            ->assertViewHas('company', fn ($company) => $company['name'] === 'FERRYMAS C&R' && $company['establishment_name'] === 'CORPORACIÓN FERRYMAS, SOCIEDAD ANÓNIMA')
            ->assertSee('Dirección nueva')->assertDontSee('Dirección histórica');
        Http::assertNothingSent();
    }

    public function test_fel_print_normalizes_heading_entities_without_changing_fiscal_evidence(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner');
        $this->felSettings($business);
        $this->actingAs($user);
        Http::fake();

        foreach ([
            ['FERRYMAS C&amp;R', 'FERRYMAS C&R', false],
            ['FERRYMAS C&AMP;R', 'FERRYMAS C&R', true],
            ['FERRYMAS C&R', 'FERRYMAS C&R', false],
            ['FERRYMAS C&#38;R', 'FERRYMAS C&R', true],
            ['FERRYMAS C&#x26;R', 'FERRYMAS C&R', false],
            ['FERRYMAS C&amp;amp;R', 'FERRYMAS C&R', true],
            ['Comercio &Aacute;gil &lt;script&gt;felPrintProbe&lt;/script&gt;', 'Comercio Ágil <script>felPrintProbe</script>', false],
            ['Comercio &amp;lt;script&amp;gt;felPrintProbe&amp;lt;/script&amp;gt;', 'Comercio &lt;script&gt;felPrintProbe&lt;/script&gt;', true],
        ] as [$storedName, $printedName, $supplementOnly]) {
            $uuid = (string) Str::uuid();
            $issuerName = $supplementOnly ? 'Ferrymas' : 'Raz&oacute;n social de prueba';
            $payload = DigifactRecoveryEvidence::payload();
            $payload['Seller'] = ['TaxID' => '116806982', 'Name' => $issuerName, 'BranchInfo' => ['Name' => $storedName]];
            $xmlIssuer = htmlspecialchars($issuerName, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $xmlTrade = htmlspecialchars($storedName, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $xml = <<<XML
                <GTDocumento><SAT><DTE><DatosEmision>
                <DatosGenerales Tipo="FACT" CodigoMoneda="GTQ" FechaHoraEmision="2026-10-30T15:33:25-06:00"/>
                <Emisor NITEmisor="116806982" NombreEmisor="$xmlIssuer" NombreComercial="$xmlTrade"/>
                <Receptor IDReceptor="CF"/><Totales><GranTotal>100.00</GranTotal></Totales>
                </DatosEmision><Certificacion><NumeroAutorizacion Serie="A" Numero="42">$uuid</NumeroAutorizacion></Certificacion>
                </DTE></SAT></GTDocumento>
                XML;
            $encoded = base64_encode($xml);
            $identity = FelPrintIdentity::capture($payload, [], $uuid, $encoded);
            $this->assertSame('matched', $identity['xml_status']);
            $this->assertSame($storedName, $identity['trade_name']);
            $this->assertSame(hash('sha256', $xml), $identity['xml_sha256']);

            $sale = Sale::create([
                'business_id' => $business->id, 'total' => '100.00', 'payment_method' => 'cash', 'document_type' => 'invoice',
                'status' => 'completed', 'certification_status' => 'certified', 'fel_uuid' => $uuid, 'created_by' => $user->id,
            ]);
            $document = ElectronicDocument::create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
                'environment' => 'test', 'document_type' => 'invoice', 'status' => 'certified',
                'uuid' => $uuid, 'series' => 'A', 'number' => '42', 'request_payload' => $payload,
                'fiscal_identity' => $supplementOnly ? FelPrintIdentity::capture($payload, [], $uuid) : $identity,
                'xml_base64' => $supplementOnly ? null : $encoded,
            ]);
            if ($supplementOnly) {
                $document->fiscalIdentityEvidence()->create([
                    'source' => 'digifact_get_document', 'recorded_by' => $user->id, 'recorded_at' => now(),
                    'xml_sha256' => $identity['xml_sha256'], 'xml_base64' => $encoded, 'identity' => $identity,
                ]);
            }
            $sale->update(['electronic_document_id' => $document->id]);
            $documentBefore = $document->fresh()->getAttributes();
            $evidenceBefore = $document->fiscalIdentityEvidence()->orderBy('id')->get()->map->getAttributes()->all();

            foreach (['document' => '.document-page', 'ticket' => '.ticket'] as $format => $pdfTarget) {
                TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => $format]);
                $this->get(route('sales.fel-document', $sale))->assertOk()->assertViewIs("sales.fel-{$format}")
                    ->assertViewHas('company', fn (array $company) => $company['name'] === ($supplementOnly ? 'FERRYMAS' : $printedName)
                        && $company['establishment_name'] === ($supplementOnly ? $printedName : 'Razón social de prueba'))
                    ->assertSee($printedName)
                    ->assertDontSee('<script>felPrintProbe</script>', false)
                    ->assertSee('data-pdf-target="'.$pdfTarget.'"', false);
            }

            $this->assertSame($documentBefore, $document->fresh()->getAttributes());
            $this->assertSame($evidenceBefore, $document->fiscalIdentityEvidence()->orderBy('id')->get()->map->getAttributes()->all());
        }

        Http::assertNothingSent();
    }

    public function test_fel_historical_print_without_evidence_does_not_use_current_configuration(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(modules: ['pos', 'fel_gt'], role: 'owner');
        $this->felSettings($business);
        $sale = Sale::create(['business_id' => $business->id, 'total' => 88, 'payment_method' => 'cash',
            'document_type' => 'invoice', 'status' => 'completed', 'certification_status' => 'certified',
            'fel_uuid' => '851D92FD-166F-4CFE-925C-ADC0ABB4260D']);
        $this->actingAs($user)->get(route('sales.fel-document', $sale))->assertOk()
            ->assertSee('Identidad fiscal histórica incompleta')->assertSee('Falta el NIT histórico del emisor')
            ->assertDontSee('5888492')->assertDontSee('data-download-pdf', false)->assertDontSee('data:image/png;base64,', false);

        $document = ElectronicDocument::create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
            'environment' => 'test', 'document_type' => 'invoice', 'status' => 'certified', 'uuid' => $sale->fel_uuid,
            'request_payload' => ['Seller' => ['TaxID' => '5888492'], 'Buyer' => ['TaxID' => 'CF']],
            'xml_base64' => base64_encode('<GTDocumento><DTE><DatosDTE><DatosEmision><Emisor NITEmisor="1234567"/>'
                .'</DatosEmision><Certificacion><NumeroAutorizacion>'.$sale->fel_uuid.'</NumeroAutorizacion></Certificacion></DatosDTE></DTE></GTDocumento>'),
        ]);
        $sale->update(['electronic_document_id' => $document->id]);
        $this->get(route('sales.fel-document', $sale))->assertStatus(409)->assertViewIs('sales.fel-print-unavailable')
            ->assertSee('datos fiscales contradictorios')->assertDontSee('5888492')->assertDontSee('1234567')
            ->assertDontSee('data-download-pdf', false)->assertDontSee('data:image/png;base64,', false);

        $document->update([
            'request_payload' => $document->request_payload + ['Header' => ['IssuedDateTime' => '2026-10-01T09:30:00-06:00']],
            'xml_base64' => base64_encode('<GTDocumento><DTE><DatosDTE><DatosEmision>'
                .'<DatosGenerales Tipo="FACT" FechaHoraEmision="2026-10-01T16:30:00Z"/><Emisor NITEmisor="5888492"/>'
                .'<Receptor IDReceptor="CF"/><Totales><GranTotal>88.00</GranTotal></Totales></DatosEmision>'
                .'<Certificacion><NumeroAutorizacion>'.$sale->fel_uuid.'</NumeroAutorizacion></Certificacion></DatosDTE></DTE></GTDocumento>'),
        ]);
        $this->get(route('sales.fel-document', $sale))->assertStatus(409)->assertViewIs('sales.fel-print-unavailable')
            ->assertSee('datos fiscales contradictorios')->assertDontSee('data-download-pdf', false)->assertDontSee('data:image/png;base64,', false);
        $this->assertSame('certified', $document->fresh()->status);
    }

    public function test_fel_print_reads_certified_dte_siblings_and_recovers_the_local_certification_date(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner');
        $this->felSettings($business);
        $product = $this->product($business, name: 'Producto FEL de prueba', stock: 20, salePrice: 10);
        Http::fake();

        foreach ([
            ['851D92FD-166F-4CFE-925C-ADC0ABB4260D', '0.032000', '0.32', '0.10', '0.22', false],
            ['951D92FD-166F-4CFE-925C-ADC0ABB4260D', '10', '100.00', '0.00', '100.00', true],
        ] as [$uuid, $quantity, $gross, $discount, $total, $supplementOnly]) {
            $xml = <<<XML
                <dte:GTDocumento xmlns:dte="http://www.sat.gob.gt/dte/fel/0.2.0" Version="0.1">
                <dte:SAT><dte:DTE ID="DatosCertificados"><dte:DatosEmision>
                <dte:DatosGenerales Tipo="FACT" CodigoMoneda="GTQ" FechaHoraEmision="2026-12-18T16:22:27"/>
                <dte:Emisor NITEmisor="5888492" NombreEmisor="Emisor histórico" NombreComercial="Comercio histórico" CodigoEstablecimiento="2"/>
                <dte:Receptor IDReceptor="CF" NombreReceptor="Consumidor Final"/>
                <dte:Items><dte:Item NumeroLinea="1"><dte:Cantidad>$quantity</dte:Cantidad><dte:PrecioUnitario>10.000000</dte:PrecioUnitario>
                <dte:Precio>$gross</dte:Precio><dte:Descuento>$discount</dte:Descuento><dte:Total>$total</dte:Total></dte:Item></dte:Items>
                <dte:Totales><dte:GranTotal>$total</dte:GranTotal></dte:Totales></dte:DatosEmision>
                <dte:Certificacion><dte:NumeroAutorizacion Serie="A" Numero="42">$uuid</dte:NumeroAutorizacion>
                <dte:FechaHoraCertificacion>2026-12-18T16:22:29</dte:FechaHoraCertificacion></dte:Certificacion>
                </dte:DTE></dte:SAT></dte:GTDocumento>
                XML;
            $encoded = base64_encode($xml);
            $payload = DigifactRecoveryEvidence::payload($total, '2026-12-18T16:22:27-06:00');
            $identifiers = app(DigifactInvoiceService::class)->extractCertificationIdentifiers(['GUID' => $uuid, 'ResponseDATA1' => $encoded]);
            $this->assertSame('2026-12-18T22:22:29+00:00', $identifiers['certification_date']?->toIso8601String());
            $identity = FelPrintIdentity::capture($payload, [], $uuid, $encoded);
            $this->assertSame('matched', $identity['xml_status']);
            $this->assertSame('CF', $identity['receiver']);
            $previous = array_replace(FelPrintIdentity::capture($payload, [], $uuid), [
                'xml_status' => 'invalid', 'xml_sha256' => hash('sha256', $xml),
            ]);
            $sale = Sale::create([
                'business_id' => $business->id, 'customer_name' => 'Consumidor Final', 'customer_doc_number' => 'CF',
                'subtotal_before_discount' => $gross, 'discount_amount' => $discount, 'total' => $total,
                'payment_method' => 'cash', 'document_type' => 'invoice', 'status' => 'completed',
                'certification_status' => 'certified', 'fel_uuid' => $uuid, 'created_by' => $user->id,
            ]);
            $document = ElectronicDocument::create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
                'environment' => 'test', 'document_type' => 'invoice', 'status' => 'certified',
                'uuid' => $uuid, 'series' => 'A', 'number' => '42', 'request_payload' => $payload,
                'fiscal_identity' => $previous, 'xml_base64' => $supplementOnly ? null : $encoded,
            ]);
            if ($supplementOnly) {
                $document->fiscalIdentityEvidence()->create([
                    'source' => 'digifact_get_document', 'recorded_by' => $user->id,
                    'xml_sha256' => hash('sha256', $xml), 'xml_base64' => $encoded,
                    'identity' => $identity, 'recorded_at' => now(),
                ]);
            }
            $sale->update(['electronic_document_id' => $document->id]);
            SaleItem::create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'product_id' => $product->id,
                'product_name' => $product->name, 'quantity' => $quantity, 'unit_price' => 10, 'unit_cost' => 5,
                'total_before_discount' => $gross, 'line_discount_amount' => $discount, 'discount_amount' => $discount,
                'total_after_discount' => $total, 'total' => $total,
            ]);

            TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => 'ticket']);
            $signed = URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id]);
            $expectedTime = '2026-12-18 16:22:29';
            $displayQuantity = $supplementOnly ? '10' : '0.032';
            $felTicket = $this->actingAs($user)->get($signed)->assertOk()->assertViewIs('sales.fel-ticket')
                ->assertViewHas('fel', fn ($fel) => $fel['certified_at'] === $expectedTime
                    && $fel['certifier_tax_id'] === 'No disponible'
                    && $fel['certifier_name'] === 'No disponible')
                ->assertSee('Identidad fiscal histórica incompleta')
                ->assertSee('Certificador NIT No disponible')
                ->assertSee('Fecha Hora Certificación: '.$expectedTime)
                ->assertSee('Q '.$total);
            $receiptTicket = $this->get(route('sales.receipt', $sale))->assertOk()->assertViewIs('sales.receipt-ticket')
                ->assertSee('Q '.$total);
            $showDiscount = ! $supplementOnly;
            $expectedRow = [$displayQuantity, '10.00', ...($showDiscount ? [$gross, $discount] : []), $total];
            $rows = $this->saleTicketRows($felTicket->getContent(), $showDiscount, hasFractionalQuantities: $showDiscount);
            $this->assertSame([['Producto FEL de prueba', $expectedRow]], $rows);
            $this->assertSame($rows, $this->saleTicketRows($receiptTicket->getContent(), $showDiscount, hasFractionalQuantities: $showDiscount));
            if (! $supplementOnly) {
                $this->get(route('sales.fel-document', $sale))->assertSee('0.10');
            }
            TenantSetting::query()->where('business_id', $business->id)->update(['receipt_format' => 'document']);
            $this->get(route('sales.fel-document', $sale))->assertOk()->assertViewIs('sales.fel-document')
                ->assertViewHas('paperSize', 'Letter')
                ->assertSeeInOrder([
                    'Importe bruto', $displayQuantity, 'Producto FEL de prueba', 'Q 10.00', 'Q '.$gross,
                    ($showDiscount ? '-' : '').'Q '.$discount, 'Q '.$total, 'Fecha de certificación: '.$expectedTime,
                ]);
            $this->get(route('sales.show', $sale))->assertInertia(fn (Assert $page) => $page
                ->where('sale.electronic_document.certification_date', '2026-12-18 16:22'));
            $this->assertEquals($previous, $document->fresh()->fiscal_identity);
            $this->assertNull($document->fresh()->certification_date);
            if (! $supplementOnly) {
                $document->update(['xml_base64' => base64_encode(str_replace('Comercio histórico', 'Otro comercio', $xml))]);
                $this->get(route('sales.fel-document', $sale))->assertStatus(409)->assertSee('datos fiscales contradictorios');
            }
        }

        Http::assertNothingSent();
    }

    public function test_fel_print_identity_rejects_xml_with_mismatched_authorization_or_issuer(): void
    {
        $payload = ['Header' => ['DocType' => 'FACT'], 'Seller' => ['TaxID' => '116806982', 'Name' => 'Nombre conservado'],
            'Buyer' => ['TaxID' => 'CF'], 'Totals' => ['GrandTotal' => ['InvoiceTotal' => '80.00']]];
        $this->assertSame('unavailable', FelPrintIdentity::capture($payload, [], 'expected-authorization')['xml_status']);
        $this->assertSame('invalid', FelPrintIdentity::capture($payload, [], 'expected-authorization', base64_encode('<DTE'))['xml_status']);
        foreach ([
            ['authorization', 'wrong-authorization', '116806982', 'CF', 'FACT', '80.00'],
            ['nit', 'expected-authorization', '1234567', 'CF', 'FACT', '80.00'],
            ['receiver', 'expected-authorization', '116806982', '1234567', 'FACT', '80.00'],
            ['document_type', 'expected-authorization', '116806982', 'CF', 'FCAM', '80.00'],
            ['total', 'expected-authorization', '116806982', 'CF', 'FACT', '90.00'],
        ] as [$field, $uuid, $nit, $buyer, $type, $total]) {
            $xml = '<GTDocumento><DTE><DatosEmision><DatosGenerales Tipo="'.$type.'"/>'
                .'<Emisor NITEmisor="'.$nit.'" NombreEmisor="Nombre de otro documento"/><Receptor IDReceptor="'.$buyer.'"/>'
                .'<Totales><GranTotal>'.$total.'</GranTotal></Totales></DatosEmision>'
                .'<Certificacion><NumeroAutorizacion>'.$uuid.'</NumeroAutorizacion></Certificacion></DTE></GTDocumento>';
            $snapshot = FelPrintIdentity::capture($payload, [], 'expected-authorization', base64_encode($xml));
            $this->assertSame('Nombre conservado', $snapshot['issuer_name']);
            $this->assertSame('request_payload', $snapshot['sources']['issuer_name']);
            $this->assertSame('conflict', $snapshot['xml_status']);
            $this->assertSame([$field], $snapshot['conflicts']);
            $this->assertFalse(FelPrintIdentity::usable($snapshot));
        }
    }

    public function test_fel_certified_total_rounds_only_against_a_frozen_cent_amount(): void
    {
        $uuid = (string) Str::uuid();
        $reference = (string) Str::uuid();
        foreach ([
            ['10482.28', '10482.2847', null, true],
            ['10482.28', '10482.2751', null, true],
            ['10482.28', '10482.2850', 'total', false],
            ['10482.28', '10482.29', 'total', false],
            ['10482.28', '10483.28', 'total', false],
            ['10482.2801', '10482.2847', 'total', false],
            ['10482.28', '10482.2847', 'currency', false],
            ['10482.28', '10482.2847', 'receiver', false],
            ['10482.28', '10482.2847', 'nit', false],
            ['10482.28', '10482.2847', 'authorization', false],
        ] as [$submitted, $certified, $conflict, $matches]) {
            $payload = DigifactRecoveryEvidence::payload($submitted);
            $encoded = $this->felTotalXml(
                $conflict === 'authorization' ? (string) Str::uuid() : $uuid,
                $certified,
                $conflict === 'currency' ? 'USD' : 'GTQ',
                $conflict === 'nit' ? '1234567' : '5888492',
                $conflict === 'receiver' ? '1234567' : 'CF',
            );
            $identity = FelPrintIdentity::capture($payload, [], $uuid, $encoded);
            $this->assertSame($matches ? 'matched' : 'conflict', $identity['xml_status']);
            $this->assertSame($conflict === null ? [] : [$conflict], $identity['conflicts']);
            $this->assertSame(hash('sha256', base64_decode($encoded, true)), $identity['xml_sha256']);
            $this->assertSame($matches ? $certified : $submitted, $identity['total']);
            $result = DigifactRecoveryEvidence::candidate($payload, $reference, ['GUID' => $uuid], $encoded);
            $this->assertSame($matches, DigifactReconciliationService::verifiesFrozenDocument($result, $payload, $reference));
        }

        $payload = DigifactRecoveryEvidence::payload('10482.28');
        $firstXml = $this->felTotalXml($uuid, '10482.2847');
        $first = FelPrintIdentity::capture($payload, [], $uuid, $firstXml);
        $other = FelPrintIdentity::capture($payload, [], $uuid, $this->felTotalXml($uuid, '10482.2751'));
        $this->assertSame(['total'], FelPrintIdentity::verifiedConflicts($first, $other));
        $withDuplicateTotal = base64_encode(str_replace('</Totales>', '<GranTotal>10482.29</GranTotal></Totales>', base64_decode($firstXml, true)));
        $this->assertSame('invalid', FelPrintIdentity::capture($payload, [], $uuid, $withDuplicateTotal)['xml_status']);
    }

    public function test_fel_print_recovers_historical_total_conflict_only_from_linked_and_verified_xml(): void
    {
        $this->withoutVite();
        Http::fake();
        [$business, $owner] = $this->tenant(modules: ['pos', 'fel_gt'], role: 'owner');
        [$foreignBusiness, $foreignOwner] = $this->tenant(modules: ['pos', 'fel_gt'], role: 'owner');
        $this->felSettings($business);
        $this->felSettings($foreignBusiness);
        $this->actingAs($owner);

        foreach ([
            'document' => true, 'intent' => true, 'absent' => false, 'bad-hash' => false,
            'other-tenant' => false, 'other-reference' => false, 'other-conflict' => false, 'real-difference' => false,
        ] as $source => $recoverable) {
            $uuid = (string) Str::uuid();
            $reference = (string) Str::uuid();
            $payload = DigifactRecoveryEvidence::payload('10482.28');
            $xml = $this->felTotalXml($uuid, $source === 'real-difference' ? '10482.2850' : '10482.2847');
            $snapshot = array_replace(FelPrintIdentity::capture($payload, [], $uuid), [
                'xml_status' => 'conflict',
                'conflicts' => $source === 'other-conflict' ? ['total', 'receiver'] : ['total'],
                'xml_sha256' => hash('sha256', base64_decode($xml, true)),
            ]);
            $sale = Sale::create([
                'business_id' => $business->id, 'total' => '10482.28', 'payment_method' => 'cash', 'document_type' => 'invoice',
                'status' => 'completed', 'certification_status' => 'certified', 'fel_uuid' => $uuid, 'fel_internal_reference' => $reference,
            ]);
            $document = ElectronicDocument::create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
                'environment' => 'test', 'document_type' => 'invoice', 'status' => 'certified',
                'uuid' => $uuid, 'series' => 'A', 'number' => '42', 'request_payload' => $payload,
                'internal_reference' => $reference, 'fiscal_identity' => $snapshot,
                'xml_base64' => match ($source) {
                    'document', 'other-conflict', 'real-difference' => $xml,
                    'bad-hash' => $this->felTotalXml($uuid, '10482.2751'),
                    default => null,
                },
            ]);
            $sale->update(['electronic_document_id' => $document->id]);
            $intent = in_array($source, ['intent', 'other-tenant', 'other-reference'], true) ? FiscalDocumentIntent::create([
                'business_id' => $source === 'other-tenant' ? $foreignBusiness->id : $business->id, 'finalized_sale_id' => $sale->id,
                'country' => 'GT', 'provider' => 'digifact', 'environment' => 'test', 'document_type' => 'invoice',
                'operation_type' => 'sale', 'internal_reference' => $source === 'other-reference' ? (string) Str::uuid() : $reference,
                'status' => FiscalDocumentIntent::FINALIZED, 'operation_payload' => [], 'fiscal_payload' => $payload,
                'fiscal_identity_context' => ['snapshot' => $snapshot, 'review_xml_base64' => $xml],
            ]) : null;
            $documentBefore = $document->fresh()->getAttributes();
            $intentBefore = $intent?->fresh()->getAttributes();
            $url = route('sales.fel-document', $sale);
            if ($recoverable) {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $this->get($url)->assertOk()->assertViewHas('total', 10482.28);
                }
                $this->assertSame('10482.2847', FelPrintIdentity::forPrinting($sale->fresh(), $uuid)['total']);
            } else {
                $this->get($url)->assertStatus(409);
            }
            $this->actingAs($foreignOwner)->get($url)->assertForbidden();
            $this->actingAs($owner);
            $this->assertSame($documentBefore, $document->fresh()->getAttributes());
            $this->assertSame($intentBefore, $intent?->fresh()->getAttributes());
        }
        Http::assertNothingSent();
    }

    public function test_fel_new_pos_certification_with_additional_total_precision_prints_without_recertifying(): void
    {
        $this->withoutVite();
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        $uuid = (string) Str::uuid();
        $xml = $this->felTotalXml($uuid, '100.0047', nit: $settings->issuer_tax_id, issuedAt: null);
        Http::fake(['*v2/transform/nuc_json*' => Http::response([
            'Codigo' => 1, 'GUID' => $uuid, 'Serie' => 'A', 'Numero' => '42', 'ResponseDATA1' => $xml,
        ])]);
        $checkout = $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $this->salePayload(
            $product, quantity: 1, total: 100, documentType: 'invoice',
            customer: ['name' => 'Consumidor Final', 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT', 'consumidor_final' => true],
        ))->assertRedirect(route('sales.create'))->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::where('business_id', $business->id)->sole();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $sale = $intent->finalizedSale;
        $checkout->assertSessionHas('fel_print_sale_id', $sale->id)->assertSessionHas('fel_print_url');
        $printUrl = session('fel_print_url');

        $document = $sale->electronicDocument;
        $this->assertSame('matched', $document->fiscal_identity['xml_status']);
        $this->assertSame('100.0047', $document->fiscal_identity['total']);
        $this->assertSame(hash('sha256', base64_decode($xml, true)), $document->fiscal_identity['xml_sha256']);
        $this->assertSame($xml, $document->xml_base64);
        $this->assertFalse(Permissions::canViewFelDocuments($user));
        $this->get(route('sales.fel-document', $sale))->assertForbidden();

        $writer = Mockery::mock(WriterInterface::class);
        $writer->shouldReceive('write')->once()
            ->with(Mockery::on(fn (QrCodeInterface $qr) => str_contains($qr->getData(), 'numero='.$uuid.'|')
                && str_ends_with($qr->getData(), '|monto=100.00')))
            ->andReturnUsing(fn (QrCodeInterface $qr) => (new PngWriter)->write($qr));
        $this->app->instance(FelVerificationQr::class, new FelVerificationQr($writer));
        $this->get($printUrl)->assertOk()->assertViewHas('total', 100.0);
        Http::assertSentCount(1);
    }

    private function felTotalXml(
        string $uuid, string $total, string $currency = 'GTQ', string $nit = '5888492', string $buyer = 'CF',
        ?string $issuedAt = '2026-10-30T15:33:25-06:00',
    ): string {
        $date = $issuedAt === null ? '' : ' FechaHoraEmision="'.$issuedAt.'"';

        return base64_encode(<<<XML
            <GTDocumento><DTE><DatosEmision><DatosGenerales Tipo="FACT" CodigoMoneda="$currency"$date/>
            <Emisor NITEmisor="$nit" NombreEmisor="Emisor de prueba"/><Receptor IDReceptor="$buyer"/>
            <Totales><GranTotal>$total</GranTotal></Totales></DatosEmision>
            <Certificacion><NumeroAutorizacion Serie="A" Numero="42">$uuid</NumeroAutorizacion></Certificacion></DTE></GTDocumento>
            XML);
    }

    public function test_fel_identity_compares_issue_dates_as_instants_and_distinguishes_invalid_and_missing_dates(): void
    {
        $xml = static fn (string $attributes) => base64_encode('<GTDocumento><DTE><DatosDTE><DatosEmision>'
            .'<DatosGenerales Tipo="FACT"'.$attributes.'/><Emisor NITEmisor="5888492"/>'
            .'<Receptor IDReceptor="CF"/><Totales><GranTotal>88.00</GranTotal></Totales></DatosEmision>'
            .'<Certificacion><NumeroAutorizacion>auth</NumeroAutorizacion><FechaHoraCertificacion>2026-10-01T16:00:00Z</FechaHoraCertificacion>'
            .'</Certificacion></DatosDTE></DTE></GTDocumento>');
        $payload = ['Header' => ['IssuedDateTime' => '2026-10-01T09:30:00-06:00']];
        $equivalent = FelPrintIdentity::capture($payload, [], 'auth', $xml(' FechaHoraEmision="2026-10-01T15:30:00Z"'));
        $this->assertSame('matched', $equivalent['xml_status']);
        $this->assertSame('valid', $equivalent['issue_date_status']);
        $this->assertSame('certified_xml', $equivalent['sources']['issued_at']);
        $payloadOnly = FelPrintIdentity::capture($payload, [], 'auth', $xml(''));
        $this->assertSame('2026-10-01T09:30:00-06:00', $payloadOnly['issued_at']);
        $this->assertSame('request_payload', $payloadOnly['sources']['issued_at']);
        $conflict = FelPrintIdentity::capture($payload, [], 'auth', $xml(' FechaHoraEmision="2026-10-01T16:30:00Z"'));
        $this->assertSame('conflict', $conflict['issue_date_status']);
        $this->assertSame(['issued_at'], $conflict['conflicts']);
        $this->assertFalse(FelPrintIdentity::usable($conflict));
        $missing = FelPrintIdentity::capture([], [], 'auth', $xml(''));
        $this->assertSame('missing', $missing['issue_date_status']);
        $this->assertArrayNotHasKey('issued_at', $missing);
        $this->assertTrue(FelPrintIdentity::usable($missing));
        $invalid = FelPrintIdentity::capture($payload, [], 'auth', $xml(' FechaHoraEmision="2026-02-31T09:30:00"'));
        $this->assertSame('invalid', $invalid['issue_date_status']);
        $this->assertSame('invalid', $invalid['issue_date_sources']['certified_xml']);
        $this->assertFalse(FelPrintIdentity::usable($invalid));
        $recovered = FelPrintIdentity::capture(
            ['Header' => ['IssuedDateTime' => '2026-02-31T09:30:00']], [], 'auth',
            $xml(' FechaHoraEmision="2026-10-01T15:30:00Z"'),
        );
        $this->assertSame('invalid', $recovered['issue_date_sources']['request_payload']);
        $this->assertSame('valid', $recovered['issue_date_status']);
        $this->assertSame('certified_xml', $recovered['sources']['issued_at']);
        $this->assertTrue(FelPrintIdentity::usable($recovered));
    }

    public function test_fel_qr_failure_blocks_printing_until_retry_without_changing_the_sale(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner');
        $this->felSettings($business);
        $sale = Sale::create([
            'business_id' => $business->id, 'customer_name' => 'Consumidor Final', 'total' => 80,
            'payment_method' => 'cash', 'document_type' => 'invoice', 'status' => 'completed',
            'certification_status' => 'certified', 'fel_uuid' => '851D92FD-166F-4CFE-925C-ADC0ABB4260D',
        ]);
        $document = ElectronicDocument::create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
            'environment' => 'test', 'document_type' => 'invoice', 'status' => 'certified', 'uuid' => $sale->fel_uuid,
            'request_payload' => ['Seller' => ['TaxID' => '5888492', 'Name' => 'Emisor histórico'], 'Buyer' => ['TaxID' => 'CF']],
        ]);
        $sale->update(['electronic_document_id' => $document->id]);

        $attempts = 0;
        $writer = Mockery::mock(WriterInterface::class);
        $writer->shouldReceive('write')->twice()->andReturnUsing(function (QrCodeInterface $qr) use (&$attempts) {
            if (++$attempts === 1) {
                throw new \RuntimeException('QR generation unavailable');
            }

            return (new PngWriter)->write($qr);
        });
        $this->app->instance(FelVerificationQr::class, new FelVerificationQr($writer));
        Http::fake();
        $url = URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id, 'trace_id' => (string) Str::uuid()]);
        $this->actingAs($user)->get($url)->assertStatus(503)
            ->assertViewIs('sales.fel-print-unavailable')
            ->assertSee(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))
            ->assertSee('Reintentar impresión')
            ->assertDontSee('window.print()', false)
            ->assertDontSee('data-download-pdf', false);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame('certified', $sale->fresh()->certification_status);
        $this->get($url)->assertOk()->assertSee('data:image/png;base64,', false);
        Http::assertNothingSent();
    }

    public function test_fel_qr_keeps_signed_access_and_tenant_and_branch_isolation(): void
    {
        $this->withoutVite();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt', 'branches'], role: 'cashier');
        [$foreignBusiness] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt']);
        $this->felSettings($business);
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $main = BranchInventory::defaultBranchForBusiness($business);
        $other = Branch::create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'OTHER', 'is_active' => true]);
        app(BranchAccessService::class)->replaceAccess($user, false, [$main->id], $main->id);
        $attributes = ['customer_name' => 'Consumidor Final', 'total' => 80, 'payment_method' => 'cash',
            'document_type' => 'invoice', 'status' => 'completed', 'certification_status' => 'certified'];
        $allowed = Sale::create($attributes + ['business_id' => $business->id, 'branch_id' => $main->id]);
        $document = ElectronicDocument::create(['business_id' => $business->id, 'sale_id' => $allowed->id,
            'status' => 'certified', 'provider' => 'digifact', 'environment' => 'test', 'document_type' => 'FACT',
            'uuid' => '851D92FD-166F-4CFE-925C-ADC0ABB4260D',
            'request_payload' => ['Seller' => ['TaxID' => '5888492', 'Name' => 'Emisor histórico'], 'Buyer' => ['TaxID' => 'CF']]]);
        $allowed->update(['electronic_document_id' => $document->id]);
        $otherSale = Sale::create($attributes + ['business_id' => $business->id, 'branch_id' => $other->id]);
        $foreign = Sale::create($attributes + ['business_id' => $foreignBusiness->id]);
        $writer = Mockery::mock(WriterInterface::class);
        $writer->shouldReceive('write')->once()->with(Mockery::on(
            fn (QrCodeInterface $qr) => str_contains($qr->getData(), 'numero='.$document->uuid.'|emisor=')
        ))->andReturnUsing(fn (QrCodeInterface $qr) => (new PngWriter)->write($qr));
        $this->app->instance(FelVerificationQr::class, new FelVerificationQr($writer));
        $signed = fn (Sale $sale) => URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id]);
        $this->actingAs($user->refresh())->get(route('sales.fel-document', $allowed))->assertForbidden();
        $this->get($signed($otherSale))->assertForbidden();
        $this->get($signed($foreign))->assertForbidden();
        $this->get($signed($allowed))->assertOk()->assertSee('data:image/png;base64,', false);
    }

    public function test_business_logo_print_sources_preserve_branch_business_and_setting_precedence(): void
    {
        [$business] = $this->tenant(modules: ['pos'], role: 'owner');
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $setting = TenantSetting::query()->where('business_id', $business->id)->firstOrFail();
        $setting->update(['company_logo_url' => 'https://example.test/setting.png']);
        $branch->update(['logo_url' => 'https://example.test/branch.png']);
        $this->assertSame($setting->company_logo_url, BusinessLogo::forPrint($business, $branch));
        $business->update(['logo_url' => 'https://example.test/business.png']);
        $this->assertSame($business->logo_url, BusinessLogo::forPrint($business, $branch));
        TenantModule::create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $this->assertSame($branch->logo_url, BusinessLogo::forPrint($business, $branch));
        $this->assertSame($branch->logo_url, BusinessLogo::printSources(BusinessLogo::forPrint($business, $branch), 'ticket')['logo_original_url']);
    }

    public function test_pos_prewarm_refreshes_missing_fel_token_silently(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt']);
        $this->felSettings($business);

        Http::fake([
            '*login/get_token' => Http::response(['Token' => 'prewarmed-token'], 200),
        ]);

        $this->actingAs($user)
            ->postJson(route('sales.fel.prewarm-token'))
            ->assertOk()
            ->assertJson(['prewarmed' => true, 'token_source' => 'prewarmed']);

        $this->assertSame('prewarmed-token', TenantFelSetting::query()->where('business_id', $business->id)->firstOrFail()->token);
        Http::assertSentCount(1);
    }

    public function test_pos_prewarm_does_not_refresh_a_valid_cached_fel_token(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt']);
        $this->felSettings($business);
        TenantFelSetting::query()->where('business_id', $business->id)->firstOrFail()->update([
            'token' => 'already-valid',
            'token_expires_at' => now()->addMinutes(10),
        ]);

        Http::fake();

        $this->actingAs($user)
            ->postJson(route('sales.fel.prewarm-token'))
            ->assertOk()
            ->assertJson(['prewarmed' => false, 'token_source' => 'cached']);

        Http::assertNothingSent();
    }

    public function test_tenant_users_cannot_access_company_settings_or_branch_management(): void
    {
        [$business, $owner] = $this->tenant(modules: ['branches'], role: 'owner');
        $branch = BranchInventory::defaultBranch($business->id);

        $this->actingAs($owner)->get('/settings/company')->assertNotFound();
        $this->actingAs($owner)->post('/settings/company')->assertNotFound();
        $this->actingAs($owner)->get('/branches')->assertNotFound();
        $this->actingAs($owner)->get('/branches/create')->assertNotFound();
        $this->actingAs($owner)->get('/branches/'.$branch->id.'/edit')->assertNotFound();
        $this->actingAs($owner)->put('/branches/'.$branch->id)->assertNotFound();
        $this->actingAs($owner)->delete('/branches/'.$branch->id)->assertNotFound();
    }

    public function test_tenant_user_management_remains_available_for_owner(): void
    {
        [, $owner] = $this->tenant(role: 'owner');

        $this->actingAs($owner)
            ->get(route('users.index'))
            ->assertOk();
    }

    public function test_super_admin_can_manage_tenant_branches_from_internal_area(): void
    {
        [$business] = $this->tenant(modules: ['branches']);
        $superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $this->actingAs($superAdmin)
            ->get(route('super-admin.tenants.branches', $business))
            ->assertOk();

        $this->actingAs($superAdmin)
            ->post(route('super-admin.tenants.branches.store', $business), [
                'name' => 'Sucursal Norte',
                'code' => 'NORTE',
                'address' => 'Zona 1',
                'phone' => '5555-0000',
                'is_active' => true,
            ])
            ->assertRedirect();

        $branch = $business->branches()->where('code', 'NORTE')->firstOrFail();

        $this->actingAs($superAdmin)
            ->put(route('super-admin.tenants.branches.update', [$business, $branch]), [
                'name' => 'Sucursal Norte Actualizada',
                'code' => 'NORTE',
                'address' => 'Zona 2',
                'phone' => '5555-1111',
                'is_active' => false,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('branches', [
            'id' => $branch->id,
            'business_id' => $business->id,
            'name' => 'Sucursal Norte Actualizada',
            'is_active' => false,
        ]);
    }

    public function test_credit_receipt_reserves_stock_without_creating_sale_payment_or_digifact(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);

        Http::fake();

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 3))
            ->assertRedirect(route('sales.create'));

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseHas('credit_receipts', [
            'business_id' => $business->id,
            'receipt_number' => 1,
            'status' => 'pending',
            'total' => 300,
            'pending_total' => 300,
        ]);
        $this->assertDatabaseHas('credit_receipt_lines', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'qty_pending' => 3,
            'status' => 'pending',
        ]);

        $this->assertSame(10.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame('3.0000', CreditReceiptLine::query()->where('product_id', $product->id)->value('qty_reserved'));
        $this->assertSame(3, StockAvailability::reservedStock($product, null, BranchInventory::defaultBranch($business->id)->id));
        $this->assertSame(7.0, StockAvailability::availableStock($product, null, BranchInventory::defaultBranch($business->id)->id));
        Http::assertNothingSent();
    }

    public function test_inertia_credit_reservation_payload_conflict_returns_an_operational_error(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->creditPayload($product, 1);
        $payload['idempotency_key'] = 'credit-inertia-payload-conflict';

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $payload)
            ->assertRedirect(route('sales.create'));

        $changedPayload = $payload;
        $changedPayload['items'][0]['unit_price'] = 95;

        $this->actingAs($user)
            ->withHeader('X-Inertia', 'true')
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $changedPayload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors([
                'idempotency_key' => 'La venta cambió después del intento anterior. Intenta confirmar nuevamente.',
            ]);

        $this->assertDatabaseCount('credit_receipts', 1);
        $this->assertDatabaseHas('credit_receipt_lines', [
            'unit_price' => 100,
        ]);
    }

    public function test_credit_receipt_can_skip_stock_reservation_when_tenant_setting_is_disabled(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'credits'],
            enableCredits: true,
            allowNegativeStock: false,
            reserveStockOnCreditReservations: false,
        );
        $product = $this->product($business, stock: 0, salePrice: 100);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 2))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('credit_receipt_lines', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'qty_reserved' => 0,
            'qty_pending' => 2,
        ]);
        $branchId = BranchInventory::defaultBranch($business->id)->id;
        $this->assertSame(0.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame(0, StockAvailability::reservedStock($product, null, $branchId));
        $this->assertSame(0.0, StockAvailability::availableStock($product, null, $branchId));
    }

    public function test_credit_reservation_stock_setting_is_scoped_per_tenant(): void
    {
        [$businessWithoutReservation, $userWithoutReservation] = $this->tenant(
            modules: ['credits'],
            enableCredits: true,
            reserveStockOnCreditReservations: false,
        );
        $productWithoutReservation = $this->product($businessWithoutReservation, stock: 5, salePrice: 100);

        [$businessWithReservation, $userWithReservation] = $this->tenant(
            modules: ['credits'],
            enableCredits: true,
            reserveStockOnCreditReservations: true,
        );
        $productWithReservation = $this->product($businessWithReservation, stock: 5, salePrice: 100);

        $this->actingAs($userWithoutReservation)
            ->post(route('credits.receipts.store'), $this->creditPayload($productWithoutReservation, 2))
            ->assertSessionHasNoErrors();
        $this->actingAs($userWithReservation)
            ->post(route('credits.receipts.store'), $this->creditPayload($productWithReservation, 2))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, StockAvailability::reservedStock(
            $productWithoutReservation,
            null,
            BranchInventory::defaultBranch($businessWithoutReservation->id)->id,
        ));
        $this->assertSame(2, StockAvailability::reservedStock(
            $productWithReservation,
            null,
            BranchInventory::defaultBranch($businessWithReservation->id)->id,
        ));
    }

    public function test_disabling_credit_reservation_stock_setting_releases_existing_reserved_quantities(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], enableCredits: true);
        $product = $this->product($business, stock: 5, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 3))
            ->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('3.0000', $line->qty_reserved);

        TenantSetting::query()->where('business_id', $business->id)->update([
            'reserve_stock_on_credit_reservations' => false,
        ]);
        Credits::releaseReservationStock($business->id);

        $line->refresh();
        $this->assertSame('0.0000', $line->qty_reserved);
        $this->assertSame('3.0000', $line->qty_pending);
        $this->assertSame(0, StockAvailability::reservedStock(
            $product,
            null,
            BranchInventory::defaultBranch($business->id)->id,
        ));
    }

    public function test_credit_reservation_without_stock_reserve_validates_stock_when_generating_sale(): void
    {
        [$business, $user] = $this->tenant(
            modules: ['pos', 'credits', 'cash_register'],
            enableCredits: true,
            allowNegativeStock: false,
            reserveStockOnCreditReservations: false,
        );
        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_INVOICE]);
        $product = $this->product($business, stock: 0, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 2))
            ->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->where('business_id', $business->id)->firstOrFail();
        $this->openCashRegister($business, $user);

        $payload = $this->salePayload($product, quantity: 2, total: 200, customer: $line->receipt()->firstOrFail()->customer()->firstOrFail()->only(['id', 'name', 'doc_type', 'doc_number', 'country']), itemOverrides: ['credit_line_id' => $line->id]);

        $this->actingAs($user)
            ->post(route('sales.store'), $payload)
            ->assertSessionHasErrors([
                'items' => $product->name.': no hay suficiente stock disponible para generar la venta.',
            ]);

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame('2.0000', $line->fresh()->qty_pending);
    }

    public function test_credit_receipt_rejects_generic_final_consumer_without_creating_a_reservation(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $generic = Customer::getOrCreateGenericFinalConsumer($business);

        $payload = $this->creditPayload($product, 1);
        $payload['customer']['name'] = 'Consumidor Final';
        $payload['customer']['doc_type'] = 'C/F';
        $payload['customer']['doc_number'] = 'C/F';

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('credits.receipts.store'), $payload)
            ->assertSessionHasErrors('customer.name');

        $this->assertDatabaseCount('credit_receipts', 0);
        $this->assertTrue($generic->fresh()->isGenericFinalConsumer());
    }

    public function test_credit_line_cancellation_releases_reserved_stock_without_deleting_line(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 4))
            ->assertRedirect();

        $line = CreditReceiptLine::query()->firstOrFail();

        $this->actingAs($user)
            ->delete(route('credits.lines.cancel', $line), [
                'idempotency_key' => 'test-credit-line-cancel',
                'reason' => 'Cliente desistió',
            ])
            ->assertRedirect();

        $line->refresh();
        $this->assertSame('cancelled', $line->status);
        $this->assertSame('0.0000', $line->qty_pending);
        $this->assertSame('4.0000', $line->qty_cancelled);
        $this->assertDatabaseHas('credit_receipt_lines', ['id' => $line->id]);
        $this->assertSame(0, StockAvailability::reservedStock($product, null, BranchInventory::defaultBranch($business->id)->id));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_credit_invoice_selection_creates_normal_sale_and_reduces_pending_credit_line(bool $json): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 2))
            ->assertRedirect();

        $line = CreditReceiptLine::query()->firstOrFail();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->post(route('credits.invoice-selection'), ['line_ids' => [$line->id]])->assertRedirect(route('sales.create'));
        $this->get(route('sales.create'))->assertInertia(fn ($page) => $page
            ->where('credit_invoice.lines.0.credit_line_id', $line->id)
            ->where('credit_available', false)
            ->has('reservation_invoice_context'));

        $counts = [];
        foreach (['credit_receipts', 'credit_receipt_lines', 'stock_movements', 'customer_account_movements', 'credit_receipt_line_invoice'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $attempt = $this->creditPayload($product, 1);
        $this->postJson(route('credits.receipts.store'), $attempt)->assertUnprocessable()->assertJsonValidationErrors('reservation_invoice');
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $this->assertSame('2.0000', (string) $line->fresh()->qty_pending);

        $payload = $this->salePayload(
                $product,
                quantity: 2,
                total: 200,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => $customer->doc_type,
                    'doc_number' => $customer->doc_number,
                    'country' => $customer->country,
                ],
                itemOverrides: ['credit_line_id' => $line->id],
        );
        if ($json) {
            config(['pos.json_checkout' => true]);
            $this->postJson(route('sales.store'), $payload, ['X-POS-Checkout' => '1'])->assertOk()
                ->assertJsonPath('status', 'finalized')->assertJsonPath('replayed', false);
        } else {
            $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        }

        $line->refresh();
        $this->assertSame('2.0000', (string) $line->qty_invoiced);
        $this->assertSame('0.0000', (string) $line->qty_pending);
        $this->assertSame('invoiced', $line->status);
        $this->assertDatabaseHas('credit_receipt_line_invoice', [
            'credit_receipt_line_id' => $line->id,
            'quantity' => 2,
            'amount' => 200,
        ]);
        $this->assertSame(8.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));

        $this->post(route('credits.receipts.store'), $attempt)->assertRedirect()->assertSessionHasNoErrors();
        $remaining = CreditReceiptLine::query()->where('qty_pending', '>', 0)->sole();
        $draftId = $this->postJson(route('operation-drafts.store'), [
            'type' => 'pos_sale', 'branch_id' => $remaining->branch_id,
            'payload' => ['cart' => [['credit_line_id' => $remaining->id]]],
        ])->assertCreated()->json('draft.id');
        $newReservation = $this->creditPayload($product, 1);
        $this->postJson(route('credits.receipts.store'), $newReservation + ['draft_id' => $draftId])
            ->assertUnprocessable()->assertJsonValidationErrors('reservation_invoice');

        $restored = $this->postJson(route('credits.invoice-selection'), ['line_ids' => [$remaining->id]])
            ->assertOk()->json('reservation_invoice_context');
        $this->postJson(route('credits.receipts.store'), $newReservation)->assertUnprocessable()->assertJsonValidationErrors('reservation_invoice');
        $this->deleteJson(route('credits.invoice-selection.cancel'), ['context' => $restored])->assertNoContent();
        $this->get(route('sales.create'))->assertInertia(fn ($page) => $page
            ->where('reservation_invoice_context', null)->where('credit_available', true));
        $this->post(route('credits.receipts.store'), $newReservation)->assertRedirect()->assertSessionHasNoErrors();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_v2_reservation_preview_checkout_and_cancellation_keep_original_and_definitive_amounts_separate(bool $json): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $product = $this->product($business, stock: 20, salePrice: 10);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 10))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $receipt = $line->receipt()->firstOrFail();
        $customer = $receipt->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 4, total: 36, customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id, 'reservation_commercial' => ['unit_price' => '9.00']])
            + ['reservation_invoice_version' => 2];
        $preview = ['reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items']];

        config(['credit-reservations.commercial_invoice_v2' => false]);
        $this->postJson(route('credits.invoice-preview'), $preview)->assertForbidden();
        $this->postJson(route('sales.store'), $payload)->assertForbidden();
        config(['credit-reservations.commercial_invoice_v2' => true]);
        $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.lines.0.plan.original.net', '40.00')->assertJsonPath('data.totals.net', '36.00');
        $cashier = User::factory()->create(['business_id' => $business->id, 'is_active' => true, 'all_branches_access' => true]);
        Permissions::assignRole($cashier, 'cashier');
        Permissions::assignDirectPermissions($cashier, [Permissions::CREDITS_INVOICE]);
        $this->actingAs($cashier)->postJson(route('credits.invoice-preview'), $preview)->assertForbidden();
        [, $foreignOwner] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $this->actingAs($foreignOwner)->postJson(route('credits.invoice-preview'), $preview)->assertNotFound();
        $this->actingAs($user);
        $main = BranchInventory::defaultBranch($business->id);
        $other = Branch::query()->create(['business_id' => $business->id, 'name' => 'Sucursal v2', 'code' => 'RES-V2', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true]);
        $this->withSession(['active_branch_id' => $other->id])->postJson(route('credits.invoice-preview'), $preview)
            ->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->withSession(['active_branch_id' => $main->id]);
        $this->postJson(route('credits.invoice-selection'), ['line_ids' => [$line->id]])->assertOk();
        $this->postJson(route('credits.receipts.store'), $this->creditPayload($product, 1))
            ->assertUnprocessable()->assertJsonValidationErrors('reservation_invoice');
        $this->assertDatabaseCount('credit_receipt_line_invoice', 0);
        $this->postJson(route('credits.invoice-preview'), array_replace($preview, ['reservation_invoice_version' => 3]))->assertUnprocessable();
        $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        $statusUrl = route('operation-drafts.pos-sale-status', [
            'idempotency_key' => $payload['idempotency_key'],
            'branch_id' => $main->id,
        ]);
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('status', 'not_found');
        if ($json) {
            config(['pos.json_checkout' => true]);
            $this->postJson(route('sales.store'), $payload, ['X-POS-Checkout' => '1'])->assertOk()
                ->assertJsonPath('status', 'finalized')->assertJsonPath('replayed', false);
        } else {
            $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        }
        $sale = Sale::query()->sole();
        $this->getJson($statusUrl)->assertOk()
            ->assertJsonPath('status', 'finalized')
            ->assertJsonPath('sale_id', $sale->id)
            ->assertJsonPath('document_type', 'receipt')
            ->assertJsonPath('sale_url', route('sales.show', $sale));
        $this->get(route('sales.create'))->assertInertia(fn ($page) => $page->where('reservation_invoice_context', null));
        $newContext = $this->postJson(route('credits.invoice-selection'), ['line_ids' => [$line->id]])
            ->assertOk()->json('reservation_invoice_context');
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->get(route('sales.create'))->assertInertia(fn ($page) => $page->where('reservation_invoice_context', $newContext));
        $this->deleteJson(route('credits.invoice-selection.cancel'), ['context' => $newContext])->assertNoContent();
        $changed = $payload;
        $changed['items'][0]['reservation_commercial']['unit_price'] = '11.00';
        $this->postJson(route('sales.store'), $changed)->assertConflict();

        $this->assertDatabaseCount('sales', 1);
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertSame('40.00', $allocation->amount);
        $this->assertSame('40.00', $allocation->total_after_discount);
        $this->assertSame(2, $allocation->commercial_contract_version);
        $this->assertSame('36.00', $allocation->definitive_commercial['net']);
        $this->assertSame('36.00', $sale->total);
        $this->assertSame('36.00', $sale->payments()->sole()->amount);
        $this->assertSame('6.0000', $line->fresh()->qty_pending);
        $this->assertSame('60.00', $line->fresh()->pending_total);
        $this->assertSame('10.00', $line->fresh()->unit_price);
        $this->assertSame('100.00', $line->fresh()->total_after_discount);

        $cancel = ['idempotency_key' => 'v2-cancel-reservation-01', 'reason' => 'Corrección de prueba'];
        $this->post(route('sales.cancel', $sale), $cancel)->assertSessionHasNoErrors();
        $this->assertSame('10.0000', $line->fresh()->qty_pending);
        $this->assertSame('100.00', $line->fresh()->pending_total);
        $this->assertNotNull($allocation->fresh()->reversed_at);
        $this->assertSame('36.00', $allocation->fresh()->definitive_commercial['net']);
        $this->assertDatabaseHas('cash_movements', ['business_id' => $business->id, 'amount' => '-36.00']);
    }

    public function test_v2_mixed_credit_sale_keeps_original_general_discount_and_can_remove_line_discount(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'discounts'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $product = $this->product($business, stock: 20, salePrice: 10);
        $regular = $this->product($business, name: 'Producto normal', stock: 20, salePrice: 10);
        $reservation = $this->creditPayload($product, 10);
        $reservation['items'][0]['line_discount_amount'] = '2.00';
        $reservation['items'][0]['line_discount_reason'] = 'Descuento original';
        $reservation['discount'] = ['type' => 'fixed', 'value' => '1.00', 'reason' => 'Descuento de reserva'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $payload = $this->salePayload($product, quantity: 4, total: 41.04, customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            items: [
                ['product' => $product, 'quantity' => 4, 'credit_line_id' => $line->id, 'reservation_commercial' => [
                    'unit_price' => '9.00', 'line_discount' => ['type' => 'fixed', 'value' => '0.00', 'reason' => 'Retirar descuento de línea'],
                ]],
                ['product' => $regular, 'quantity' => 1],
            ],
            discount: ['type' => 'fixed', 'value' => '4.56', 'reason' => 'Descuento adicional']);
        $payload = array_replace($payload, ['reservation_invoice_version' => 2, 'payment_condition' => 'credit', 'payments' => []]);
        $preview = ['reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items'], 'discount' => $payload['discount']];
        $validPreview = $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.lines.0.plan.original.net', '38.80')
            ->assertJsonPath('data.lines.0.definitive.line_discount', '0.00')
            ->assertJsonPath('data.lines.0.definitive.original_general_discount', '0.40')
            ->assertJsonPath('data.lines.0.definitive.additional_general_discount', '3.56')
            ->assertJsonPath('data.lines.1.definitive.additional_general_discount', '1.00')
            ->assertJsonPath('data.totals.net', '41.04');
        $this->postJson(route('credits.invoice-preview'), array_replace($preview, [
            'discount' => ['type' => 'fixed', 'value' => '50.00', 'reason' => 'Excede la base'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('discount.value');
        $payload['reservation_preview_fingerprint'] = $validPreview->json('data.fingerprint');
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->assertSame('41.04', Sale::query()->sole()->credit_balance);
        $this->assertSame('38.80', CreditReceiptLineInvoice::query()->sole()->amount);
        $this->assertSame('32.04', CreditReceiptLineInvoice::query()->sole()->definitive_commercial['net']);
        $this->assertDatabaseHas('customer_account_movements', ['customer_id' => $customer->id, 'type' => 'charge', 'amount' => '41.04']);
    }

    public function test_v2_preview_and_checkout_reject_incomplete_or_inconsistent_persisted_allocations(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 10))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 4, total: 36, customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id, 'reservation_commercial' => ['unit_price' => '9.00']])
            + ['reservation_invoice_version' => 2];
        $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $terms = $allocation->definitive_commercial;

        $payload['idempotency_key'] .= '-remaining';
        $payload['items'][0]['quantity'] = '1';
        $payload['payments'][0]['amount'] = '9.00';
        $preview = ['reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items']];
        foreach ([
            [2, []],
            [2, array_diff_key($terms, ['additional_general_discount' => true])],
            [2, array_replace($terms, ['unit_price' => '9.001'])],
            [2, array_replace($terms, ['line_discount' => '-0.01', 'net' => '36.01'])],
            [2, array_replace($terms, ['line_discount' => '0.01', 'net' => '35.99'])],
            [2, array_replace($terms, ['gross' => '36.01', 'net' => '36.01'])],
            [2, array_replace($terms, ['original_general_discount' => '0.01', 'net' => '35.99'])],
            [2, array_replace($terms, ['net' => '35.99'])],
            [3, $terms],
        ] as [$version, $invalidTerms]) {
            $allocation->update(['commercial_contract_version' => $version, 'definitive_commercial' => $invalidTerms]);
            $this->postJson(route('credits.invoice-preview'), $preview)->assertUnprocessable()->assertJsonValidationErrors('lines');
            $this->postJson(route('sales.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('items');
        }

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
        $this->assertSame('60.00', $line->fresh()->pending_total);
        $allocation->update(['commercial_contract_version' => 2, 'definitive_commercial' => $terms]);
        $allocation->update(['amount' => '40.01']);
        $this->postJson(route('credits.invoice-preview'), $preview)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $allocation->update(['amount' => '40.00']);
        $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()->assertJsonPath('data.totals.net', '9.00');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ferrymasV2ReservationCases')]
    public function test_ferrymas_v2_reservation_preserves_original_balance_and_certifies_definitive_money(
        ?string $generalAmount, string $total, string $lineNet, string $generalShare, string $fiscalDiscount,
    ): void {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        Http::preventStrayRequests();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowManualPrice: true, allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, name: 'Ferrymas', stock: 120, salePrice: 9.85);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 100))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $receipt = $line->receipt()->firstOrFail();
        $customer = $receipt->customer()->firstOrFail();
        $original = $line->only(['quantity', 'unit_price', 'subtotal_before_discount', 'line_discount_amount', 'general_discount_amount', 'total_after_discount']);
        $this->openCashRegister($business, $user);
        $certifications = 0;
        $this->mockRealIntentPayload(function () use (&$certifications) {
            $certifications++;
            $this->travel(16)->seconds();
            return ($this->successfulIntentCertification('FERRYMAS-RES-V2'))();
        });
        $items = [[
            'product' => $product, 'quantity' => 90, 'credit_line_id' => $line->id,
            'reservation_commercial' => [
                'unit_price' => '9.67',
                'line_discount' => ['type' => 'fixed', 'value' => '0.56', 'reason' => 'Ajuste Ferrymas'],
            ],
        ]];
        $discount = null;
        if ($generalAmount !== null) {
            $other = $this->product($business, name: 'Producto normal', stock: 5, salePrice: 20);
            $items[] = ['product' => $other, 'quantity' => 1];
            $discount = ['type' => 'fixed', 'value' => $generalAmount, 'reason' => 'Descuento distribuido'];
        }

        $payload = $this->salePayload($product, quantity: 90, total: (float) $total, documentType: 'invoice',
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']), items: $items, discount: $discount)
            + ['reservation_invoice_version' => 2];
        $preview = $this->postJson(route('credits.invoice-preview'), [
            'reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items'], 'discount' => $discount,
        ])->assertOk()
            ->assertJsonPath('data.lines.0.plan.original.net', '886.50')
            ->assertJsonPath('data.lines.0.definitive.unit_price', '9.67')
            ->assertJsonPath('data.lines.0.definitive.gross', '870.30')
            ->assertJsonPath('data.lines.0.definitive.line_discount', '0.56')
            ->assertJsonPath('data.lines.0.definitive.additional_general_discount', $generalShare)
            ->assertJsonPath('data.lines.0.definitive.net', $lineNet)
            ->assertJsonPath('data.totals.net', $total);
        if ($discount !== null) {
            $preview->assertJsonPath('data.lines.1.definitive.additional_general_discount', '0.01')
                ->assertJsonPath('data.lines.1.definitive.net', '19.99');
        }

        $payload['reservation_preview_fingerprint'] = $preview->json('data.fingerprint');
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors()->assertSessionHas('fel_print_url');
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, $certifications);
        $sale = Sale::query()->sole();
        $item = $sale->items()->where('product_id', $product->id)->sole();
        $this->assertSame('90.0000', $item->quantity);
        $this->assertSame('9.67', $item->unit_price);
        $this->assertSame('870.30', $item->total_before_discount);
        $this->assertSame('0.56', $item->line_discount_amount);
        $this->assertSame($generalShare, $item->general_discount_amount);
        $this->assertSame($lineNet, $item->total);
        $this->assertSame($total, $sale->total);
        $this->assertSame($total, $sale->payments()->sole()->amount);
        $this->assertSame($total, CashMovement::query()->where('type', 'sale_cash')->sole()->amount);
        if ($discount !== null) {
            $this->assertSame('0.01', $sale->items()->where('product_id', $other->id)->sole()->general_discount_amount);
        }

        $fiscal = FiscalDocumentIntent::query()->sole()->fiscal_payload;
        $fiscalItem = collect($fiscal['Items'])->firstWhere('Description', $product->name);
        $this->assertEquals(90, $fiscalItem['Qty']);
        $this->assertSame(9.67, $fiscalItem['Price']);
        $this->assertEquals((float) $fiscalDiscount, data_get($fiscalItem, 'Discounts.Discount.0.Amount'));
        $this->assertEquals((float) $lineNet, data_get($fiscalItem, 'Totals.TotalItem'));
        $this->assertEquals((float) $total, data_get($fiscal, 'Totals.GrandTotal.InvoiceTotal'));

        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertSame('90.0000', $allocation->quantity);
        $this->assertSame('886.50', $allocation->amount);
        $this->assertSame($lineNet, $allocation->definitive_commercial['net']);
        $this->assertSame('10.0000', $line->fresh()->qty_pending);
        $this->assertSame('98.50', $line->fresh()->pending_total);
        $this->assertSame('98.50', $receipt->fresh()->pending_total);
        $this->assertSame('985.00', $receipt->fresh()->total);
        $this->assertSame($original, $line->fresh()->only(array_keys($original)));
    }

    public static function ferrymasV2ReservationCases(): array
    {
        return [
            'sin descuento adicional' => [null, '869.74', '869.74', '0.00', '0.56'],
            'reparte veinticinco centavos' => ['0.25', '889.49', '869.50', '0.24', '0.80'],
        ];
    }

    public function test_v2_confirmed_fel_cancellation_retries_local_finalization_without_reversing_twice(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true, 'digifact.cancel_invoice_enabled' => true]);
        Http::preventStrayRequests();
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'fel_gt'], role: 'owner', allowManualPrice: true, allowInvoices: true, enableCredits: true);
        $this->felSettings($business)->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 10))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('FEL-CANCEL-V2'));
        $payload = $this->salePayload($product, quantity: 4, total: 36, documentType: 'invoice',
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id, 'reservation_commercial' => ['unit_price' => '9.00']])
            + ['reservation_invoice_version' => 2];
        $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $terms = $allocation->definitive_commercial;
        $this->assertSame('40.00', $allocation->amount);
        $this->assertSame('36.00', $terms['net']);
        $this->assertSame('36.00', $sale->total);
        $this->assertSame('60.00', $line->fresh()->pending_total);

        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => $sale->fel_uuid])]);
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $session->update(['status' => 'closed']);
        $cancel = ['idempotency_key' => 'v2-fel-cancel-retry', 'reason' => 'Corrección de prueba'];
        $this->post(route('sales.cancel', $sale), $cancel)->assertSessionHasErrors('cash_register');
        $cancellation = FelCancellationRequest::query()->sole();
        $this->assertSame(FelCancellationRequest::CONFIRMED, $cancellation->status);
        $this->assertNull($cancellation->finalized_at);
        $this->assertNull($allocation->fresh()->reversed_at);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame('6.0000', $line->fresh()->qty_pending);
        $this->assertSame('60.00', $line->fresh()->pending_total);

        $session->update(['status' => 'open']);
        $this->post(route('sales.cancel', $sale), $cancel)->assertSessionHasNoErrors();
        $reversedAt = $allocation->fresh()->reversed_at;
        $this->post(route('sales.cancel', $sale), array_replace($cancel, ['idempotency_key' => 'v2-fel-cancel-replay']))->assertSessionHasNoErrors();

        $this->assertNotNull($reversedAt);
        $this->assertEquals($reversedAt, $allocation->fresh()->reversed_at);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertNotNull($cancellation->fresh()->finalized_at);
        $this->assertSame('10.0000', $line->fresh()->qty_pending);
        $this->assertSame('0.0000', $line->fresh()->qty_invoiced);
        $this->assertSame('100.00', $line->fresh()->pending_total);
        $this->assertSame('100.00', $line->receipt()->firstOrFail()->pending_total);
        $this->assertSame('40.00', $allocation->fresh()->amount);
        $this->assertSame($terms, $allocation->fresh()->definitive_commercial);
        $this->assertSame('-36.00', CashMovement::query()->where('type', 'sale_cash_cancel')->sole()->amount);
        $this->assertSame('4.0000', StockMovement::query()->where('type', 'sale_cancel')->sole()->quantity);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('contingencyReservationVersions')]
    public function test_fel_contingency_restores_a_discounted_decimal_reservation_exactly_once(bool $v2): void
    {
        config(['credit-reservations.commercial_invoice_v2' => $v2, 'digifact.cancel_invoice_enabled' => true]);
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt', 'reports'],
            role: 'owner', allowManualPrice: true, allowInvoices: true, enableCredits: true);
        $this->felSettings($business)->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour(), 'cancel_contingency_enabled' => true]);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '1.5000';
        $reservation['discount'] = ['type' => 'fixed', 'value' => '0.45', 'reason' => 'Descuento de prueba'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('FEL-CONTINGENCY-RESERVATION'));
        $payload = $this->salePayload($product, '1.5000', 14.55, 'invoice',
            $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id]);
        if ($v2) {
            $payload['reservation_invoice_version'] = 2;
            $payload['items'][0]['reservation_commercial'] = ['unit_price' => '9.00'];
            $preview = $this->postJson(route('credits.invoice-preview'), [
                'reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items'],
            ])->assertOk()->json('data');
            $payload['reservation_preview_fingerprint'] = $preview['fingerprint'];
            $payload['payments'][0]['amount'] = $preview['totals']['net'];
        }
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $original = $allocation->only(['amount', 'line_discount_amount', 'general_discount_amount', 'definitive_commercial']);
        $this->assertSame('14.55', $allocation->amount);
        $this->assertSame($v2 ? '13.05' : '14.55', $sale->total);
        if ($v2) {
            $this->assertSame('13.05', $allocation->definitive_commercial['net']);
            $this->assertSame('1.50', bcsub($allocation->amount, $sale->total, 2));
        }
        $this->assertSame('0.0000', $line->fresh()->qty_pending);
        $this->assertFalse(Permissions::userHas($user, Permissions::SALES_CANCEL_FEL_CONTINGENCY));
        Http::fake(['*CancelFelGT' => Http::sequence()->push(['Codigo' => 9019])
            ->push(['Codigo' => 1, 'Autorizacion' => $sale->fel_uuid])]);
        $this->post(route('sales.cancel', $sale), ['reason' => 'Anular factura de prueba', 'idempotency_key' => 'contingency-fiscal-attempt'])
            ->assertSessionHasErrors('sale');
        $request = FelCancellationRequest::query()->sole();
        $data = ['request_id' => $request->id, 'reason' => 'Contingencia de prueba', 'confirmed' => true];
        $this->post(route('sales.fel-contingency', $sale), $data)->assertForbidden();
        Permissions::assignDirectPermissions($user, [Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
        $this->post(route('sales.fel-contingency', $sale), array_replace($data, ['confirmed' => false]))->assertSessionHasErrors('confirmed');
        $this->post(route('sales.fel-contingency', $sale), $data)->assertSessionHasNoErrors();
        $reversedAt = $allocation->fresh()->reversed_at;
        $this->post(route('sales.fel-contingency', $sale), $data)->assertSessionHasNoErrors();

        $this->assertNotNull($reversedAt);
        $this->assertEquals($reversedAt, $allocation->fresh()->reversed_at);
        $this->assertSame($original, $allocation->fresh()->only(array_keys($original)));
        $this->assertSame('1.5000', $line->fresh()->qty_pending);
        $this->assertSame('1.5000', $line->fresh()->qty_reserved);
        $this->assertSame('0.0000', $line->fresh()->qty_invoiced);
        $this->assertSame('14.55', $line->fresh()->pending_total);
        $this->assertSame('14.55', $line->receipt()->firstOrFail()->pending_total);
        $this->assertSame('1.5000', StockMovement::query()->where('type', 'sale_cancel')->sole()->quantity);
        $this->assertSame('certified', $sale->electronicDocument()->firstOrFail()->status);
        $this->assertSame(1, CreditReceiptLineInvoice::query()->where('sale_id', $sale->id)->count());
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        $this->assertNull($request->fresh()->finalized_at);
        $this->get(route('reports.sales', ['status' => 'cancelled']))
            ->assertInertia(fn ($page) => $page->where('rows.data.0.status', 'Anulada internamente — FEL pendiente'));
        $this->get(route('reports.sales', ['status' => 'completed']))
            ->assertInertia(fn ($page) => $page->where('rows.total', 0));
        $this->get(route('sales.fel-document', $sale))
            ->assertSee('Anulada internamente — FEL pendiente')->assertDontSee('FACTURA FEL ANULADA');
        Http::assertSentCount(1);
        if ($v2) {
            $this->assertContingencySalesExports($user, 'Anulada internamente — FEL pendiente');
        }

        $superAdmin = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $pending = $request->fresh();
        $token = $service->retryToken($pending, $service->attemptContext($pending));
        $this->assertNotNull($token);
        $confirmed = $service->retry($pending, $superAdmin, $token, 'Verifiqué la solicitud y autorizo el envío sintético.');
        $this->assertNotNull($confirmed->finalized_at);
        $this->assertSame('cancelled', $sale->electronicDocument()->firstOrFail()->status);
        $this->assertSame('resolved', $confirmed->incident()->sole()->status);
        $this->assertEquals($reversedAt, $allocation->fresh()->reversed_at);
        $this->assertSame($original, $allocation->fresh()->only(array_keys($original)));
        $this->assertSame('1.5000', $line->fresh()->qty_pending);
        $this->assertSame('1.5000', $line->fresh()->qty_reserved);
        $this->assertSame('0.0000', $line->fresh()->qty_invoiced);
        $this->assertSame('14.55', $line->fresh()->pending_total);
        $this->assertSame('14.55', $line->receipt()->firstOrFail()->pending_total);
        $this->assertSame('1.5000', StockMovement::query()->where('type', 'sale_cancel')->sole()->quantity);
        $this->assertSame(bcsub('0', $sale->total, 2), CashMovement::query()->where('type', 'sale_cash_cancel')->sole()->amount);
        $this->assertSame(1, CreditReceiptLineInvoice::query()->where('sale_id', $sale->id)->count());
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        if ($v2) {
            $this->assertContingencySalesExports($user, 'Anulada fiscalmente');
        }
        Http::assertSentCount(2);
    }

    private function assertContingencySalesExports(User $user, string $label): void
    {
        $controller = app(\App\Http\Controllers\ReportController::class);
        $payloadMethod = new \ReflectionMethod($controller, 'reportExportPayload');
        foreach (['excel', 'pdf'] as $format) {
            $url = route('reports.sales.export.'.$format, ['status' => 'cancelled']);
            $download = $this->get($url)->assertOk()->assertDownload($format === 'excel' ? 'sales.xlsx' : 'sales.pdf');
            if ($format === 'excel') {
                $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($download->baseResponse->getFile()->getPathname());
                $this->assertContains($label, collect($sheet->getActiveSheet()->toArray())->flatten()->all());
                $sheet->disconnectWorksheets();
                continue;
            }
            $request = \Illuminate\Http\Request::create($url, 'GET');
            $request->setUserResolver(fn () => $user);
            $payload = $payloadMethod->invoke($controller, $request, 'sales');
            $this->assertCount(1, $payload['rows']);
            $this->assertContains($label, $payload['rows'][0]);
            $this->assertStringContainsString($label, view('exports.table', $payload)->render());
        }
    }

    public static function contingencyReservationVersions(): array
    {
        return ['clásica' => [false], 'comercial V2' => [true]];
    }

    public function test_v2_reservation_enforces_the_manual_price_floor_after_combined_discounts(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $business->tenantSetting()->firstOrFail()->update([
            'manual_price_percentage_mode' => ManualPricePolicy::MODE_PRICE_DISCOUNT,
            'manual_price_max_discount_percent' => 10,
        ]);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $reservation = $this->creditPayload($product, 1);
        $reservation['discount'] = ['type' => 'fixed', 'value' => '0.20', 'reason' => 'Original'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 1, total: 8.90, customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            discount: ['type' => 'fixed', 'value' => '0.30', 'reason' => 'Adicional'],
            itemOverrides: ['credit_line_id' => $line->id, 'reservation_commercial' => [
                'unit_price' => '9.50',
                'line_discount' => ['type' => 'fixed', 'value' => '0.10', 'reason' => 'Descuento de línea'],
            ]]) + ['reservation_invoice_version' => 2];
        $preview = ['reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items'], 'discount' => $payload['discount']];
        $aboveMinimum = $this->postJson(route('credits.invoice-preview'), array_replace($preview, ['discount' => null]))->assertOk()
            ->assertJsonPath('data.totals.net', '9.20');
        $this->postJson(route('credits.invoice-preview'), $preview)->assertUnprocessable()
            ->assertJsonValidationErrors(['items' => ManualPricePolicy::INVALID_PRICE_MESSAGE]);
        $payload['reservation_preview_fingerprint'] = $aboveMinimum->json('data.fingerprint');
        $this->postJson(route('sales.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['items' => ManualPricePolicy::INVALID_PRICE_MESSAGE]);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 0);
        $this->assertSame('9.80', $line->fresh()->pending_total);
        $payload['discount']['value'] = '0.20';
        $payload['payments'][0]['amount'] = '9.00';

        $payload['idempotency_key'] = 'test-sale-'
            .str_replace('.', '-', uniqid('', true));

        $validPreview = $this->postJson(
            route('credits.invoice-preview'),
            array_replace($preview, ['discount' => $payload['discount']])
        )->assertOk()
            ->assertJsonPath('data.totals.net', '9.00');

        $payload['reservation_preview_fingerprint'] = $validPreview->json('data.fingerprint');
        $this->post(route('sales.store'), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sales', 1);
        $this->assertSame('9.00', Sale::query()->sole()->total);
    }

    public function test_v2_restoring_price_and_line_discount_recovers_the_unmodified_preview(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'discounts'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $reservation = $this->creditPayload($product, 2);
        $reservation['items'][0]['line_discount_amount'] = '2.00';
        $reservation['items'][0]['line_discount_reason'] = 'Descuento original';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $preview = [
            'reservation_invoice_version' => 2, 'customer_id' => $customer->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'credit_line_id' => $line->id]],
        ];
        $original = $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.lines.0.definitive.unit_price', '10.00')
            ->assertJsonPath('data.lines.0.definitive.line_discount', '1.00')
            ->assertJsonPath('data.totals.net', '9.00')->json('data.fingerprint');

        $preview['items'][0]['reservation_commercial'] = [
            'unit_price' => '11.00',
            'line_discount' => ['type' => 'percent', 'value' => '20.00', 'reason' => 'Sustitución'],
        ];
        $changed = $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.lines.0.definitive.line_discount', '2.20')
            ->assertJsonPath('data.totals.net', '8.80')->json('data.fingerprint');
        $this->assertNotSame($original, $changed);

        unset($preview['items'][0]['reservation_commercial']['unit_price']);
        $preview['items'][0]['reservation_commercial']['line_discount']['value'] = '0.00';
        $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.lines.0.definitive.unit_price', '10.00')
            ->assertJsonPath('data.lines.0.definitive.line_discount', '0.00')
            ->assertJsonPath('data.totals.net', '10.00');
        unset($preview['items'][0]['reservation_commercial']);
        $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.fingerprint', $original)->assertJsonPath('data.totals.net', '9.00');
        $this->assertSame('18.00', $line->fresh()->pending_total);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_v2_replaces_inherited_general_discount_only_on_reserved_lines_and_reverses_the_original_allocation(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', enableCredits: true);
        $first = $this->product($business, stock: 10, salePrice: 10);
        $second = $this->product($business, name: 'Segunda reserva', stock: 10, salePrice: 20);
        $ordinary = $this->product($business, name: 'Producto ordinario', stock: 10, salePrice: 5);
        $reservation = $this->creditPayload($first, 2);
        $reservation['items'][] = ['product_id' => $second->id, 'quantity' => 2];
        $reservation['discount'] = ['type' => 'percent', 'value' => '10.00', 'reason' => 'Descuento original'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $lines = CreditReceiptLine::query()->get()->keyBy('product_id');
        $customer = $lines[$first->id]->receipt->customer;
        $this->openCashRegister($business, $user);
        $sale = $this->salePayload($first, quantity: 1, total: 34, customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']), items: [
            ['product' => $first, 'quantity' => 1, 'credit_line_id' => $lines[$first->id]->id],
            ['product' => $second, 'quantity' => 1, 'credit_line_id' => $lines[$second->id]->id],
            ['product' => $ordinary, 'quantity' => 1],
        ]) + ['reservation_invoice_version' => 2];
        $preview = ['reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $sale['items']];
        $original = $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
            ->assertJsonPath('data.totals.original_general_discount', '3.00')->assertJsonPath('data.totals.net', '32.00')->json('data.fingerprint');

        $override = ['type' => 'fixed', 'value' => '0.00', 'reason' => 'Eliminar descuento heredado'];
        $this->postJson(route('credits.invoice-preview'), $preview + ['reservation_general_discount' => $override])->assertOk()
            ->assertJsonPath('data.totals.net', '35.00')->assertJsonPath('data.lines.0.definitive.general_discount_override.value', '0.00');
        $this->postJson(route('credits.invoice-preview'), $preview + [
            'reservation_general_discount' => ['type' => 'percent', 'value' => '20.00', 'reason' => 'Sustituir por porcentaje'],
        ])->assertOk()->assertJsonPath('data.totals.net', '29.00')
            ->assertJsonPath('data.lines.2.definitive.net', '5.00');
        $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()->assertJsonPath('data.fingerprint', $original);

        $cashier = User::factory()->create(['business_id' => $business->id, 'is_active' => true, 'all_branches_access' => true]);
        Permissions::assignRole($cashier, 'cashier');
        Permissions::assignDirectPermissions($cashier, [Permissions::CREDITS_INVOICE, Permissions::POS_SELL]);
        $this->actingAs($cashier)->postJson(route('credits.invoice-preview'), $preview)->assertOk();
        $this->postJson(route('credits.invoice-preview'), $preview + ['reservation_general_discount' => $override])->assertForbidden();
        $this->postJson(route('sales.store'), $sale + ['reservation_general_discount' => $override])->assertForbidden();
        $this->assertDatabaseCount('sales', 0);
        $this->actingAs($user);

        $sale['reservation_general_discount'] = ['type' => 'fixed', 'value' => '1.00', 'reason' => 'Sustituir por importe'];
        $sale['reservation_preview_fingerprint'] = $this->postJson(route('credits.invoice-preview'), $preview + [
            'reservation_general_discount' => $sale['reservation_general_discount'],
        ])->assertOk()->assertJsonPath('data.totals.net', '34.00')
            ->assertJsonPath('data.lines.0.definitive.replacement_general_discount', '0.33')
            ->assertJsonPath('data.lines.1.definitive.replacement_general_discount', '0.67')
            ->assertJsonPath('data.lines.2.definitive.net', '5.00')->json('data.fingerprint');
        $this->post(route('sales.store'), $sale)->assertSessionHasNoErrors();
        $stored = Sale::query()->sole();
        $this->assertSame('34.00', $stored->total);
        $this->post(route('sales.store'), $sale)->assertSessionHasNoErrors();
        $changed = $sale;
        $changed['reservation_general_discount']['value'] = '2.00';
        $this->postJson(route('sales.store'), $changed)->assertConflict();
        $this->assertDatabaseCount('sales', 1);
        $allocations = CreditReceiptLineInvoice::query()->get()->keyBy('credit_receipt_line_id');
        foreach ([[$first, '9.00', '2.00', '9.67'], [$second, '18.00', '4.00', '19.33']] as [$product, $originalAmount, $historicalDiscount, $invoiced]) {
            $line = $lines[$product->id]->fresh();
            $this->assertSame($historicalDiscount, $line->general_discount_amount);
            $this->assertSame($originalAmount, $line->pending_total);
            $this->assertSame($originalAmount, $allocations[$line->id]->amount);
            $this->assertSame($invoiced, $allocations[$line->id]->definitive_commercial['net']);
        }
        $this->post(route('sales.cancel', $stored), ['idempotency_key' => 'res-pos-04-reversal', 'reason' => 'Corrección de prueba'])->assertSessionHasNoErrors();
        $this->assertSame('18.00', $lines[$first->id]->fresh()->pending_total);
        $this->assertSame('36.00', $lines[$second->id]->fresh()->pending_total);
    }

    public function test_v2_credit_checkout_rejects_missing_and_stale_preview_after_catalog_repricing(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $extra = $this->product($business, name: 'Producto de catálogo', stock: 10, salePrice: 20);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 4))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $payload = array_replace($this->salePayload($product, quantity: 1, total: 30,
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            items: [
                ['product' => $product, 'quantity' => 1, 'credit_line_id' => $line->id],
                ['product' => $extra, 'quantity' => 1],
            ]), ['reservation_invoice_version' => 2, 'payment_condition' => 'credit', 'payments' => []]);
        $this->postJson(route('sales.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('reservation_preview_fingerprint');
        $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        $this->assertSame($payload['reservation_preview_fingerprint'], $this->reservationPreviewFingerprint($payload));

        ProductPrice::query()->where('product_id', $extra->id)->update(['price' => '21.00']);
        $this->postJson(route('sales.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('reservation_preview_fingerprint');
        $this->postJson(route('sales.store'), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('reservation_preview_fingerprint');
        foreach (['sales', 'sale_payments', 'cash_movements', 'stock_movements', 'customer_account_movements', 'fiscal_document_intents', 'credit_receipt_line_invoice'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame('40.00', $line->fresh()->pending_total);

        $newFingerprint = $this->reservationPreviewFingerprint($payload);
        $this->assertNotSame($payload['reservation_preview_fingerprint'], $newFingerprint);
        $payload['reservation_preview_fingerprint'] = $newFingerprint;
        $payload['idempotency_key'] .= '-reviewed';
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->assertSame('31.00', Sale::query()->sole()->credit_balance);
        $this->assertSame('10.00', CreditReceiptLineInvoice::query()->sole()->amount);
    }

    public function test_v2_checkout_rejects_preview_when_another_sale_consumes_original_reservation_balance(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        Http::preventStrayRequests();
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'cash_register', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('buildIntentPayload', 'certifyIntent')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);
        $product = $this->product($business, stock: 10, salePrice: 10);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 4))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, quantity: 1, total: 10,
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id]);
        $v2 = array_replace($payload, [
            'reservation_invoice_version' => 2,
            'idempotency_key' => 'v2-consumption-stale-preview',
            'document_type' => 'invoice',
        ]);
        $v2['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($v2);

        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->postJson(route('sales.store'), $v2)->assertUnprocessable()
            ->assertJsonValidationErrors('reservation_preview_fingerprint');
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertSame('3.0000', $line->fresh()->qty_pending);
        $this->assertSame('30.00', $line->fresh()->pending_total);
    }

    public function test_v2_fiscal_intent_recovers_with_frozen_final_money_and_original_reservation_money(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'fel_gt'], role: 'owner', allowManualPrice: true, allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 20, salePrice: 10);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 10))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $calls = 0;
        $this->mockRealIntentPayload(function () use ($session, &$calls): array {
            $calls++;
            $session->update(['status' => 'closed']);
            return ($this->successfulIntentCertification('UUID-CREDIT-V2'))();
        });
        $payload = $this->salePayload($product, quantity: 4, total: 44, documentType: 'invoice',
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id, 'reservation_commercial' => ['unit_price' => '11.00']])
            + ['reservation_invoice_version' => 2];
        $payload['payments'] = [['method' => 'cash', 'amount' => 40], ['method' => 'card', 'amount' => 4]];
        $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        $this->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasErrors('document_type');
        $intent = FiscalDocumentIntent::query()->sole();
        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $intent->status);
        $this->assertSame(2, data_get($intent->operation_payload, 'credit_reservation_invoice_plan.version'));
        $this->assertSame('40.00', data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.original.net'));
        $this->assertSame('44.00', data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.definitive.net'));
        $this->assertEquals(44, data_get($intent->fiscal_payload, 'Items.0.Totals.TotalItem'));
        $this->assertDatabaseCount('credit_receipt_line_invoice', 0);

        config(['credit-reservations.commercial_invoice_v2' => false]);
        $product->update(['sale_price' => 25]);
        $session->update(['status' => 'open']);
        $service = app(FiscalDocumentIntentService::class);
        $service->retryFinalization($intent);
        $service->retryFinalization($intent->refresh());
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->fresh()->status);
        $sale = Sale::query()->sole();
        $this->assertSame('44.00', $sale->total);
        $this->assertSame(['40.00', '4.00'], $sale->payments()->orderBy('id')->pluck('amount')->all());
        $this->assertSame('40.00', CreditReceiptLineInvoice::query()->sole()->amount);
        $this->assertSame('60.00', $line->fresh()->pending_total);
        $this->assertSame(1, $calls);
    }

    public function test_v2_ambiguous_fel_keeps_the_reservation_held_and_replays_without_a_second_certification(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => true]);
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'fel_gt'], role: 'owner', allowManualPrice: true, allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 20, salePrice: 10);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 10))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $calls = 0;
        $this->mockRealIntentPayload(function () use (&$calls) {
            $calls++;
            throw new FelException('Respuesta ambigua simulada');
        });
        $payload = $this->salePayload($product, quantity: 4, total: 36, documentType: 'invoice',
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']),
            itemOverrides: ['credit_line_id' => $line->id, 'reservation_commercial' => ['unit_price' => '9.00']])
            + ['reservation_invoice_version' => 2];
        $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        $this->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHas('warning');
        $intent = FiscalDocumentIntent::query()->sole();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        config(['credit-reservations.commercial_invoice_v2' => false]);
        $this->post(route('sales.store'), $payload)->assertSessionHas('warning');
        config(['credit-reservations.commercial_invoice_v2' => true]);
        $second = array_replace($payload, ['idempotency_key' => 'v2-ordinary-blocked-by-fel', 'document_type' => 'receipt']);
        $this->post(route('sales.store'), $second)->assertSessionHasErrors('items');
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 0);
        $this->assertSame('100.00', $line->fresh()->pending_total);
        $this->assertSame(1, $calls);
    }

    public function test_ordinary_credit_reservation_invoice_uses_the_discount_snapshot_and_persists_its_allocation(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => false]);
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 58.45);
        $reservation = $this->creditPayload($product, 1);
        $reservation['discount'] = ['type' => 'fixed', 'value' => 0.45, 'reason' => 'Ajuste comercial'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 1,
            total: 58.00,
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $saleItem = $sale->items()->sole();
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertSame('58.00', (string) $sale->total);
        $this->assertSame('58.45', (string) $saleItem->total_before_discount);
        $this->assertSame('0.00', (string) $saleItem->line_discount_amount);
        $this->assertSame('0.45', (string) $saleItem->general_discount_amount);
        $this->assertSame('58.00', (string) $saleItem->total_after_discount);
        $this->assertSame('58.45', (string) $allocation->subtotal_before_discount);
        $this->assertSame('0.45', (string) $allocation->general_discount_amount);
        $this->assertSame('58.00', (string) $allocation->total_after_discount);
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);

        // A replay of exactly the same finalized assignment is harmless.
        // A mutated plan must never silently reuse the original allocation.
        $planLine = [
            'commercial_mode' => 'snapshot',
            'credit_line_id' => $line->id,
            'quantity' => '1.0000',
            'gross' => '58.45',
            'line_discount' => '0.00',
            'general_discount' => '0.45',
            'net' => '58.00',
        ];
        $allocator = app(\App\Services\Credits\CreditReservationInvoiceAllocationService::class);
        $this->assertSame($allocation->id, $allocator->persist($sale, $saleItem, $line->fresh(), $planLine)->id);
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);

        try {
            $allocator->persist($sale, $saleItem, $line->fresh(), [...$planLine, 'net' => '57.99']);
            $this->fail('Una asignación repetida con importe diferente debe rechazarse.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('importes distintos', $exception->getMessage());
        }
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
    }

    public function test_ordinary_credit_reservation_invoice_keeps_partial_decimal_snapshot_allocations_exact(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '1.0005';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: '0.5000',
            total: 21.07,
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertSame('0.5000', (string) $allocation->quantity);
        $this->assertSame('21.07', (string) $allocation->subtotal_before_discount);
        $this->assertSame('21.07', (string) $allocation->total_after_discount);
        $this->assertSame('0.5005', (string) $line->fresh()->qty_pending);
        $this->assertSame('21.10', (string) $line->fresh()->pending_total);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reservationLineIdentityContracts')]
    public function test_reservation_line_identity_survives_reordering_and_replay(bool $v2): void
    {
        config(['credit-reservations.commercial_invoice_v2' => $v2]);
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', allowManualPrice: true, enableCredits: true);
        $a = $this->product($business, name: 'A', stock: 20, salePrice: 10);
        $b = $this->product($business, name: 'B', stock: 20, salePrice: 20);
        $c = $this->product($business, name: 'C', stock: 20, salePrice: 30);
        $first = $this->creditPayload($a, 1);
        $first['items'][] = ['product_id' => $b->id, 'quantity' => 2, 'unit_price' => 20, 'line_discount_amount' => 10, 'line_discount_reason' => 'Original B'];
        $first['items'][] = ['product_id' => $c->id, 'quantity' => 3, 'unit_price' => 30];
        $first['discount'] = ['type' => 'fixed', 'value' => 13, 'reason' => 'Original general'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $first)->assertSessionHasNoErrors();
        $second = $this->creditPayload($a, 4);
        $second['items'][0]['unit_price'] = 15;
        $second['items'][0]['line_discount_amount'] = 4;
        $second['items'][0]['line_discount_reason'] = 'Original A2';
        $this->post(route('credits.receipts.store'), $second)->assertSessionHasNoErrors();
        $lines = CreditReceiptLine::query()->orderBy('id')->get();
        $this->assertCount(4, $lines);
        $customer = $lines[0]->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->post(route('credits.invoice-selection'), ['line_ids' => $lines->modelKeys()])->assertRedirect(route('sales.create'));
        $this->get(route('sales.create'))->assertInertia(fn (Assert $page) => $page
            ->where('credit_invoice.lines.0.credit_line_id', $lines[0]->id)
            ->where('credit_invoice.lines.3.credit_line_id', $lines[3]->id)
            ->where('credit_invoice.lines.3.product_id', $a->id));

        $items = [];
        foreach ([3, 0, 2, 1] as $index) {
            $items[] = ['product' => [$a, $b, $c, $a][$index], 'quantity' => $index + 1, 'credit_line_id' => $lines[$index]->id];
        }
        $payload = $this->salePayload($a, quantity: 1, total: $v2 ? 184 : 173,
            customer: $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']), items: $items);
        if ($v2) {
            $payload['reservation_invoice_version'] = 2;
            $payload['items'][3]['reservation_commercial'] = [
                'line_discount' => ['type' => 'fixed', 'value' => '5.00', 'reason' => 'Solo B'],
            ];
            $preview = ['reservation_invoice_version' => 2, 'customer_id' => $customer->id, 'items' => $payload['items']];
            $wrongProduct = $preview;
            $wrongProduct['items'][3]['product_id'] = $a->id;
            $this->postJson(route('credits.invoice-preview'), $wrongProduct)->assertUnprocessable()->assertJsonValidationErrors('items');
            $result = $this->postJson(route('credits.invoice-preview'), $preview)->assertOk()
                ->assertJsonPath('data.totals.net', '178.00');
            $byDetail = collect($result->json('data.lines'))->keyBy('plan.credit_line_id');
            $this->assertCount(4, $byDetail);
            foreach (['9.00', '32.00', '81.00', '56.00'] as $index => $expectedNet) {
                $detail = $lines[$index];
                $this->assertTrue($byDetail->has($detail->id));
                $row = $byDetail->get($detail->id);
                $this->assertSame($detail->product_id, $row['plan']['product_id']);
                $this->assertSame(0, bccomp($detail->quantity, $row['plan']['quantity'], 4));
                $this->assertSame($detail->unit_price, $row['definitive']['unit_price']);
                $this->assertSame($expectedNet, $row['definitive']['net']);
            }

            // An optional override must not move an ordinary item out of its cart slot.
            $mixed = $preview;
            array_splice($mixed['items'], 1, 0, [['product_id' => $a->id, 'quantity' => 1]]);
            $this->postJson(route('credits.invoice-preview'), $mixed)->assertOk()
                ->assertJsonPath('data.lines.1.plan', null)
                ->assertJsonPath('data.lines.1.definitive.net', '10.00')
                ->assertJsonPath('data.totals.net', '188.00');
            $payload['items'][0]['reservation_commercial'] = [
                'unit_price' => '16.00',
                'line_discount' => ['type' => 'fixed', 'value' => '2.00', 'reason' => 'Solo A2'],
            ];
            $payload['reservation_preview_fingerprint'] = $this->reservationPreviewFingerprint($payload);
        }
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()->sole();
        $this->assertSame($v2 ? '184.00' : '173.00', $sale->total);
        $this->assertSame($sale->total, $sale->payments()->sole()->amount);
        $this->assertDatabaseCount('sale_items', 4);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 4);
        $this->assertSame(4, StockMovement::query()->where('type', 'sale')->count());
        $this->assertSame(1, CashMovement::query()->where('type', 'sale_cash')->count());
        $this->assertDatabaseCount('customer_account_movements', 0);

        $expected = [
            [$a, '10.00', '10.00', '0.00', '1.00', '9.00'],
            [$b, '20.00', '20.00', $v2 ? '5.00' : '10.00', '3.00', $v2 ? '32.00' : '27.00'],
            [$c, '30.00', '30.00', '0.00', '9.00', '81.00'],
            [$a, '15.00', $v2 ? '16.00' : '15.00', $v2 ? '2.00' : '4.00', '0.00', $v2 ? '62.00' : '56.00'],
        ];
        foreach ($expected as $index => [$product, $original, $price, $discount, $general, $net]) {
            $line = $lines[$index];
            $allocation = CreditReceiptLineInvoice::query()->where('credit_receipt_line_id', $line->id)->sole();
            $item = $sale->items()->findOrFail($allocation->sale_line_id);
            $this->assertSame($product->id, $item->product_id);
            $this->assertSame($line->quantity, $item->quantity);
            $this->assertSame($original, $item->original_price);
            $this->assertSame($price, $item->unit_price);
            $this->assertSame(bcmul($price, $line->quantity, 2), $item->total_before_discount);
            $this->assertSame($discount, $item->line_discount_amount);
            $this->assertSame($general, $item->general_discount_amount);
            $this->assertSame($net, $item->total);
            $this->assertSame($line->total_after_discount, $allocation->amount);
            if ($v2) {
                $this->assertSame($net, $allocation->definitive_commercial['net']);
                $this->assertSame($price, $allocation->definitive_commercial['unit_price']);
            }
            $snapshot = ['unit_price', 'line_discount_amount', 'general_discount_amount', 'total_after_discount'];
            $fresh = $line->fresh();
            $this->assertSame($line->only($snapshot), $fresh->only($snapshot));
            $this->assertSame('0.0000', $fresh->qty_pending);
        }
    }

    public static function reservationLineIdentityContracts(): array
    {
        return ['clásico' => [false], 'v2' => [true]];
    }

    public function test_ordinary_credit_reservation_invoice_keeps_multiple_discounted_reservations_separate(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits', 'discounts'], role: 'owner', enableCredits: true);
        $productA = $this->product($business, stock: 10, salePrice: 100);
        $productB = $this->product($business, stock: 10, salePrice: 200);
        $reservationA = $this->creditPayload($productA, 1);
        $reservationA['items'][0]['line_discount_amount'] = 10;
        $reservationA['items'][0]['line_discount_reason'] = 'Promoción A';
        $reservationA['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General A'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationA)->assertSessionHasNoErrors();
        $reservationB = $this->creditPayload($productB, 1);
        $reservationB['items'][0]['line_discount_amount'] = 20;
        $reservationB['items'][0]['line_discount_reason'] = 'Promoción B';
        $reservationB['discount'] = ['type' => 'fixed', 'value' => 15, 'reason' => 'General B'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationB)->assertSessionHasNoErrors();

        $lines = CreditReceiptLine::query()->orderBy('id')->get();
        $customer = $lines->first()->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $productA,
            quantity: 1,
            total: 250,
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            items: [
                ['product' => $productA, 'quantity' => 1, 'credit_line_id' => $lines[0]->id],
                ['product' => $productB, 'quantity' => 1, 'credit_line_id' => $lines[1]->id],
            ],
        ))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->assertSame('250.00', (string) $sale->total);
        $this->assertCount(2, $sale->items);
        $this->assertDatabaseHas('credit_receipt_line_invoice', ['credit_receipt_line_id' => $lines[0]->id, 'sale_id' => $sale->id, 'total_after_discount' => 85]);
        $this->assertDatabaseHas('credit_receipt_line_invoice', ['credit_receipt_line_id' => $lines[1]->id, 'sale_id' => $sale->id, 'total_after_discount' => 165]);
    }

    public function test_discounted_credit_reservation_snapshot_is_finalized_with_its_exact_fel_allocation(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 58.45);
        $reservation = $this->creditPayload($product, 1);
        $reservation['discount'] = ['type' => 'fixed', 'value' => 0.45, 'reason' => 'Ajuste comercial'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-CREDIT-SNAPSHOT'));

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 1,
            total: 58,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->sole();
        $sale = Sale::query()->sole();
        $item = $sale->items()->sole();
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->assertSame('58.00', (string) $sale->total);
        $this->assertSame('58.45', (string) $item->total_before_discount);
        $this->assertSame('0.45', (string) $item->general_discount_amount);
        $this->assertSame('58.00', (string) $item->total_after_discount);
        $this->assertSame('58.45', (string) $allocation->subtotal_before_discount);
        $this->assertSame('0.45', (string) $allocation->general_discount_amount);
        $this->assertSame('58.00', (string) $allocation->total_after_discount);
        $this->assertSame('58.45', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.gross'));
        $this->assertSame('0.45', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.general_discount'));
        $this->assertSame('58.00', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.net'));
        $this->assertSame(58.45, data_get($intent->fiscal_payload, 'Items.0.Price'));
        $this->assertSame(0.45, data_get($intent->fiscal_payload, 'Items.0.Discounts.Discount.0.Amount'));
        $this->assertEquals(58.00, data_get($intent->fiscal_payload, 'Items.0.Totals.TotalItem'));
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
    }

    public function test_decimal_credit_reservation_is_billed_partially_without_losing_pending_stock(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);

        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '3.7500';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->assertSame('3.7500', $line->quantity);
        $this->assertSame('3.7500', $line->qty_pending);
        $this->openCashRegister($business, $user);

        foreach ([['1.1250', '47.42'], ['0.6250', '26.34']] as [$quantity, $total]) {
            $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: $quantity,
                total: (float) $total,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => $customer->doc_type,
                    'doc_number' => $customer->doc_number,
                    'country' => $customer->country,
                ],
                itemOverrides: ['credit_line_id' => $line->id],
            ))->assertSessionHasNoErrors();
        }

        $line->refresh();
        $this->assertSame('1.7500', $line->qty_invoiced);
        $this->assertSame('2.0000', $line->qty_pending);
        $this->assertSame('2.0000', $line->qty_reserved);
        $this->assertSame('8.2500', (string) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
        $this->assertDatabaseCount('credit_receipt_line_invoice', 2);
    }

    public function test_decimal_credit_reservation_cannot_be_invoiced_above_its_pending_quantity(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '3.7500';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: '3.7501',
            total: 158.07,
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasErrors('items');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame('3.7500', $line->fresh()->qty_pending);
    }

    public function test_decimal_credit_reservation_replay_does_not_consume_the_pending_quantity_twice(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '3.7500';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload(
            $product,
            quantity: '1.1250',
            total: 47.42,
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        );
        $payload['idempotency_key'] = 'decimal-credit-replay-'.uniqid();

        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
        $this->assertSame('1.1250', $line->fresh()->qty_invoiced);
        $this->assertSame('2.6250', $line->fresh()->qty_pending);
    }

    public function test_classic_decimal_reservation_intent_keeps_its_exact_plan_after_enabling_v2(): void
    {
        config(['credit-reservations.commercial_invoice_v2' => false]);
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'credits', 'fel_gt'],
            role: 'owner',
            allowInvoices: true,
            enableCredits: true,
        );
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '3.7500';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $calls = 0;
        $this->mockRealIntentPayload(function () use ($session, &$calls): array {
            $calls++;
            $session->update(['status' => 'closed']);
            return ($this->successfulIntentCertification('UUID-CREDIT-DECIMAL-PARTIAL'))();
        });
        $payload = $this->salePayload(
            $product,
            quantity: '1.1250',
            total: 47.42,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        );
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasErrors('document_type');

        $intent = FiscalDocumentIntent::query()->sole();
        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $intent->status);
        $this->assertSame(1, data_get($intent->operation_payload, 'credit_reservation_invoice_plan.version'));
        $this->assertDatabaseCount('credit_receipt_line_invoice', 0);

        config(['credit-reservations.commercial_invoice_v2' => true]);
        $session->update(['status' => 'open']);
        app(FiscalDocumentIntentService::class)->retryFinalization($intent);
        $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('sales', 1);
        $intent->refresh();
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertNull($allocation->commercial_contract_version);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->assertSame('1.1250', (string) $allocation->quantity);
        $this->assertSame('47.42', (string) $allocation->total_after_discount);
        $this->assertSame('1.125', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.quantity'));
        $this->assertSame('47.42', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.net'));
        $this->assertSame('2.6250', $line->fresh()->qty_pending);
        $this->assertSame('2.6250', $line->fresh()->qty_reserved);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('creditSnapshotFiscalStatuses')]
    public function test_unknown_credit_reservation_fel_intent_keeps_its_snapshot_line_exclusive(string $status): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '2.2500';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockPosFiscalStatus($status);

        $payload = $this->salePayload(
            $product,
            quantity: '1.0005',
            total: 42.17,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        );

        $initial = $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'));
        if (in_array($status, [FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE], true)) {
            $initial->assertSessionHasNoErrors()->assertSessionHas('warning');
        } else {
            $initial->assertSessionHasErrors($status === FiscalDocumentIntent::REJECTED ? 'fiscal_intent_status' : 'document_type');
        }
        $this->assertPosFiscalStatus($status, FiscalDocumentIntent::query()->sole());

        if ($status !== FiscalDocumentIntent::REJECTED) {
            $this->post(route('sales.store'), [...$payload, 'idempotency_key' => 'credit-snapshot-held-'.uniqid()])
                ->assertSessionHasErrors('items');
        }

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame('2.2500', (string) $line->fresh()->qty_pending);

        $ordinary = $this->from(route('sales.create'))->post(route('sales.store'), [
            ...$payload,
            'document_type' => 'receipt',
            'idempotency_key' => 'credit-ordinary-'.$status.'-'.uniqid(),
        ]);
        if ($status !== FiscalDocumentIntent::REJECTED) {
            $ordinary->assertSessionHasErrors('items');
            $this->assertDatabaseCount('sales', 0);
            $this->assertDatabaseCount('credit_receipt_line_invoice', 0);
            $this->assertDatabaseCount('stock_movements', 0);
            $this->assertDatabaseCount('sale_payments', 0);
            $this->assertDatabaseCount('cash_movements', 0);
            $this->assertSame('2.2500', (string) $line->fresh()->qty_pending);

            return;
        }

        $ordinary->assertSessionHasNoErrors();
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
        $this->assertSame('1.2495', (string) $line->fresh()->qty_pending);
    }

    public function test_fel_credit_invoice_keeps_multiple_reservation_discount_snapshots_separate(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $productA = $this->product($business, stock: 10, salePrice: 100);
        $productB = $this->product($business, stock: 10, salePrice: 200);
        $reservationA = $this->creditPayload($productA, 1);
        $reservationA['items'][0]['line_discount_amount'] = 10;
        $reservationA['items'][0]['line_discount_reason'] = 'Promoción A';
        $reservationA['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General A'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationA)->assertSessionHasNoErrors();
        $reservationB = $this->creditPayload($productB, 1);
        $reservationB['items'][0]['line_discount_amount'] = 20;
        $reservationB['items'][0]['line_discount_reason'] = 'Promoción B';
        $reservationB['discount'] = ['type' => 'fixed', 'value' => 15, 'reason' => 'General B'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationB)->assertSessionHasNoErrors();

        $lines = CreditReceiptLine::query()->orderBy('id')->get();
        $customer = $lines->first()->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-CREDIT-MULTIPLE'));

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $productA,
            quantity: 1,
            total: 250,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            items: [
                ['product' => $productA, 'quantity' => 1, 'credit_line_id' => $lines[0]->id],
                ['product' => $productB, 'quantity' => 1, 'credit_line_id' => $lines[1]->id],
            ],
        ))->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->sole();
        $sale = Sale::query()->sole();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->assertSame('250.00', (string) $sale->total);
        $this->assertDatabaseHas('credit_receipt_line_invoice', ['credit_receipt_line_id' => $lines[0]->id, 'sale_id' => $sale->id, 'total_after_discount' => 85]);
        $this->assertDatabaseHas('credit_receipt_line_invoice', ['credit_receipt_line_id' => $lines[1]->id, 'sale_id' => $sale->id, 'total_after_discount' => 165]);
        $this->assertSame('5.00', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.0.general_discount'));
        $this->assertSame('15.00', (string) data_get($intent->operation_payload, 'credit_reservation_invoice_plan.lines.1.general_discount'));
    }

    public function test_certified_credit_reservation_snapshot_recovers_local_finalization_once(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 58.45);
        $reservation = $this->creditPayload($product, 1);
        $reservation['discount'] = ['type' => 'fixed', 'value' => 0.45, 'reason' => 'Ajuste comercial'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $this->mockRealIntentPayload(function () use ($session): array {
            $session->update(['status' => 'closed']);

            return ($this->successfulIntentCertification('UUID-CREDIT-RECOVERY'))();
        });

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 1,
            total: 58,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasErrors('document_type');

        $intent = FiscalDocumentIntent::query()->sole();
        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $intent->status);
        $this->assertDatabaseCount('sales', 0);
        $session->update(['status' => 'open']);

        $service = app(FiscalDocumentIntentService::class);
        $service->retryFinalization($intent);
        $service->retryFinalization($intent->refresh());

        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->refresh()->status);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmedReservationCancellationCases')]
    public function test_confirmed_fel_cancellation_restores_discounted_reservation_snapshot_exactly_once(bool $requiresManualResolution): void
    {
        [$business, $user, $line, $sale, $cancellation] = $this->discountedFelCancellationFixture();
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
        $this->assertSame('58.00', (string) CreditReceiptLineInvoice::query()->sole()->total_after_discount);

        Http::fake(); // Finalization is local; it must never send another Digifact request.
        if ($requiresManualResolution) {
            $cancellation = app(FelCancellationRequestService::class)
                ->markManualResolutionRequired($cancellation, 'La finalización local requiere revisión.');
            $this->assertSame(FelCancellationRequest::MANUAL_RESOLUTION_REQUIRED, $cancellation->status);
        }
        $finalizer = app(\App\Services\Fel\FelCancellationFinalizer::class);
        $finalizer->finalize($cancellation, $user, $business->id);
        $firstReversal = CreditReceiptLineInvoice::query()->sole()->reversed_at;
        $finalizer->finalize($cancellation->refresh(), $user, $business->id);

        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertNotNull($cancellation->fresh()->finalized_at);
        $this->assertSame('cancelled', $sale->electronicDocument()->firstOrFail()->status);
        $this->assertSame('0.0000', (string) $line->fresh()->qty_invoiced);
        $this->assertSame('1.0000', (string) $line->fresh()->qty_pending);
        $this->assertSame('1.0000', (string) $line->fresh()->qty_reserved);
        $this->assertSame('58.00', (string) $line->fresh()->pending_total);
        $this->assertSame('58.00', (string) $line->receipt()->firstOrFail()->pending_total);
        $this->assertSame($firstReversal?->toDateTimeString(), CreditReceiptLineInvoice::query()->sole()->reversed_at?->toDateTimeString());
        $this->assertSame(1, StockMovement::query()->where('business_id', $business->id)->where('type', 'sale_cancel')->count());
        $this->assertSame(1, CashMovement::query()->where('business_id', $business->id)->where('type', 'sale_cash_cancel')->count());
        Http::assertNothingSent();
    }

    public static function confirmedReservationCancellationCases(): array
    {
        return [
            'confirmed' => [false],
            'manual resolution with fiscal confirmation' => [true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unconfirmedReservationCancellationStatuses')]
    public function test_unconfirmed_fel_cancellation_never_reverses_snapshot_allocations(string $status): void
    {
        [$business, $user, $line, $sale, $cancellation] = $this->discountedFelCancellationFixture($status);
        $this->assertSame($status, $cancellation->status);
        $this->assertNull($cancellation->confirmed_at);
        $this->assertNull($cancellation->response_payload);
        Http::fake();

        try {
            app(\App\Services\Fel\FelCancellationFinalizer::class)->finalize($cancellation, $user, $business->id);
            $this->fail("An unconfirmed {$status} cancellation must not reverse a reservation.");
        } catch (FelException) {
            $this->assertSame('completed', $sale->fresh()->status);
            $this->assertNull(CreditReceiptLineInvoice::query()->sole()->reversed_at);
            $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
            $this->assertSame('0.00', (string) $line->fresh()->pending_total);
            $this->assertNull($cancellation->fresh()->finalized_at);
        }

        $this->assertSame(0, StockMovement::query()->where('business_id', $business->id)->where('type', 'sale_cancel')->count());
        Http::assertNothingSent();
    }

    public static function unconfirmedReservationCancellationStatuses(): array
    {
        return [
            'pending' => [FelCancellationRequest::PENDING],
            'rejected' => [FelCancellationRequest::REJECTED],
            'unknown' => [FelCancellationRequest::UNKNOWN],
            'manual resolution without fiscal confirmation' => [FelCancellationRequest::MANUAL_RESOLUTION_REQUIRED],
        ];
    }

    public function test_confirmed_fel_cancellation_with_failed_local_finalization_remains_recoverable_without_reversal(): void
    {
        [$business, $user, $line, $sale, $cancellation] = $this->discountedFelCancellationFixture();
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $session->update(['status' => 'closed']);
        Http::fake();

        try {
            app(\App\Services\Fel\FelCancellationFinalizer::class)->finalize($cancellation, $user, $business->id);
            $this->fail('Cancellation with cash must not finalize without an open cash session.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame(FelCancellationRequest::CONFIRMED, $cancellation->fresh()->status);
            $this->assertNull($cancellation->fresh()->finalized_at);
            $this->assertNotEmpty($cancellation->fresh()->finalization_error);
            $this->assertSame('completed', $sale->fresh()->status);
            $this->assertNull(CreditReceiptLineInvoice::query()->sole()->reversed_at);
            $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
        }

        $session->update(['status' => 'open']);
        $finalizer = app(\App\Services\Fel\FelCancellationFinalizer::class);
        $finalizer->finalize($cancellation->refresh(), $user, $business->id);
        $finalizer->finalize($cancellation->refresh(), $user, $business->id);

        $this->assertNotNull(CreditReceiptLineInvoice::query()->sole()->reversed_at);
        $this->assertSame('58.00', (string) $line->fresh()->pending_total);
        $this->assertSame('1.0000', (string) $line->fresh()->qty_pending);
        $this->assertNull($cancellation->fresh()->finalization_error);
        $this->assertSame(1, StockMovement::query()->where('business_id', $business->id)->where('type', 'sale_cancel')->count());
        Http::assertNothingSent();
    }

    public function test_confirmed_fel_cancellation_restores_each_reservation_discount_independently(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $productA = $this->product($business, stock: 10, salePrice: 100);
        $productB = $this->product($business, stock: 10, salePrice: 200);
        $reservationA = $this->creditPayload($productA, 1);
        $reservationA['items'][0]['line_discount_amount'] = 10;
        $reservationA['items'][0]['line_discount_reason'] = 'Promoción A';
        $reservationA['discount'] = ['type' => 'fixed', 'value' => 5, 'reason' => 'General A'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationA)->assertSessionHasNoErrors();
        $reservationB = $this->creditPayload($productB, 1);
        $reservationB['items'][0]['line_discount_amount'] = 20;
        $reservationB['items'][0]['line_discount_reason'] = 'Promoción B';
        $reservationB['discount'] = ['type' => 'fixed', 'value' => 15, 'reason' => 'General B'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservationB)->assertSessionHasNoErrors();

        $lines = CreditReceiptLine::query()->orderBy('id')->get();
        $customer = $lines->first()->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-CREDIT-CANCEL-MULTIPLE'));
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $productA,
            quantity: 1,
            total: 250,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            items: [
                ['product' => $productA, 'quantity' => 1, 'credit_line_id' => $lines[0]->id],
                ['product' => $productB, 'quantity' => 1, 'credit_line_id' => $lines[1]->id],
            ],
        ))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $cancellation = $this->creditFelCancellation($sale, $user);
        Http::fake();
        app(\App\Services\Fel\FelCancellationFinalizer::class)->finalize($cancellation, $user, $business->id);

        $this->assertSame('85.00', (string) $lines[0]->fresh()->pending_total);
        $this->assertSame('165.00', (string) $lines[1]->fresh()->pending_total);
        $this->assertSame('1.0000', (string) $lines[0]->fresh()->qty_pending);
        $this->assertSame('1.0000', (string) $lines[1]->fresh()->qty_pending);
        $this->assertSame(2, CreditReceiptLineInvoice::query()->whereNotNull('reversed_at')->count());
        $this->assertSame(0, CreditReceiptLineInvoice::query()->whereNull('reversed_at')->count());
        Http::assertNothingSent();
    }

    public function test_cancelling_an_intermediate_fel_partial_leaves_other_invoice_unchanged_and_allows_exact_refacturation(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 25.98);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '2.2500';
        $reservation['discount'] = ['type' => 'fixed', 'value' => 0.46, 'reason' => 'Descuento de prueba'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $customerPayload = [
            'id' => $customer->id,
            'name' => $customer->name,
            'doc_type' => $customer->doc_type,
            'doc_number' => $customer->doc_number,
            'country' => $customer->country,
        ];
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $planService = app(CreditReservationInvoicePlanService::class);
        $firstPlan = $planService->prepare($business->id, $branch->id, [
            ['credit_line_id' => $line->id, 'quantity' => '1.2500'],
        ]);
        $firstNet = (string) $firstPlan['totals']['net'];
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-CREDIT-PARTIAL-CANCEL'));
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product, '1.2500', (float) $firstNet, 'invoice', $customerPayload,
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $fiscalSale = Sale::query()->sole();
        $fiscalAllocation = CreditReceiptLineInvoice::query()->where('sale_id', $fiscalSale->id)->sole();
        $remainingPlan = $planService->prepare($business->id, $branch->id, [
            ['credit_line_id' => $line->id, 'quantity' => '1.0000'],
        ]);
        $secondNet = (string) $remainingPlan['totals']['net'];
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product, '1.0000', (float) $secondNet, 'receipt', $customerPayload,
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $ordinarySale = Sale::query()->where('id', '!=', $fiscalSale->id)->sole();
        $ordinaryAllocation = CreditReceiptLineInvoice::query()->where('sale_id', $ordinarySale->id)->sole();
        $ordinaryNet = (string) $ordinaryAllocation->total_after_discount;
        $ordinaryReversal = $ordinaryAllocation->reversed_at;
        $cancellation = $this->creditFelCancellation($fiscalSale, $user);
        Http::fake();
        app(\App\Services\Fel\FelCancellationFinalizer::class)->finalize($cancellation, $user, $business->id);

        $this->assertNotNull($fiscalAllocation->fresh()->reversed_at);
        $this->assertSame($ordinaryNet, (string) $ordinaryAllocation->fresh()->total_after_discount);
        $this->assertSame($ordinaryReversal, $ordinaryAllocation->fresh()->reversed_at);
        $this->assertSame('completed', $ordinarySale->fresh()->status);
        $this->assertSame('1.2500', (string) $line->fresh()->qty_pending);
        $this->assertSame($firstNet, (string) $line->fresh()->pending_total);
        Http::assertNothingSent();

        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product, '1.2500', (float) $firstNet, 'receipt', $customerPayload,
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $replacement = CreditReceiptLineInvoice::query()
            ->where('sale_id', '!=', $fiscalSale->id)
            ->where('sale_id', '!=', $ordinarySale->id)
            ->sole();
        $this->assertSame($firstNet, (string) $replacement->total_after_discount);
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
        $this->assertSame('58.00', bcadd($ordinaryNet, (string) $replacement->total_after_discount, 2));
    }

    /** @return array{Business, User, CreditReceiptLine, Sale, FelCancellationRequest} */
    private function discountedFelCancellationFixture(string $cancellationStatus = FelCancellationRequest::CONFIRMED): array
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'cash_register', 'credits', 'discounts', 'fel_gt'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $this->setConfirmedFelBranchLocation($business);
        $product = $this->product($business, stock: 10, salePrice: 58.45);
        $reservation = $this->creditPayload($product, 1);
        $reservation['discount'] = ['type' => 'fixed', 'value' => 0.45, 'reason' => 'Ajuste comercial'];
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $customer = $line->receipt()->firstOrFail()->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-CREDIT-CANCEL'));
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: 1,
            total: 58,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        return [$business, $user, $line, $sale, $this->creditFelCancellation($sale, $user, $cancellationStatus)];
    }

    private function creditFelCancellation(Sale $sale, User $user, string $status = FelCancellationRequest::CONFIRMED): FelCancellationRequest
    {
        $document = $sale->electronicDocument()->firstOrFail();
        $confirmed = $status === FelCancellationRequest::CONFIRMED;

        return FelCancellationRequest::query()->create([
            'business_id' => $sale->business_id,
            'sale_id' => $sale->id,
            'electronic_document_id' => $document->id,
            'requested_by' => $user->id,
            'provider' => $document->provider,
            'environment' => $document->environment,
            'uuid' => $document->uuid,
            'reason' => $confirmed ? 'Corrección fiscal confirmada de prueba' : 'Corrección fiscal sin confirmar de prueba',
            'status' => $status,
            'confirmed_at' => $confirmed ? now() : null,
            'response_payload' => $confirmed ? ['Codigo' => '1', 'Autorizacion' => $document->uuid] : null,
        ]);
    }

    public function test_cancelling_a_decimal_credit_reservation_sale_restores_the_exact_pending_quantity_once(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 42.15);
        $product->update(['allow_decimal_quantity' => true]);
        $reservation = $this->creditPayload($product, 1);
        $reservation['items'][0]['quantity'] = '3.7500';
        $this->actingAs($user)->post(route('credits.receipts.store'), $reservation)->assertSessionHasNoErrors();

        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);
        $this->actingAs($user)->post(route('sales.store'), $this->salePayload(
            $product,
            quantity: '1.1250',
            total: 47.42,
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => $customer->doc_type,
                'doc_number' => $customer->doc_number,
                'country' => $customer->country,
            ],
            itemOverrides: ['credit_line_id' => $line->id],
        ))->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();
        $this->actingAs($user)->post(route('sales.cancel', $sale), [
            'idempotency_key' => 'decimal-credit-cancel-'.uniqid(),
            'reason' => 'Corrección de prueba',
        ])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame('0.0000', $line->fresh()->qty_invoiced);
        $this->assertSame('3.7500', $line->fresh()->qty_pending);
        $this->assertSame('3.7500', $line->fresh()->qty_reserved);
        $allocation = CreditReceiptLineInvoice::query()->sole();
        $this->assertNotNull($allocation->reversed_at);
        $this->assertSame('158.06', (string) $line->fresh()->pending_total);

        $this->actingAs($user)->post(route('sales.cancel', $sale), [
            'idempotency_key' => 'decimal-credit-cancel-repeat-'.uniqid(),
            'reason' => 'Reintento de prueba',
        ])->assertSessionHasErrors('reason');
        $this->assertSame('3.7500', $line->fresh()->qty_pending);
        $this->assertNotNull($allocation->fresh()->reversed_at);
    }

    public function test_credit_reservation_checkout_rejects_a_different_customer_without_side_effects(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 2))->assertRedirect();

        $line = CreditReceiptLine::query()->firstOrFail();
        $receipt = CreditReceipt::query()->findOrFail($line->credit_receipt_id);
        $otherCustomer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente no titular',
            'doc_type' => 'NIT',
            'doc_number' => '999999',
            'country' => 'GT',
        ]);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 2,
                total: 200,
                customer: [
                    'id' => $otherCustomer->id,
                    'name' => $otherCustomer->name,
                    'doc_type' => 'NIT',
                    'doc_number' => '999999',
                    'country' => 'GT',
                ],
                itemOverrides: ['credit_line_id' => $line->id],
            ))
            ->assertSessionHasErrors('customer.id');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(10.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame('2.0000', $line->refresh()->qty_pending);
        $this->assertSame($receipt->customer_id, $receipt->refresh()->customer_id);
        $this->assertSame('Cliente no titular', $otherCustomer->refresh()->name);
    }

    public function test_credit_reservation_checkout_rejects_a_changed_custom_cf_name_without_side_effects(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $line = $this->creditReservation($business, $branch, $product, 1);
        $receipt = CreditReceipt::query()->findOrFail($line->credit_receipt_id);
        $customer = $receipt->customer()->firstOrFail();
        $customer->update([
            'name' => 'CF personalizado original',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'is_final_consumer' => true,
        ]);
        $receipt->update([
            'customer_name' => 'CF personalizado original',
            'customer_doc_type' => 'CF',
            'customer_doc_number' => 'CF',
        ]);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                customer: [
                    'id' => $customer->id,
                    'name' => 'CF personalizado modificado',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
                itemOverrides: ['credit_line_id' => $line->id],
            ))
            ->assertSessionHasErrors('customer.doc_number');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame('CF personalizado original', $customer->refresh()->name);
        $this->assertSame('1.0000', $line->refresh()->qty_pending);
        $this->assertSame(10.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
    }

    public function test_credit_reservation_checkout_rejects_nit_marked_as_final_consumer(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 1))->assertRedirect();
        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => 'NIT',
                    'doc_number' => $customer->doc_number,
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
                itemOverrides: ['credit_line_id' => $line->id],
            ))
            ->assertSessionHasErrors('customer.doc_number');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame('1.0000', $line->refresh()->qty_pending);
        $this->assertFalse((bool) $customer->refresh()->is_final_consumer);
    }

    public function test_credit_reservation_checkout_rejects_a_changed_customer_country(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 1))->assertRedirect();
        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => 'NIT',
                    'doc_number' => $customer->doc_number,
                    'country' => 'AR',
                ],
                itemOverrides: ['credit_line_id' => $line->id],
            ))
            ->assertSessionHasErrors('customer.doc_number');

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame('GT', $customer->refresh()->country);
        $this->assertSame('1.0000', $line->refresh()->qty_pending);
    }

    public function test_credit_reservation_checkout_allows_its_owner_and_additional_normal_products(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $reservedProduct = $this->product($business, stock: 10, salePrice: 100);
        $normalProduct = $this->product($business, name: 'Producto normal adicional', stock: 5, salePrice: 50);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($reservedProduct, 1))->assertRedirect();
        $line = CreditReceiptLine::query()->sole();
        $customer = CreditReceipt::query()->findOrFail($line->credit_receipt_id)->customer()->firstOrFail();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $reservedProduct,
                quantity: 1,
                total: 150,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => $customer->doc_type,
                    'doc_number' => $customer->doc_number,
                    'country' => $customer->country,
                ],
                items: [
                    ['product' => $reservedProduct, 'quantity' => 1, 'credit_line_id' => $line->id],
                    ['product' => $normalProduct, 'quantity' => 1],
                ],
            ))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sales', 1);
        $this->assertSame('0.0000', $line->refresh()->qty_pending);
        $this->assertSame(9.0, (float) ProductBranchStock::query()->where('product_id', $reservedProduct->id)->value('stock'));
        $this->assertSame(4.0, (float) ProductBranchStock::query()->where('product_id', $normalProduct->id)->value('stock'));
    }

    public function test_credit_reservation_checkout_allows_one_consistent_historical_identity_for_an_unverified_owner(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $line = $this->creditReservation($business, $branch, $product, 2);
        $receipt = $line->receipt()->firstOrFail();
        $customer = $receipt->customer()->firstOrFail();
        $customer->update(['name' => 'Cliente histórico', 'doc_number' => '12345678']);
        $receipt->update(['customer_name' => $customer->name, 'customer_doc_number' => $customer->doc_number]);
        $this->assertNull($customer->fresh()->tax_lookup_verified_at);
        $this->assertFalse((bool) $customer->fresh()->name_locked);
        $this->verifiedNitLookup($business, $customer->name, '12345678');
        Http::preventStrayRequests();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 2,
                total: 200,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => 'NIT',
                    'doc_number' => '12345678',
                    'country' => 'GT',
                ],
                itemOverrides: ['credit_line_id' => $line->id],
            ))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->sole();

        $this->assertSame($customer->id, $sale->customer_id);
        $this->assertSame('NIT', $sale->customer_doc_type);
        $this->assertSame('12345678', $sale->customer_doc_number);
        $this->assertSame('0.0000', $line->refresh()->qty_pending);
        $this->assertNotNull($customer->refresh()->tax_lookup_verified_at);
        $this->assertTrue((bool) $customer->name_locked);
    }

    public function test_credit_reservation_checkout_rejects_ambiguous_historical_identities_without_side_effects(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $line = $this->creditReservation($business, $branch, $product, 1);
        $receipt = $line->receipt()->firstOrFail();
        $customer = $receipt->customer()->firstOrFail();
        $customer->update(['name' => 'Cliente histórico', 'doc_number' => '12345678']);
        $receipt->update(['customer_name' => $customer->name, 'customer_doc_number' => $customer->doc_number]);
        $this->assertNull($customer->fresh()->tax_lookup_verified_at);
        $this->assertFalse((bool) $customer->fresh()->name_locked);
        $otherReceipt = $receipt->replicate();
        $otherReceipt->fill(['receipt_number' => 2, 'customer_doc_number' => '87654321'])->save();
        $otherLine = $line->replicate();
        $otherLine->fill(['credit_receipt_id' => $otherReceipt->id])->save();
        $lines = collect([$line, $otherLine]);
        Http::preventStrayRequests();
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 2,
                total: 200,
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => 'NIT',
                    'doc_number' => '12345678',
                    'country' => 'GT',
                ],
                items: [
                    ['product' => $product, 'quantity' => 1, 'unit_price' => 100, 'credit_line_id' => $lines->first()->id],
                    ['product' => $product, 'quantity' => 1, 'unit_price' => 100, 'credit_line_id' => $lines->last()->id],
                ],
            ))
            ->assertSessionHasErrors('customer.doc_number');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertSame(10.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame('1.0000', $lines->first()->refresh()->qty_pending);
        $this->assertSame('1.0000', $lines->last()->refresh()->qty_pending);
    }

    public function test_credit_permissions_are_enforced(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], role: 'stock_manager', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 1))
            ->assertForbidden();

        [$otherBusiness, $owner] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', enableCredits: true);
        $otherProduct = $this->product($otherBusiness, stock: 10, salePrice: 100);
        $this->actingAs($owner)
            ->post(route('credits.receipts.store'), $this->creditPayload($otherProduct, 1))
            ->assertRedirect();

        $line = CreditReceiptLine::query()->where('business_id', $otherBusiness->id)->firstOrFail();
        $owner->roles()->detach();
        Permissions::assignRole($owner->refresh(), 'cashier');

        $this->actingAs($owner)
            ->post(route('credits.invoice-selection'), ['line_ids' => [$line->id]])
            ->assertForbidden();
    }

    public function test_credit_transfer_to_existing_nit_does_not_call_digifact(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 1))->assertRedirect();
        $from = Customer::query()->where('business_id', $business->id)->where('doc_number', '57289085')->firstOrFail();
        $to = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente existente',
            'doc_type' => 'NIT',
            'doc_number' => '999999',
            'country' => 'GT',
        ]);

        Http::fake();

        $this->actingAs($user)
            ->post(route('credits.customers.transfer', $from), [
                'idempotency_key' => 'test-credit-transfer-existing',
                'to_customer_doc_number' => '999-999',
                'reason' => 'Cambio de NIT',
            ])
            ->assertRedirect(route('credits.customers.show', $to));

        Http::assertNothingSent();
        $this->assertDatabaseHas('credit_receipts', [
            'business_id' => $business->id,
            'customer_id' => $to->id,
            'customer_name' => 'Cliente existente',
        ]);
        $this->assertSame('existing', CreditCustomerTransfer::query()->firstOrFail()->metadata['target_customer_source']);
    }

    public function test_credit_transfer_to_new_valid_nit_uses_digifact_and_creates_customer(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'fel_gt'], role: 'owner', enableCredits: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 1))->assertRedirect();
        $from = Customer::query()->where('business_id', $business->id)->where('doc_number', '57289085')->firstOrFail();

        Http::fake([
            '*login/get_token' => Http::response(['Token' => 'test-token'], 200),
            '*Shared*' => Http::response([
                'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]],
                'RESPONSE' => [[
                    'NIT' => '1234567',
                    'NOMBRE' => 'CLIENTE DIGIFACT',
                    'Direccion' => 'ZONA 1',
                    'DEPARTAMENTO' => 'GUATEMALA',
                    'MUNICIPIO' => 'GUATEMALA',
                ]],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post(route('credits.customers.transfer', $from), [
                'idempotency_key' => 'test-credit-transfer-digifact',
                'to_customer_doc_number' => '1234567',
                'reason' => 'Cambio validado',
            ])
            ->assertRedirect();

        $to = Customer::query()->where('business_id', $business->id)->where('doc_number', '1234567')->firstOrFail();
        $this->assertSame('CLIENTE DIGIFACT', $to->name);
        $this->assertSame('ZONA 1', $to->address);
        $this->assertSame('GUATEMALA', $to->department);
        $this->assertSame('GUATEMALA', $to->municipality);
        $this->assertDatabaseHas('credit_receipts', ['customer_id' => $to->id]);
        $this->assertSame('digifact_created', CreditCustomerTransfer::query()->firstOrFail()->metadata['target_customer_source']);
    }

    public function test_credit_transfer_blocks_cf_and_unresolved_nit_with_readable_error(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'fel_gt'], role: 'owner', enableCredits: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 1))->assertRedirect();
        $from = Customer::query()->where('business_id', $business->id)->where('doc_number', '57289085')->firstOrFail();

        $this->actingAs($user)
            ->from(route('credits.customers.show', $from))
            ->post(route('credits.customers.transfer', $from), [
                'idempotency_key' => 'test-credit-transfer-cf',
                'to_customer_doc_number' => 'CF',
                'reason' => 'No permitido',
            ])
            ->assertSessionHasErrors('to_customer_doc_number');

        Http::fake([
            '*login/get_token' => Http::response(['Token' => 'test-token'], 200),
            '*Shared*' => Http::response(['REQUEST_DATA' => [['Codigo' => 0, 'Mensaje' => 'No encontrado']], 'RESPONSE' => []], 200),
        ]);

        $this->actingAs($user)
            ->from(route('credits.customers.show', $from))
            ->post(route('credits.customers.transfer', $from), [
                'idempotency_key' => 'test-credit-transfer-unresolved',
                'to_customer_doc_number' => '1111111',
                'reason' => 'No encontrado',
            ])
            ->assertSessionHasErrors(['to_customer_doc_number' => 'No se pudo validar el NIT. Verifica el número e inténtalo nuevamente.']);
    }

    public function test_user_without_credit_transfer_permission_gets_403(): void
    {
        [$business, $owner] = $this->tenant(modules: ['pos', 'credits'], role: 'owner', enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($owner)->post(route('credits.receipts.store'), $this->creditPayload($product, 1))->assertRedirect();
        $from = Customer::query()->where('business_id', $business->id)->where('doc_number', '57289085')->firstOrFail();

        $owner->roles()->detach();
        Permissions::assignRole($owner->refresh(), 'cashier');

        $this->actingAs($owner)
            ->post(route('credits.customers.transfer', $from), [
                'idempotency_key' => 'test-credit-transfer-forbidden',
                'to_customer_doc_number' => '999999',
                'reason' => 'Sin permiso',
            ])
            ->assertForbidden();
    }

    public function test_fel_payload_uses_default_branch_establishment_when_branches_are_disabled(): void
    {
        [$business] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $settings = $this->felSettings($business);
        BranchInventory::defaultBranchForBusiness($business)->update([
            'fel_establishment_code' => '10',
            'fel_establishment_name' => 'Sucursal Principal FEL',
            'fel_address' => '1 avenida 1-01',
            'fel_postal_code' => GuatemalaPostalCodes::forLocation('Huehuetenango', 'Huehuetenango'),
            'fel_municipality' => 'Huehuetenango',
            'fel_department' => 'Huehuetenango',
            'fel_country' => 'GT',
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload(
            $this->invoiceSale($business),
            $settings->refresh(),
        );

        $this->assertSame('Razón Social de Prueba, S.A.', $payload['Seller']['Name']);
        $this->assertSame('10', $payload['Seller']['BranchInfo']['Code']);
        $this->assertSame('Sucursal Principal FEL', $payload['Seller']['BranchInfo']['Name']);
        $this->assertSame('1 avenida 1-01', $payload['Seller']['BranchInfo']['AddressInfo']['Address']);
    }

    public function test_fel_payload_uses_active_sale_branch_establishment_when_branches_are_enabled(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt', 'branches'], role: 'admin', allowInvoices: true);
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $settings = $this->felSettings($business);

        BranchInventory::defaultBranchForBusiness($business)->update([
            'fel_establishment_code' => '1',
            'fel_establishment_name' => 'Establecimiento A',
            'fel_address' => 'Direccion A',
            'fel_postal_code' => '01001',
            'fel_municipality' => 'Guatemala',
            'fel_department' => 'Guatemala',
            'fel_country' => 'GT',
        ]);
        $branchB = Branch::create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
            'fel_establishment_code' => '2',
            'fel_establishment_name' => 'Establecimiento B',
            'fel_address' => 'Direccion B',
            'fel_postal_code' => '02002',
            'fel_municipality' => 'Mixco',
            'fel_department' => 'Guatemala',
            'fel_country' => 'GT',
        ]);

        $user->forceFill(['current_branch_id' => $branchB->id])->save();
        $this->actingAs($user);
        $payload = app(DigifactNucJsonBuilder::class)
            ->buildInvoicePayload($this->invoiceSale($business, $branchB), $settings->refresh());

        $this->assertSame('Razón Social de Prueba, S.A.', $payload['Seller']['Name']);
        $this->assertSame('2', $payload['Seller']['BranchInfo']['Code']);
        $this->assertSame('Establecimiento B', $payload['Seller']['BranchInfo']['Name']);
        $this->assertSame('Direccion B', $payload['Seller']['BranchInfo']['AddressInfo']['Address']);
    }

    public function test_fel_buyer_payload_marks_only_cui_tax_ids_with_tax_id_type(): void
    {
        [$business] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $settings = $this->felSettings($business);
        $sale = $this->invoiceSale($business, $this->setConfirmedFelBranchLocation($business));
        $builder = app(DigifactNucJsonBuilder::class);

        $sale->update([
            'customer_department' => 'Huehuetenango',
            'customer_municipality' => 'Huehuetenango',
            'customer_doc_type' => 'CUI',
            'customer_doc_number' => '2249256361307',
            'customer_name' => 'Emanuel Alejandro López López',
        ]);
        $cuiBuyer = $builder->buildInvoicePayload($sale->refresh(), $settings->refresh())['Buyer'];

        $this->assertSame('2249256361307', $cuiBuyer['TaxID']);
        $this->assertSame('CUI', $cuiBuyer['TaxIDType']);

        $sale->update(['customer_doc_type' => 'NIT', 'customer_doc_number' => '57289085']);
        $nitBuyer = $builder->buildInvoicePayload($sale->refresh(), $settings->refresh())['Buyer'];

        $this->assertSame('57289085', $nitBuyer['TaxID']);
        $this->assertArrayNotHasKey('TaxIDType', $nitBuyer);

        $sale->update(['customer_doc_type' => 'CF', 'customer_doc_number' => 'CF']);
        $cfBuyer = $builder->buildInvoicePayload($sale->refresh(), $settings->refresh())['Buyer'];

        $this->assertSame('CF', $cfBuyer['TaxID']);
        $this->assertArrayNotHasKey('TaxIDType', $cfBuyer);
    }

    public function test_fel_buyer_location_uses_a_valid_branch_pair_when_customer_location_is_invalid(): void
    {
        [$business] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $settings = $this->felSettings($business);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'fel_department' => 'El Quiche',
            'fel_municipality' => 'Chichicastenango',
            'fel_postal_code' => '14006',
        ]);
        $sale = $this->invoiceSale($business, $branch);
        $sale->update([
            'customer_address' => null,
            'customer_department' => 'Departamento inválido',
            'customer_municipality' => 'Municipio inválido',
        ]);

        $buyer = app(DigifactNucJsonBuilder::class)
            ->buildInvoicePayload($sale->refresh(), $settings->refresh())['Buyer']['AddressInfo'];

        $this->assertSame('Ciudad', $buyer['Address']);
        $this->assertSame('14006', $buyer['City']);
        $this->assertSame('Chichicastenango', $buyer['District']);
        $this->assertSame('El Quiche', $buyer['State']);
    }

    public function test_fel_invoice_rejects_an_unknown_buyer_postal_code_before_certification(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'fel_department' => 'Departamento fiscal no válido',
            'fel_municipality' => 'Municipio fiscal no válido',
        ]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $certificationCalls = 0;
        $this->mockRealIntentPayload(function () use (&$certificationCalls): array {
            $certificationCalls++;

            return [
                'request_payload' => [],
                'response_payload' => ['RESPONSE' => [['UUID' => 'UUID-INVALID-POSTAL', 'Serie' => 'A', 'Numero' => '1']]],
                'identifiers' => ['uuid' => 'UUID-INVALID-POSTAL', 'series' => 'A', 'number' => '1', 'certification_date' => now()],
                'issued_at' => now(),
            ];
        });

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'name' => 'Consumidor Final sin ubicación verificable',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
            ))
            ->assertSessionHasErrors([
                'document_type' => 'No se pudo determinar un código postal de Guatemala para el receptor. Configura un departamento y municipio con código postal confirmado en el cliente o la sucursal FEL.',
            ]);

        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(0, $certificationCalls);
    }

    public function test_post_invoice_preserves_custom_cf_and_uses_its_el_quiche_location(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        BranchInventory::defaultBranchForBusiness($business)->update([
            'fel_department' => 'Guatemala',
            'fel_municipality' => 'Mixco',
            'fel_postal_code' => '01057',
        ]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente CF personalizado',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'is_final_consumer' => true,
            'address' => '5a avenida 10-25',
            'department' => 'El Quiche',
            'municipality' => 'Chichicastenango',
        ]);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-CF-CUSTOM'));
        $payload = $this->salePayload(
            $product,
            quantity: 1,
            total: 100,
            documentType: 'invoice',
            customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'country' => 'GT',
                'consumidor_final' => true,
                'address' => $customer->address,
                'department' => 'El Quiche',
                'municipality' => 'Chichicastenango',
            ],
        );

        $this->actingAs($user)
            ->post(route('sales.store'), $payload)
            ->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $buyer = $intent->fiscal_payload['Buyer'];

        $this->assertSame('CF', $buyer['TaxID']);
        $this->assertSame('14006', $buyer['AddressInfo']['City']);
        $this->assertSame('El Quiche', $buyer['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $buyer['AddressInfo']['District']);
        $this->assertSame('El Quiche', $customer->fresh()->department);
        $this->assertSame('Chichicastenango', $customer->fresh()->municipality);
        $this->assertSame(1, Sale::query()->where('business_id', $business->id)->count());

        $this->actingAs($user)
            ->post(route('sales.store'), $payload)
            ->assertSessionHasNoErrors();

        $this->assertSame(1, FiscalDocumentIntent::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, Sale::query()->where('business_id', $business->id)->count());
    }

    public function test_custom_cf_invoice_at_or_above_2500_is_blocked_before_creating_an_intent(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 2500);
        $this->openCashRegister($business, $user);
        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('buildIntentPayload')->never();
        $digifact->shouldReceive('certifyIntent')->never();
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 2500,
                documentType: 'invoice',
                customer: [
                    'name' => 'Cliente CF personalizado',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                    'address' => '5a avenida 10-25',
                ],
            ))
            ->assertSessionHasErrors('document_type');

        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_post_invoice_uses_valid_fel_branch_location_when_verified_nit_location_is_invalid(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $this->felSettings($business);
        BranchInventory::defaultBranchForBusiness($business)->update([
            'fel_department' => 'El Quiche',
            'fel_municipality' => 'Chichicastenango',
            'fel_postal_code' => '14006',
        ]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente NIT validado',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
            'department' => 'Departamento inválido',
            'municipality' => 'Municipio inválido',
        ]);
        $this->verifiedNitLookup($business, $customer->name);
        $this->mockRealIntentPayload($this->successfulIntentCertification('UUID-NIT-BRANCH-FALLBACK'));

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => 'NIT',
                    'doc_number' => '57289085',
                    'country' => 'GT',
                    'department' => 'Departamento inválido',
                    'municipality' => 'Municipio inválido',
                ],
            ))
            ->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $buyer = $intent->fiscal_payload['Buyer']['AddressInfo'];

        $this->assertSame('14006', $buyer['City']);
        $this->assertSame('El Quiche', $buyer['State']);
        $this->assertSame('Chichicastenango', $buyer['District']);
        $this->assertSame('Departamento inválido', $customer->fresh()->department);
        $this->assertSame('Municipio inválido', $customer->fresh()->municipality);
    }

    public function test_fel_certification_is_blocked_when_branch_establishment_data_is_missing(): void
    {
        [$business] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $settings = $this->felSettings($business);
        $settings->update([
            'establishment_code' => null,
            'establishment_name' => null,
            'establishment_address' => null,
            'establishment_postal_code' => null,
            'establishment_municipality' => null,
            'establishment_department' => null,
            'establishment_country' => 'GT',
        ]);
        BranchInventory::defaultBranchForBusiness($business)->update([
            'fel_establishment_code' => null,
            'fel_establishment_name' => null,
            'fel_address' => null,
        ]);

        $this->expectException(FelException::class);
        $this->expectExceptionMessage('Faltan datos del establecimiento FEL. Configura código, nombre y dirección del establecimiento.');

        app(DigifactNucJsonBuilder::class)->buildInvoicePayload($this->invoiceSale($business), $settings->refresh());
    }

    public function test_fel_phrase_renderer_maps_visible_phrases_and_skips_unmapped(): void
    {
        $phrases = FelPhraseRenderer::visiblePhrases([
            ['phrase_type' => '1', 'scenario_code' => '1'],
            ['phrase_type' => '1', 'scenario_code' => '2'],
            ['phrase_type' => '1', 'scenario_code' => '3', 'resolution_number' => 'SAT-123', 'resolution_date' => '2026-05-31'],
            ['phrase_type' => '2', 'scenario_code' => '1'],
            ['phrase_type' => '3', 'scenario_code' => '1'],
            ['phrase_type' => '99', 'scenario_code' => '99'],
        ]);

        $this->assertSame([
            'SUJETO A PAGOS TRIMESTRALES',
            'SUJETO A RETENCIÓN DEFINITIVA',
            'SUJETO A PAGO DIRECTO (SAT-123 - 31/05/2026)',
            'AGENTE DE RETENCIÓN DEL IVA',
            'NO GENERA DERECHO A CRÉDITO FISCAL',
        ], $phrases);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_real_credit_sale_creates_receivable_and_deducts_stock_without_cash_movement(bool $json): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente crédito real');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 2, total: 200, customer: [
            'name' => 'Cliente crédito real',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'address' => 'Ciudad',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];

        $this->actingAs($user);
        if ($json) {
            config(['pos.json_checkout' => true]);
            $payload['branch_id'] = BranchInventory::defaultBranchForBusiness($business)->id;
            $payload['items'][0]['unit_price'] = 100;
            $payload['checkout_context'] = ['business_id' => $business->id, 'user_id' => $user->id];
            $payload['checkout_expected_total'] = '200.00';
            $headers = ['X-POS-Checkout' => '1', 'X-POS-Checkout-Sealed' => '1'];
            $this->postJson(route('sales.checkout.prepare'), $payload, $headers)->assertNoContent();
            $this->postJson(route('sales.store'), $payload, $headers)->assertOk()->assertJsonPath('status', 'finalized');
            $this->postJson(route('sales.store'), $payload, $headers)->assertOk()->assertJsonPath('replayed', true);
            $this->assertDatabaseCount('customer_account_movements', 1);
        } else {
            $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        }

        $sale = Sale::query()->latest('id')->firstOrFail();
        $this->assertTrue($sale->is_credit_sale);
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertSame('200.00', $sale->credit_balance);
        $this->assertSame(8.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertDatabaseHas('customer_credit_accounts', ['business_id' => $business->id, 'customer_id' => $sale->customer_id, 'current_balance' => 200]);
        $this->assertDatabaseHas('customer_account_movements', ['sale_id' => $sale->id, 'type' => 'charge', 'direction' => 'debit', 'amount' => 200]);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_credit_sale_rejects_blocked_customer_and_credit_limit(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Cliente limitado',
            'doc_type' => 'NIT',
            'doc_number' => '1234567',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);
        CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'credit_limit' => 50, 'current_balance' => 0]);
        $payload = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'id' => $customer->id, 'name' => $customer->name, 'doc_type' => 'NIT', 'doc_number' => $customer->doc_number,
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];

        $this->actingAs($user)->post(route('sales.store'), $payload)
            ->assertSessionHasErrors('payment_condition');
        $this->assertDatabaseCount('sales', 0);

        $customer->creditAccount()->update(['credit_limit' => null, 'is_blocked' => true]);
        $this->actingAs($user)->post(route('sales.store'), $payload)
            ->assertSessionHasErrors('payment_condition');
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_non_cash_credit_payment_reduces_balance_and_allocates_oldest_sale(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente abono');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 2, total: 200, customer: [
            'name' => 'Cliente abono',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];
        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()->latest('id')->firstOrFail();

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-partial',
            'customer_id' => $sale->customer_id,
            'amount' => 75,
            'payment_method' => 'bank_transfer',
            'reference' => 'TRX-1',
        ])->assertSessionHasNoErrors();

        $this->assertSame('125.00', $sale->refresh()->credit_balance);
        $this->assertSame('partial', $sale->payment_status);
        $this->assertSame('125.00', $sale->customer->creditAccount->current_balance);
        $payment = CustomerCreditPayment::query()->firstOrFail();
        $this->assertDatabaseHas('customer_credit_payment_allocations', ['payment_id' => $payment->id, 'sale_id' => $sale->id, 'amount' => 75]);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_cash_credit_payment_requires_open_register_and_cancellation_reverses_it(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'cash_register'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente efectivo');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'name' => 'Cliente efectivo',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];
        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()->latest('id')->firstOrFail();

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-cash-missing',
            'customer_id' => $sale->customer_id, 'amount' => 100, 'payment_method' => 'cash',
        ])->assertSessionHasErrors('cash_register');

        $this->openCashRegister($business, $user);
        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-cash-open',
            'customer_id' => $sale->customer_id, 'amount' => 100, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();
        $payment = CustomerCreditPayment::query()->firstOrFail();
        $this->assertDatabaseHas('cash_movements', ['type' => 'credit_payment_cash', 'amount' => 100]);
        $this->assertSame('0.00', $sale->customer->creditAccount->fresh()->current_balance);

        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_PAYMENTS_CANCEL]);
        $this->actingAs($user)->post(route('credits.payments.cancel', $payment), [
            'idempotency_key' => 'test-credit-payment-cancel-cash',
        ])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $payment->refresh()->status);
        $this->assertSame('100.00', $sale->customer->creditAccount->fresh()->current_balance);
        $this->assertSame('unpaid', $sale->refresh()->payment_status);
        $this->assertDatabaseHas('cash_movements', ['type' => 'credit_payment_cash_cancel', 'amount' => -100]);
    }

    public function test_credit_reservation_does_not_create_receivable_charge(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);

        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 2))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('customer_credit_accounts', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_credit_invoice_ambiguous_fel_failure_keeps_an_unfinalized_intent_without_sale_effects(): void
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'credits', 'fel_gt'],
            allowInvoices: true,
            enableCredits: true,
        );
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Cliente FEL credito',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'address' => 'Ciudad',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);

        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('buildIntentPayload')->once()->andReturn(['Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')]]);
        $digifact->shouldReceive('certifyIntent')->once()->andThrow(new FelException('Digifact rechazo la factura.'));
        $this->app->instance(DigifactInvoiceService::class, $digifact);

        $payload = $this->salePayload($product, quantity: 2, total: 200, documentType: 'invoice', customer: [
            'id' => $customer->id,
            'name' => 'Cliente FEL credito',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'address' => 'Ciudad',
            'name_locked' => true,
            'tax_lookup_verified_at' => now()->toDateTimeString(),
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_items', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertDatabaseHas('fiscal_document_intents', [
            'business_id' => $business->id,
            'status' => 'unknown',
            'operation_type' => 'sale',
        ]);
        $this->assertSame(10.0, (float) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
    }

    public function test_user_without_credit_sales_permission_cannot_create_credit_sale(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $user->roles()->detach();
        Permissions::assignDirectPermissions($user, [Permissions::POS_SELL]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'name' => 'Cliente sin permiso',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];

        $this->actingAs($user)->post(route('sales.store'), $payload)->assertForbidden();
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_user_without_credit_payment_permission_cannot_record_payment(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], enableCredits: true);
        $user->roles()->detach();
        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_VIEW]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente pago', 'doc_type' => 'NIT', 'doc_number' => '57289085']);
        CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'current_balance' => 100]);

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-forbidden',
            'customer_id' => $customer->id,
            'amount' => 25,
            'payment_method' => 'bank_transfer',
        ])->assertForbidden();
    }

    public function test_credit_sale_requires_nit_customer_and_rejects_cf(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $product = $this->product($business, stock: 10, salePrice: 100);

        $missingCustomer = $this->salePayload($product, quantity: 1, total: 100);
        $missingCustomer['payment_condition'] = 'credit';
        $missingCustomer['payments'] = [];

        $this->actingAs($user)
            ->post(route('sales.store'), $missingCustomer)
            ->assertSessionHasErrors(['customer.id' => 'Para una venta al crédito debes identificar un cliente distinto de Consumidor Final.']);
        $this->assertDatabaseCount('sales', 0);

        $cfCustomer = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'consumidor_final' => true,
        ]);
        $cfCustomer['payment_condition'] = 'credit';
        $cfCustomer['payments'] = [];

        $this->actingAs($user)
            ->post(route('sales.store'), $cfCustomer)
            ->assertSessionHasErrors(['customer.id' => 'Para una venta al crédito debes identificar un cliente distinto de Consumidor Final.']);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_statement_is_business_scoped(): void
    {
        [, $user] = $this->tenant(modules: ['credits'], enableCredits: true);
        [$otherBusiness] = $this->tenant(modules: ['credits'], enableCredits: true);
        $otherCustomer = Customer::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Otro tenant',
            'doc_type' => 'NIT',
            'doc_number' => '9999999',
        ]);

        $this->actingAs($user)
            ->get(route('credits.accounts.statement', $otherCustomer))
            ->assertForbidden();
    }

    public function test_statement_movements_are_branch_scoped(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits', 'branches'], role: 'owner', enableCredits: true);
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $branchA = BranchInventory::defaultBranchForBusiness($business);
        $branchB = Branch::create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);
        $user->forceFill(['current_branch_id' => $branchA->id])->save();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente sucursal', 'doc_type' => 'NIT', 'doc_number' => '57289085']);
        $account = CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'current_balance' => 200]);

        CustomerAccountMovement::create([
            'business_id' => $business->id,
            'branch_id' => $branchA->id,
            'customer_id' => $customer->id,
            'customer_credit_account_id' => $account->id,
            'type' => 'charge',
            'direction' => 'debit',
            'description' => 'Movimiento A',
            'amount' => 100,
            'balance_after' => 100,
            'created_by' => $user->id,
        ]);
        CustomerAccountMovement::create([
            'business_id' => $business->id,
            'branch_id' => $branchB->id,
            'customer_id' => $customer->id,
            'customer_credit_account_id' => $account->id,
            'type' => 'charge',
            'direction' => 'debit',
            'description' => 'Movimiento B',
            'amount' => 100,
            'balance_after' => 200,
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('credits.accounts.statement', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Credits/Statement')
                ->has('movements.data', 1)
                ->where('movements.data.0.description', 'Movimiento A')
            );
    }

    public function test_credit_payment_print_route_works(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente recibo');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'name' => 'Cliente recibo',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];
        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()->firstOrFail();

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-print',
            'customer_id' => $sale->customer_id,
            'amount' => 25,
            'payment_method' => 'bank_transfer',
        ])->assertSessionHasNoErrors();
        $payment = CustomerCreditPayment::query()->firstOrFail();

        $this->actingAs($user)
            ->get(route('credits.payments.print', $payment))
            ->assertOk()
            ->assertSee('RECIBO DE ABONO')
            ->assertSee('AB-');
    }

    public function test_credit_payment_print_route_requires_print_or_payment_view_permission(): void
    {
        [, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $payment = $this->creditPaymentForPrint($user);

        $user->roles()->detach();
        $user->directPermissions()->sync([]);

        $this->actingAs($user)
            ->get(route('credits.payments.print', $payment))
            ->assertForbidden();
    }

    public function test_credit_payment_print_route_allows_print_or_payment_view_permission(): void
    {
        [, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $payment = $this->creditPaymentForPrint($user);

        $user->roles()->detach();
        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_PRINT]);

        $this->actingAs($user)
            ->get(route('credits.payments.print', $payment))
            ->assertOk()
            ->assertSee('RECIBO DE ABONO');

        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_PAYMENTS_VIEW]);

        $this->actingAs($user)
            ->get(route('credits.payments.print', $payment))
            ->assertOk()
            ->assertSee('RECIBO DE ABONO');
    }

    public function test_credit_payment_allocates_oldest_unpaid_sales_first(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente FIFO');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $customerData = ['name' => 'Cliente FIFO', 'doc_type' => 'NIT', 'doc_number' => '57289085'];

        $first = $this->salePayload($product, quantity: 1, total: 100, customer: $customerData);
        $first['payment_condition'] = 'credit';
        $first['payments'] = [];
        $this->actingAs($user)->post(route('sales.store'), $first)->assertSessionHasNoErrors();
        $firstSale = Sale::query()->latest('id')->firstOrFail();

        $second = $this->salePayload($product, quantity: 2, total: 200, customer: ['id' => $firstSale->customer_id, ...$customerData]);
        $second['payment_condition'] = 'credit';
        $second['payments'] = [];
        $this->actingAs($user)->post(route('sales.store'), $second)->assertSessionHasNoErrors();
        $secondSale = Sale::query()->latest('id')->firstOrFail();

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-fifo',
            'customer_id' => $firstSale->customer_id,
            'amount' => 150,
            'payment_method' => 'bank_transfer',
        ])->assertSessionHasNoErrors();
        $payment = CustomerCreditPayment::query()->firstOrFail();

        $this->assertSame('paid', $firstSale->refresh()->payment_status);
        $this->assertSame('0.00', $firstSale->credit_balance);
        $this->assertSame('partial', $secondSale->refresh()->payment_status);
        $this->assertSame('150.00', $secondSale->credit_balance);
        $this->assertDatabaseHas('customer_credit_payment_allocations', [
            'payment_id' => $payment->id,
            'sale_id' => $firstSale->id,
            'amount' => 100,
        ]);
        $this->assertDatabaseHas('customer_credit_payment_allocations', [
            'payment_id' => $payment->id,
            'sale_id' => $secondSale->id,
            'amount' => 50,
        ]);
    }

    public function test_credit_sale_with_payments_cannot_be_cancelled(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente anular');
        Permissions::assignDirectPermissions($user, [Permissions::SALES_CANCEL]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'name' => 'Cliente anular',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];
        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()->firstOrFail();

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-credit-payment-before-cancel-sale',
            'customer_id' => $sale->customer_id,
            'amount' => 10,
            'payment_method' => 'bank_transfer',
        ])->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->post(route('sales.cancel', $sale), ['idempotency_key' => 'test-sale-cancel-credit-paid', 'reason' => 'Error de prueba'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertSame('90.00', $sale->credit_balance);
    }

    public function test_credit_reservation_invoiced_as_credit_sale_creates_receivable_charge(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente crédito');
        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_INVOICE]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 2))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->firstOrFail();

        $payload = $this->salePayload($product, quantity: 2, total: 200, customer: $line->receipt()->firstOrFail()->customer()->firstOrFail()->only(['id', 'name', 'doc_type', 'doc_number', 'country']), itemOverrides: ['credit_line_id' => $line->id]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];

        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()->firstOrFail();

        $this->assertTrue($sale->is_credit_sale);
        $this->assertDatabaseHas('customer_account_movements', ['sale_id' => $sale->id, 'type' => 'charge', 'amount' => 200]);
        $this->assertSame('0.0000', $line->fresh()->qty_pending);
    }

    public function test_credit_reservation_invoiced_as_paid_sale_does_not_create_receivable_charge(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'credits', 'cash_register'], enableCredits: true);
        $this->verifiedNitLookup($business, 'Cliente crédito');
        Permissions::assignDirectPermissions($user, [Permissions::CREDITS_INVOICE]);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->actingAs($user)->post(route('credits.receipts.store'), $this->creditPayload($product, 2))->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->firstOrFail();
        $this->openCashRegister($business, $user);

        $payload = $this->salePayload($product, quantity: 2, total: 200, customer: $line->receipt()->firstOrFail()->customer()->firstOrFail()->only(['id', 'name', 'doc_type', 'doc_number', 'country']), itemOverrides: ['credit_line_id' => $line->id]);

        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $sale = Sale::query()->firstOrFail();
        $this->assertFalse($sale->is_credit_sale);
        $this->assertDatabaseMissing('customer_account_movements', ['sale_id' => $sale->id, 'type' => 'charge']);
        $this->assertSame('0.0000', $line->fresh()->qty_pending);
    }

    public function test_fel_reconciliation_found_without_local_sale_requires_manual_review(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $this->felSettings($business);
        $request = FelReconciliationRequest::create([
            'business_id' => $business->id,
            'internal_reference' => 'BLUNK-'.$business->id.'-999',
            'issued_date' => now(),
            'provider' => 'digifact',
            'environment' => 'test',
            'status' => 'pending',
        ]);

        $service = Mockery::mock(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class);
        $service->shouldReceive('findByInternalReference')->once()->andReturn([
            'found' => true,
            'authNumber' => 'UUID-FOUND',
            'serial' => '123',
            'batch' => 'A',
            'raw' => ['Autorizacion' => 'UUID-FOUND'],
        ]);
        $this->app->instance(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class, $service);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.reconciliations.check', $request))
            ->assertSessionHasErrors('reconciliation');

        $this->assertSame('found', $request->refresh()->status);
        $this->assertStringContainsString('venta local legacy', $request->last_error);
    }

    public function test_tenant_fel_reconciliation_route_is_removed_and_incidents_are_super_admin_only(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user);
        $this->assertFalse(Route::has('fel.reconciliation.check'));

        $this->actingAs($user)
            ->get(route('super-admin.fel-incidents.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('super-admin.fel-incidents.intents.reconcile', $intent))
            ->assertForbidden();
    }

    public function test_super_admin_reconciliation_keeps_the_selected_unknown_intent_when_digifact_is_unavailable(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user);
        $otherIntent = $this->unknownFiscalIntent($business, $user);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')
            ->once()
            ->withArgs(fn (Business $actualBusiness, string $reference, mixed $issuedAt): bool =>
                $actualBusiness->is($business) && $reference === $intent->internal_reference,
            )
            ->andThrow(new FelException('Servicio de consulta no disponible.'));
        $this->app->instance(
            FiscalDocumentIntentService::class,
            new FiscalDocumentIntentService(Mockery::mock(DigifactInvoiceService::class), $reconciliation),
        );
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.intents.reconcile', $intent))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', 'La consulta a Digifact no está disponible o no devolvió una respuesta inequívoca. La intención sigue en verificación y no se reemitió.');

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->refresh()->status);
        $this->assertSame(0, $intent->negative_reconciliation_count);
        $this->assertSame('reconciliation_unavailable', $intent->last_reconciliation_result['outcome']);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $otherIntent->refresh()->status);
        $this->assertSame(0, $otherIntent->negative_reconciliation_count);
    }

    public function test_super_admin_intent_reconciliation_ui_shows_progress_and_operational_feedback(): void
    {
        $source = file_get_contents(resource_path('js/Pages/SuperAdmin/FelIncidents/Index.tsx'));

        $this->assertStringContainsString("router.post(route('super-admin.fel-incidents.intents.reconcile', id)", $source);
        $this->assertStringContainsString('onError: (errors)', $source);
        $this->assertStringContainsString('disabled={activeIntentAction !== null}', $source);
        $this->assertStringContainsString("'Consultando Digifact...'", $source);
        $this->assertStringContainsString('{actionFeedback.message}', $source);
        $this->assertStringContainsString('function formatLocalDateTime', $source);
        $this->assertStringContainsString('Intl.DateTimeFormat', $source);
        $this->assertStringContainsString('formatLocalDateTime(intent.next_reconciliation_at)', $source);
        $this->assertStringContainsString("found: 'Documento encontrado en Digifact'", $source);
        $this->assertStringContainsString('function reconciliationSummary', $source);
        $this->assertStringContainsString('Abrir factura recuperada', $source);
        $this->assertStringContainsString('Consultar y conciliar sin emitir', $source);
        $this->assertStringContainsString('onResult={showIntentResult}', $source);
        $this->assertStringContainsString('Ver detalle técnico', $source);
        $this->assertStringContainsString("intent.status !== 'finalized' && intent.next_reconciliation_at", $source);
        $this->assertStringNotContainsString("Resultado: {intent.last_reconciliation_result ? JSON.stringify(intent.last_reconciliation_result) : '-'}", $source);
    }

    public function test_pos_customer_suggestions_keep_long_names_visible_without_horizontal_overflow(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString('w-[min(32rem,calc(100vw-2rem))]', $source);
        $this->assertStringContainsString('overflow-x-hidden overflow-y-auto', $source);
        $this->assertStringContainsString('whitespace-normal break-words', $source);
        $this->assertStringContainsString('role="listbox"', $source);
        $this->assertStringContainsString('role="option"', $source);
    }

    public function test_super_admin_fel_intent_dates_are_serialized_as_utc_iso_timestamps(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user);
        $intent->update([
            'last_reconciliation_at' => '2026-10-30 20:16:38+00:00',
            'next_reconciliation_at' => '2026-10-30 21:21:38+00:00',
        ]);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->get(route('super-admin.fel-incidents.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuperAdmin/FelIncidents/Index')
                ->where('intents.data.0.last_reconciliation_at', '2026-10-30T20:16:38+00:00')
                ->where('intents.data.0.next_reconciliation_at', '2026-10-30T21:21:38+00:00')
            );
    }

    public function test_provisional_receipt_requires_commercial_acceptance_and_remains_reprintable_with_current_fiscal_status(): void
    {
        [$business, $user, $intent, $product, $session] = $this->provisionalCashReceiptFixture();

        $this->actingAs($user)
            ->get(route('fiscal-intents.provisional-receipt', $intent))
            ->assertNotFound();

        $this->actingAs($user)
            ->post(route('fiscal-intents.provisional-receipt.accept', $intent))
            ->assertSessionHasNoErrors();

        $intent->refresh();
        $this->assertNotNull($intent->provisional_accepted_at);
        $this->assertSame($user->id, $intent->provisional_accepted_by);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $sale = $intent->finalizedSale()->firstOrFail();
        $this->assertSame('completed', $sale->status);
        $this->assertSame('unknown', $sale->certification_status);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_items', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseMissing('electronic_documents', ['sale_id' => $sale->id]);
        $this->assertDatabaseHas('stock_reservations', ['id' => StockReservation::query()->where('source_id', $intent->id)->sole()->id, 'status' => 'consumed']);
        $this->assertSame(9.0, (float) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));

        $provisionalReceipt = $this->actingAs($user)
            ->get(route('fiscal-intents.provisional-receipt', $intent))
            ->assertOk()
            ->assertSeeInOrder([
                'RECIBO TEMPORAL',
                'No es factura ni documento tributario',
                'Documento provisional pendiente de certificación FEL. No sustituye la factura electrónica.',
            ]);

        $provisionalReceipt
            ->assertDontSee('UUID fiscal')
            ->assertDontSee('Serie FEL')
            ->assertDontSee('Número de autorización')
            ->assertDontSee('QR tributario');

        $acceptedAt = $intent->provisional_accepted_at;
        $this->actingAs($user)->post(route('fiscal-intents.provisional-receipt.accept', $intent))->assertSessionHasNoErrors();
        $this->assertTrue($acceptedAt->equalTo($intent->refresh()->provisional_accepted_at));
        $this->assertSame($sale->id, $intent->finalized_sale_id);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('stock_movements', 1);

        $session->update(['status' => 'closed']);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn(DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->certification_dispatch['reference'] ?? $intent->internal_reference, ['GUID' => DigifactRecoveryEvidence::UUID, 'Serie' => 'A', 'Numero' => '1']));
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldNotReceive('certifyIntent');
        $invoice->shouldReceive('extractCertificationIdentifiers')->twice()->andReturn([
            'uuid' => DigifactRecoveryEvidence::UUID,
            'series' => 'A',
            'number' => '1',
            'certification_date' => now(),
        ]);

        $result = (new FiscalDocumentIntentService($invoice, $reconciliation))->reconcile($intent);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $result->status);
        $this->assertSame($sale->id, $result->finalized_sale_id);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('electronic_documents', ['sale_id' => $sale->id, 'uuid' => DigifactRecoveryEvidence::UUID]);

        $this->actingAs($user)
            ->get(route('fiscal-intents.provisional-receipt', $intent))
            ->assertOk()
            ->assertSee('Factura FEL certificada posteriormente');

        [$otherBusiness, $otherUser] = $this->tenant(country: 'GT', modules: ['fel_gt', 'pos'], allowInvoices: true);
        $this->actingAs($otherUser)
            ->get(route('fiscal-intents.provisional-receipt', $intent))
            ->assertForbidden();
    }

    public function test_super_admin_recovers_and_prints_the_original_provisional_invoice_without_reissuing(): void
    {
        $this->withoutVite();
        Http::fake();
        [, $user, $intent, $product, $session] = $this->provisionalCashReceiptFixture();
        $admin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true, 'is_active' => true]);
        $this->actingAs($user)->post(route('fiscal-intents.provisional-receipt.accept', $intent))->assertSessionHasNoErrors();
        $sale = $intent->fresh()->finalizedSale;
        $session->update(['status' => 'closed']);
        $url = route('super-admin.fel-incidents.intents.recovered-invoice', $intent);
        $reconcile = route('super-admin.fel-incidents.intents.reconcile', $intent);
        $index = route('super-admin.fel-incidents.index');
        $this->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertNotFound();

        $uuid = DigifactRecoveryEvidence::UUID;
        $xml = $this->felTotalXml($uuid, '100.00');
        $candidate = DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference,
            ['GUID' => $uuid, 'Serie' => 'A', 'Numero' => '42'], $xml);
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->twice()
            ->withArgs(fn (Business $scope, string $reference, string $issuedAt) =>
                $scope->id === $intent->business_id && $reference === $intent->internal_reference
                && $issuedAt === '2026-10-30T15:33:25-06:00')
            ->andReturn(array_replace($candidate, ['receiverTaxID' => '1234567']), $candidate);
        $invoice = Mockery::mock(DigifactInvoiceService::class)->makePartial();
        $invoice->shouldNotReceive('certifyIntent');
        $this->app->instance(FiscalDocumentIntentService::class, new FiscalDocumentIntentService($invoice, $lookup));

        $this->from($index)->post($reconcile, ['daily_fallback' => true])->assertSessionHas('warning');
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->fresh()->status);
        $this->get($url)->assertNotFound();
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->post($reconcile, ['daily_fallback' => true])->assertSessionHas('success');
        $this->post($reconcile)->assertSessionHas('success');
        $this->get($index)->assertInertia(fn (Assert $page) => $page
            ->where('intents.data.0.sale_id', $sale->id)
            ->where('intents.data.0.status', FiscalDocumentIntent::FINALIZED)
            ->where('intents.data.0.recovered_invoice_url', $url)
            ->where('intents.data.0.can_reconcile', false));
        $this->get($url)->assertOk()->assertViewHas('fel', fn (array $fel) => $fel['uuid'] === $uuid);
        $this->actingAs($user)->get($url)->assertForbidden();
        $this->assertSame($sale->id, $intent->fresh()->finalized_sale_id);
        $this->assertSame($xml, $sale->fresh()->electronicDocument->xml_base64);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertSame(9.0, (float) ProductBranchStock::where('product_id', $product->id)->sole()->stock);
        Http::assertNothingSent();
    }

    public function test_super_admin_closes_a_provisional_cash_sale_once_and_keeps_late_fiscal_evidence_separate(): void
    {
        [$business, $user, $intent, $product, $session] = $this->provisionalCashReceiptFixture();
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true, 'is_active' => true]);
        $this->actingAs($user)->post(route('fiscal-intents.provisional-receipt.accept', $intent))->assertSessionHasNoErrors();
        $sale = $intent->fresh()->finalizedSale;
        $action = route('super-admin.fel-incidents.intents.cancel-provisional-cash', $intent);
        $evidence = [
            'reason' => 'Devolución completa de mercadería y efectivo',
            'portal_evidence' => 'Revisión sintética de la referencia en el portal',
            'portal_verified_at' => now()->toIso8601String(),
            'portal_no_dte_confirmed' => true,
            'cash_refund_confirmed' => true,
            'physical_return_confirmed' => true,
        ];
        $this->actingAs($user)->post($action, $evidence)->assertForbidden();
        foreach (['portal_no_dte_confirmed', 'cash_refund_confirmed', 'physical_return_confirmed'] as $required) {
            $this->actingAs($superAdmin)->post($action, array_replace($evidence, [$required => false]))
                ->assertSessionHasErrors($required);
        }
        $this->assertSame('completed', $sale->fresh()->status);

        $candidate = DigifactRecoveryEvidence::candidate(
            $intent->fiscal_payload, $intent->internal_reference, ['GUID' => DigifactRecoveryEvidence::UUID],
        );
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->times(3)->withArgs(fn (Business $scope, string $ref, string $date) =>
            $scope->is($business) && $ref === $intent->internal_reference && $date === '2026-10-30T15:33:25-06:00')
            ->andReturn(
                ['found' => false, 'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE],
                ['found' => false, 'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE],
                $candidate,
            );
        $lookup->shouldReceive('findInDailyReport')->twice()->andReturn([
            'outcome' => 'daily_no_match',
            'daily' => ['reported_count' => '1 ITEMS', 'document_count' => 1, 'reference_matches' => 0],
        ]);
        $this->app->instance(DigifactReconciliationService::class, $lookup);
        Http::fake();

        $restoration = Mockery::mock(\App\Services\SaleStockCancellationService::class);
        $restoration->shouldReceive('restore')->once()->andReturnUsing(function (Sale $sale, User $actor): void {
            (new \App\Services\SaleStockCancellationService)->restore($sale, $actor, requireCompleteReturn: true);
            throw new \RuntimeException('Fallo simulado después de restaurar inventario.');
        });
        $this->app->instance(\App\Services\SaleStockCancellationService::class, $restoration);
        $this->actingAs($superAdmin)->post($action, $evidence)->assertSessionHasErrors('reconciliation');
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->fresh()->status);
        $this->assertNotNull($intent->fresh()->last_reconciliation_result['administrative_check']);
        $this->assertDatabaseMissing('stock_movements', ['product_id' => $product->id, 'type' => 'sale_cancel']);
        $this->assertDatabaseMissing('cash_movements', ['reference_id' => $sale->id, 'type' => 'sale_cash_cancel']);
        $this->app->forgetInstance(\App\Services\SaleStockCancellationService::class);

        $this->actingAs($superAdmin)->post($action, $evidence)->assertSessionHasNoErrors();
        $this->actingAs($superAdmin)->post($action, $evidence)->assertSessionHasNoErrors();
        $closed = $intent->fresh();
        $this->assertSame(FiscalDocumentIntent::CANCELLED_NO_DTE, $closed->status);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertNull($closed->next_reconciliation_at);
        $this->assertNull($closed->certified_at);
        $this->assertSame($superAdmin->id, $closed->last_reconciliation_result['administrative_resolution']['actor_id']);
        $this->assertSame(0, bccomp('0.00', (string) CashMovement::query()
            ->where('reference_type', 'sale')->where('reference_id', $sale->id)->sum('amount'), 2));
        $this->assertDatabaseHas('cash_movements', [
            'cash_register_session_id' => $session->id, 'type' => 'sale_cash_cancel', 'reference_id' => $sale->id, 'amount' => '-100.00',
        ]);
        $this->assertSame(1, CashMovement::query()->where('reference_type', 'sale')
            ->where('reference_id', $sale->id)->where('type', 'sale_cash_cancel')->count());
        $this->assertDatabaseHas('stock_movements', ['product_id' => $product->id, 'type' => 'sale_cancel', 'quantity' => 1]);
        $this->assertSame(1, StockMovement::query()->where('product_id', $product->id)->where('type', 'sale_cancel')->count());
        $this->assertDatabaseMissing('customer_account_movements', ['sale_id' => $sale->id]);
        $this->assertDatabaseMissing('electronic_documents', ['sale_id' => $sale->id]);
        $this->assertDatabaseMissing('fel_cancellation_requests', ['sale_id' => $sale->id]);
        $this->actingAs($user)->get(route('fiscal-intents.provisional-receipt', $intent))->assertNotFound();

        $this->actingAs($superAdmin)->post(route('super-admin.fel-incidents.intents.reconcile', $intent), [
            'uuid' => DigifactRecoveryEvidence::UUID, 'reason' => 'Evidencia fiscal posterior al cierre administrativo',
        ])->assertSessionHasNoErrors();
        $this->assertSame(FiscalDocumentIntent::CANCELLED_NO_DTE, $intent->fresh()->status);
        $this->assertSame($closed->last_reconciliation_result['administrative_resolution'], $intent->fresh()->last_reconciliation_result['administrative_resolution']);
        $this->assertDatabaseHas('fel_incidents', ['sale_id' => $sale->id, 'type' => 'certification_found_after_internal_cancellation']);
        $this->get(route('super-admin.fel-incidents.intents.recovered-invoice', $intent))->assertNotFound();
        $this->assertDatabaseMissing('electronic_documents', ['sale_id' => $sale->id]);
        Http::assertNothingSent();
    }

    public function test_super_admin_retries_only_local_finalization_for_a_certified_intent(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user);
        $intent->update(['status' => FiscalDocumentIntent::CERTIFIED]);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.intents.finalize', $intent))
            ->assertSessionHasNoErrors()->assertSessionHas('warning');

        $intent->refresh();
        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $intent->status);
        $this->assertNotNull($intent->last_finalization_error);
    }

    public function test_legacy_cancelled_sale_found_in_digifact_requires_manual_resolution_without_restoring_effects(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente legacy anulado',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
        ]);
        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'business_number' => 1,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_type' => 'CF',
            'customer_doc_number' => 'CF',
            'total' => 100,
            'subtotal_before_discount' => 100,
            'payment_method' => 'cash',
            'payment_status' => 'cancelled',
            'status' => 'cancelled',
            'document_type' => 'invoice',
            'certification_status' => 'unknown',
            'fel_internal_reference' => 'LEGACY-CANCELLED-'.uniqid(),
            'created_by' => $user->id,
        ]);
        $request = FelReconciliationRequest::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'sale_id' => $sale->id,
            'internal_reference' => $sale->fel_internal_reference,
            'issued_date' => now(),
            'provider' => 'digifact',
            'environment' => 'test',
            'status' => 'pending',
        ]);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn([
            'found' => true,
            'authNumber' => 'UUID-CANCELLED',
            'serial' => '7',
            'batch' => 'A',
            'raw' => ['UUID' => 'UUID-CANCELLED', 'Serie' => 'A', 'Numero' => '7'],
        ]);
        $this->app->instance(DigifactReconciliationService::class, $reconciliation);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.reconciliations.check', $request))
            ->assertSessionHasErrors('reconciliation');

        $this->assertSame('manual_resolution_required', $request->refresh()->status);
        $this->assertSame('cancelled', $sale->refresh()->status);
        $this->assertDatabaseMissing('electronic_documents', ['sale_id' => $sale->id]);
        $this->assertDatabaseMissing('customer_account_movements', ['sale_id' => $sale->id]);
    }

    public function test_unknown_existing_sale_intent_found_by_reconciliation_finalizes_once_without_replaying_commercial_effects(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $customer = Customer::query()->create([
            'business_id' => $business->id, 'name' => 'Cliente conciliado',
            'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT',
        ]);
        $sale = Sale::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => 1,
            'customer_id' => $customer->id, 'customer_name' => $customer->name,
            'customer_doc_type' => 'CF', 'customer_doc_number' => 'CF',
            'total' => 100, 'subtotal_before_discount' => 100,
            'payment_method' => 'cash', 'payment_status' => 'paid', 'amount_paid' => 100,
            'status' => 'completed', 'document_type' => 'invoice', 'certification_status' => 'unknown',
            'created_by' => $user->id,
        ]);
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'finalized_sale_id' => $sale->id,
            'created_by' => $user->id, 'country' => 'GT', 'provider' => 'digifact', 'environment' => 'test',
            'document_type' => 'invoice', 'operation_type' => 'certify_existing_sale',
            'internal_reference' => 'FIS-FOUND-'.uniqid(), 'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => ['existing_sale_id' => $sale->id],
            'fiscal_payload' => DigifactRecoveryEvidence::payload(),
        ]);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn(DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference, ['UUID' => DigifactRecoveryEvidence::UUID, 'Serie' => 'A', 'Numero' => '10']));
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('extractCertificationIdentifiers')->andReturn([
            'uuid' => DigifactRecoveryEvidence::UUID, 'series' => 'A', 'number' => '10', 'certification_date' => now(),
        ]);

        $result = (new FiscalDocumentIntentService($invoice, $reconciliation))->reconcile($intent);

        $this->assertSame(FiscalDocumentIntent::FINALIZED, $result->status);
        $this->assertDatabaseHas('electronic_documents', ['sale_id' => $sale->id, 'status' => 'certified', 'uuid' => DigifactRecoveryEvidence::UUID]);
        $this->assertSame(1, Sale::query()->where('business_id', $business->id)->count());
        $this->assertSame('completed', $sale->refresh()->status);
    }

    public function test_pending_or_unknown_fiscal_intent_blocks_normal_sale_cancellation(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner', allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $customer = Customer::query()->create([
            'business_id' => $business->id, 'name' => 'Cliente fiscal pendiente',
            'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT',
        ]);

        foreach ([FiscalDocumentIntent::PENDING, FiscalDocumentIntent::UNKNOWN] as $status) {
            $sale = Sale::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => Sale::query()->count() + 1,
                'customer_id' => $customer->id, 'customer_name' => $customer->name,
                'customer_doc_type' => 'CF', 'customer_doc_number' => 'CF',
                'total' => 100, 'subtotal_before_discount' => 100, 'payment_method' => 'cash',
                'payment_status' => 'paid', 'amount_paid' => 100, 'status' => 'completed',
                'document_type' => 'invoice', 'created_by' => $user->id,
            ]);
            FiscalDocumentIntent::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'finalized_sale_id' => $sale->id,
                'created_by' => $user->id, 'country' => 'GT', 'provider' => 'digifact', 'environment' => 'test',
                'document_type' => 'invoice', 'operation_type' => 'certify_existing_sale',
                'internal_reference' => 'FIS-CANCEL-'.$status.'-'.uniqid(), 'status' => $status,
                'operation_payload' => ['existing_sale_id' => $sale->id], 'fiscal_payload' => [],
            ]);

            $this->actingAs($user)
                ->post(route('sales.cancel', $sale), ['reason' => 'Prueba fiscal pendiente', 'idempotency_key' => 'cancel-'.$status.'-'.uniqid()])
                ->assertSessionHasErrors('sale');

            $this->assertSame('completed', $sale->refresh()->status);
        }
    }

    public function test_certified_guatemala_fel_sale_without_a_verifiable_document_is_blocked_from_local_cancellation(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner', allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'business_number' => 1,
            'customer_name' => 'Consumidor Final',
            'customer_doc_type' => 'CF',
            'customer_doc_number' => 'CF',
            'customer_country' => 'GT',
            'subtotal_before_discount' => 100,
            'total' => 100,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'status' => 'completed',
            'document_type' => 'invoice',
            'certification_status' => 'certified',
            'fel_uuid' => 'FEL-CERTIFIED-WITHOUT-DOCUMENT',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->post(route('sales.cancel', $sale), [
                'reason' => 'Anulación fiscal pendiente de validar',
                'idempotency_key' => 'cancel-certified-without-document-'.uniqid(),
            ])
            ->assertSessionHasErrors('sale');

        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_confirmed_fel_cancellation_finalizes_the_sale_once_without_a_second_provider_call(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner', allowInvoices: true);
        $settings = $this->felSettings($business);
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        Permissions::assignDirectPermissions($user, [Permissions::SALES_CANCEL]);
        $sale = $this->invoiceSale($business);
        $sale->update([
            'created_by' => $user->id,
            'certification_status' => 'certified',
            'fel_uuid' => 'FEL-CANCEL-CONFIRMED-001',
            'fel_issued_at' => now('America/Guatemala'),
        ]);
        $document = ElectronicDocument::create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'status' => 'certified',
            'uuid' => $sale->fel_uuid,
            'issued_at' => $sale->fel_issued_at,
            'request_payload' => ['Seller' => ['TaxID' => '5888492'], 'Buyer' => ['TaxID' => $sale->customer_doc_number ?: 'CF']],
        ]);
        $sale->update(['electronic_document_id' => $document->id]);
        config(['digifact.cancel_invoice_enabled' => true]);
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => $document->uuid])]);

        $payload = ['reason' => 'Error fiscal de prueba', 'idempotency_key' => 'fel-cancel-confirmed-'.uniqid()];
        $this->actingAs($user)->post(route('sales.cancel', $sale), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('sales.cancel', $sale), $payload)->assertSessionHasNoErrors();

        $request = FelCancellationRequest::query()->firstOrFail();
        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->status);
        $this->assertNotNull($request->finalized_at);
        $this->assertSame('cancelled', $sale->refresh()->status);
        $this->assertSame(1, StockMovement::query()->where('business_id', $business->id)->where('type', 'sale_cancel')->count());
        Http::assertSentCount(1);
    }

    public function test_rejected_fel_cancellation_keeps_sale_effects_untouched(): void
    {
        $this->assertUnfinalizedFelCancellation(
            ['Codigo' => '0', 'Mensaje' => 'Rechazada'],
            FelCancellationRequest::REJECTED,
        );
    }

    public function test_unknown_fel_cancellation_keeps_sale_effects_untouched(): void
    {
        $this->assertUnfinalizedFelCancellation(
            ['Codigo' => '1'],
            FelCancellationRequest::UNKNOWN,
        );
    }

    public function test_super_admin_fel_incident_ui_limits_fiscal_actions_to_their_allowed_states(): void
    {
        $source = file_get_contents(resource_path('js/Pages/SuperAdmin/FelIncidents/Index.tsx'));

        $this->assertStringContainsString('intent.can_reconcile', $source);
        $this->assertStringContainsString('Consultar y conciliar sin emitir', $source);
        $this->assertStringContainsString("intent.status === 'certified'", $source);
        $this->assertStringContainsString('Reintentar finalización local', $source);
        $this->assertStringContainsString('Reintentar certificación', $source);
        $this->assertStringContainsString('intent.certification_retry?.token && <button', $source);
        $this->assertStringContainsString('if (form.processing || !form.data.token) return;', $source);
        $this->assertStringContainsString('super-admin.fel-incidents.intents.retry-certification', $source);
        $this->assertStringContainsString('Cerrar alerta administrativa', $source);
    }

    public function test_fel_reconciliation_not_found_marks_request_without_creating_local_records(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $this->felSettings($business);
        $request = FelReconciliationRequest::create([
            'business_id' => $business->id,
            'internal_reference' => 'BLUNK-'.$business->id.'-NOTFOUND',
            'issued_date' => now(),
            'provider' => 'digifact',
            'environment' => 'test',
            'status' => 'pending',
        ]);

        $service = Mockery::mock(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class);
        $service->shouldReceive('findByInternalReference')->once()->andReturn([
            'found' => false,
            'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE,
            'raw' => [],
        ]);
        $this->app->instance(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class, $service);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.reconciliations.check', $request))
            ->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame('not_found', $request->status);
        $this->assertSame(1, $request->attempts);
        $this->assertNotNull($request->checked_at);
        $this->assertNull($request->last_error);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_fel_reconciliation_provider_error_increments_attempts_and_keeps_pending(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], role: 'owner', allowInvoices: true);
        $this->felSettings($business);
        $request = FelReconciliationRequest::create([
            'business_id' => $business->id,
            'internal_reference' => 'BLUNK-'.$business->id.'-ERROR',
            'issued_date' => now(),
            'provider' => 'digifact',
            'environment' => 'test',
            'status' => 'pending',
        ]);

        $service = Mockery::mock(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class);
        $service->shouldReceive('findByInternalReference')->once()->andThrow(new FelException('Servicio Digifact no disponible.'));
        $this->app->instance(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class, $service);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.reconciliations.check', $request))
            ->assertSessionHasErrors('reconciliation');

        $request->refresh();
        $this->assertSame('pending', $request->status);
        $this->assertSame(1, $request->attempts);
        $this->assertSame('Servicio Digifact no disponible.', $request->last_error);
        $this->assertNotNull($request->checked_at);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_fel_reconciliation_found_with_local_credit_sale_certifies_and_creates_missing_ar_charge(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt', 'credits'], role: 'owner', allowInvoices: true, enableCredits: true);
        $this->felSettings($business);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente conciliado', 'doc_type' => 'NIT', 'doc_number' => '57289085']);
        $sale = Sale::create([
            'business_id' => $business->id,
            'business_number' => 1,
            'branch_id' => BranchInventory::defaultBranchForBusiness($business)->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_type' => 'NIT',
            'customer_doc_number' => $customer->doc_number,
            'total' => 100,
            'subtotal_before_discount' => 100,
            'payment_method' => 'credit',
            'payment_status' => 'unpaid',
            'amount_paid' => 0,
            'credit_balance' => 100,
            'is_credit_sale' => true,
            'document_type' => 'invoice',
            'status' => 'completed',
            'created_by' => $user->id,
            'fel_internal_reference' => 'BLUNK-'.$business->id.'-LOCAL',
        ]);
        $document = ElectronicDocument::create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'status' => 'unknown',
            'created_by' => $user->id,
        ]);
        $sale->update(['electronic_document_id' => $document->id]);
        $request = FelReconciliationRequest::create([
            'business_id' => $business->id,
            'branch_id' => $sale->branch_id,
            'sale_id' => $sale->id,
            'internal_reference' => $sale->fel_internal_reference,
            'issued_date' => now(),
            'provider' => 'digifact',
            'environment' => 'test',
            'status' => 'pending',
        ]);

        $service = Mockery::mock(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class);
        $document->update(['request_payload' => DigifactRecoveryEvidence::payload()]);
        $service->shouldReceive('findByInternalReference')->once()->andReturn(DigifactRecoveryEvidence::candidate(
            $document->request_payload, $request->internal_reference,
            ['Autorizacion' => DigifactRecoveryEvidence::UUID, 'Serial' => '123', 'Batch' => 'A'],
        ));
        $this->app->instance(\App\Services\Fel\Providers\Digifact\DigifactReconciliationService::class, $service);
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);

        $this->actingAs($superAdmin)
            ->post(route('super-admin.fel-incidents.reconciliations.check', $request))
            ->assertSessionHasNoErrors();

        $this->assertSame('resolved', $request->refresh()->status);
        $this->assertSame('certified', $sale->refresh()->certification_status);
        $this->assertSame(DigifactRecoveryEvidence::UUID, $sale->fel_uuid);
        $this->assertDatabaseHas('customer_account_movements', ['sale_id' => $sale->id, 'type' => 'charge', 'amount' => 100]);
    }

    public function test_pos_props_expose_negative_stock_policy_and_zero_available_product(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos'], allowNegativeStock: true);
        $product = $this->product($business, stock: 0, salePrice: 100);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('allow_negative_stock', true)
                ->where('products', [])
            );

        $this->actingAs($user)
            ->get(route('sales.products.search', ['q' => $product->code]))
            ->assertOk()
            ->assertJsonPath('products.0.available_stock', '0');

        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $this->assertStringContainsString('const disabledByStock = !allow_negative_stock && outOfStock;', $source);
        $this->assertStringContainsString('disabled={disabledByStock || processing}', $source);
    }

    public function test_negative_stock_policy_controls_pos_sales(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register'], allowNegativeStock: false);
        $product = $this->product($business, stock: 1, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 2, total: 200))
            ->assertSessionHasErrors('items');
        $this->assertSame(1.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));

        [$businessAllowed, $userAllowed] = $this->tenant(modules: ['pos', 'cash_register'], allowNegativeStock: true);
        $productAllowed = $this->product($businessAllowed, stock: 1, salePrice: 100);
        $this->openCashRegister($businessAllowed, $userAllowed);

        $this->actingAs($userAllowed)
            ->post(route('sales.store'), $this->salePayload($productAllowed, quantity: 2, total: 200))
            ->assertSessionHasNoErrors();
        $this->assertSame(-1.0, (float) ProductBranchStock::query()->where('product_id', $productAllowed->id)->value('stock'));
    }

    public function test_negative_stock_policy_controls_transfers(): void
    {
        [$business, $user] = $this->tenant(modules: ['branches', 'inventory'], role: 'owner', allowNegativeStock: false);
        TenantSetting::query()->where('business_id', $business->id)->update(['use_branches' => true]);
        $from = BranchInventory::defaultBranchForBusiness($business);
        $to = Branch::create(['business_id' => $business->id, 'name' => 'Destino', 'code' => 'D', 'is_active' => true]);
        $product = $this->product($business, stock: 1, salePrice: 100);

        $this->actingAs($user)->post(route('inventory.transfers.store'), [
            'idempotency_key' => 'test-transfer-negative-block',
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertSessionHasErrors(['items' => 'No hay suficiente stock disponible para trasladar.']);

        [$businessAllowed, $userAllowed] = $this->tenant(modules: ['branches', 'inventory'], role: 'owner', allowNegativeStock: true);
        TenantSetting::query()->where('business_id', $businessAllowed->id)->update(['use_branches' => true]);
        $fromAllowed = BranchInventory::defaultBranchForBusiness($businessAllowed);
        $toAllowed = Branch::create(['business_id' => $businessAllowed->id, 'name' => 'Destino', 'code' => 'D', 'is_active' => true]);
        $productAllowed = $this->product($businessAllowed, stock: 1, salePrice: 100);

        $this->actingAs($userAllowed)->post(route('inventory.transfers.store'), [
            'idempotency_key' => 'test-transfer-negative-allowed',
            'from_branch_id' => $fromAllowed->id,
            'to_branch_id' => $toAllowed->id,
            'items' => [['product_id' => $productAllowed->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(-1.0, (float) ProductBranchStock::query()->where('product_id', $productAllowed->id)->where('branch_id', $fromAllowed->id)->value('stock'));
        $this->assertSame(2.0, (float) ProductBranchStock::query()->where('product_id', $productAllowed->id)->where('branch_id', $toAllowed->id)->value('stock'));
    }

    public function test_negative_stock_policy_controls_credit_reservations(): void
    {
        [$business, $user] = $this->tenant(modules: ['credits'], enableCredits: true, allowNegativeStock: false);
        $product = $this->product($business, stock: 1, salePrice: 100);

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), $this->creditPayload($product, 2))
            ->assertSessionHasErrors('items');

        [$businessAllowed, $userAllowed] = $this->tenant(modules: ['credits'], enableCredits: true, allowNegativeStock: true);
        $productAllowed = $this->product($businessAllowed, stock: 1, salePrice: 100);

        $this->actingAs($userAllowed)
            ->post(route('credits.receipts.store'), $this->creditPayload($productAllowed, 2))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, StockAvailability::reservedStock($productAllowed, null, BranchInventory::defaultBranch($businessAllowed->id)->id));
        $this->assertSame(-1.0, StockAvailability::availableStock($productAllowed, null, BranchInventory::defaultBranch($businessAllowed->id)->id));
    }

    public function test_negative_stock_policy_controls_stock_outputs(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory'], role: 'stock_manager', allowNegativeStock: false);
        $product = $this->product($business, stock: 1, salePrice: 100);

        $this->actingAs($user)->post(route('stock.quick.store'), [
            'idempotency_key' => 'test-stock-output-block',
            'product_id' => $product->id,
            'type' => 'exit',
            'quantity' => 2,
            'note' => 'Salida prueba',
        ])->assertSessionHasErrors('quantity');

        [$businessAllowed, $userAllowed] = $this->tenant(modules: ['inventory'], role: 'stock_manager', allowNegativeStock: true);
        $productAllowed = $this->product($businessAllowed, stock: 1, salePrice: 100);

        $this->actingAs($userAllowed)->post(route('stock.quick.store'), [
            'idempotency_key' => 'test-stock-output-allowed',
            'product_id' => $productAllowed->id,
            'type' => 'exit',
            'quantity' => 2,
            'note' => 'Salida prueba',
        ])->assertSessionHasNoErrors();
        $this->assertSame(-1.0, (float) ProductBranchStock::query()->where('product_id', $productAllowed->id)->value('stock'));
    }

    public function test_inventory_and_low_stock_reports_show_negative_stock(): void
    {
        [$business, $user] = $this->tenant(modules: ['inventory', 'reports'], role: 'owner', allowNegativeStock: true);
        $product = $this->product($business, stock: -2, salePrice: 100);

        $this->actingAs($user)
            ->get(route('reports.inventory', ['product_name' => $product->name]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.stock', fn ($value) => (float) $value === -2.0)
                ->where('rows.data.0.available', fn ($value) => (float) $value === -2.0)
            );

        $this->actingAs($user)
            ->get(route('reports.low-stock', ['product_search' => $product->name]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.available', fn ($value) => (float) $value === -2.0)
            );
    }

    public function test_pos_receives_active_branch_location_defaults(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos']);
        BranchInventory::defaultBranchForBusiness($business)->update([
            'department' => 'Guatemala',
            'municipality' => 'Guatemala',
        ]);

        $this->actingAs($user)
            ->get(route('sales.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/POS')
                ->where('active_branch.department', 'Guatemala')
                ->where('active_branch.municipality', 'Guatemala')
            );
    }

    public function test_pos_customer_sale_saves_department_and_municipality(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $this->verifiedNitLookup($business, 'Cliente POS');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, customer: [
                'name' => 'Cliente POS',
                'doc_type' => 'NIT',
                'doc_number' => '57289085',
                'address' => 'Ciudad',
                'department' => 'Guatemala',
                'municipality' => 'Guatemala',
                'phone' => '5555-1111',
            ]))
            ->assertSessionHasNoErrors();

        $customer = Customer::query()
            ->where('business_id', $business->id)
            ->where('doc_number', '57289085')
            ->firstOrFail();

        $this->assertSame('Guatemala', $customer->department);
        $this->assertSame('Guatemala', $customer->municipality);

        $sale = Sale::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Guatemala', $sale->customer_department);
        $this->assertSame('Guatemala', $sale->customer_municipality);
    }

    public function test_pos_receipt_persists_cui_customer_and_sale_snapshot_without_enabling_fel(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'doc_type' => 'CUI',
            'doc_number' => '1234567890123',
            'name' => 'NOMBRE OFICIAL CUI',
            'provider' => 'digifact',
            'raw_response' => ['RESPONSE' => []],
            'last_lookup_at' => now(),
        ]);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, customer: [
                'name' => 'Nombre manual ignorado',
                'doc_type' => 'CUI',
                'doc_number' => '1234-5678-9012-3',
                'address' => 'Dirección declarada',
            ]))
            ->assertSessionHasNoErrors();

        $customer = Customer::query()->where('business_id', $business->id)->where('doc_type', 'CUI')->sole();
        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $this->assertSame('1234567890123', $customer->doc_number);
        $this->assertSame('NOMBRE OFICIAL CUI', $customer->name);
        $this->assertSame('CUI', $sale->customer_doc_type);
        $this->assertSame('1234567890123', $sale->customer_doc_number);
        $this->assertNull($sale->fel_uuid);
    }

    public function test_pos_receipt_accepts_a_selected_customer_with_legacy_location_without_relaxing_fel_identity_rules(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente con ubicación histórica',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'department' => 'Departamento legado',
            'municipality' => 'Municipio legado',
            'country' => 'GT',
            'is_final_consumer' => true,
        ]);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, customer: [
                'id' => $customer->id,
                'name' => $customer->name,
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'department' => $customer->department,
                'municipality' => $customer->municipality,
                'country' => 'GT',
            ]))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->where('business_id', $business->id)->sole();
        $this->assertSame('receipt', $sale->document_type);
        $this->assertSame('Departamento legado', $sale->customer_department);
        $this->assertSame('Municipio legado', $sale->customer_municipality);
    }

    public function test_pos_invoice_accepts_a_verified_cui_customer(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $this->felSettings($business);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Persona CUI sintética',
            'doc_type' => 'CUI',
            'doc_number' => '1234567890123',
            'address' => 'Dirección declarada',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);

        $this->mockResilientIntentCertification('UUID-CUI');

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'id' => $customer->id,
                    'name' => 'Persona CUI sintética',
                    'doc_type' => 'CUI',
                    'doc_number' => '1234567890123',
                    'address' => 'Dirección declarada',
                    'country' => 'GT',
                ],
            ))
            ->assertSessionHasNoErrors();

        $this->assertSame('invoice', Sale::query()->where('business_id', $business->id)->sole()->document_type);
    }

    public function test_pos_invoice_rejects_a_malformed_cui_customer(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register', 'fel_gt'], allowInvoices: true);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $this->felSettings($business);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'name' => 'Persona CUI inválida',
                    'doc_type' => 'CUI',
                    'doc_number' => '123456789012',
                    'address' => 'Dirección declarada',
                ],
            ))
            ->assertSessionHasErrors(['customer.doc_number' => 'El CUI/DPI debe tener 13 digitos.']);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_rejects_unknown_guatemala_customer_document_type(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, customer: [
                'name' => 'Persona inválida',
                'doc_type' => 'DPI-LEGACY',
                'doc_number' => '1234567890123',
            ]))
            ->assertSessionHasErrors(['customer.doc_type']);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_customer_update_does_not_clear_existing_commercial_name_when_payload_is_empty(): void
    {
        [$business, $user] = $this->tenant(modules: ['pos', 'cash_register']);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Cliente Fiscal',
            'commercial_name' => 'Negocio existente',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, total: 100, customer: [
                'id' => $customer->id,
                'name' => 'Cliente Fiscal Actualizado',
                'commercial_name' => '',
                'doc_type' => 'NIT',
                'doc_number' => '57289085',
                'department' => 'Guatemala',
                'municipality' => 'Guatemala',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Negocio existente', $customer->refresh()->commercial_name);
    }

    public function test_pos_customer_form_does_not_render_business_name_field_but_routes_still_do(): void
    {
        $posSource = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $routeWorkDaySource = file_get_contents(resource_path('js/Pages/Routes/Mobile/WorkDay.tsx'));
        $routeVisitSource = file_get_contents(resource_path('js/Pages/Routes/Mobile/Visit.tsx'));

        $this->assertStringNotContainsString('Nombre del negocio', $posSource);
        $this->assertStringContainsString('Nombre del negocio', $routeWorkDaySource.$routeVisitSource);
    }

    public function test_legacy_retryable_intent_only_reconciles_the_original_reference(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'created_by' => $user->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => 'FIS-RETRY-'.strtoupper(uniqid()),
            'idempotency_key' => 'retry-final-check-'.uniqid(),
            'status' => FiscalDocumentIntent::RETRYABLE,
            'operation_payload' => [],
            'fiscal_payload' => ['Header' => ['IssuedDateTime' => '2026-10-30T15:33:25-06:00']],
            'negative_reconciliation_count' => 3,
        ]);

        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn([
            'found' => false,
            'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE,
            'raw' => [],
        ]);
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldNotReceive('certifyIntent');

        $result = (new FiscalDocumentIntentService($invoice, $reconciliation))->retry($intent);

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $result->status);
        $this->assertSame(3, $result->negative_reconciliation_count);
        $this->assertSame('manual_review_required', $result->last_reconciliation_result['outcome']);
    }

    public function test_three_negative_reconciliations_require_manual_review_without_reemission(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->times(4)->andReturn([
            'found' => false,
            'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE,
            'raw' => [],
        ]);
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $service = new FiscalDocumentIntentService($invoice, $reconciliation);

        $intent = $service->reconcile($intent);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $this->assertSame(1, $intent->negative_reconciliation_count);
        $intent = $service->reconcile($intent);
        $this->assertSame(1, $intent->negative_reconciliation_count);
        $this->assertSame('negative_interval_not_met', $intent->last_reconciliation_result['outcome']);
        $this->travel(5)->minutes();
        $intent = $service->reconcile($intent);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $this->assertSame(2, $intent->negative_reconciliation_count);
        $this->travel(5)->minutes();
        $intent = $service->reconcile($intent);

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $this->assertSame(3, $intent->negative_reconciliation_count);
        $this->assertSame('manual_review_required', $intent->last_reconciliation_result['outcome']);
        $this->assertNull($intent->next_reconciliation_at);
    }

    public function test_technical_reconciliation_error_keeps_unknown_without_counting_a_negative(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andThrow(new FelException('Tiempo de espera de Digifact.'));

        $result = (new FiscalDocumentIntentService(Mockery::mock(DigifactInvoiceService::class), $reconciliation))->reconcile($intent);

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $result->status);
        $this->assertSame(0, $result->negative_reconciliation_count);
        $this->assertSame('reconciliation_unavailable', $result->last_reconciliation_result['outcome']);
    }

    public function test_only_an_explicit_provider_rejection_marks_a_pending_intent_rejected(): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt'], allowInvoices: true);
        $intent = $this->unknownFiscalIntent($business, $user, sendReady: true);
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('certifyIntent')->once()->andThrow(new FelProviderRejectedException('Rechazo fiscal explícito.', responsePayload: ['code' => 'REJECTED']));

        $result = (new FiscalDocumentIntentService($invoice, Mockery::mock(DigifactReconciliationService::class)))->certify($intent);

        $this->assertSame(FiscalDocumentIntent::REJECTED, $result->status);
        $this->assertSame(['code' => 'REJECTED'], $result->provider_response);
    }

    public function test_pos_fel_direct_certification_uses_independent_http_timeouts_and_finishes_after_fifteen_seconds(): void
    {
        [$business, $user, $product] = $this->realDigifactInvoiceContext();
        config(['digifact.connect_timeout' => 5, 'digifact.token_timeout' => 10, 'digifact.certification_timeout' => 20]);
        $uuid = (string) Str::uuid();
        $started = now();
        $calls = [];
        Http::preventStrayRequests();
        Http::fake([
            '*login/get_token' => function ($request, $options) use (&$calls) {
                $calls[] = 'token';
                $this->assertEquals(5, $options['connect_timeout']);
                $this->assertEquals(10, $options['timeout']);
                $this->travel(2)->seconds();
                return Http::response(['Token' => 'pos-token']);
            },
            '*v2/transform/nuc_json*' => function ($request, $options) use (&$calls, $uuid) {
                $calls[] = 'certify';
                $this->assertEquals(5, $options['connect_timeout']);
                $this->assertEquals(20, $options['timeout']);
                $intent = FiscalDocumentIntent::query()->sole();
                $this->assertSame('dispatch_reserved', $intent->last_reconciliation_result['outcome']);
                $this->assertFalse($intent->canAcceptProvisional());
                $this->assertDatabaseCount('sales', 0);
                $this->travel(14)->seconds();
                return Http::response(['Codigo' => 1, 'GUID' => $uuid, 'Serie' => 'A', 'Numero' => '42']);
            },
        ]);
        $payload = $this->salePayload($product, quantity: 1, total: 100, documentType: 'invoice', customer: [
            'name' => 'Consumidor Final', 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT', 'consumidor_final' => true,
        ]);
        try {
            $this->actingAs($user)->post(route('sales.store'), $payload)->assertRedirect(route('sales.create'))
                ->assertSessionHasNoErrors()->assertSessionHas('fel_print_url');
            $this->assertTrue(now()->greaterThanOrEqualTo($started->copy()->addSeconds(16)));
            $intent = FiscalDocumentIntent::query()->sole();
            $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
            $this->assertSame($business->id, $intent->business_id);
            $this->assertNull($intent->provisional_accepted_at);
            $this->post(route('sales.store'), $payload)->assertSessionHasNoErrors()
                ->assertSessionHas('fel_print_sale_id', $intent->finalized_sale_id);
            $this->assertSame(['token', 'certify'], $calls);
            Http::assertSentCount(2);
            foreach (['sales', 'sale_items', 'sale_payments', 'stock_movements', 'cash_movements', 'electronic_documents'] as $table) {
                $this->assertDatabaseCount($table, 1);
            }
        } finally {
            $this->travelBack();
        }
    }

    public function test_digifact_token_timeout_leaves_the_intent_unknown_without_final_sale_effects(): void
    {
        [$business, $user, $product] = $this->realDigifactInvoiceContext();

        Http::fake([
            '*login/get_token' => function ($request, $options) {
                $this->assertEquals(config('digifact.token_timeout'), $options['timeout']);
                throw new \Illuminate\Http\Client\ConnectionException('token timeout');
            },
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'token timeout');
    }

    public function test_digifact_certification_timeout_leaves_the_intent_unknown_and_preserves_its_hold(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => function ($request, $options) {
                $this->assertEquals(config('digifact.certification_timeout'), $options['timeout']);
                throw new \Illuminate\Http\Client\ConnectionException('certification timeout');
            },
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'certification timeout');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unavailableDigifactStatuses')]
    public function test_digifact_unavailable_http_status_is_unknown_not_rejected(int $status): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response(['message' => "upstream {$status}"], $status),
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'Digifact no respondió correctamente');
        $this->assertSame(
            "upstream {$status}",
            FiscalDocumentIntent::query()->where('business_id', $business->id)->firstOrFail()->provider_response['message'] ?? null,
        );
    }

    public static function unavailableDigifactStatuses(): array
    {
        return [[500], [502], [503]];
    }

    public function test_digifact_html_certification_response_is_unknown_not_rejected(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response('<html><body>upstream unavailable</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'respuesta no válida');
    }

    public function test_digifact_malformed_json_certification_response_is_unknown_not_rejected(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response('{"REQUEST_DATA":', 200, ['Content-Type' => 'application/json']),
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'No se pudo leer la respuesta');
    }

    public function test_digifact_internal_5024_on_certification_preserves_the_uncertain_dispatch(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        $response = [
            'REQUEST_DATA' => [[
                'Respuesta' => 0, 'Codigo' => 0, 'Mensaje' => 'No existe el recurso solicitado.',
                'CodeError' => 'INT-002', 'DescriptionGlobal' => '[INT-002][5024]',
            ]],
            'RESPONSE' => [],
        ];
        Http::fake(['*v2/transform/nuc_json*' => Http::response($response)]);

        $this->submitRealDigifactInvoice($user, $product);

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $normalize = static function (array $value) use (&$normalize): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn ($entry) => is_array($entry) ? $normalize($entry) : $entry, $value);
        };
        $this->assertSame(
            $normalize($response['REQUEST_DATA']),
            $normalize($intent->certification_dispatch_response['REQUEST_DATA']),
        );
        $this->assertSame('certification_ambiguous', $intent->last_reconciliation_result['initial_dispatch_failure']['reason']);
        $this->assertSame(0, $intent->negative_reconciliation_count);
        $this->assertDatabaseHas('stock_reservations', ['source_id' => $intent->id, 'status' => 'active']);
        $this->assertDatabaseCount('sales', 0);
        Http::assertSentCount(1);
    }

    public function test_digifact_explicit_fiscal_rejection_is_rejected_not_unknown(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response([
                'REQUEST_DATA' => [[
                    'Codigo' => 0,
                    'Mensaje' => 'Rechazo fiscal explícito de prueba',
                ]],
            ], 200),
        ]);

        $this->submitRealDigifactInvoice($user, $product, expectsValidationError: true);

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame(FiscalDocumentIntent::REJECTED, $intent->status);
        $this->assertStringContainsString('Rechazo fiscal explícito', (string) $intent->last_reconciliation_error);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseMissing('stock_reservations', ['source_type' => 'fiscal_document_intent', 'source_id' => $intent->id, 'status' => 'active']);
    }

    public function test_digifact_http_400_with_an_explicit_nuc_schema_rejection_is_rejected_not_unknown(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response([
                'code' => 400,
                'message' => 'El contenido del mensaje en formato JSON no coincide con el esquema NUC',
            ], 400),
        ]);

        $this->submitRealDigifactInvoice($user, $product, expectsValidationError: true);

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame(FiscalDocumentIntent::REJECTED, $intent->status);
        $this->assertStringContainsString('esquema NUC', (string) $intent->last_reconciliation_error);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseMissing('stock_reservations', ['source_type' => 'fiscal_document_intent', 'source_id' => $intent->id, 'status' => 'active']);
    }

    public function test_digifact_http_400_without_a_structured_provider_rejection_remains_unknown(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response(['message' => 'Solicitud no confirmada'], 400),
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'Solicitud no confirmada');
    }

    public function test_digifact_http_200_without_fiscal_authorization_remains_unknown(): void
    {
        [$business, $user, $product, $settings] = $this->realDigifactInvoiceContext();
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);

        Http::fake([
            '*v2/transform/nuc_json*' => Http::response(['code' => 200, 'message' => 'Solicitud recibida'], 200),
        ]);

        $this->submitRealDigifactInvoice($user, $product);

        $this->assertAmbiguousDigifactIntent($business, $product, 'No se pudo identificar la autorización FEL');
    }

    public function test_pos_only_completes_an_invoice_when_the_backend_supplies_a_finalized_fel_print_sale(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString("if (effectiveDocumentType === 'invoice' && !felPrintSaleId)", $source);
        $this->assertStringContainsString('Conserva la operación y no la reenvíes.', $source);
        $this->assertStringContainsString("route('fiscal-intents.provisional-receipt.accept', provisionalIntent.id)", $source);
        $this->assertStringContainsString('Guardar venta e imprimir comprobante temporal', $source);
        $this->assertStringContainsString('La constancia provisional no es factura ni documento tributario.', $source);
        $this->assertStringContainsString('watchClassicFel(submittedAt', $source);
        $this->assertStringNotContainsString('provisionalIntent.receiptUrl', $source);
        $this->assertStringContainsString("if (effectiveDocumentType === 'invoice' && felPrintSaleId)", $source);
    }

    public function test_pos_emits_opt_in_timing_marks_without_changing_fel_completion_guards(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));
        $controller = file_get_contents(app_path('Http/Controllers/SaleController.php'));
        $invoiceService = file_get_contents(app_path('Services/Fel/Providers/Digifact/DigifactInvoiceService.php'));

        $this->assertStringContainsString('performance.now()', $source);
        $this->assertStringContainsString('requestAnimationFrame', $source);
        $this->assertStringContainsString('pos_trace_id', $source);
        $this->assertStringContainsString('trace_id: printTraceId ?? posTrace?.id ?? null', $source);
        $this->assertStringContainsString("'trace_id' => ['nullable', 'uuid']", $controller);
        $this->assertStringContainsString('destination_get_finished', $controller);
        $this->assertStringContainsString("'pos_trace_id' => \$posTraceId", $invoiceService);
        $this->assertStringContainsString('traceId: $posTraceId', $controller);
        $this->assertStringContainsString('certification_http_completed', $invoiceService);
        $this->assertStringContainsString("route('sales.trace.timing')", $source);
        $this->assertStringContainsString("if (effectiveDocumentType === 'invoice' && !felPrintSaleId)", $source);
        $traceBuffer = Str::before(Str::after($source, 'function createPosTraceBuffer('), 'function observePosPrintLoad(');
        $jsonHeaders = Str::before(Str::after($source, 'async function sendFrozenPosCheckout('), 'body: envelope.body');
        $csrf = Str::before(Str::after($source, 'function posCsrfHeaders()'), 'function cleanPaymentDetails(');
        $this->assertStringContainsString('...posCsrfHeaders()', $traceBuffer);
        $this->assertStringContainsString('...posCsrfHeaders()', $jsonHeaders);
        $this->assertMatchesRegularExpression("/XSRF-TOKEN=.*?'X-XSRF-TOKEN'.*?meta\[name=/s", $csrf);
        $this->assertStringContainsString('keepalive: true', $traceBuffer);
        $this->assertStringContainsString("window.addEventListener('pagehide', flush)", $traceBuffer);
        $this->assertStringContainsString('if (events.length === 8) flush();', $traceBuffer);
        $this->assertStringContainsString('window.setTimeout(flush, 650)', $traceBuffer);
        foreach (['success', 'error', 'finish'] as $phase) {
            $this->assertStringContainsString("tracePosSale('inertia_on_{$phase}'", $source);
            $this->assertStringContainsString("tracePosSale('json_on_{$phase}'", $source);
        }
        $this->assertMatchesRegularExpression("/tracePosSale\('inertia_on_finish'\);\s*finishCheckout\(\);/", $source);
        $this->assertStringContainsString('setPendingPrintUrl(jsonPrint.url);', $source);
        $this->assertMatchesRegularExpression('/if \(!jsonPrint\.url \|\| jsonPrint\.replayed [^\n]+\) \{\s*jsonPrint\.popup\?\.close\(\);\s*\} else \{\s*try \{\s*jsonPrint\.popup\.location\.replace\(jsonPrint\.url\);/s', $source);
        $this->assertStringContainsString("popup.document.readyState === 'complete'", $source);
        $this->assertStringContainsString("observePosPrintLoad(jsonPrint.popup, () => tracePosSale('print_document_loaded', traceId))", $source);
        $printGuard = file_get_contents(resource_path('views/sales/partials/fel-print-guard.blade.php'));
        $this->assertStringContainsString('qr?.complete && qr.naturalWidth > 0', $printGuard);
        $this->assertMatchesRegularExpression("/window\.addEventListener\('load', \(\) => \{\s*if \(canPrint\(\)\) \{\s*button.disabled = false;\s*print\(\);/", $printGuard);
        $this->assertStringNotContainsString('setTimeout', $printGuard);
    }

    private function realDigifactInvoiceContext(): array
    {
        [$business, $user] = $this->tenant(
            country: 'GT',
            modules: ['pos', 'cash_register', 'fel_gt'],
            allowInvoices: true,
        );
        $settings = $this->felSettings($business);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'fel_department' => 'Huehuetenango',
            'fel_municipality' => 'Huehuetenango',
            'fel_postal_code' => '13001',
        ]);
        $this->assertSame('13001', GuatemalaPostalCodes::forLocation(
            $branch->fel_department,
            $branch->fel_municipality,
        ));
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);

        return [$business, $user, $product, $settings];
    }

    private function submitRealDigifactInvoice(User $user, Product $product, bool $expectsValidationError = false): void
    {
        $response = $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload(
                $product,
                quantity: 1,
                total: 100,
                documentType: 'invoice',
                customer: [
                    'name' => 'Consumidor Final',
                    'doc_type' => 'CF',
                    'doc_number' => 'CF',
                    'country' => 'GT',
                    'consumidor_final' => true,
                ],
            ))
            ->assertRedirect(route('sales.create'));

        if ($expectsValidationError) {
            $response->assertSessionHasErrors();

            return;
        }

        $response->assertSessionHasNoErrors()->assertSessionHas('warning');
    }

    private function assertAmbiguousDigifactIntent(Business $business, Product $product, string $error): void
    {
        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->firstOrFail();

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $this->assertStringContainsString($error, (string) $intent->last_reconciliation_error);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_items', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('stock_reservations', [
            'source_type' => 'fiscal_document_intent',
            'source_id' => $intent->id,
            'product_id' => $product->id,
            'status' => 'active',
            'quantity' => 1,
        ]);
        $this->assertSame(10.0, (float) ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('product_id', $product->id)
            ->value('stock'));
    }

    private function mockPosFiscalStatus(string $status): void
    {
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('buildIntentPayload')->once()->andReturn([
            'Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')],
        ]);
        if ($status === FiscalDocumentIntent::PENDING) {
            $invoice->shouldNotReceive('certifyIntent');
        } else {
            $dispatch = $invoice->shouldReceive('certifyIntent')->once();
            match ($status) {
                FiscalDocumentIntent::CERTIFIED, FiscalDocumentIntent::FINALIZED => $dispatch->andReturnUsing($this->successfulIntentCertification('FEL-WAITING-LOCAL-FINALIZATION')),
                FiscalDocumentIntent::REJECTED => $dispatch->andThrow(new FelProviderRejectedException(
                    'Rechazo fiscal explícito.', responsePayload: ['code' => 'REJECTED'],
                )),
                default => $dispatch->andThrow(new FelException('Timeout de certificación simulado.')),
            };
        }
        if ($status === FiscalDocumentIntent::FINALIZED) {
            $invoice->shouldReceive('extractCertificationIdentifiers')->once()
                ->andReturn(['uuid' => 'FEL-WAITING-LOCAL-FINALIZATION', 'series' => 'A', 'number' => '1']);
        }

        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldNotReceive('findByInternalReference');
        $service = Mockery::mock(FiscalDocumentIntentService::class, [$invoice, $reconciliation])->makePartial();
        if ($status === FiscalDocumentIntent::PENDING) {
            // Pause the checkout between creating its durable hold and claiming the dispatch.
            $service->shouldReceive('certify')->once()->andReturnUsing(fn (FiscalDocumentIntent $intent) => $intent);
        } elseif ($status === FiscalDocumentIntent::CERTIFIED) {
            $service->shouldReceive('finalize')->once()->andThrow(new \RuntimeException('Finalización local interrumpida.'));
        }
        $this->app->instance(DigifactInvoiceService::class, $invoice);
        $this->app->instance(FiscalDocumentIntentService::class, $service);
    }

    private function assertPosFiscalStatus(string $status, FiscalDocumentIntent $intent): void
    {
        if ($status === FiscalDocumentIntent::PENDING) {
            $this->assertSame($status, $intent->status);
            $this->assertTrue($intent->certification_send_ready);
            $this->assertNull($intent->certification_dispatched_at);
            $this->assertNull($intent->certification_dispatch);

            return;
        }

        $this->assertFalse($intent->certification_send_ready);
        $this->assertNotNull($intent->certification_dispatched_at);
        $dispatch = $intent->certification_dispatch;
        $this->assertSame($intent->internal_reference, $dispatch['reference']);
        if ($status === FiscalDocumentIntent::RETRYABLE) {
            // Model a legacy retryable record without removing the durable dispatch.
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
            $intent->update([
                'status' => FiscalDocumentIntent::RETRYABLE,
                'negative_reconciliation_count' => 3,
                'last_reconciliation_result' => ['outcome' => 'not_found', 'response' => ['found' => false]],
            ]);
            $this->assertSame($status, app(FiscalDocumentIntentService::class)->certify($intent)->status);
            $this->assertSame($dispatch, $intent->fresh()->certification_dispatch);
        }
        $this->assertSame($status, $intent->status);
        $this->assertNull($intent->finalized_sale_id);
        if ($status === FiscalDocumentIntent::CERTIFIED) {
            $this->assertNotNull($intent->certified_at);
            $this->assertSame('FEL-WAITING-LOCAL-FINALIZATION', data_get($intent->certification_dispatch_response, 'RESPONSE.0.UUID'));
            $this->assertSame('Finalización local interrumpida.', $intent->last_finalization_error);
        } elseif ($status === FiscalDocumentIntent::REJECTED) {
            $this->assertSame(['code' => 'REJECTED'], $intent->certification_dispatch_response);
        }
    }

    private function provisionalCashReceiptFixture(): array
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['fel_gt', 'pos', 'cash_register'], allowInvoices: true);
        $this->felSettings($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $this->openCashRegister($business, $user);
        $intent = $this->unknownFiscalIntent($business, $user);
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $intent->update([
            'cash_register_session_id' => $session->id,
            'fiscal_payload' => DigifactRecoveryEvidence::payload(),
            'operation_payload' => [
                'sale' => [
                    'business_id' => $business->id,
                    'branch_id' => $intent->branch_id,
                    'customer_name' => 'Consumidor Final',
                    'customer_doc_type' => 'CF',
                    'customer_doc_number' => 'CF',
                    'customer_country' => 'GT',
                    'subtotal_before_discount' => 100,
                    'discount_amount' => 0,
                    'total' => 100,
                    'payment_method' => 'cash',
                    'is_credit_sale' => false,
                    'document_type' => 'invoice',
                    'created_by' => $user->id,
                ],
                'items' => [[
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 1,
                    'unit_price' => 100,
                    'original_price' => 100,
                    'unit_cost' => 50,
                    'total_cost' => 50,
                    'profit_amount' => 50,
                    'total' => 100,
                    'total_before_discount' => 100,
                    'total_after_discount' => 100,
                    'discount_amount' => 0,
                ]],
                'payments' => [['method' => 'cash', 'amount' => 100]],
                'cash_register_session_id' => $session->id,
            ],
        ]);
        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $intent->branch_id,
            'product_id' => $product->id,
            'source_type' => 'fiscal_document_intent',
            'source_id' => $intent->id,
            'quantity' => 1,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        return [$business, $user, $intent, $product, $session];
    }

    private function unknownFiscalIntent(Business $business, User $user, bool $sendReady = false): FiscalDocumentIntent
    {
        return FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => BranchInventory::defaultBranchForBusiness($business)->id,
            'created_by' => $user->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => 'FIS-UNKNOWN-'.strtoupper(uniqid()),
            'idempotency_key' => 'unknown-intent-'.uniqid(),
            'status' => $sendReady ? FiscalDocumentIntent::PENDING : FiscalDocumentIntent::UNKNOWN,
            'certification_send_ready' => $sendReady,
            'operation_payload' => [],
            'fiscal_payload' => ['Header' => ['IssuedDateTime' => '2026-10-30T15:33:25-06:00']],
            'next_reconciliation_at' => now()->addMinutes(5),
        ]);
    }

    private function assertUnfinalizedFelCancellation(array $providerResponse, string $expectedStatus): void
    {
        [$business, $user] = $this->tenant(country: 'GT', modules: ['pos', 'fel_gt'], role: 'owner', allowInvoices: true);
        $settings = $this->felSettings($business);
        $settings->update(['token' => 'cached-token', 'token_expires_at' => now()->addHour()]);
        Permissions::assignDirectPermissions($user, [Permissions::SALES_CANCEL]);
        $sale = $this->invoiceSale($business);
        $sale->update([
            'certification_status' => 'certified',
            'fel_uuid' => 'FEL-CANCEL-'.uniqid(),
            'fel_issued_at' => now('America/Guatemala'),
        ]);
        $document = ElectronicDocument::create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'status' => 'certified',
            'uuid' => $sale->fel_uuid,
            'issued_at' => $sale->fel_issued_at,
            'request_payload' => ['Seller' => ['TaxID' => '5888492'], 'Buyer' => ['TaxID' => $sale->customer_doc_number ?: 'CF']],
        ]);
        $sale->update(['electronic_document_id' => $document->id]);
        config(['digifact.cancel_invoice_enabled' => true]);
        Http::fake(['*CancelFelGT' => Http::response($providerResponse)]);

        $this->actingAs($user)
            ->post(route('sales.cancel', $sale), [
                'reason' => 'Error fiscal de prueba',
                'idempotency_key' => 'fel-cancel-no-finalize-'.uniqid(),
            ])
            ->assertSessionHasErrors('sale');

        $cancellationRequest = FelCancellationRequest::query()
            ->where('business_id', $business->id)
            ->where('electronic_document_id', $document->id)
            ->sole();

        $this->assertSame($expectedStatus, $cancellationRequest->status);
        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertSame(0, StockMovement::query()->where('business_id', $business->id)->where('type', 'sale_cancel')->count());
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->where('type', 'sale_cash_cancel')->count());
        $this->assertSame(0, CustomerAccountMovement::query()->where('sale_id', $sale->id)->where('type', 'cancellation')->count());
    }

    private function tenant(
        string $country = 'GT',
        array $modules = [],
        string $role = 'cashier',
        bool $allowManualPrice = false,
        bool $allowReceipts = true,
        bool $allowInvoices = false,
        bool $enableCredits = false,
        ?bool $enableCreditReservations = null,
        string $pricingScope = 'global',
        bool $allowNegativeStock = false,
        bool $reserveStockOnCreditReservations = true,
        bool $showOtherBranchesStockInPos = false,
    ): array
    {
        $business = Business::create([
            'name' => 'Blunk Test',
            'slug' => 'blunk-test-'.uniqid(),
            'currency' => 'GTQ',
            'country' => $country,
            'is_active' => true,
        ]);

        TenantSetting::create([
            'business_id' => $business->id,
            'use_product_images' => true,
            'max_users' => 10,
            'use_branches' => false,
            'products_shared_across_branches' => true,
            'pricing_scope' => $pricingScope,
            'allow_manual_price' => $allowManualPrice,
            'remember_last_customer_product_price' => false,
            'enable_credit_sales' => $enableCredits,
            'enable_credit_reservations' => $enableCreditReservations ?? $enableCredits,
            'allow_negative_stock' => $allowNegativeStock,
            'show_other_branches_stock_in_pos' => $showOtherBranchesStockInPos,
            'reserve_stock_on_credit_reservations' => $reserveStockOnCreditReservations,
            'allow_receipts' => $allowReceipts,
            'allow_invoices' => $allowInvoices,
        ]);

        foreach (array_unique($modules) as $module) {
            TenantModule::create([
                'business_id' => $business->id,
                'module' => $module,
                'is_enabled' => true,
                'enabled_at' => now(),
            ]);
        }

        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => $role,
            'is_active' => true,
            'is_super_admin' => false,
            // This shared fixture exercises existing cross-branch flows; SEC-1
            // makes that authority explicit rather than relying on a role name.
            'all_branches_access' => true,
        ]);
        Permissions::assignRole($user, $role);

        return [$business, $user];
    }

    private function product(Business $business, string $name = 'Producto test', int $stock = 10, float $salePrice = 100): Product
    {
        $product = Product::create([
            'business_id' => $business->id,
            'name' => $name,
            'code' => 'SKU-'.uniqid(),
            'cost_price' => round($salePrice / 2, 2),
            'sale_price' => $salePrice,
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $branch = BranchInventory::defaultBranch($business->id);

        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['stock' => $stock],
        );

        PriceType::query()
            ->where('business_id', $business->id)
            ->update(['is_default' => false]);

        $priceType = PriceType::updateOrCreate(
            ['business_id' => $business->id, 'name' => 'General'],
            ['is_default' => true, 'is_active' => true],
        );

        ProductPrice::query()->updateOrCreate(
            ['business_id' => $business->id, 'product_id' => $product->id, 'price_type_id' => $priceType->id],
            ['price' => $salePrice, 'is_active' => true],
        );

        return $product;
    }

    private function productRecord(Business $business, array $overrides = []): array
    {
        return [
            'business_id' => $business->id,
            'category_id' => $overrides['category_id'] ?? null,
            'name' => $overrides['name'] ?? 'Producto existente',
            'code' => $overrides['code'] ?? 'CODE-'.uniqid(),
            'barcode' => $overrides['barcode'] ?? null,
            'cost_price' => $overrides['cost_price'] ?? 50,
            'sale_price' => $overrides['sale_price'] ?? 100,
            'stock' => $overrides['stock'] ?? 0,
            'min_stock' => $overrides['min_stock'] ?? 0,
            'is_active' => $overrides['is_active'] ?? true,
        ];
    }

    private function productFormPayload(array $overrides = []): array
    {
        return [
            'idempotency_key' => $overrides['idempotency_key'] ?? (string) Str::uuid(),
            'name' => $overrides['name'] ?? 'Producto nuevo',
            'code' => $overrides['code'] ?? 'NEW-'.uniqid(),
            'barcode' => $overrides['barcode'] ?? null,
            'cost_price' => $overrides['cost_price'] ?? 50,
            'sale_price' => $overrides['sale_price'] ?? 100,
            'stock' => $overrides['stock'] ?? 0,
            'min_stock' => $overrides['min_stock'] ?? 0,
            'location' => $overrides['location'] ?? null,
            'is_active' => $overrides['is_active'] ?? true,
            'category_name' => $overrides['category_name'] ?? null,
            'prices' => $overrides['prices'] ?? [],
        ];
    }

    private function openCashRegister(Business $business, User $user): void
    {
        CashRegisterSession::create([
            'business_id' => $business->id,
            'branch_id' => BranchInventory::activeBranch($business->id)->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'opening_amount' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);
    }

    private function invoiceSale(Business $business, ?Branch $branch = null): Sale
    {
        $branch ??= BranchInventory::defaultBranchForBusiness($business);
        $product = $this->product($business, stock: 10, salePrice: 100);
        $sale = Sale::create([
            'business_id' => $business->id,
            'business_number' => 1,
            'branch_id' => $branch->id,
            'customer_name' => 'Consumidor Final',
            'customer_doc_type' => 'CF',
            'customer_doc_number' => 'CF',
            'customer_address' => 'Ciudad',
            'customer_country' => 'GT',
            'subtotal_before_discount' => 100,
            'discount_amount' => 0,
            'total' => 100,
            'payment_method' => 'cash',
            'document_type' => 'invoice',
            'status' => 'completed',
        ]);

        SaleItem::create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 100,
            'unit_cost' => 50,
            'total_before_discount' => 100,
            'total_after_discount' => 100,
            'total' => 100,
            'discount_amount' => 0,
        ]);

        return $sale->refresh();
    }

    private function felSettings(Business $business, bool $enabled = true): TenantFelSetting
    {
        $settings = TenantFelSetting::create([
            'business_id' => $business->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'enabled' => $enabled,
            'issuer_tax_id' => '5888492', 'issuer_name' => 'Razón Social de Prueba, S.A.',
            'username' => 'TESTUSER',
            'password' => 'secret',
            'test_base_url' => 'https://testnucgt.digifact.com/api',
            'production_base_url' => null,
            'establishment_code' => '1',
            'establishment_name' => 'Casa Matriz',
            'establishment_address' => 'Ciudad',
            'establishment_postal_code' => '01001',
            'establishment_municipality' => 'Guatemala',
            'establishment_department' => 'Guatemala',
            'establishment_country' => 'GT',
            'affiliate_type' => 'GEN',
        ]);

        TenantFelPhrase::create([
            'business_id' => $business->id,
            'tenant_fel_setting_id' => $settings->id,
            'data_identifier' => '1',
            'phrase_type' => '1',
            'scenario_code' => '2',
            'type_data' => '1',
            'type_value' => '1',
            'scenario_data' => '1',
            'scenario_value' => '2',
        ]);

        BranchInventory::defaultBranchForBusiness($business)->update([
            'department' => 'Guatemala',
            'municipality' => 'Guatemala',
            'fel_establishment_code' => '1',
            'fel_establishment_name' => 'Casa Matriz',
            'fel_address' => 'Ciudad',
            'fel_postal_code' => '01001',
            'fel_municipality' => 'Guatemala',
            'fel_department' => 'Guatemala',
            'fel_country' => 'GT',
        ]);

        return $settings;
    }

    private function setConfirmedFelBranchLocation(Business $business): Branch
    {
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'department' => 'Huehuetenango',
            'municipality' => 'Huehuetenango',
            'fel_department' => 'Huehuetenango',
            'fel_municipality' => 'Huehuetenango',
            'fel_postal_code' => '13001',
        ]);

        $this->assertTrue(GuatemalaLocations::isValidDepartment($branch->fel_department));
        $this->assertTrue(GuatemalaLocations::isValidMunicipality($branch->fel_department, $branch->fel_municipality));
        $this->assertSame('13001', GuatemalaPostalCodes::confirmed()['Huehuetenango']['Huehuetenango']);
        $this->assertSame('13001', GuatemalaPostalCodes::forLocation($branch->fel_department, $branch->fel_municipality));

        return $branch->refresh();
    }

    private function salePayload(
        Product $product,
        int|string $quantity,
        float $total,
        string $documentType = 'receipt',
        ?array $customer = null,
        ?array $items = null,
        ?array $discount = null,
        array $itemOverrides = [],
    ): array {
        $items ??= [
            ['product' => $product, 'quantity' => $quantity],
        ];

        return [
            'idempotency_key' => 'test-sale-'.str_replace('.', '-', uniqid('', true)),
            'document_type' => $documentType,
            'customer' => $customer,
            'items' => array_map(function (array $item) use ($itemOverrides) {
                /** @var Product $product */
                $product = $item['product'];
                unset($item['product']);

                return [
                    'product_id' => $product->id,
                    ...$item,
                    ...$itemOverrides,
                ];
            }, $items),
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => $total,
                ],
            ],
            'discount' => $discount,
        ];
    }

    private function reservationPreviewFingerprint(array $salePayload): string
    {
        return $this->postJson(route('credits.invoice-preview'), [
            'reservation_invoice_version' => 2,
            'customer_id' => $salePayload['customer']['id'],
            'items' => $salePayload['items'],
            'discount' => $salePayload['discount'] ?? null,
        ])->assertOk()->json('data.fingerprint');
    }

    private function creditPayload(Product $product, int $quantity): array
    {
        $this->verifiedNitLookup(
            Business::query()->findOrFail($product->business_id),
            'Cliente crédito',
        );

        return [
            'idempotency_key' => 'test-credit-'.str_replace('.', '-', uniqid('', true)),
            'customer' => [
                'name' => 'Cliente crédito',
                'doc_type' => 'NIT',
                'doc_number' => '57289085',
                'address' => 'Ciudad',
                'phone' => '5555-5555',
            ],
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_price' => (float) $product->sale_price,
                ],
            ],
            'note' => 'Reserva a crédito',
        ];
    }

    private function creditReservation(Business $business, Branch $branch, Product $product, int $quantity): CreditReceiptLine
    {
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente crédito',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'country' => 'GT',
        ]);

        $receipt = CreditReceipt::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'customer_name' => 'Cliente crédito',
            'customer_doc_type' => 'NIT',
            'customer_doc_number' => '57289085',
            'receipt_number' => 1,
            'status' => 'pending',
            'subtotal' => $quantity * (float) $product->sale_price,
            'discount_amount' => 0,
            'total' => $quantity * (float) $product->sale_price,
            'pending_total' => $quantity * (float) $product->sale_price,
        ]);

        return CreditReceiptLine::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'credit_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->code,
            'quantity' => $quantity,
            'qty_reserved' => $quantity,
            'qty_pending' => $quantity,
            'unit_price' => $product->sale_price,
            'line_total' => $quantity * (float) $product->sale_price,
            'pending_total' => $quantity * (float) $product->sale_price,
            'status' => 'pending',
        ]);
    }

    private function creditPaymentForPrint(User $user): CustomerCreditPayment
    {
        $business = Business::query()->findOrFail($user->business_id);
        $this->verifiedNitLookup($business, 'Cliente recibo');
        $product = $this->product($business, stock: 10, salePrice: 100);
        $payload = $this->salePayload($product, quantity: 1, total: 100, customer: [
            'name' => 'Cliente recibo',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
        ]);
        $payload['payment_condition'] = 'credit';
        $payload['payments'] = [];

        $this->actingAs($user)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $sale = Sale::query()
            ->where('business_id', $business->id)
            ->latest('id')
            ->firstOrFail();

        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'test-payment-print-fixture',
            'customer_id' => $sale->customer_id,
            'amount' => 25,
            'payment_method' => 'bank_transfer',
        ])->assertSessionHasNoErrors();

        return CustomerCreditPayment::query()
            ->where('business_id', $business->id)
            ->latest('id')
            ->firstOrFail();
    }

    private function verifiedNitLookup(Business $business, string $name, string $docNumber = '57289085'): void
    {
        CustomerTaxLookup::query()->updateOrCreate(
            [
                'business_id' => $business->id,
                'country' => 'GT',
                'doc_type' => 'NIT',
                'doc_number' => $docNumber,
            ],
            [
                'name' => $name,
                'provider' => 'digifact',
                'raw_response' => ['NIT' => $docNumber, 'NOMBRE' => $name],
                'last_lookup_at' => now(),
            ],
        );
    }

    private function mockResilientIntentCertification(string $uuid): void
    {
        $digifact = Mockery::mock(DigifactInvoiceService::class);
        $digifact->shouldReceive('buildIntentPayload')->once()->andReturn([
            'Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')],
        ]);
        $digifact->shouldReceive('certifyIntent')->once()->andReturn([
            'request_payload' => [],
            'response_payload' => ['RESPONSE' => [['UUID' => $uuid, 'Serie' => 'A', 'Numero' => '1']]],
            'identifiers' => ['uuid' => $uuid, 'series' => 'A', 'number' => '1', 'certification_date' => now()],
            'issued_at' => now(),
        ]);
        $digifact->shouldReceive('extractCertificationIdentifiers')->andReturn([
            'uuid' => $uuid,
            'series' => 'A',
            'number' => '1',
            'certification_date' => now(),
        ]);
        $this->app->instance(DigifactInvoiceService::class, $digifact);
    }

    private function mockRealIntentPayload(callable $certifyIntent): void
    {
        $digifact = Mockery::mock(DigifactInvoiceService::class, [app(DigifactNucJsonBuilder::class)])->makePartial();
        $digifact->shouldReceive('certifyIntent')->andReturnUsing($certifyIntent);
        $digifact->shouldReceive('extractCertificationIdentifiers')->andReturnUsing(
            fn (array $response): array => [
                'uuid' => data_get($response, 'RESPONSE.0.UUID'),
                'series' => data_get($response, 'RESPONSE.0.Serie'),
                'number' => data_get($response, 'RESPONSE.0.Numero'),
                'certification_date' => now(),
            ],
        );
        $this->app->instance(DigifactInvoiceService::class, $digifact);
        $this->app->forgetInstance(FiscalDocumentIntentService::class);
    }

    private function successfulIntentCertification(string $uuid): callable
    {
        return fn (): array => [
            'request_payload' => [],
            'response_payload' => ['RESPONSE' => [['UUID' => $uuid, 'Serie' => 'A', 'Numero' => '1']]],
            'identifiers' => ['uuid' => $uuid, 'series' => 'A', 'number' => '1', 'certification_date' => now()],
            'issued_at' => now(),
        ];
    }
}
