<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Business;
use App\Models\Branch;
use App\Models\CashRegisterSession;
use App\Models\Customer;
use App\Models\PreSale;
use App\Models\PreSaleItem;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Purchase;
use App\Models\RoutePreSaleCollection;
use App\Models\RoutePreparationBatch;
use App\Models\RouteVisit;
use App\Models\RouteWorkDay;
use App\Models\RouteZone;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Supplier;
use App\Models\TenantSetting;
use App\Models\TenantModule;
use App\Models\User;
use App\Services\Routes\RoutePreparationBatchService;
use App\Services\Routes\RoutePreparationDocuments;
use App\Services\Routes\RoutePreparationDocumentSnapshot;
use App\Services\Routes\RouteGlobalOperationsService;
use App\Services\BranchAccessService;
use App\Services\Routes\RoutePreSalePreparationService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class RoutePreparationBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permissions::syncDefaults();
    }

    public function test_closed_presale_edit_updates_reservations_before_global_preparation(): void
    {
        [$business, $branch, $user, $preSale, $item, $product] = $this->preSale('invoice');
        $this->attachVisitForClosedEdit($preSale);
        $originalSubmission = $preSale->submitted_at;
        $stockMovements = StockMovement::query()->count();
        $extra = $product->replicate()->fill(['code' => 'EXTRA-'.uniqid()]);
        $extra->save();
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $extra->id, 'stock' => 10]);
        $payload = ['idempotency_key' => 'edit-closed-presale', 'items' => [
            ['product_id' => $product->id, 'quantity' => 5],
            ['product_id' => $extra->id, 'quantity' => 2],
        ]];

        $this->actingAs($user)->get(route('routes.pre-sales.closed-edit', $preSale))
            ->assertInertia(fn (Assert $page) => $page->component('Routes/Mobile/Visit')->where('closedEdit', true));
        $this->get(route('routes.pre-sales.show', $preSale))
            ->assertInertia(fn (Assert $page) => $page->where('canEditClosedPreSale', true));
        $this->get(route('routes.global-operations.index'))
            ->assertInertia(fn (Assert $page) => $page->where('can_edit_closed_pre_sales', true)
                ->where('preparation_preview.sellers.0.pre_sales.0.editable_before_preparation', true));
        $this->post(route('routes.pre-sales.closed-edit.save', $preSale), $payload)
            ->assertRedirect(route('routes.pre-sales.show', $preSale))->assertSessionHasNoErrors();
        $this->assertSame('140.00', $preSale->fresh()->total);
        $this->assertDatabaseHas('stock_reservations', ['source_id' => $preSale->id, 'product_id' => $extra->id, 'status' => 'active', 'quantity' => 2]);
        $this->assertDatabaseHas('operation_idempotency_keys', [
            'user_id' => $user->id, 'operation_type' => 'route_closed_pre_sale_edit', 'result_id' => (string) $preSale->id,
        ]);
        $this->post(route('routes.pre-sales.closed-edit.save', $preSale), [
            'idempotency_key' => 'closed-edit-insufficient-stock', 'items' => [['product_id' => $product->id, 'quantity' => 11]],
        ])->assertSessionHasErrors();
        $this->assertSame('140.00', $preSale->fresh()->total);
        $this->assertDatabaseHas('stock_reservations', ['source_item_id' => $item->id, 'status' => 'active', 'quantity' => 5]);
        $this->assertSame(2, $preSale->items()->count());
        $this->post(route('routes.pre-sales.closed-edit.save', $preSale), [
            'idempotency_key' => 'edit-closed-remove-and-reduce',
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'discount' => 3]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('77.00', $preSale->fresh()->total);
        $this->assertTrue($originalSubmission->equalTo($preSale->fresh()->submitted_at));
        $this->assertSame('closed', $preSale->workDay->fresh()->status);
        $this->assertDatabaseHas('stock_reservations', ['source_item_id' => $item->id, 'status' => 'active', 'quantity' => 4]);
        $this->assertDatabaseHas('stock_reservations', ['source_id' => $preSale->id, 'product_id' => $extra->id, 'status' => 'released']);
        $this->assertDatabaseHas('product_branch_stocks', ['branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => 10]);
        $this->assertSame($stockMovements, StockMovement::query()->count());

        app(RouteGlobalOperationsService::class)->prepareAll($user, 'prepare-after-closed-edit');
        $this->assertDatabaseHas('pre_sale_items', ['id' => $item->id, 'picked_quantity' => 4, 'total' => 77]);
        $this->post(route('routes.pre-sales.closed-edit.save', $preSale), [
            ...$payload, 'idempotency_key' => 'edit-after-preparation',
        ])->assertSessionHasErrors('pre_sale');
    }

    public function test_closed_presale_edit_enforces_scope_permissions_and_commercial_state(): void
    {
        [$business, $branch, $owner, $preSale, , $product] = $this->preSale('invoice');
        $this->attachVisitForClosedEdit($preSale);
        $url = route('routes.pre-sales.closed-edit.save', $preSale);
        $payload = ['idempotency_key' => 'protected-closed-pre-sale', 'items' => [['product_id' => $product->id, 'quantity' => 4]]];
        $cashier = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id]);
        Permissions::assignRole($cashier, 'cashier');
        $this->actingAs($cashier)->post($url, $payload)->assertForbidden();

        [, , $otherTenant] = $this->preSale('invoice');
        $this->actingAs($otherTenant)->post($url, $payload)->assertForbidden();
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'OTRA', 'is_active' => true]);
        $otherBranchOwner = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $otherBranch->id]);
        Permissions::assignRole($otherBranchOwner, 'owner');
        $this->actingAs($otherBranchOwner)->post($url, $payload)->assertForbidden();

        $preSale->update(['status' => PreSale::STATUS_CONVERTED, 'converted_at' => now()]);
        $this->actingAs($owner)->post($url, $payload)->assertSessionHasErrors('pre_sale');
        $preSale->update(['status' => PreSale::STATUS_SUBMITTED, 'converted_at' => null]);
        RoutePreSaleCollection::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'pre_sale_id' => $preSale->id,
            'collected_by' => $owner->id, 'recorded_by' => $owner->id, 'amount' => 60,
            'payment_method' => 'cash', 'collected_at' => now(), 'status' => 'captured', 'custody_status' => 'held_by_collector',
        ]);
        $this->post($url, [...$payload, 'idempotency_key' => 'closed-edit-with-linked-collection'])->assertSessionHasErrors('pre_sale');
        $this->assertSame('60.00', $preSale->fresh()->total);
        $this->assertDatabaseHas('stock_reservations', ['source_id' => $preSale->id, 'status' => 'active', 'quantity' => 3]);
    }

    public function test_closed_presale_edit_and_global_preparation_serialize_on_the_work_day(): void
    {
        $default = DB::getDefaultConnection();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $schema = 'route_edit_race_'.bin2hex(random_bytes(6));
        $original = config("database.connections.{$default}");
        $config = array_replace($original, ['search_path' => $schema]);
        config([
            'database.connections.route_edit_admin' => $original,
            'database.connections.route_edit_primary' => $config,
            'database.connections.route_edit_contender' => $config,
        ]);
        DB::connection('route_edit_admin')->statement('CREATE SCHEMA "'.$schema.'"');

        try {
            DB::usingConnection('route_edit_primary', function (): void {
                $this->artisan('migrate', ['--database' => 'route_edit_primary'])->assertExitCode(0);
                Permissions::syncDefaults();
                [, , $user, $preSale, $item, $product] = $this->preSale('invoice');
                $this->attachVisitForClosedEdit($preSale);
                $this->actingAs($user)->withoutExceptionHandling([ValidationException::class]);
                $contender = DB::connection('route_edit_contender');
                $contender->statement("SET lock_timeout = '250ms'");
                $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
                $edit = fn (string $key, int $quantity) => $this->postJson(route('routes.pre-sales.closed-edit.save', $preSale), [
                    'idempotency_key' => $key, 'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
                ]);
                $prepare = fn () => app(RouteGlobalOperationsService::class)->prepareAll($user, 'race-global-preparation');

                DB::transaction(function () use ($edit, $prepare): void {
                    $edit('race-edit-winner', 4)->assertRedirect();
                    $competing = DB::usingConnection('route_edit_contender', $prepare);
                    $this->assertEmpty($competing['processed']);
                    $this->assertCount(1, $competing['failed']);
                    $this->assertStringContainsString('55P03', $competing['failed'][0]['message']);
                    $this->assertStringContainsString('from "route_work_days"', strtolower($competing['failed'][0]['message']));
                });
                DB::transaction(function () use ($edit, $prepare): void {
                    $result = $prepare();
                    $this->assertCount(1, $result['processed']);
                    $this->assertRouteWorkDayLockTimeout(fn () => $edit('race-edit-contender', 6));
                });
                DB::usingConnection('route_edit_contender', fn () => $edit('race-edit-contender', 6))
                    ->assertUnprocessable()->assertJsonValidationErrors('pre_sale');
                $this->assertDatabaseHas('pre_sale_items', ['id' => $item->id, 'quantity' => 4, 'picked_quantity' => 4]);
                $this->assertDatabaseHas('stock_reservations', ['source_item_id' => $item->id, 'status' => 'active', 'quantity' => 4]);
                $this->assertDatabaseCount('route_preparation_batches', 1);
            });
        } finally {
            DB::purge('route_edit_contender');
            DB::purge('route_edit_primary');
            DB::connection('route_edit_admin')->statement('DROP SCHEMA "'.$schema.'" CASCADE');
            DB::purge('route_edit_admin');
        }
    }

    private function assertRouteWorkDayLockTimeout(callable $operation): void
    {
        try {
            DB::usingConnection('route_edit_contender', $operation);
            $this->fail('La operación concurrente debía esperar el bloqueo de la jornada.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->errorInfo[0]);
            $this->assertStringContainsString('from "route_work_days"', strtolower($exception->getSql()));
            $this->assertStringContainsString('for update', strtolower($exception->getSql()));
        }
    }

    private function attachVisitForClosedEdit(PreSale $preSale): void
    {
        $visit = RouteVisit::query()->create([
            'business_id' => $preSale->business_id,
            'branch_id' => $preSale->branch_id,
            'route_work_day_id' => $preSale->route_work_day_id,
            'route_zone_id' => $preSale->route_zone_id,
            'customer_id' => $preSale->customer_id,
            'seller_id' => $preSale->seller_id,
            'status' => 'with_pre_sale',
        ]);
        $preSale->update(['route_visit_id' => $visit->id]);
    }

    public function test_preparation_reports_share_order_and_keep_per_seller_products_and_totals(): void
    {
        [, , $user, $preSale] = $this->preSale('invoice');
        $result = app(RoutePreparationBatchService::class)->prepareAll($preSale->workDay, $user, 'document-order-by-seller');
        $batch = RoutePreparationBatch::query()->findOrFail($result->resultId);
        $snapshot = $batch->document_snapshot;
        $base = $snapshot['orders'][0];
        $product = $base['lines'][0];
        $snapshot['orders'] = [
            [...$base, 'pre_sale_id' => 3, 'seller' => ['id' => 2000, 'name' => 'Vendedor común'],
                'visit_order' => 1, 'total_amount' => '40.00', 'lines' => [[...$product, 'prepared_quantity' => '2.5000']]],
            [...$base, 'pre_sale_id' => 2, 'seller' => ['id' => 1000, 'name' => 'Vendedor común'],
                'visit_order' => 8, 'total_amount' => '20.00', 'lines' => [[...$product, 'prepared_quantity' => '2']]],
            [...$base, 'pre_sale_id' => 1, 'seller' => ['id' => 1000, 'name' => 'Vendedor común'],
                'visit_order' => 1, 'total_amount' => '50.00', 'lines' => [[...$product, 'prepared_quantity' => '10']]],
        ];
        $batch->document_snapshot = $snapshot;
        $document = app(RoutePreparationDocuments::class)->document($batch);
        $this->assertSame([1000, 2000], array_column(array_column($document['groups'], 'seller'), 'id'));
        $this->assertSame(['70.00', '40.00'], array_column($document['groups'], 'total'));
        $this->assertSame('12.0000', $document['groups'][0]['products'][0]['quantity']);
        $this->assertSame('2.5000', $document['groups'][1]['products'][0]['quantity']);
        $this->assertSame(1, $document['groups'][0]['client_count']);
        $this->assertSame('1020', RoutePreparationDocuments::quantity('1020'));
        $this->assertSame('1020', RoutePreparationDocuments::quantity('1020.0000'));

        foreach (['consolidated', 'receipts'] as $name) {
            $html = view("pdf.route-preparation-batches.{$name}", compact('batch', 'document'))->render();
            preg_match_all('/data-order="(\d+)"/', $html, $matches);
            $this->assertSame(['1', '2', '3'], $matches[1]);
            if ($name === 'receipts') {
                $this->assertStringContainsString('<td class="center">2.5</td>', $html);
            }
        }
        $products = view('pdf.route-preparation-batches.products', compact('batch', 'document'))->render();
        $this->assertStringContainsString('>12</td>', $products);
        $this->assertStringContainsString('>2.5</td>', $products);
    }

    public function test_sap_report_filters_original_order_lines_and_exports_the_same_numeric_values(): void
    {
        [$business, $branch, $owner, $order, $line, $product] = $this->preSale('invoice');
        $branchId = $branch->id;
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Sucursal restringida', 'code' => 'RESTRINGIDA', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$branchId], $branchId);
        $product->update(['code' => '000710', 'name' => 'Producto comercial']);
        $order->customer->update(['commercial_name' => 'Tienda de prueba', 'municipality' => 'Uspantán', 'department' => 'Quiché']);
        $sale = Sale::query()->create([
            'business_id' => $business->id, 'branch_id' => $branchId, 'customer_id' => $order->customer_id,
            'total' => '47.00', 'payment_status' => 'paid', 'amount_paid' => '47.00', 'credit_balance' => '0.00',
            'is_credit_sale' => false, 'payment_method' => 'cash', 'document_type' => 'receipt', 'created_by' => $owner->id,
        ]);
        $order->update(['status' => PreSale::STATUS_CONVERTED, 'submitted_at' => '2026-06-15 06:00:00', 'converted_sale_id' => $sale->id]);
        $line->update(['quantity' => '2.5000', 'picked_quantity' => '1.0000', 'unit_price' => '20.00', 'discount' => '3.00', 'total' => '47.00']);
        $unassociated = Product::query()->create(['business_id' => $business->id, 'name' => 'Producto sin compras', 'code' => '0009']);
        $order->items()->create(['business_id' => $business->id, 'product_id' => $unassociated->id,
            'quantity' => '1', 'unit_price' => '5.00', 'total' => '5.00']);
        $batch = RoutePreparationBatch::query()->create([
            'business_id' => $business->id, 'branch_id' => $branchId, 'route_work_day_id' => $order->route_work_day_id,
            'status' => 'completed', 'document_snapshot_version' => 1,
            'document_snapshot' => ['version' => 1, 'batch' => ['zone' => ['name' => 'Ruta histórica']], 'orders' => [[
                'pre_sale_id' => $order->id,
                'lines' => [['pre_sale_item_id' => $line->id, 'product' => ['id' => $product->id, 'name' => 'Producto histórico', 'code' => '000710']]],
            ]]],
        ]);
        $batch->preSales()->create(['pre_sale_id' => $order->id, 'status' => 'prepared']);
        $product->update(['code' => 'ACTUAL', 'name' => 'Producto renombrado']);

        $purchase = function (string $name, string $date, string $status, Branch $scope) use ($business, $product): Supplier {
            $supplier = Supplier::query()->create(['business_id' => $business->id, 'name' => $name]);
            $document = Purchase::query()->create(['business_id' => $business->id, 'branch_id' => $scope->id,
                'supplier_id' => $supplier->id, 'status' => $status, 'total' => 20]);
            $document->forceFill(['created_at' => $date])->save();
            $document->items()->create(['business_id' => $business->id, 'product_id' => $product->id,
                'product_name' => $product->name, 'quantity' => 2, 'unit_cost' => 10, 'previous_cost' => 10,
                'new_average_cost' => 10, 'total' => 20]);

            return $supplier;
        };
        $purchase('Proveedor anterior', '2026-05-01', 'completed', $branch);
        $purchase('Proveedor empate anterior', '2026-05-03', 'completed', $branch);
        $supplier = $purchase('=Proveedor vigente', '2026-05-03', 'completed', $branch);
        $purchase('Proveedor anulado', '2026-06-25', 'cancelled', $branch);
        $purchase('Proveedor restringido', '2026-06-26', 'completed', $otherBranch);

        foreach ([
            [PreSale::STATUS_DRAFT, '2026-06-15 12:00:00', $branchId],
            [PreSale::STATUS_CANCELLED, '2026-06-15 12:00:00', $branchId],
            [PreSale::STATUS_SUBMITTED, '2026-06-15 05:59:59', $branchId],
            [PreSale::STATUS_SUBMITTED, '2026-06-16 06:00:00', $branchId],
            [PreSale::STATUS_PICKED, '2026-06-16 05:59:59', $otherBranch->id],
            [PreSale::STATUS_PICKED, '2026-06-16 05:59:59', $branchId],
        ] as [$status, $date, $scopeId]) {
            $copy = $order->replicate();
            $copy->fill(['status' => $status, 'submitted_at' => $date, 'branch_id' => $scopeId, 'converted_sale_id' => null])->save();
            $copy->items()->create(['business_id' => $business->id, 'product_id' => $unassociated->id,
                'quantity' => 1, 'unit_price' => 5, 'total' => 5]);
        }
        [$foreignBusiness, $foreignBranch, , $foreignOrder] = $this->preSale('invoice');
        $foreignOrder->update(['submitted_at' => '2026-06-15 12:00:00']);
        $this->assertNotSame($business->id, $foreignBusiness->id);

        $filters = ['from' => '2026-06-15', 'to' => '2026-06-15'];
        $this->actingAs($owner->fresh())->get(route('routes.reports.sap', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Routes/Reports/Sap')->where('rows.total', 3));
        $this->get(route('routes.reports.sap', $filters + ['supplier' => 'none']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)->where('rows.data.0.1', 'Sin proveedor'));
        $selected = $filters + ['supplier' => $supplier->id];
        $this->get(route('routes.reports.sap', $selected))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.4', '000710')
                ->where('rows.data.0.5', '2.5')->where('rows.data.0.6', 'UNIDADES')->where('rows.data.0.7', '0.00')
                ->where('rows.data.0.8', 'Producto histórico')->where('rows.data.0.10', '47.00')
                ->where('rows.data.0.12', 'Ruta histórica')->where('rows.data.0.14', (string) $order->customer_id));

        $download = $this->get(route('routes.reports.sap.export', $selected))->assertOk()->assertDownload('reporte-sap.xlsx');
        $workbook = IOFactory::load($download->baseResponse->getFile()->getPathname());
        $sheet = $workbook->getActiveSheet();
        $this->assertSame(['No.', 'Proveedor', 'Casa', 'Fechapedido', 'Cod Prod', 'Cantidad', 'Presentacion', 'Tot Fard',
            'Producto', 'Precio', 'Total Q', 'Numero Pedido', 'Ruta', 'Vendedor', 'Codigo Cliente', 'Cliente', 'Municipio', 'Departamento'],
            $sheet->rangeToArray('A1:R1')[0]);
        $this->assertSame('A2', $sheet->getFreezePane());
        $this->assertSame('A1:R2', $sheet->getAutoFilter()->getRange());
        $this->assertSame('15/06/2026', $sheet->getCell('D2')->getFormattedValue());
        $this->assertSame('000710', $sheet->getCell('E2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());
        $this->assertSame($supplier->name, $sheet->getCell('B2')->getValue());
        foreach (['F2', 'H2', 'J2', 'K2'] as $cell) {
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($cell)->getDataType());
        }
        $this->assertEquals(2.5, $sheet->getCell('F2')->getValue());
        $this->assertEquals(0, $sheet->getCell('H2')->getValue());
        $this->assertEquals(47, $sheet->getCell('K2')->getValue());
        $workbook->disconnectWorksheets();

        foreach ([$otherBranch, $foreignBranch] as $forbidden) {
            $this->get(route('routes.reports.sap', $filters + ['branch_id' => $forbidden->id]))->assertForbidden();
            $this->get(route('routes.reports.sap.export', $filters + ['branch_id' => $forbidden->id]))->assertForbidden();
        }
        $cashier = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($cashier, 'cashier');
        $this->actingAs($cashier)->get(route('routes.reports.sap', $filters))->assertForbidden();
        $this->get(route('routes.reports.sap.export', $filters))->assertForbidden();
    }

    public function test_route_preparation_schema_preserves_compatible_defaults(): void
    {
        $this->assertTrue(Schema::hasColumn('tenant_settings', 'route_pre_sale_stock_deduction_timing'));
        $this->assertTrue(Schema::hasColumn('pre_sale_items', 'stock_deducted_quantity'));
        $this->assertTrue(Schema::hasTable('route_preparation_batches'));
        $this->assertTrue(Schema::hasTable('route_preparation_batch_pre_sales'));
        $this->assertTrue(Schema::hasColumn('route_preparation_batches', 'document_snapshot'));
        $this->assertTrue(Schema::hasColumn('route_preparation_batches', 'document_snapshot_version'));

        $business = Business::query()->create([
            'name' => 'Preparation defaults '.uniqid(),
            'slug' => 'preparation-defaults-'.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);

        $settings = TenantSetting::query()->create(['business_id' => $business->id])->fresh();

        $this->assertSame('invoice', $settings->route_pre_sale_stock_deduction_timing);
        $this->assertSame('manual', $settings->route_pre_sale_invoicing_mode);
    }

    public function test_batch_membership_cannot_include_the_same_pre_sale_twice(): void
    {
        $indexes = collect(Schema::getIndexes('route_preparation_batch_pre_sales'));

        $this->assertTrue($indexes->contains(fn (array $index) =>
            ($index['name'] ?? null) === 'route_preparation_batch_pre_sales_unique'
            && ($index['unique'] ?? false) === true,
        ));
    }

    public function test_invoice_timing_prepares_without_decreasing_stock_or_consuming_reservation(): void
    {
        [$business, $branch, $user, $preSale, $item, $product] = $this->preSale('invoice');

        DB::transaction(fn () => app(RoutePreSalePreparationService::class)->prepare($preSale, [[
            'id' => $item->id,
            'picked_quantity' => 3,
        ]], $user, 'invoice'));

        $this->assertSame(PreSale::STATUS_PICKED, $preSale->refresh()->status);
        $this->assertSame(3.0, (float) $item->refresh()->picked_quantity);
        $this->assertSame(0.0, (float) $item->stock_deducted_quantity);
        $this->assertSame(10.0, (float) ProductBranchStock::query()->where('business_id', $business->id)->where('branch_id', $branch->id)->where('product_id', $product->id)->value('stock'));
        $this->assertSame(3.0, (float) StockReservation::query()->where('source_id', $preSale->id)->where('status', 'active')->sum('quantity'));
        $this->assertSame(0, StockMovement::query()->where('business_id', $business->id)->count());
    }

    public function test_picking_timing_decreases_stock_records_movement_and_consumes_reservation(): void
    {
        [$business, $branch, $user, $preSale, $item, $product] = $this->preSale('picking');

        DB::transaction(fn () => app(RoutePreSalePreparationService::class)->prepare($preSale, [[
            'id' => $item->id,
            'picked_quantity' => 3,
        ]], $user, 'picking'));

        $this->assertSame(PreSale::STATUS_PICKED, $preSale->refresh()->status);
        $this->assertSame(3.0, (float) $item->refresh()->stock_deducted_quantity);
        $this->assertSame(7.0, (float) ProductBranchStock::query()->where('business_id', $business->id)->where('branch_id', $branch->id)->where('product_id', $product->id)->value('stock'));
        $this->assertDatabaseHas('stock_movements', ['business_id' => $business->id, 'product_id' => $product->id, 'type' => 'pre_sale_picking', 'quantity' => -3]);
        $this->assertSame(0, StockReservation::query()->where('source_id', $preSale->id)->where('status', 'active')->count());
        $this->assertSame(1, StockReservation::query()->where('source_id', $preSale->id)->where('status', 'consumed')->count());
    }

    public function test_prepare_all_leaves_no_writes_when_all_reservations_are_invalid(): void
    {
        [$business, $branch, $user, $first] = $this->preSale('picking');
        [, , , $second] = $this->preSale('picking', $business, $branch, $user);
        $second->update(['route_work_day_id' => $first->route_work_day_id, 'route_zone_id' => $first->route_zone_id]);
        StockReservation::query()->where('source_type', 'pre_sale')->whereIn('source_id', [$first->id, $second->id])->update(['quantity' => 0]);

        $this->actingAs($user);

        try {
            app(RoutePreparationBatchService::class)->prepareAll($first->workDay, $user, 'route-prepare-all-invalid-key');
            $this->fail('Expected preparation validation to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('pre_sales', $exception->errors());
        }

        $this->assertSame(PreSale::STATUS_SUBMITTED, $first->refresh()->status);
        $this->assertSame(PreSale::STATUS_SUBMITTED, $second->refresh()->status);
        $this->assertSame(10.0, (float) ProductBranchStock::query()->where('business_id', $business->id)->where('branch_id', $branch->id)->value('stock'));
        $this->assertDatabaseCount('route_preparation_batches', 0);
        $this->assertDatabaseCount('route_preparation_batch_pre_sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_prepare_all_reports_invalid_reservations_and_only_prepares_eligible_orders(): void
    {
        [$business, $branch, $user, $first, , $firstProduct] = $this->preSale('picking');
        [, , , $second, $secondItem, $secondProduct] = $this->preSale('picking', $business, $branch, $user);
        $second->update(['route_work_day_id' => $first->route_work_day_id, 'route_zone_id' => $first->route_zone_id]);
        StockReservation::query()->where('source_type', 'pre_sale')->where('source_item_id', $secondItem->id)->update(['quantity' => 0]);
        $this->actingAs($user);

        $result = app(RoutePreparationBatchService::class)->prepareAll($first->workDay, $user, 'route-prepare-all-partly-invalid-key');

        $this->assertSame(1, $result->responsePayload['total_pre_sales']);
        $this->assertSame([$second->id], array_column($result->responsePayload['blocked_pre_sales'], 'pre_sale_id'));
        $this->assertSame('items', $result->responsePayload['blocked_pre_sales'][0]['reason_code']);
        $this->assertSame(PreSale::STATUS_PICKED, $first->refresh()->status);
        $this->assertSame(PreSale::STATUS_SUBMITTED, $second->refresh()->status);
        $this->assertNull($secondItem->refresh()->picked_quantity);
        $this->assertDatabaseHas('route_preparation_batch_pre_sales', ['route_preparation_batch_id' => $result->resultId, 'pre_sale_id' => $first->id]);
        $this->assertDatabaseCount('route_preparation_batch_pre_sales', 1);
        $stocks = ProductBranchStock::query()->where('branch_id', $branch->id)->pluck('stock', 'product_id');
        $this->assertSame('7.0000', $stocks[$firstProduct->id]);
        $this->assertSame('10.0000', $stocks[$secondProduct->id]);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_prepare_all_rolls_back_eligible_orders_if_the_batch_cannot_be_completed(): void
    {
        [$business, $branch, $user, $first] = $this->preSale('picking');
        [, , , $second] = $this->preSale('picking', $business, $branch, $user);
        $second->update(['route_work_day_id' => $first->route_work_day_id, 'route_zone_id' => $first->route_zone_id]);
        $this->actingAs($user);
        $this->mock(RoutePreparationDocumentSnapshot::class)->shouldReceive('capture')->once()
            ->andThrow(new \RuntimeException('No se pudo guardar el documento de prueba.'));

        try {
            app(RoutePreparationBatchService::class)->prepareAll($first->workDay, $user, 'route-prepare-all-snapshot-error');
            $this->fail('Expected batch finalization to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('No se pudo guardar el documento de prueba.', $exception->getMessage());
        }

        foreach ([$first, $second] as $preSale) {
            $this->assertSame(PreSale::STATUS_SUBMITTED, $preSale->refresh()->status);
            $this->assertNull($preSale->items()->sole()->picked_quantity);
        }
        $this->assertSame(['10.0000', '10.0000'], ProductBranchStock::query()->where('branch_id', $branch->id)->orderBy('id')->pluck('stock')->all());
        $this->assertDatabaseCount('route_preparation_batches', 0);
        $this->assertDatabaseCount('route_preparation_batch_pre_sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_prepare_all_creates_one_completed_batch_and_replays_the_same_key(): void
    {
        [$business, $branch, $user, $first] = $this->preSale('invoice');
        [, , , $second] = $this->preSale('invoice', $business, $branch, $user);
        $second->update(['route_work_day_id' => $first->route_work_day_id, 'route_zone_id' => $first->route_zone_id]);
        $this->actingAs($user);

        $result = app(RoutePreparationBatchService::class)->prepareAll($first->workDay, $user, 'route-prepare-all-replay-key');
        $replay = app(RoutePreparationBatchService::class)->prepareAll($first->workDay, $user, 'route-prepare-all-replay-key');

        $this->assertFalse($result->replayed);
        $this->assertTrue($replay->replayed);
        $this->assertSame($result->resultId, $replay->resultId);
        $this->assertDatabaseHas('route_preparation_batches', ['id' => $result->resultId, 'business_id' => $business->id, 'branch_id' => $branch->id, 'status' => 'completed', 'total_pre_sales' => 2]);
        $this->assertSame(2, \App\Models\RoutePreparationBatchPreSale::query()->where('route_preparation_batch_id', $result->resultId)->count());
        $this->assertSame(PreSale::STATUS_PICKED, $first->refresh()->status);
        $this->assertSame(PreSale::STATUS_PICKED, $second->refresh()->status);
    }

    public function test_preparation_documents_use_the_immutable_batch_snapshot_after_live_data_changes(): void
    {
        [$business, , $user, $preSale, $item, $product] = $this->preSale('invoice');
        $this->actingAs($user);
        $preSale->customer->update([
            'name' => 'Cliente histórico', 'phone' => '11111111', 'address' => 'Dirección histórica',
            'address_reference' => 'Referencia histórica',
        ]);
        $preSale->update(['notes' => 'Nota histórica del pedido']);
        $brand = Brand::query()->create(['business_id' => $business->id, 'name' => 'Marca histórica']);
        $product->update(['name' => 'Producto histórico', 'code' => '000710', 'brand_id' => $brand->id]);

        $result = app(RoutePreparationBatchService::class)->prepareAll($preSale->workDay, $user, 'route-preparation-document-snapshot-key');
        $batch = \App\Models\RoutePreparationBatch::query()->findOrFail($result->resultId);

        $this->assertSame(1, $batch->document_snapshot_version);
        $this->assertSame('Cliente histórico', $batch->document_snapshot['orders'][0]['customer']['name']);
        $this->assertSame('Producto histórico', $batch->document_snapshot['orders'][0]['lines'][0]['product']['name']);
        $this->assertSame('20.00', $batch->document_snapshot['orders'][0]['lines'][0]['unit_price']);
        $this->assertSame('3.0000', $batch->document_snapshot['orders'][0]['lines'][0]['prepared_quantity']);

        $preSale->customer->update([
            'name' => 'Cliente actualizado', 'phone' => '55555555', 'address' => 'Dirección nueva',
            'address_reference' => 'Referencia actualizada',
        ]);
        $product->update(['name' => 'Producto actualizado', 'code' => 'NUEVO-CODIGO']);
        $brand->update(['name' => 'Marca actualizada']);
        $item->update(['unit_price' => 99, 'discount' => 12, 'picked_quantity' => 1]);
        $user->update(['name' => 'Vendedor actualizado']);
        $sale = Sale::query()->create([
            'business_id' => $business->id, 'branch_id' => $preSale->branch_id, 'customer_id' => $preSale->customer_id,
            'total' => '60.00', 'payment_status' => 'paid', 'amount_paid' => '60.00', 'credit_balance' => '0.00',
            'is_credit_sale' => false, 'payment_method' => 'cash', 'document_type' => 'receipt', 'created_by' => $user->id,
        ]);
        $preSale->update(['status' => PreSale::STATUS_CONVERTED, 'converted_sale_id' => $sale->id, 'notes' => 'Nota actualizada']);

        $html = view('pdf.route-preparation-batches.receipts', [
            'batch' => $batch,
            'document' => app(\App\Services\Routes\RoutePreparationDocuments::class)->document($batch),
        ])->render();
        $this->assertStringContainsString('Cliente histórico', $html);
        $this->assertStringNotContainsString('Cliente actualizado', $html);
        $this->assertStringContainsString('Producto histórico', $html);
        $this->assertStringNotContainsString('Producto actualizado', $html);
        $this->assertStringContainsString('<strong>Teléfono:</strong> 11111111', $html);
        $this->assertStringContainsString('<strong>Referencia:</strong> Referencia histórica', $html);
        $this->assertStringContainsString('<strong>Notas del pedido:</strong> Nota histórica del pedido', $html);
        $this->assertStringContainsString('<td>000710</td>', $html);
        $this->assertStringContainsString('<td>Marca histórica</td>', $html);
        foreach (['55555555', 'Referencia actualizada', 'NUEVO-CODIGO', 'Marca actualizada', 'Nota actualizada', 'Vendedor actualizado'] as $liveValue) {
            $this->assertStringNotContainsString($liveValue, $html);
        }
        preg_match_all('/<th scope="col"[^>]*>([^<]+)<\/th>/', $html, $columns);
        $this->assertSame(['Cantidad', 'Nombre', 'Código', 'Marca', 'Precio', 'Subtotal'], $columns[1]);
        $this->assertStringContainsString('<td class="center">3</td>', $html);
        $this->assertStringContainsString('<td class="right">Q 20.00</td>', $html);
        $this->assertStringContainsString('<td class="right">Q 60.00</td>', $html);
        $this->assertStringContainsString('<td class="right"><strong>Q 60.00</strong></td>', $html);

        $pdf = $this->get(route('routes.preparation-batches.documents.receipts', $batch))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, preg_match('/\\/MediaBox\\s*\\[\\s*0(?:\\.0+)?\\s+0(?:\\.0+)?\\s+([0-9.]+)\\s+([0-9.]+)\\s*\\]/', $pdf, $matches));
        $this->assertEqualsWithDelta(396.0, (float) $matches[1], 0.1);
        $this->assertEqualsWithDelta(612.0, (float) $matches[2], 0.1);

        $replay = app(RoutePreparationBatchService::class)->prepareAll($preSale->workDay, $user->fresh(), 'route-preparation-document-snapshot-key');
        $this->assertTrue($replay->replayed);
        $this->assertSame($batch->document_snapshot, $batch->fresh()->document_snapshot);
    }

    public function test_prepare_all_route_and_work_day_props_are_limited_to_the_active_branch(): void
    {
        [$business, $branch, $user, $preSale] = $this->preSale('invoice');
        $this->actingAs($user)
            ->get(route('routes.work-days.show', $preSale->workDay))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Routes/WorkDays/Show')
                ->where('preparation.can_prepare_all', true)
                ->where('preparation.preparable_count', 1)
                ->where('preparation.stock_deduction_timing', 'invoice'));

        $this->actingAs($user)
            ->post(route('routes.work-days.prepare-all', $preSale->workDay), ['idempotency_key' => 'route-prepare-all-http-key'])
            ->assertRedirect();

        $this->assertSame(1, \App\Models\RoutePreparationBatch::query()->where('business_id', $business->id)->count());
    }

    public function test_preparation_documents_are_available_only_to_the_active_tenant_branch(): void
    {
        [$business, , $user, $preSale] = $this->preSale('invoice');
        $this->actingAs($user);
        $result = app(RoutePreparationBatchService::class)->prepareAll($preSale->workDay, $user, 'route-prepare-all-documents-key');
        $other = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'RUT-OTRA', 'is_active' => true]);
        $outside = RoutePreparationBatch::query()->findOrFail($result->resultId)->replicate();
        $outside->fill(['branch_id' => $other->id])->save();

        $this->get(route('routes.preparation-batches.index'))->assertOk();
        $this->get(route('routes.preparation-batches.show', $result->resultId))->assertOk();

        foreach (['consolidated' => 'consolidado', 'receipts' => 'recibos', 'products' => 'productos'] as $document => $suffix) {
            $response = $this->get(route("routes.preparation-batches.documents.{$document}", $result->resultId))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf')
                ->assertDownload("preparacion-lote-{$result->resultId}-{$suffix}.pdf");
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->get(route("routes.preparation-batches.documents.{$document}", $outside))->assertForbidden();
        }
    }

    public function test_legacy_batch_documents_are_explicitly_marked_as_reconstructed(): void
    {
        [$business, $branch, $user, $preSale] = $this->preSale('invoice');
        $batch = \App\Models\RoutePreparationBatch::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'route_work_day_id' => $preSale->route_work_day_id,
            'route_zone_id' => $preSale->route_zone_id, 'prepared_by' => $user->id, 'prepared_at' => now(),
            'status' => 'completed', 'stock_deduction_timing' => 'invoice', 'invoicing_mode' => 'manual',
        ]);

        $document = app(\App\Services\Routes\RoutePreparationDocuments::class)->document($batch);

        $this->assertTrue($document['legacy']);
        $this->assertStringContainsString('Lote anterior al histórico documental', view('pdf.route-preparation-batches.consolidated', compact('batch', 'document'))->render());
    }

    public function test_automatic_all_is_snapshotted_without_creating_sales_or_fel_documents(): void
    {
        [$business, , $user, $preSale] = $this->preSale('invoice');
        TenantSetting::query()->where('business_id', $business->id)->update(['route_pre_sale_invoicing_mode' => 'automatic_all']);
        $this->actingAs($user);

        $result = app(RoutePreparationBatchService::class)->prepareAll($preSale->workDay, $user, 'route-prepare-all-automatic-key');

        $this->assertDatabaseHas('route_preparation_batches', ['id' => $result->resultId, 'invoicing_mode' => 'automatic_all']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
    }

    public function test_prepare_all_and_documents_cannot_cross_tenants(): void
    {
        [, , $userA] = $this->preSale('invoice');
        [, , $userB, $preSaleB] = $this->preSale('invoice');

        $this->actingAs($userA)
            ->post(route('routes.work-days.prepare-all', $preSaleB->workDay), ['idempotency_key' => 'route-prepare-all-other-tenant-key'])
            ->assertForbidden();

        $this->actingAs($userB);
        $result = app(RoutePreparationBatchService::class)->prepareAll($preSaleB->workDay, $userB, 'route-prepare-all-tenant-document-key');

        $this->actingAs($userA)
            ->get(route('routes.preparation-batches.documents.consolidated', $result->resultId))
            ->assertForbidden();
    }

    private function preSale(string $timing, ?Business $business = null, $branch = null, ?User $user = null): array
    {
        $business ??= Business::query()->create([
            'name' => 'Preparation '.uniqid(),
            'slug' => 'preparation-'.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);
        $branch ??= BranchInventory::defaultBranchForBusiness($business);
        $user ??= User::factory()->create([
            'business_id' => $business->id,
            'current_branch_id' => $branch->id,
            'is_active' => true,
        ]);
        Permissions::assignRole($user, 'owner');

        TenantSetting::query()->updateOrCreate(['business_id' => $business->id], [
            'use_branches' => true,
            'products_shared_across_branches' => true,
            'allow_negative_stock' => false,
            'route_pre_sale_stock_deduction_timing' => $timing,
        ]);
        TenantModule::query()->firstOrCreate(['business_id' => $business->id, 'module' => 'routes'], ['is_enabled' => true, 'enabled_at' => now()]);

        $zone = RouteZone::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'assigned_user_id' => $user->id,
            'name' => 'Zona '.uniqid(),
            'is_active' => true,
        ]);
        $workDay = RouteWorkDay::query()->firstOrCreate([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'route_zone_id' => $zone->id,
            'seller_id' => $user->id,
            'work_date' => today(),
        ], ['status' => 'closed', 'started_at' => now()->subHour(), 'closed_at' => now()]);
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente '.uniqid(), 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT']);
        $product = Product::query()->create(['business_id' => $business->id, 'name' => 'Producto '.uniqid(), 'code' => 'PREP-'.uniqid(), 'cost_price' => 10, 'sale_price' => 20, 'stock' => 10, 'min_stock' => 0, 'is_active' => true]);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => 10]);
        $preSale = PreSale::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'route_work_day_id' => $workDay->id, 'route_zone_id' => $zone->id, 'customer_id' => $customer->id, 'seller_id' => $user->id, 'status' => PreSale::STATUS_SUBMITTED, 'subtotal' => 60, 'discount_total' => 0, 'total' => 60, 'submitted_at' => now()]);
        $item = PreSaleItem::query()->create(['business_id' => $business->id, 'pre_sale_id' => $preSale->id, 'product_id' => $product->id, 'quantity' => 3, 'unit_price' => 20, 'discount' => 0, 'total' => 60]);
        StockReservation::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'source_type' => 'pre_sale', 'source_id' => $preSale->id, 'source_item_id' => $item->id, 'quantity' => 3, 'status' => 'active', 'created_by' => $user->id]);
        $preSale->update(['payment_method' => 'cash', 'payment_method_set_at' => now(), 'payment_method_set_by' => $user->id]);
        CashRegisterSession::query()->firstOrCreate(['business_id' => $business->id, 'branch_id' => $branch->id, 'status' => 'open'], ['opened_by' => $user->id, 'opening_amount' => 0, 'expected_cash' => 0, 'opened_at' => now()]);

        return [$business, $branch, $user, $preSale, $item, $product];
    }
}
