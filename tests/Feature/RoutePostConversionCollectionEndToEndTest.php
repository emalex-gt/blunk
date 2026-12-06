<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CashRegisterSession;
use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\FiscalDocumentIntent;
use App\Models\PreSale;
use App\Models\PreSaleItem;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\RouteDeliveryBatch;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\RouteCashSettlement;
use App\Models\RoutePostConversionCollection;
use App\Models\RouteWorkDay;
use App\Models\RouteZone;
use App\Models\SalePayment;
use App\Models\StockReservation;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Routes\RouteBranchCollectionSettingsService;
use App\Services\Routes\RouteCashSettlementEligibility;
use App\Services\Routes\RouteCashSettlementDraftService;
use App\Services\Routes\RouteCashSettlementService;
use App\Services\Routes\RouteGlobalOperationsService;
use App\Services\Routes\RoutePostConversionCollectionReader;
use App\Services\Routes\RoutePostConversionCollectionReversalService;
use App\Services\Routes\RoutePostConversionCollectionService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RoutePostConversionCollectionEndToEndTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Permissions::syncDefaults();
    }

    public function test_commercial_correction_preserves_route_history_and_collects_the_replacement(): void
    {
        $this->withoutVite();
        [$business, $branch, $admin, $seller, $preSale, $entry] = $this->correctionEntry();
        $original = $entry->sale;
        $line = $original->items()->sole();
        $payload = [
            'sale_id' => $original->id,
            'reason' => 'Una unidad regresó físicamente.',
            'idempotency_key' => 'correction-test-first',
            'items' => [['product_id' => $line->product_id, 'quantity' => 1, 'returned_quantity' => 1]],
        ];

        $response = $this->actingAs($admin)->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload)->assertOk();
        $replacement = $entry->refresh()->sale;
        $this->assertNotSame($original->id, $replacement->id);
        $this->assertSame($original->id, $preSale->refresh()->converted_sale_id);
        $this->assertSame('cancelled', $original->refresh()->status);
        $this->assertSame('1.0000', $replacement->items()->sole()->quantity);
        $this->assertSame(1, \App\Models\Sale::query()->where('business_id', $business->id)->where('status', 'completed')->count());
        $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload)->assertOk()->assertJson($response->json());
        $this->assertDatabaseCount('route_commercial_corrections', 1);

        $collection = app(RoutePostConversionCollectionService::class)->collect($entry, [
            'payment_method' => 'cash',
        ], $seller, 'corrected-sale-collection');
        $this->assertDatabaseHas('route_post_conversion_collections', ['id' => $collection->resultId, 'sale_id' => $replacement->id, 'amount' => $replacement->total]);
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->count());
        $draft = app(RouteCashSettlementDraftService::class)->create($admin, $seller->id, [
            ['origin' => 'post_conversion_collection', 'collection_id' => $collection->resultId],
        ], 'corrected-sale-settlement-draft');
        $settlement = RouteCashSettlement::query()->findOrFail($draft->resultId);
        app(RouteCashSettlementService::class)->confirm($settlement, $admin, $admin->id, $replacement->total, null, 'corrected-sale-settlement-confirm');
        $this->assertSame('confirmed', $settlement->refresh()->status);
        $this->assertSame(1, CashMovement::query()->where('business_id', $business->id)->count());
        $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
            ...$payload, 'sale_id' => $replacement->id, 'idempotency_key' => 'correction-after-settlement',
        ])->assertUnprocessable()->assertJsonValidationErrors('sale_id');
    }

    public function test_commercial_correction_rejects_foreign_scope_missing_permission_and_fiscal_intent(): void
    {
        [$business, $branch, $admin, $seller, $preSale, $entry] = $this->correctionEntry();
        $url = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $payload = $this->correctionPayload($entry, 'correction-protected');
        $this->actingAs($seller)->postJson($url, $payload)->assertForbidden();
        [, , $foreignAdmin] = $this->submittedRoutePreSale();
        $this->actingAs($foreignAdmin)->postJson($url, $payload)->assertForbidden();
        $otherBranch = \App\Models\Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'OTRA', 'is_active' => true]);
        $branchAdmin = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $otherBranch->id]);
        Permissions::assignRole($branchAdmin, 'owner');
        $this->actingAs($branchAdmin)->postJson($url, $payload)->assertForbidden();
        FiscalDocumentIntent::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'created_by' => $admin->id,
            'country' => 'GT', 'provider' => 'digifact', 'environment' => 'test', 'document_type' => 'invoice',
            'operation_type' => 'route_pre_sale_invoice', 'internal_reference' => 'SYNTHETIC-ROUTE-CORRECTION',
            'status' => FiscalDocumentIntent::PENDING, 'operation_payload' => ['route_pre_sale' => ['pre_sale_id' => $preSale->id]],
        ]);
        $this->actingAs($admin)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $this->assertSame($preSale->refresh()->converted_sale_id, $entry->refresh()->sale_id);
        $this->assertDatabaseCount('route_commercial_corrections', 0);
    }

    private function correctionEntry(): array
    {
        [$business, $branch, $admin, $seller, $preSale] = $this->submittedRoutePreSale(2);
        app(RouteBranchCollectionSettingsService::class)->save($business->id, $branch, [
            'collection_workflow_mode' => 'per_order_collection',
            'allowed_payment_methods' => ['cash', 'transfer'], 'primary_payment_method' => 'cash',
        ]);
        $global = app(RouteGlobalOperationsService::class);
        $global->prepareAll($admin, 'correction-prepare');
        $global->generateSales($admin, 'correction-generate');
        $entry = RouteDeliveryBatchPreSale::query()->where('pre_sale_id', $preSale->id)->sole();

        return [$business, $branch, $admin, $seller, $preSale, $entry];
    }

    public function test_commercial_editor_quotes_on_the_server_and_refreshes_the_current_sale(): void
    {
        [, , $admin, $seller, , $entry] = $this->correctionEntry();
        $this->withoutVite();
        $edit = route('routes.delivery-entries.commercial-corrections.show', $entry);
        $preview = route('routes.delivery-entries.commercial-corrections.preview', $entry);
        $store = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $payload = $this->correctionPayload($entry, 'commercial-editor-confirm');
        $this->actingAs($seller)->get($edit)->assertForbidden();
        $this->actingAs($admin)->get($edit)
            ->assertInertia(fn ($page) => $page->component('Routes/CommercialCorrection')
                ->where('editor.sale.id', $entry->sale_id)->where('editor.block_reason', null));
        $this->get(route('routes.global-operations.index'))
            ->assertInertia(fn ($page) => $page->where('commercial_batches.0.id', $entry->route_delivery_batch_id));
        $this->get(route('routes.delivery-batches.show', $entry->route_delivery_batch_id))
            ->assertInertia(fn ($page) => $page->where('can_review_commercial', true)->where('batch.pre_sales.0.id', $entry->id));
        $product = $entry->sale->items()->sole()->product;
        $this->getJson(route('routes.delivery-entries.commercial-corrections.products', ['entry' => $entry->id, 'q' => $product->code]))
            ->assertOk()->assertJsonPath('0.id', $product->id);
        $quote = $this->postJson($preview, $payload)->assertOk()
            ->assertJsonPath('total', '123.47')->assertJsonPath('changes.0.returned', '1.0000');
        $this->assertDatabaseCount('route_commercial_corrections', 0);
        $increment = [...$payload, 'items' => [['product_id' => $product->id, 'quantity' => 3, 'additional_origin' => 'branch_stock']]];
        $incrementQuote = $this->postJson($preview, $increment)->assertOk()
            ->assertJsonPath('total', '370.41')->assertJsonPath('changes.0.added', '1.0000');
        $product->update(['sale_price' => 145]);
        $this->postJson($store, [...$increment, 'quote' => $incrementQuote->json('quote')])
            ->assertUnprocessable()->assertJsonValidationErrors('quote');
        $payload['idempotency_key'] = 'commercial-editor-valid-confirm';
        $payload['quote'] = $quote->json('quote');
        $saved = $this->postJson($store, $payload)->assertOk();
        $this->postJson($store, $payload)->assertOk()->assertJsonPath('sale_id', $saved->json('sale_id'));
        $this->get($edit)->assertInertia(fn ($page) => $page
            ->where('editor.sale.id', $saved->json('sale_id'))->where('editor.history.0.id', $entry->sale_id));
        $collection = app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'commercial-editor-collection');
        $this->assertDatabaseHas('route_post_conversion_collections', ['id' => $collection->resultId, 'sale_id' => $saved->json('sale_id')]);
        $this->get($edit)->assertInertia(fn ($page) => $page->where('editor.block_reason', 'La operación conserva cobros, abonos o movimientos de caja vinculados.'));
    }

    private function correctionPayload(RouteDeliveryBatchPreSale $entry, string $key): array
    {
        return [
            'sale_id' => $entry->sale_id, 'reason' => 'Una unidad regresó físicamente.', 'idempotency_key' => $key,
            'items' => [['product_id' => $entry->sale->items()->sole()->product_id, 'quantity' => 1, 'returned_quantity' => 1]],
        ];
    }

    public function test_commercial_correction_serializes_with_post_conversion_collection(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $schema = 'route_correction_race_'.bin2hex(random_bytes(6));
        $original = config('database.connections.'.DB::getDefaultConnection());
        $config = array_replace($original, ['search_path' => $schema]);
        config([
            'database.connections.correction_admin' => $original,
            'database.connections.correction_primary' => $config,
            'database.connections.correction_contender' => $config,
        ]);
        DB::connection('correction_admin')->statement('CREATE SCHEMA "'.$schema.'"');

        try {
            DB::usingConnection('correction_primary', function (): void {
                $this->artisan('migrate', ['--database' => 'correction_primary'])->assertExitCode(0);
                Permissions::syncDefaults();
                $contender = DB::connection('correction_contender');
                $contender->statement("SET lock_timeout = '250ms'");
                $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
                $this->withoutExceptionHandling([ValidationException::class]);

                foreach ([true, false] as $correctionFirst) {
                    [, , $admin, $seller, , $entry] = $this->correctionEntry();
                    $originalSale = $entry->sale_id;
                    $payload = $this->correctionPayload($entry, 'race-correction');
                    $correct = fn () => $this->actingAs($admin)->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload);
                    $collect = fn () => app(RoutePostConversionCollectionService::class)
                        ->collect($entry, ['payment_method' => 'cash'], $seller, 'race-collection');

                    DB::transaction(function () use ($correctionFirst, $correct, $collect): void {
                        if ($correctionFirst) {
                            $correct()->assertOk();
                        } else {
                            $collect();
                        }
                        try {
                            DB::usingConnection('correction_contender', $correctionFirst ? $collect : $correct);
                            $this->fail('El competidor debía esperar el bloqueo comercial.');
                        } catch (QueryException $exception) {
                            $this->assertSame('55P03', $exception->errorInfo[0]);
                            $this->assertStringContainsString('from "branches"', strtolower($exception->getSql()));
                        }
                    });

                    if ($correctionFirst) {
                        DB::usingConnection('correction_contender', $collect);
                        $this->assertNotSame($originalSale, $entry->refresh()->sale_id);
                    } else {
                        DB::usingConnection('correction_contender', $correct)->assertUnprocessable();
                        $this->assertSame($originalSale, $entry->refresh()->sale_id);
                    }
                    $this->assertSame([$entry->sale_id], RoutePostConversionCollection::query()
                        ->where('route_delivery_batch_pre_sale_id', $entry->id)->pluck('sale_id')->all());
                }
                $this->assertDatabaseCount('route_commercial_corrections', 1);
                $this->assertDatabaseCount('cash_movements', 0);
            });
        } finally {
            DB::purge('correction_contender');
            DB::purge('correction_primary');
            DB::connection('correction_admin')->statement('DROP SCHEMA "'.$schema.'" CASCADE');
            DB::purge('correction_admin');
        }
    }

    public function test_per_order_pre_seller_completes_the_global_generation_collection_reversal_and_recollection_lifecycle(): void
    {
        [$business, $branch, $admin, $seller, $preSale, $preparationSession] = $this->submittedRoutePreSale();
        $settings = app(RouteBranchCollectionSettingsService::class);
        $settings->save($business->id, $branch, [
            'collection_workflow_mode' => 'per_order_collection',
            'allowed_payment_methods' => ['cash', 'transfer'],
            'primary_payment_method' => 'cash',
        ]);

        $global = app(RouteGlobalOperationsService::class);
        $global->prepareAll($admin, 'task-7d-prepare-0001');
        $this->assertSame(PreSale::STATUS_PICKED, $preSale->fresh()->status);
        $preparationSession->update(['status' => 'closed', 'closed_at' => now()]);

        $preview = $global->salesPreview($business->id, $branch->id);
        $this->assertSame([], array_values(array_filter($preview['blocked'], fn (array $block) => $block['reason_code'] === 'pre_seller_post_conversion_collection_unavailable')));
        $this->assertSame(1, $preview['summary']['sales_eligible_count']);

        $generated = $global->generateSales($admin, 'task-7d-generate-0001');
        $this->assertCount(1, $generated['processed']);
        $this->assertSame([], $generated['blocked']);
        $this->assertSame([], $generated['failed']);
        $this->assertCount(1, $global->generateSales($admin, 'task-7d-generate-0001')['processed']);

        $batch = RouteDeliveryBatch::query()->where('business_id', $business->id)->sole();
        $entry = $batch->preSales()->sole();
        $sale = $preSale->fresh()->convertedSale()->firstOrFail();
        $this->assertSame('per_order_collection', $batch->collection_workflow_mode_snapshot);
        $this->assertSame('pre_seller', $batch->collection_responsibility_snapshot);
        $this->assertSame(['cash', 'transfer'], $batch->allowed_payment_methods_snapshot);
        $this->assertSame('cash', $batch->primary_payment_method_snapshot);
        $this->assertSame('cash', $entry->agreed_payment_method_snapshot);
        $this->assertSame('cash', $entry->payment_method);
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertSame(0.0, (float) $sale->amount_paid);
        $this->assertSame(0.0, (float) $sale->credit_balance);
        $this->assertFalse((bool) $sale->is_credit_sale);
        $this->assertNull($sale->due_date);
        $this->assertSame(0, SalePayment::query()->where('sale_id', $sale->id)->count());
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->count());
        $this->assertDatabaseCount('route_post_conversion_collections', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);

        $this->assertSame([$entry->id], app(RoutePostConversionCollectionReader::class)->pendingForSeller($seller)->pluck('entry_id')->all());
        $collector = app(RoutePostConversionCollectionService::class);
        $captured = $collector->collect($entry, ['payment_method' => 'transfer'], $seller, 'task-7d-collect-transfer-0001');
        $this->assertFalse($captured->replayed);
        $this->assertTrue($collector->collect($entry, ['payment_method' => 'transfer'], $seller, 'task-7d-collect-transfer-0001')->replayed);

        $first = RoutePostConversionCollection::query()->findOrFail($captured->resultId);
        $this->assertSame('captured', $first->status);
        $this->assertSame('transfer', $first->payment_method);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame('transfer', $entry->fresh()->payment_method);
        $this->assertSame('cash', $entry->fresh()->agreed_payment_method_snapshot);
        $this->assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->where('status', 'captured')->count());
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->count());

        $reversals = app(RoutePostConversionCollectionReversalService::class);
        $reverseData = ['reason_code' => 'wrong_amount', 'explanation' => 'Corrección de prueba.', 'confirmed' => true];
        $reversed = $reversals->reverse($first, $reverseData, $admin, 'task-7d-reverse-0001');
        $this->assertFalse($reversed->replayed);
        $this->assertTrue($reversals->reverse($first, $reverseData, $admin, 'task-7d-reverse-0001')->replayed);
        $this->assertSame('reversed', $first->fresh()->status);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
        $this->assertSame('cash', $entry->fresh()->payment_method);
        $this->assertSame('cash', $entry->fresh()->agreed_payment_method_snapshot);
        $this->assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->where('status', 'reversed')->count());

        $settings->save($business->id, $branch, [
            'collection_workflow_mode' => 'per_order_collection',
            'allowed_payment_methods' => ['transfer', 'card'],
            'primary_payment_method' => 'transfer',
        ]);
        try {
            $collector->collect($entry->fresh(), ['payment_method' => 'cash'], $seller, 'task-7d-recollect-cash-0001');
            $this->fail('Expected the live policy to reject cash after the policy change.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_method', $exception->errors());
        }
        $second = $collector->collect($entry->fresh(), ['payment_method' => 'card'], $seller, 'task-7d-recollect-card-0001');
        $this->assertFalse($second->replayed);
        $this->assertSame(2, RoutePostConversionCollection::query()->where('sale_id', $sale->id)->count());
        $this->assertSame('reversed', $first->fresh()->status);
        $this->assertSame('captured', RoutePostConversionCollection::query()->findOrFail($second->resultId)->status);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $this->assertSame('card', $entry->fresh()->payment_method);
        $this->assertSame('cash', $entry->fresh()->agreed_payment_method_snapshot);
        $this->assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->where('status', 'captured')->count());
        $this->assertSame(1, SalePayment::query()->where('sale_id', $sale->id)->where('status', 'reversed')->count());
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->count());
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_per_order_pre_seller_generates_without_cash_and_held_cash_collection_is_settlement_eligible(): void
    {
        [$business, $branch, $admin, $seller, $preSale, $preparationSession] = $this->submittedRoutePreSale();
        app(RouteBranchCollectionSettingsService::class)->save($business->id, $branch, [
            'collection_workflow_mode' => 'per_order_collection',
            'allowed_payment_methods' => ['cash'],
            'primary_payment_method' => 'cash',
        ]);

        $global = app(RouteGlobalOperationsService::class);
        $global->prepareAll($admin, 'task-7d-cash-prepare-0001');
        $preparationSession->update(['status' => 'closed', 'closed_at' => now()]);
        $global->generateSales($admin, 'task-7d-cash-generate-0001');

        $entry = RouteDeliveryBatch::query()->where('business_id', $business->id)->sole()->preSales()->sole();
        $captured = app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'task-7d-cash-collect-0001');
        $collection = RoutePostConversionCollection::query()->findOrFail($captured->resultId);

        $this->assertSame('held_by_collector', $collection->custody_status);
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->count());
        $this->assertSame([$collection->id], app(RouteCashSettlementEligibility::class)->forCollector($business->id, $branch->id, $seller->id)
            ->where('origin', 'route_post_conversion_collection')->pluck('collection_id')->all());
    }

    /** @return array{Business, \App\Models\Branch, User, User, PreSale, CashRegisterSession} */
    private function submittedRoutePreSale(int $quantity = 1): array
    {
        $business = Business::query()->create(['name' => 'Task 7D '.uniqid(), 'slug' => 'task-7d-'.uniqid(), 'currency' => 'GTQ', 'country' => 'GT', 'is_active' => true]);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        TenantSetting::query()->create(['business_id' => $business->id, 'route_pre_sale_stock_deduction_timing' => 'picking', 'route_pre_sale_invoicing_mode' => 'manual', 'route_cash_custody_policy' => 'collector_custody_until_settlement']);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'routes', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'cash_register', 'is_enabled' => true, 'enabled_at' => now()]);
        $admin = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'role' => 'owner', 'is_active' => true]);
        $seller = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'role' => 'pre_seller', 'is_active' => true]);
        Permissions::assignRole($admin, 'owner');
        Permissions::assignRole($seller, 'pre_seller');
        $session = CashRegisterSession::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'opened_by' => $admin->id, 'status' => 'open', 'opening_amount' => 0, 'expected_cash' => 0, 'opened_at' => now()]);
        $zone = RouteZone::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'assigned_user_id' => $seller->id, 'name' => 'Zona '.uniqid(), 'is_active' => true]);
        $workDay = RouteWorkDay::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'route_zone_id' => $zone->id, 'seller_id' => $seller->id, 'work_date' => today(), 'status' => 'closed', 'started_at' => now()->subHour(), 'closed_at' => now()]);
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente '.uniqid(), 'doc_type' => 'CF', 'doc_number' => 'CF', 'country' => 'GT']);
        $product = Product::query()->create(['business_id' => $business->id, 'name' => 'Producto '.uniqid(), 'code' => 'T7D-'.uniqid(), 'cost_price' => 10, 'sale_price' => 123.47, 'stock' => 10, 'min_stock' => 0, 'is_active' => true]);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => 10]);
        $preSale = PreSale::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'route_work_day_id' => $workDay->id, 'route_zone_id' => $zone->id, 'customer_id' => $customer->id, 'seller_id' => $seller->id, 'status' => PreSale::STATUS_SUBMITTED, 'subtotal' => 123.47, 'discount_total' => 0, 'total' => 123.47, 'payment_method' => 'cash', 'agreed_payment_method' => 'cash']);
        $preSale->update(['subtotal' => $quantity * 123.47, 'total' => $quantity * 123.47]);
        $item = PreSaleItem::query()->create(['business_id' => $business->id, 'pre_sale_id' => $preSale->id, 'product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 123.47, 'original_price' => 123.47, 'discount' => 0, 'total' => $quantity * 123.47]);
        StockReservation::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'source_type' => 'pre_sale', 'source_id' => $preSale->id, 'source_item_id' => $item->id, 'quantity' => $quantity, 'status' => 'active', 'created_by' => $seller->id]);

        return [$business, $branch, $admin->fresh(), $seller->fresh(), $preSale, $session];
    }
}
