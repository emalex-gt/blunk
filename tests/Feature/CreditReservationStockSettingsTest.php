<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Customer;
use App\Models\FiscalDocumentIntent;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\TenantModule;
use App\Models\User;
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Support\Credits;
use App\Support\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CreditReservationStockSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_effective_settings_restore_only_open_pending_quantities_across_branches(): void
    {
        $business = $this->tenant();
        $otherBusiness = $this->tenant(true);
        [$branch, $product] = $this->stock($business, 'Central');
        [$otherBranch] = $this->stock($business, 'Norte', $product);
        [$foreignBranch, $foreignProduct] = $this->stock($otherBusiness, 'Otra empresa');

        $pending = $this->line($business, $branch, $product);
        $partial = $this->line($business, $otherBranch, $product, 'partially_invoiced', '1.2345', '1.1000', '0.4000');
        $invoiced = $this->line($business, $branch, $product, 'invoiced', '0.0000', '2.5000');
        $cancelled = $this->line($business, $branch, $product, 'cancelled', '0.0000', '0.0000', '2.5000');
        $closedReceipt = $this->line($business, $branch, $product, receiptStatus: 'cancelled');
        $foreign = $this->line($otherBusiness, $foreignBranch, $foreignProduct);
        $foreign->update(['qty_reserved' => '0.5000']);

        $partialReceipt = $partial->receipt()->firstOrFail();
        $linePendingTotal = $partial->fresh()->pending_total;
        $receiptPendingTotal = $partialReceipt->pending_total;
        $saveAndCheckPendingTotals = function (
            bool $reservations = true,
            bool $reserve = true,
            array $modules = ['credits'],
        ) use ($business, $partial, $partialReceipt, $linePendingTotal, $receiptPendingTotal): void {
            $this->saveSettings($business, reservations: $reservations, reserve: $reserve, modules: $modules)
                ->assertSessionHasNoErrors();
            $this->assertSame($linePendingTotal, $partial->fresh()->pending_total);
            $this->assertSame($receiptPendingTotal, $partialReceipt->fresh()->pending_total);
        };

        $saveAndCheckPendingTotals(reserve: false);
        $this->assertSame('0.0000', $pending->fresh()->qty_reserved);
        $saveAndCheckPendingTotals();
        $saveAndCheckPendingTotals();

        $this->assertSame('2.5000', $pending->fresh()->qty_reserved);
        $this->assertSame('1.2345', $partial->fresh()->qty_reserved);
        $this->assertSame('1.1000', $partial->fresh()->qty_invoiced);
        $this->assertSame('0.4000', $partial->fresh()->qty_cancelled);
        $this->assertSame('0.0000', $invoiced->fresh()->qty_reserved);
        $this->assertSame('0.0000', $cancelled->fresh()->qty_reserved);
        $this->assertSame('0.0000', $closedReceipt->fresh()->qty_reserved);
        $this->assertSame('0.5000', $foreign->fresh()->qty_reserved);
        $this->assertEquals(2.5, StockAvailability::reservedStock($product, null, $branch->id));
        $this->assertEquals(1.2345, StockAvailability::reservedStock($product, null, $otherBranch->id));
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('sales', 0);

        $saveAndCheckPendingTotals(reserve: false);
        $this->assertSame('0.0000', $pending->fresh()->qty_reserved);
        $this->assertSame('0.0000', $partial->fresh()->qty_reserved);
        $saveAndCheckPendingTotals();
        $this->assertSame('1.2345', $partial->fresh()->qty_reserved);

        $saveAndCheckPendingTotals(reservations: false);
        $this->assertSame('0.0000', $pending->fresh()->qty_reserved);
        $saveAndCheckPendingTotals();
        $this->assertSame('2.5000', $pending->fresh()->qty_reserved);

        $saveAndCheckPendingTotals(modules: ['pos']);
        $this->assertSame('0.0000', $pending->fresh()->qty_reserved);
        $saveAndCheckPendingTotals();
        $this->assertSame('2.5000', $pending->fresh()->qty_reserved);
        $this->assertSame('0.5000', $foreign->fresh()->qty_reserved);
    }

    public function test_activation_includes_other_holds_and_rolls_back_all_changes_on_a_deficit(): void
    {
        $business = $this->tenant();
        [$branch, $product] = $this->stock($business, 'Central');
        [$otherBranch] = $this->stock($business, 'Norte', $product);
        $pending = $this->line($business, $branch, $product);
        $otherPending = $this->line($business, $otherBranch, $product);
        $hold = StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $otherBranch->id,
            'product_id' => $product->id,
            'source_type' => 'fiscal_document_intent',
            'source_id' => 1,
            'quantity' => '8.1250',
            'status' => 'active',
        ]);

        $this->saveSettings($business, modules: ['credits', 'pos'])->assertSessionHasErrors('reserve_stock_on_credit_reservations');
        $error = session('errors')->first('reserve_stock_on_credit_reservations');
        $this->assertStringContainsString('Norte', $error);
        $this->assertStringContainsString($product->name, $error);
        $this->assertStringContainsString('0.6250', $error);
        $this->assertFalse($business->tenantSetting()->firstOrFail()->reserve_stock_on_credit_reservations);
        $this->assertFalse($business->tenantSetting()->firstOrFail()->allow_negative_stock);
        $this->assertDatabaseMissing('tenant_modules', ['business_id' => $business->id, 'module' => 'pos']);
        $this->assertSame('0.0000', $pending->fresh()->qty_reserved);
        $this->assertSame('0.0000', $otherPending->fresh()->qty_reserved);
        $this->assertSame('active', $hold->fresh()->status);

        $this->saveSettings($business, negative: true)->assertSessionHasNoErrors();
        $this->assertSame('2.5000', $pending->fresh()->qty_reserved);
        $this->assertSame('2.5000', $otherPending->fresh()->qty_reserved);
        $this->assertEquals('10.0000', ProductBranchStock::query()->where('branch_id', $otherBranch->id)->value('stock'));
        $this->assertDatabaseCount('stock_reservations', 1);
    }

    public function test_reversals_restore_pending_quantities_without_reserving_stock_when_disabled(): void
    {
        $business = $this->tenant();
        [$branch, $product] = $this->stock($business, 'Central');

        foreach ([false, true] as $useLegacyReversal) {
            $line = $this->line($business, $branch, $product, 'invoiced', '0.0000', '2.5000');
            $sale = Sale::query()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'payment_method' => 'cash',
                'document_type' => 'receipt',
                'status' => 'cancelled',
                'total' => '25.00',
            ]);
            $allocation = CreditReceiptLineInvoice::query()->create([
                'business_id' => $business->id,
                'credit_receipt_line_id' => $line->id,
                'sale_id' => $sale->id,
                'quantity' => '2.5000',
                'amount' => '25.00',
            ]);

            for ($attempt = 0; $attempt < 2; $attempt++) {
                DB::transaction(function () use ($sale, $useLegacyReversal) {
                    Credits::lockInventoryConfiguration($sale->business_id, creditMutation: true);
                    $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);

                    if ($useLegacyReversal) {
                        Credits::restoreSaleReservationInvoices($sale);
                    } else {
                        app(CreditReservationInvoiceAllocationService::class)->reverseSale($sale);
                    }
                });
            }

            $this->assertSame('0.0000', $line->fresh()->qty_invoiced);
            $this->assertSame('2.5000', $line->fresh()->qty_pending);
            $this->assertSame('0.0000', $line->fresh()->qty_reserved);
            $this->assertSame('25.00', $line->fresh()->pending_total);
            $this->assertSame('pending', $line->receipt()->firstOrFail()->status);
            $this->assertNotNull($allocation->fresh()->reversed_at);
        }
    }

    public function test_disabling_keeps_stock_backing_a_pending_fiscal_intent(): void
    {
        $business = $this->tenant(true);
        [$branch, $product] = $this->stock($business, 'Central');
        $line = $this->line($business, $branch, $product);
        $line->update(['qty_reserved' => '2.5000']);
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => 'fel-test-'.uniqid(),
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => ['credit_line_ids' => [$line->id]],
        ]);

        $this->saveSettings($business, reserve: false)->assertSessionHasErrors('reserve_stock_on_credit_reservations');
        $this->assertTrue($business->tenantSetting()->firstOrFail()->reserve_stock_on_credit_reservations);
        $this->assertSame('2.5000', $line->fresh()->qty_reserved);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->fresh()->status);

        $intent->update(['status' => FiscalDocumentIntent::REJECTED]);
        $this->saveSettings($business, reserve: false)->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $line->fresh()->qty_reserved);
    }

    public function test_activation_counts_the_fiscal_overlap_once_and_rolls_it_back_on_a_real_deficit(): void
    {
        $business = $this->tenant();
        [$branch, $product] = $this->stock($business, 'Central');
        $line = $this->line($business, $branch, $product);
        $branchStock = ProductBranchStock::query()->where('branch_id', $branch->id)->where('product_id', $product->id)->sole();
        $branchStock->update(['stock' => '9.0000']);

        $payload = [
            'sale' => ['customer_id' => $line->receipt->customer_id],
            'items' => [
                ['product_id' => $product->id, 'quantity' => '1.2500'],
                ['product_id' => $product->id, 'quantity' => '7.0000'],
            ],
            'credit_line_associations' => ['version' => 4, 'by_item_index' => [[
                'credit_line_id' => $line->id,
                'quantity' => '1.2500',
                'stock_reserved_quantity' => '0.0000',
            ], null]],
        ];
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => 'fel-overlap-'.uniqid(),
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => $payload,
        ]);
        $holdAttributes = [
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'source_type' => 'fiscal_document_intent',
            'source_id' => $intent->id,
            'status' => 'active',
        ];
        $overlap = StockReservation::query()->create($holdAttributes + ['quantity' => '1.2500']);
        $independent = StockReservation::query()->create($holdAttributes + ['quantity' => '7.0000']);

        $this->saveSettings($business)->assertSessionHasErrors('reserve_stock_on_credit_reservations');
        $this->assertStringContainsString('0.5000', session('errors')->first('reserve_stock_on_credit_reservations'));
        $this->assertSame('active', $overlap->fresh()->status);
        $this->assertSame('0.0000', $line->fresh()->qty_reserved);

        $branchStock->update(['stock' => '10.0000']);
        $this->saveSettings($business)->assertSessionHasNoErrors();
        $this->saveSettings($business)->assertSessionHasNoErrors();
        $this->assertSame('released', $overlap->fresh()->status);
        $this->assertSame('active', $independent->fresh()->status);
        $this->assertSame('7.0000', $independent->fresh()->quantity);
        $this->assertSame('2.5000', $line->fresh()->qty_reserved);
        $this->assertSame('0.5', StockAvailability::availableStockExact($product, null, $branch->id));
        $this->assertEquals($payload, $intent->fresh()->operation_payload);
    }

    private function tenant(bool $reserve = false): Business
    {
        $business = Business::query()->create([
            'name' => 'Empresa de prueba',
            'slug' => 'empresa-'.uniqid(),
            'country' => 'GT',
            'currency' => 'GTQ',
            'is_active' => true,
        ]);
        $business->tenantSetting()->create([
            'enable_credit_reservations' => true,
            'reserve_stock_on_credit_reservations' => $reserve,
            'allow_negative_stock' => false,
        ]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'credits', 'is_enabled' => true]);

        return $business;
    }

    private function stock(Business $business, string $branchName, ?Product $product = null): array
    {
        $branch = Branch::query()->create(['business_id' => $business->id, 'name' => $branchName, 'code' => $branchName, 'is_active' => true]);
        $product ??= Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Producto decimal',
            'code' => 'SKU-'.uniqid(),
            'sale_price' => '10.00',
            'cost_price' => '5.00',
            'stock' => '10.0000',
            'is_active' => true,
            'allow_decimal_quantity' => true,
        ]);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => '10.0000']);

        return [$branch, $product];
    }

    private function line(Business $business, Branch $branch, Product $product, string $status = 'pending', string $pending = '2.5000', string $invoiced = '0.0000', string $cancelled = '0.0000', ?string $receiptStatus = null): CreditReceiptLine
    {
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente de prueba', 'country' => 'GT']);
        $pendingTotal = bcadd(bcmul($pending, '10.00', 4), '0.005', 2);
        $receipt = CreditReceipt::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_number' => 'CF',
            'receipt_number' => CreditReceipt::query()->where('business_id', $business->id)->count() + 1,
            'status' => $receiptStatus ?? $status,
            'subtotal' => '25.00',
            'total' => '25.00',
            'pending_total' => $pendingTotal,
        ]);

        return $receipt->lines()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => bcadd(bcadd($pending, $invoiced, 4), $cancelled, 4),
            'qty_reserved' => '0.0000',
            'qty_invoiced' => $invoiced,
            'qty_cancelled' => $cancelled,
            'qty_pending' => $pending,
            'unit_price' => '10.00',
            'line_total' => '25.00',
            'pending_total' => $pendingTotal,
            'status' => $status,
        ]);
    }

    private function saveSettings(Business $business, bool $reservations = true, bool $reserve = true, bool $negative = false, array $modules = ['credits']): \Illuminate\Testing\TestResponse
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true, 'is_active' => true]);

        return $this->actingAs($admin)->from(route('super-admin.tenants.edit', $business))->put(route('super-admin.tenants.update', $business), [
            'name' => $business->name,
            'slug' => $business->slug,
            'country' => 'GT',
            'is_active' => true,
            'max_users' => 10,
            'receipt_format' => 'ticket',
            'allow_receipts' => true,
            'allow_invoices' => false,
            'enable_credit_reservations' => $reservations,
            'reserve_stock_on_credit_reservations' => $reserve,
            'allow_negative_stock' => $negative,
            'modules' => $modules,
        ]);
    }
}
