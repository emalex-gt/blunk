<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Supplier;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\BranchInventory;
use App\Support\CashRegister;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PurchaseTransferAsyncSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->withoutVite();
        Permissions::syncDefaults();
    }

    public function test_purchase_create_page_does_not_send_full_product_catalog(): void
    {
        [$business, $user] = $this->tenant('purchases', ['purchases']);
        $this->product($business, 'Bomba de agua');
        $this->product($business, 'Filtro de aceite');

        $this->actingAs($user)
            ->get(route('purchases.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchases/Create')
                ->where('products', []));
    }

    public function test_transfer_create_page_does_not_send_full_product_catalog(): void
    {
        [$business, $user] = $this->tenant('stock_manager', ['branches']);
        $this->product($business, 'Bomba de agua');

        $this->actingAs($user)
            ->get(route('inventory.transfers.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Transfers/Create')
                ->where('products', []));
    }

    public function test_disabled_branch_operation_rejects_new_transfers_and_keeps_history(): void
    {
        [$business, $owner] = $this->tenant('owner', ['branches', 'inventory']);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => false]);

        $this->actingAs($owner)->get(route('inventory.transfers.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_create', false)->where('branches_enabled', false));
        $this->get(route('inventory.transfers.create'))->assertForbidden();
        $this->getJson(route('inventory.transfers.products.search'))->assertForbidden();
        $this->postJson(route('inventory.transfers.store'))->assertForbidden();
        $this->postJson(route('operation-drafts.store'), ['type' => 'transfer', 'payload' => ['items' => []]])->assertForbidden();
    }

    public function test_transfer_cancellation_permission_is_backfilled_for_existing_system_roles(): void
    {
        $permission = Permission::query()->where('key', Permissions::INVENTORY_TRANSFERS_CANCEL)->firstOrFail();
        $roles = Role::query()
            ->whereNull('business_id')
            ->whereIn('key', ['owner', 'admin', 'stock_manager'])
            ->get();

        $this->assertCount(3, $roles);
        $roles->each(fn (Role $role) => $role->permissions()->detach($permission->id));

        $migration = require database_path('migrations/2026_11_21_000001_grant_inventory_transfer_cancellation_permission_to_system_roles.php');
        $migration->up();

        foreach ($roles as $role) {
            $this->assertTrue($role->fresh()->permissions()->whereKey($permission->id)->exists());
        }
    }

    public function test_purchase_product_search_is_limited_and_tenant_scoped(): void
    {
        [$business, $user] = $this->tenant('purchases', ['purchases']);
        [$otherBusiness] = $this->tenant('purchases', ['purchases'], 'Other tenant');

        foreach (range(1, 35) as $index) {
            $this->product($business, "Bomba {$index}", "BOMBA-{$index}");
        }
        $this->product($otherBusiness, 'Bomba otro tenant', 'BOMBA-OTRO');

        $response = $this->actingAs($user)
            ->getJson(route('purchases.products.search', ['q' => 'Bomba', 'limit' => 30]))
            ->assertOk()
            ->json('products');

        $this->assertCount(30, $response);
        $this->assertNotContains('BOMBA-OTRO', collect($response)->pluck('code')->all());
    }

    public function test_transfer_product_search_is_limited_tenant_scoped_and_includes_source_availability(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['branches']);
        [$otherBusiness] = $this->tenant('stock_manager', ['branches'], 'Other tenant');
        $product = $this->product($business, 'Bomba traslado', 'TR-1');
        $this->product($otherBusiness, 'Bomba traslado otro tenant', 'TR-OTRO');

        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => 12,
        ]);

        $products = $this->actingAs($user)
            ->getJson(route('inventory.transfers.products.search', [
                'q' => 'Bomba traslado',
                'source_branch_id' => $branch->id,
            ]))
            ->assertOk()
            ->json('products');

        $this->assertCount(1, $products);
        $this->assertSame($product->id, $products[0]['id']);
        $this->assertSame(12.0, (float) $products[0]['stock']);
        $this->assertSame(12.0, (float) $products[0]['available_stock']);
    }

    public function test_purchase_hydrates_products_by_ids_for_drafts(): void
    {
        [$business, $user] = $this->tenant('purchases', ['purchases']);
        $product = $this->product($business, 'Hidratado compra', 'HYD-P');

        $this->actingAs($user)
            ->getJson(route('purchases.products.search', ['ids' => (string) $product->id]))
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id);
    }

    public function test_purchase_hydrates_suppliers_by_ids_for_drafts(): void
    {
        [$business, $user] = $this->tenant('purchases', ['purchases']);
        $supplier = Supplier::query()->create([
            'business_id' => $business->id,
            'name' => 'Proveedor fuera de lista inicial',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->getJson(route('purchases.suppliers.search', ['ids' => (string) $supplier->id]))
            ->assertOk()
            ->assertJsonPath('suppliers.0.id', $supplier->id)
            ->assertJsonPath('suppliers.0.name', 'Proveedor fuera de lista inicial');
    }

    public function test_purchase_and_transfer_create_sources_require_explicit_confirmation(): void
    {
        $purchaseSource = file_get_contents(resource_path('js/Pages/Purchases/Create.tsx'));
        $transferSource = file_get_contents(resource_path('js/Pages/Inventory/Transfers/Create.tsx'));

        $this->assertStringContainsString('¿Has revisado la información de esta compra?', $purchaseSource);
        $this->assertStringContainsString('Sí, guardar compra', $purchaseSource);
        $this->assertStringContainsString('onSubmit={(event) => event.preventDefault()}', $purchaseSource);
        $this->assertStringContainsString('onClick={() => submit()}', $purchaseSource);
        $this->assertStringContainsString('Los productos saldrán de:', $transferSource);
        $this->assertStringContainsString('Los productos llegarán a:', $transferSource);
        $this->assertStringContainsString('fromBranch?.name', $transferSource);
        $this->assertStringContainsString('toBranch?.name', $transferSource);
        $this->assertStringContainsString('¿Confirmas que deseas realizar este traslado?', $transferSource);
        $this->assertStringContainsString('Confirmar traslado', $transferSource);
        $this->assertStringContainsString('onClick={requestTransferConfirmation}', $transferSource);
        $this->assertStringContainsString('onClick={submit}', $transferSource);
        $this->assertStringContainsString('onClick={requestTransferConfirmation}', $transferSource);
    }

    public function test_purchase_create_source_uses_readable_purchase_search_and_cart_layout(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Purchases/Create.tsx'));

        $this->assertStringContainsString('min-[1180px]:grid-cols-2', $source);
        $this->assertStringNotContainsString('lg:grid-cols-3 xl:grid-cols-4', $source);
        $this->assertStringContainsString('line-clamp-2', $source);
        $this->assertStringContainsString('Costo actual', $source);
        $this->assertStringContainsString('Último costo', $source);
        $this->assertStringContainsString('Costo unitario', $source);
        $this->assertStringContainsString('Subtotal', $source);
        $this->assertStringContainsString('purchaseDetailsExpanded', $source);
        $this->assertStringContainsString('Guardar datos', $source);
        $this->assertStringContainsString('Editar datos', $source);
        $this->assertStringContainsString('Datos de compra', $source);
        $this->assertStringNotContainsString('min-h-0 flex-1 overflow-y-auto p-4', $source);
    }

    public function test_purchase_quantity_control_reserves_readable_space_beside_its_increment_buttons(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Purchases/Create.tsx'));

        $this->assertStringContainsString('sm:grid-cols-[160px_minmax(0,1fr)_auto]', $source);
        $this->assertStringContainsString('xl:grid-cols-[160px_minmax(0,1fr)_auto]', $source);
        $this->assertStringContainsString("inputMode={item.product.allow_decimal_quantity ? 'decimal' : 'numeric'}", $source);
    }

    public function test_stock_menu_points_to_paginated_stock_index_not_full_catalog_quick_page(): void
    {
        $source = file_get_contents(resource_path('js/Layouts/AuthenticatedLayout.tsx'));

        $this->assertStringContainsString("href: route('stock.index')", $source);
        $this->assertStringNotContainsString("href: route('stock.quick')", $source);
    }

    public function test_pos_source_has_cash_change_and_temporary_manual_price_state(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Sales/POS.tsx'));

        $this->assertStringContainsString("const [cashReceived, setCashReceived] = useState('');", $source);
        $this->assertStringContainsString('const cashPaymentAmount = useMemo(', $source);
        $this->assertStringContainsString('Efectivo recibido', $source);
        $this->assertStringContainsString('Cambio', $source);
        $this->assertStringContainsString('type ManualPriceDraft = {', $source);
        $this->assertStringContainsString('const [manualPriceDraft, setManualPriceDraft]', $source);
        $this->assertStringContainsString('function closeManualPriceModal()', $source);
        $this->assertStringContainsString('function resetLinePrice(lineId: string)', $source);
        $this->assertStringContainsString('onClick={applyManualPriceDraft}', $source);
    }

    public function test_transfer_hydrates_products_by_ids_for_drafts(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['branches']);
        $product = $this->product($business, 'Hidratado traslado', 'HYD-T');

        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => 5,
        ]);

        $this->actingAs($user)
            ->getJson(route('inventory.transfers.products.search', [
                'ids' => (string) $product->id,
                'source_branch_id' => $branch->id,
            ]))
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.available_stock', '5');
    }

    public function test_transfer_moves_a_decimal_quantity_once_between_the_authorized_branches(): void
    {
        [$business, $user, $from] = $this->tenant('stock_manager', ['branches', 'inventory']);
        $to = Branch::query()->create(['business_id' => $business->id, 'name' => 'Destino decimal', 'code' => 'DEC-DST', 'is_active' => true]);
        $product = $this->product($business, 'Producto traslado decimal', 'TR-DECIMAL');
        $product->update(['allow_decimal_quantity' => true]);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $from->id, 'product_id' => $product->id, 'stock' => '10.5000']);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $to->id, 'product_id' => $product->id, 'stock' => '2.2500']);

        $payload = [
            'idempotency_key' => 'transfer-decimal-exact',
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1.1250']],
        ];

        $this->actingAs($user)->post(route('inventory.transfers.store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('inventory.transfers.store'), [...$payload, 'items' => [[
            'product_id' => $product->id,
            'quantity' => '1.125',
        ]]])->assertSessionHasNoErrors();

        $this->assertSame('9.3750', ProductBranchStock::query()->where('branch_id', $from->id)->where('product_id', $product->id)->value('stock'));
        $this->assertSame('3.3750', ProductBranchStock::query()->where('branch_id', $to->id)->where('product_id', $product->id)->value('stock'));
        $this->assertSame(1, DB::table('inventory_transfers')->where('business_id', $business->id)->count());
        $this->assertSame(2, StockMovement::query()->where('product_id', $product->id)->count());
    }

    public function test_transfer_rejects_fractional_quantity_for_integer_product_without_side_effects(): void
    {
        [$business, $user, $from] = $this->tenant('stock_manager', ['branches', 'inventory']);
        $to = Branch::query()->create(['business_id' => $business->id, 'name' => 'Destino entero', 'code' => 'INT-DST', 'is_active' => true]);
        $product = $this->product($business, 'Producto traslado entero', 'TR-INTEGER');
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $from->id, 'product_id' => $product->id, 'stock' => 10]);

        $this->actingAs($user)->post(route('inventory.transfers.store'), [
            'idempotency_key' => 'transfer-integer-reject',
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'items' => [['product_id' => $product->id, 'quantity' => '0.7500']],
        ])->assertSessionHasErrors('quantity');

        $this->assertSame(0, DB::table('inventory_transfers')->where('business_id', $business->id)->count());
        $this->assertSame(0, StockMovement::query()->where('product_id', $product->id)->count());
    }

    public function test_stock_index_uses_operational_async_search_source(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Stock/Index.tsx'));

        $this->assertStringContainsString("route('stock.products.search')", $source);
        $this->assertStringContainsString("route('stock.adjustments.store')", $source);
        $this->assertStringContainsString('Ajustar stock', $source);
        $this->assertStringContainsString('Confirmar ajuste', $source);
        $this->assertStringContainsString('Nota / motivo', $source);
        $this->assertStringNotContainsString('<table', $source);
    }

    public function test_stock_index_opens_without_product_catalog_payload(): void
    {
        [$business, $user] = $this->tenant('stock_manager', ['inventory']);
        foreach (range(1, 30) as $index) {
            $this->product($business, "Stock inicial {$index}", "INI-{$index}");
        }

        $this->actingAs($user)
            ->get(route('stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stock/Index')
                ->missing('products')
                ->where('can_adjust_stock', true)
                ->where('allow_negative_stock', false));
    }

    public function test_stock_product_search_is_limited_tenant_scoped_branch_scoped_and_returns_availability(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['inventory']);
        [$otherBusiness] = $this->tenant('stock_manager', ['inventory'], 'Other stock tenant');
        $otherBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal secundaria',
            'is_active' => true,
        ]);
        $lastProduct = null;

        foreach (range(1, 30) as $index) {
            $product = $this->product($business, "Stock paginado {$index}", "ST-{$index}", "BAR-{$index}");
            $lastProduct = $product;
            ProductBranchStock::query()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'stock' => $index,
            ]);
        }

        $this->product($otherBusiness, 'Stock paginado otro tenant', 'ST-OTRO', 'BAR-OTRO');
        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $otherBranch->id,
            'product_id' => $lastProduct->id,
            'stock' => 99,
        ]);

        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $lastProduct->id,
            'source_type' => 'manual_test',
            'source_id' => 1,
            'quantity' => 7,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $products = $this->actingAs($user)
            ->getJson(route('stock.products.search', ['q' => 'Stock paginado', 'limit' => 50]))
            ->assertOk()
            ->json('products');

        $this->assertCount(30, $products);
        $this->assertNotContains('ST-OTRO', collect($products)->pluck('code')->all());

        $barcodeResult = $this->actingAs($user)
            ->getJson(route('stock.products.search', ['q' => 'BAR-30']))
            ->assertOk()
            ->json('products.0');

        $this->assertSame('ST-30', $barcodeResult['code']);
        $this->assertSame(30.0, (float) $barcodeResult['physical_stock']);
        $this->assertSame(7.0, (float) $barcodeResult['reserved_stock']);
        $this->assertSame(23.0, (float) $barcodeResult['available_stock']);

        $this->assertSame([], $this->actingAs($user)
            ->getJson(route('stock.products.search', ['q' => 'ST-OTRO']))
            ->assertOk()
            ->json('products'));
    }

    public function test_stock_adjustment_increases_stock_creates_row_and_movement(): void
    {
        [$business, $user] = $this->tenant('stock_manager', ['inventory']);
        $product = $this->product($business, 'Producto sin fila stock', 'NEW-STOCK');

        $response = $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-increase',
                'product_id' => $product->id,
                'type' => 'increase',
                'quantity' => 5,
                'note' => 'Conteo físico inicial',
            ])
            ->assertOk()
            ->json();

        $this->assertSame(0.0, (float) $response['previous_stock']);
        $this->assertSame(5.0, (float) $response['new_stock']);
        $this->assertSame(5.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertDatabaseHas('stock_movements', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'type' => 'entry',
            'note' => 'Conteo físico inicial',
        ]);
    }

    public function test_stock_adjustment_decrease_validates_available_stock_and_negative_policy(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['inventory']);
        $product = $this->product($business, 'Producto reservado', 'RES-1');
        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => 10,
        ]);
        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'source_type' => 'manual_test',
            'source_id' => 1,
            'quantity' => 7,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-decrease-block',
                'product_id' => $product->id,
                'type' => 'decrease',
                'quantity' => 5,
                'note' => 'Merma por daño',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        TenantSetting::query()->where('business_id', $business->id)->update(['allow_negative_stock' => true]);

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-decrease-allow',
                'product_id' => $product->id,
                'type' => 'decrease',
                'quantity' => 5,
                'note' => 'Merma por daño',
            ])
            ->assertOk()
            ->assertJsonPath('product.physical_stock', '5');

        $this->assertDatabaseHas('stock_movements', [
            'business_id' => $business->id,
            'product_id' => $product->id,
            'type' => 'exit',
            'quantity' => -5,
        ]);
    }

    public function test_stock_adjustment_validates_note_quantity_permission_and_tenant(): void
    {
        [$business, $user] = $this->tenant('stock_manager', ['inventory']);
        [$otherBusiness] = $this->tenant('stock_manager', ['inventory'], 'Other adjust tenant');
        $product = $this->product($business, 'Producto ajuste', 'ADJ-1');
        $otherProduct = $this->product($otherBusiness, 'Producto otro negocio', 'ADJ-OTHER');

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-zero',
                'product_id' => $product->id,
                'type' => 'increase',
                'quantity' => 0,
                'note' => 'Nota válida',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-note',
                'product_id' => $product->id,
                'type' => 'increase',
                'quantity' => 1,
                'note' => 'No',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-other-tenant',
                'product_id' => $otherProduct->id,
                'type' => 'increase',
                'quantity' => 1,
                'note' => 'Intento otro tenant',
            ])
            ->assertNotFound();

        $viewer = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_active' => true,
            'current_branch_id' => BranchInventory::defaultBranch($business->id)->id,
        ]);
        Permissions::assignDirectPermissions($viewer, [Permissions::INVENTORY_VIEW]);

        $this->actingAs($viewer)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-forbidden',
                'product_id' => $product->id,
                'type' => 'increase',
                'quantity' => 1,
                'note' => 'Sin permiso ajuste',
            ])
            ->assertForbidden();
    }

    public function test_stock_adjustment_rejects_fractional_quantities_and_uses_whole_unit_spinner_steps(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['inventory']);
        $product = $this->product($business, 'Producto ajuste entero', 'ADJ-WHOLE');
        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => 7,
        ]);

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-fractional',
                'product_id' => $product->id,
                'type' => 'increase',
                'quantity' => 0.25,
                'note' => 'Intento fraccionario',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(7.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->where('branch_id', $branch->id)->value('stock'));
        $this->assertSame(0, StockMovement::query()->where('product_id', $product->id)->count());

        $source = file_get_contents(resource_path('js/Pages/Stock/Index.tsx'));
        $this->assertStringContainsString("inputMode={selectedProduct.allow_decimal_quantity ? 'decimal' : 'numeric'}", $source);
        $this->assertStringContainsString('quantityError(quantity, selectedProduct)', $source);
    }

    public function test_stock_adjustment_preserves_four_decimal_quantities_for_decimal_products(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['inventory']);
        $product = $this->product($business, 'Producto decimal', 'ADJ-DECIMAL');
        $product->update(['allow_decimal_quantity' => true]);
        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => '10.5000',
        ]);

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-decimal-in',
                'product_id' => $product->id,
                'type' => 'increase',
                'quantity' => '0.1250',
                'note' => 'Entrada decimal válida',
            ])
            ->assertOk()
            ->assertJsonPath('new_stock', '10.625');

        $this->actingAs($user)
            ->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'test-stock-adjust-decimal-out',
                'product_id' => $product->id,
                'type' => 'decrease',
                'quantity' => '1.5000',
                'note' => 'Salida decimal válida',
            ])
            ->assertOk()
            ->assertJsonPath('new_stock', '9.125');

        $this->assertSame('9.1250', ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->value('stock'));
        $this->assertSame('0.1250', StockMovement::query()->where('product_id', $product->id)->where('type', 'entry')->value('quantity'));
        $this->assertSame('-1.5000', StockMovement::query()->where('product_id', $product->id)->where('type', 'exit')->value('quantity'));
    }

    public function test_stock_adjustment_idempotency_treats_equivalent_decimal_formats_as_one_operation(): void
    {
        [$business, $user, $branch] = $this->tenant('stock_manager', ['inventory']);
        $product = $this->product($business, 'Producto decimal idempotente', 'ADJ-IDEM-DECIMAL');
        $product->update(['allow_decimal_quantity' => true]);
        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => '1.0000',
        ]);

        $payload = [
            'idempotency_key' => 'test-stock-adjust-decimal-idempotency',
            'product_id' => $product->id,
            'type' => 'increase',
            'quantity' => '0.75',
            'note' => 'Ajuste decimal idempotente',
        ];

        $this->actingAs($user)->postJson(route('stock.adjustments.store'), $payload)->assertOk();
        $this->actingAs($user)->postJson(route('stock.adjustments.store'), [...$payload, 'quantity' => '0.7500'])->assertOk();

        $this->assertSame('1.7500', ProductBranchStock::query()
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->value('stock'));
        $this->assertSame(1, StockMovement::query()->where('product_id', $product->id)->count());
    }

    public function test_purchase_cancellation_records_a_cash_refund_only_when_explicitly_declared(): void
    {
        [$business, $user, $branch] = $this->tenant('owner', ['purchases', 'cash_register']);
        $product = $this->product($business, 'Compra anulable', 'PURCHASE-CANCEL');
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['stock' => 2],
        );
        $session = CashRegisterSession::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'opening_amount' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);
        $purchase = Purchase::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'business_number' => 401,
            'status' => 'completed',
            'total' => 45,
            'payment_method' => 'cash',
            'paid_from_cash' => true,
            'cash_register_session_id' => $session->id,
            'created_by' => $user->id,
        ]);
        PurchaseItem::query()->create([
            'business_id' => $business->id,
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_cost' => 45,
            'previous_cost' => 10,
            'new_average_cost' => 45,
            'total' => 45,
        ]);
        CashRegister::recordMovement($session, 'purchase_cash', -45, 'purchase', $purchase->id, 'Compra desde caja', $user->id);

        $this->actingAs($user)
            ->post(route('purchases.cancel', $purchase), ['reason' => 'Proveedor devolvió el efectivo', 'cash_refunded' => true])
            ->assertRedirect();

        $this->assertDatabaseHas('cash_movements', [
            'cash_register_session_id' => $session->id,
            'reference_type' => 'purchase',
            'reference_id' => $purchase->id,
            'type' => 'purchase_cash_cancel',
            'amount' => '45.00',
        ]);
        $this->assertSame(0.0, CashRegister::expectedCash($session->id));
        $this->assertSame('cancelled', $purchase->fresh()->status);
        $this->assertSame(1, CashMovement::query()->where('type', 'purchase_cash_cancel')->count());
    }

    public function test_purchase_cancellation_without_cash_refund_does_not_create_cash_inflow(): void
    {
        [$business, $user, $branch] = $this->tenant('owner', ['purchases', 'cash_register']);
        $product = $this->product($business, 'Compra sin devolución', 'PURCHASE-NO-REFUND');
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['stock' => 1],
        );
        $session = CashRegisterSession::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'opening_amount' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);
        $purchase = Purchase::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'business_number' => 402,
            'status' => 'completed',
            'total' => 45,
            'payment_method' => 'cash',
            'paid_from_cash' => true,
            'cash_register_session_id' => $session->id,
            'created_by' => $user->id,
        ]);
        PurchaseItem::query()->create([
            'business_id' => $business->id,
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_cost' => 45,
            'previous_cost' => 10,
            'new_average_cost' => 45,
            'total' => 45,
        ]);
        CashRegister::recordMovement($session, 'purchase_cash', -45, 'purchase', $purchase->id, 'Compra desde caja', $user->id);

        $this->actingAs($user)
            ->post(route('purchases.cancel', $purchase), ['reason' => 'Inventario revertido sin devolución de efectivo'])
            ->assertRedirect();

        $this->assertDatabaseMissing('cash_movements', [
            'reference_type' => 'purchase',
            'reference_id' => $purchase->id,
            'type' => 'purchase_cash_cancel',
        ]);
        $this->assertSame(-45.0, CashRegister::expectedCash($session->id));
        $this->assertSame('cancelled', $purchase->fresh()->status);
    }

    private function tenant(string $role, array $modules, string $name = 'Tenant async'): array
    {
        $business = Business::query()->create([
            'name' => $name,
            'country' => 'GT',
            'currency' => 'GTQ',
            'is_active' => true,
        ]);

        TenantSetting::query()->create([
            'business_id' => $business->id,
            'use_branches' => true,
            'allow_receipts' => true,
            'allow_invoices' => false,
        ]);

        foreach ($modules as $module) {
            TenantModule::query()->create([
                'business_id' => $business->id,
                'module' => $module,
                'is_enabled' => true,
                'enabled_at' => now(),
            ]);
        }

        $branch = BranchInventory::defaultBranch($business->id);
        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => $role,
            'is_active' => true,
            'current_branch_id' => $branch->id,
            'all_branches_access' => true,
        ]);
        Permissions::assignRole($user, $role);

        return [$business, $user, $branch];
    }

    private function product(Business $business, string $name, ?string $code = null, ?string $barcode = null): Product
    {
        return Product::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'code' => $code ?? uniqid('P-'),
            'barcode' => $barcode,
            'cost_price' => 10,
            'sale_price' => 20,
            'stock' => 0,
            'min_stock' => 0,
            'is_active' => true,
        ]);
    }
}
