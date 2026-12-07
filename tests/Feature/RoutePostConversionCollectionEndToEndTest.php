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
use App\Support\AccountsReceivable;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
            ...$payload, 'sale_id' => $replacement->id, 'idempotency_key' => 'correction-after-settlement', 'confirm_financial' => true,
            'items' => [['product_id' => $line->product_id, 'quantity' => 2, 'additional_origin' => 'branch_stock']],
        ])->assertOk()->assertJsonPath('financial.pending_after', '123.47');
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);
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

    private function correctionEntry(bool $identifiedCustomer = false): array
    {
        [$business, $branch, $admin, $seller, $preSale] = $this->submittedRoutePreSale(2);
        if ($identifiedCustomer) {
            $preSale->customer->update(['doc_type' => 'NIT', 'doc_number' => '57289085']);
        }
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
        $this->get($edit)->assertInertia(fn ($page) => $page->where('editor.block_reason', null)->where('editor.sale.amount_paid', '123.47'));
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

                [, , $admin, $seller, , $entry] = $this->correctionEntry();
                $original = $entry->sale;
                app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'refund-race-original');
                $payload = $this->correctionPayload($entry, 'refund-race-correction');
                $replacement = $this->actingAs($admin)
                    ->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [...$payload, 'confirm_financial' => true])
                    ->assertOk()->json('sale_id');
                $refundUrl = route('routes.delivery-entries.commercial-corrections.refunds.store', $entry);
                $refund = [
                    'sale_id' => $replacement, 'payment_id' => $original->payments()->sole()->id, 'source' => 'custody',
                    'amount' => '100.00', 'reason' => 'Devolución acordada', 'evidence' => 'Acta de entrega',
                    'confirmed' => true, 'idempotency_key' => 'refund-race-winner',
                ];
                $competingRefund = fn () => $this->postJson($refundUrl, [...$refund, 'idempotency_key' => 'refund-race-contender']);
                DB::transaction(function () use ($refundUrl, $refund, $competingRefund): void {
                    $this->postJson($refundUrl, $refund)->assertOk()->assertJsonPath('refund_due', '23.47');
                    try {
                        DB::usingConnection('correction_contender', $competingRefund);
                        $this->fail('La segunda devolución debía esperar la operación de entrega.');
                    } catch (QueryException $exception) {
                        $this->assertSame('55P03', $exception->errorInfo[0]);
                        $this->assertStringContainsString('from "route_delivery_batches"', strtolower($exception->getSql()));
                    }
                });
                DB::usingConnection('correction_contender', $competingRefund)->assertUnprocessable()->assertJsonValidationErrors('amount');
                $this->assertDatabaseCount('sale_refunds', 1);
                $this->assertDatabaseHas('sales', ['id' => $replacement, 'amount_paid' => 146.94]);
                $this->assertDatabaseCount('cash_movements', 0);
            });
        } finally {
            DB::purge('correction_contender');
            DB::purge('correction_primary');
            DB::connection('correction_admin')->statement('DROP SCHEMA "'.$schema.'" CASCADE');
            DB::purge('correction_admin');
        }
    }

    public function test_paid_route_correction_preserves_the_original_payment_and_closed_settlement(): void
    {
        [$business, $branch, $admin, $seller, $preSale, $entry] = $this->correctionEntry();
        $this->withoutVite();
        Http::fake();
        $original = $entry->sale;
        $product = $original->items()->sole()->product;
        $substitute = $product->replicate()->fill(['code' => 'EXCHANGE-'.uniqid(), 'stock' => 10]);
        $substitute->save();
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $substitute->id, 'stock' => 10]);
        $result = app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'paid-correction-original-cash');
        $collection = RoutePostConversionCollection::query()->findOrFail($result->resultId);
        $payment = $original->payments()->sole();
        $paymentBefore = $payment->getAttributes();
        $payload = [
            'sale_id' => $original->id, 'reason' => 'Intercambio físico al mismo precio',
            'idempotency_key' => 'paid-cash-correction-held',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 0, 'returned_quantity' => 2],
                ['product_id' => $substitute->id, 'quantity' => 2, 'additional_origin' => 'branch_stock'],
            ],
        ];
        $store = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $preview = route('routes.delivery-entries.commercial-corrections.preview', $entry);
        $this->actingAs($seller)->postJson($store, [...$payload, 'confirm_financial' => true])->assertForbidden();
        $this->actingAs($admin)->postJson($store, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm_financial');
        $quote = $this->postJson($preview, $payload)->assertOk()
            ->assertJsonPath('financial.paid', '246.94')->assertJsonPath('financial.custody_status', 'held_by_collector');
        $payload['idempotency_key'] = 'paid-cash-correction-held-confirmed';
        $payload['confirm_financial'] = true;
        $payload['quote'] = $quote->json('quote');
        $held = $this->postJson($store, $payload)->assertOk()->assertJsonPath('financial.pending_after', '0.00');
        $this->assertSame('held_by_collector', $collection->refresh()->custody_status);
        $this->assertSame($paymentBefore, $payment->refresh()->getAttributes());
        $this->assertDatabaseCount('cash_movements', 0);

        $draft = app(RouteCashSettlementDraftService::class)->create($admin, $seller->id, [
            ['origin' => 'post_conversion_collection', 'collection_id' => $collection->id],
        ], 'paid-correction-settlement-draft');
        $settlement = RouteCashSettlement::query()->findOrFail($draft->resultId);
        app(RouteCashSettlementService::class)->confirm($settlement, $admin, $admin->id, $original->total, null, 'paid-correction-settlement-confirm');
        $session = CashRegisterSession::query()->findOrFail($settlement->refresh()->cash_register_session_id);
        $session->update(['status' => 'closed', 'closed_at' => now()]);
        $settlementBefore = $settlement->getAttributes();
        $sessionBefore = $session->refresh()->getAttributes();

        $second = [
            ...$payload, 'sale_id' => $held->json('sale_id'), 'idempotency_key' => 'paid-cash-correction-settled',
            'items' => [
                ['product_id' => $substitute->id, 'quantity' => 0, 'returned_quantity' => 2],
                ['product_id' => $product->id, 'quantity' => 2, 'additional_origin' => 'branch_stock'],
            ],
        ];
        $second['quote'] = $this->postJson($preview, $second)->assertOk()->assertJsonPath('financial.settled', true)->json('quote');
        $settled = $this->postJson($store, $second)->assertOk();
        $this->postJson($store, $second)->assertOk()->assertJsonPath('sale_id', $settled->json('sale_id'));
        $this->assertSame($settlementBefore, $settlement->refresh()->getAttributes());
        $this->assertSame($sessionBefore, $session->refresh()->getAttributes());
        $this->assertSame($paymentBefore, $payment->refresh()->getAttributes());
        $this->assertSame($original->id, $collection->refresh()->sale_id);
        $this->assertSame($settled->json('sale_id'), $preSale->currentCommercialSaleId());
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('cash_movements', 1);

        $extraDue = [
            ...$payload, 'sale_id' => $entry->refresh()->sale_id, 'idempotency_key' => 'paid-correction-complement-missing-confirmation',
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'additional_origin' => 'branch_stock']],
        ];
        $this->postJson($preview, $extraDue)->assertOk()->assertJsonPath('financial.pending_after', '123.47')
            ->assertJsonPath('financial.blocked_reason', null);
        unset($extraDue['quote']);
        $this->postJson($store, [...$extraDue, 'confirm_financial' => false])->assertUnprocessable()->assertJsonValidationErrors('confirm_financial');
        try {
            app(\App\Services\Fiscal\FiscalDocumentIntentService::class)
                ->createForExistingSale($entry->sale, 'paid-correction-no-fel', $admin->id);
            $this->fail('Una venta con cobro heredado no puede entrar al flujo FEL ordinario.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sale', $exception->errors());
        }

        TenantModule::query()->updateOrCreate(['business_id' => $business->id, 'module' => 'reports'], ['is_enabled' => true, 'enabled_at' => now()]);
        $this->get(route('reports.sales'))->assertInertia(fn ($page) => $page->where('summary.0.value', 1)->where('summary.2.value', 246.94));
        $issues = app(\App\Support\SystemIntegrityAuditor::class)->audit(['business' => $business->id, 'section' => 'sales'])['results']['sales'];
        $this->assertEmpty($issues, json_encode(array_column($issues, 'issue_type')) ?: '');
        $entry->refresh()->sale()->update(['certification_status' => 'pending']);
        $this->postJson($store, [...$payload, 'sale_id' => $entry->sale_id, 'idempotency_key' => 'paid-correction-fel-blocked'])
            ->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        Http::assertNothingSent();
    }

    public function test_route_commercial_complement_collects_only_the_difference_on_the_same_entry(): void
    {
        [$business, , $admin, $seller, , $entry] = $this->correctionEntry();
        $original = $entry->sale;
        $product = $original->items()->sole()->product;
        $service = app(RoutePostConversionCollectionService::class);
        $first = $service->collect($entry, ['payment_method' => 'cash'], $seller, 'route-b3-initial');
        $oldPayment = $original->payments()->sole()->getAttributes();
        $store = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $payload = [
            'sale_id' => $original->id, 'reason' => 'Se entregó una unidad adicional',
            'idempotency_key' => 'route-b3-adjustment', 'confirm_financial' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'additional_origin' => 'branch_stock']],
        ];
        $replacement = $this->actingAs($admin)->postJson($store, $payload)->assertOk()
            ->assertJsonPath('financial.pending_after', '123.47')->json('sale_id');
        $this->assertDatabaseCount('sale_payments', 1);
        $collect = route('routes.delivery-entries.commercial-corrections.collections.store', $entry);
        $data = ['payment_method' => 'transfer', 'expected_sale_id' => $replacement, 'amount' => '123.47',
            'confirmed' => true, 'idempotency_key' => 'route-b3-complement'];
        $this->actingAs($admin)->postJson($collect, [...$data, 'amount' => '370.41', 'idempotency_key' => 'wrong-complement-amount'])
            ->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $second = $this->postJson($collect, $data)->assertOk()->json('collection_id');
        $this->assertNotSame($first->resultId, $second);
        $this->assertDatabaseHas('route_post_conversion_collections', [
            'id' => $second, 'route_delivery_batch_pre_sale_id' => $entry->id, 'sale_id' => $replacement, 'amount' => 123.47,
        ]);
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'payment_status' => 'paid', 'amount_paid' => 370.41]);
        $this->assertSame($oldPayment, $original->payments()->sole()->getAttributes());
        $this->postJson($collect, $data)->assertOk()->assertJsonPath('collection_id', $second);
        $this->assertDatabaseCount('sale_payments', 2);
        $reversals = app(\App\Services\Routes\RoutePostConversionCollectionReversalService::class);
        $source = \App\Models\RoutePostConversionCollection::query()->findOrFail($first->resultId);
        $reverse = ['reason_code' => 'other', 'explanation' => 'El cobro original quedó sin efecto', 'confirmed' => true];
        $reversals->reverse($source, $reverse, $admin, 'route-b3-reverse-original');
        $this->assertTrue($reversals->reverse($source, $reverse, $admin, 'route-b3-reverse-original')->replayed);
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'payment_status' => 'partial', 'amount_paid' => 123.47]);
        $this->assertDatabaseHas('sales', ['id' => $original->id, 'status' => 'cancelled', 'amount_paid' => 246.94]);
        $this->postJson($collect, [...$data, 'idempotency_key' => 'route-b3-recollect-original', 'amount' => '246.94'])->assertOk();
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'payment_status' => 'paid', 'amount_paid' => 370.41]);
        $this->assertDatabaseCount('sale_payments', 3);
        $this->assertSame(0, CashMovement::query()->where('business_id', $business->id)->count());
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_route_excess_stays_pending_until_cash_is_returned_from_custody_and_then_from_open_cash(): void
    {
        $this->withoutVite();
        [$business, $branch, $admin, $seller, , $entry] = $this->correctionEntry();
        $original = $entry->sale;
        $product = $original->items()->sole()->product;
        $captured = app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'route-b3-refund-original');
        $payment = $original->payments()->sole();
        $originalPayment = $payment->getAttributes();
        $this->actingAs($admin);
        $saved = $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
            'sale_id' => $original->id, 'reason' => 'Devolución física de una unidad',
            'idempotency_key' => 'route-b3-excess', 'confirm_financial' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'returned_quantity' => 1]],
        ])->assertOk()->assertJsonPath('financial.excess', '123.47');
        $this->assertDatabaseCount('sale_refunds', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->get(route('routes.delivery-entries.commercial-corrections.show', $entry))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('editor.finance.refund_due', '123.47')
                ->where('editor.finance.refund_options.0.source', 'custody')->where('editor.finance.refund_options.0.available', '246.94'));
        $refund = [
            'sale_id' => $saved->json('sale_id'), 'payment_id' => $payment->id,
            'source' => 'custody', 'amount' => '20.00', 'reason' => 'Devolución parcial recibida',
            'evidence' => 'Recibido por el cliente, comprobante REF-01', 'confirmed' => true,
            'idempotency_key' => 'route-b3-custody-refund',
        ];
        $url = route('routes.delivery-entries.commercial-corrections.refunds.store', $entry);
        $this->postJson($url, [...$refund, 'confirmed' => false])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $custody = $this->postJson($url, $refund)->assertOk()->assertJsonPath('refund_due', '103.47');
        $this->postJson($url, $refund)->assertOk()->assertJsonPath('refund_id', $custody->json('refund_id'));
        $this->assertDatabaseCount('cash_movements', 0);
        $eligible = app(RouteCashSettlementEligibility::class)->forCollector($business->id, $branch->id, $seller->id)->sole();
        $this->assertSame('226.94', $eligible['amount']);
        $draft = app(RouteCashSettlementDraftService::class)->create($admin, $seller->id, [
            ['origin' => 'post_conversion_collection', 'collection_id' => $captured->resultId],
        ], 'route-b3-refund-settlement-draft');
        $settlement = RouteCashSettlement::query()->findOrFail($draft->resultId);
        $this->assertSame('226.94', $settlement->expected_amount);
        app(RouteCashSettlementService::class)->confirm($settlement, $admin, $admin->id, '226.94', null, 'route-b3-refund-settlement-confirm');
        $settlementAttributes = $settlement->refresh()->getAttributes();
        try {
            app(\App\Services\Routes\RouteCashSettlementReversalService::class)->reverse($settlement, [
                'reason_code' => 'cash_not_received_by_branch', 'explanation' => 'Conciliación de custodia', 'confirm_cash_adjustment' => true,
            ], $admin, 'route-b3-refund-settlement-reverse');
            $this->fail('Una liquidación con devoluciones parciales no puede reasignar efectivo a custodia.');
        } catch (ValidationException $exception) {
            $this->assertSame('No se puede revertir una liquidación con devoluciones parciales confirmadas.', $exception->errors()['items'][0]);
        }
        $this->postJson($url, [...$refund, 'idempotency_key' => 'route-b3-no-custody'])->assertUnprocessable()->assertJsonValidationErrors('source');
        $originalSession = CashRegisterSession::query()->findOrFail($settlement->cash_register_session_id);
        $originalSession->update(['status' => 'closed', 'closed_at' => now()]);
        $cashRefund = [...$refund, 'idempotency_key' => 'route-b3-branch-refund', 'source' => 'branch_cash', 'amount' => '30.00'];
        $this->postJson($url, $cashRefund)->assertUnprocessable();
        $newSession = CashRegisterSession::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'opened_by' => $admin->id,
            'status' => 'open', 'opening_amount' => 75, 'expected_cash' => 75, 'opened_at' => now(),
        ]);
        \App\Support\CashRegister::recordMovement($newSession, 'opening', 75, null, null, 'Apertura de prueba', $admin->id);
        $this->postJson($url, [...$cashRefund, 'idempotency_key' => 'route-b3-actual-branch-refund'])->assertOk()
            ->assertJsonPath('refund_due', '73.47');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->assertSame($settlementAttributes, $settlement->refresh()->getAttributes());
        $this->assertSame($originalPayment, $payment->refresh()->getAttributes());
        $this->assertDatabaseHas('cash_movements', ['cash_register_session_id' => $newSession->id, 'type' => 'sale_refund_cash', 'amount' => -30]);
        $this->assertDatabaseCount('sale_refunds', 2);
        $this->assertSame(0, \App\Support\CashRegisterClosingOperations::forSession($originalSession, 'cash', 'refund')['detail_total']);
        $cashRefunds = \App\Support\CashRegisterClosingOperations::forSession($newSession, 'cash', 'refund');
        $this->assertSame(1, $cashRefunds['detail_total']);
        $this->assertSame(-30.0, $cashRefunds['details'][0]['signed_amount']);
        $next = $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
            'sale_id' => $saved->json('sale_id'), 'idempotency_key' => 'route-b3-after-refunds',
            'reason' => 'Otra unidad efectivamente entregada', 'confirm_financial' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'additional_origin' => 'branch_stock']],
        ])->assertOk()->assertJsonPath('financial.pending_after', '50.00')->json('sale_id');
        $this->assertDatabaseHas('sales', ['id' => $next, 'amount_paid' => '196.94', 'payment_status' => 'partial']);
        TenantModule::query()->updateOrCreate(['business_id' => $business->id, 'module' => 'reports'], ['is_enabled' => true, 'enabled_at' => now()]);
        $this->get(route('reports.sales'))->assertInertia(fn ($page) => $page->where('summary.0.value', 1)
            ->where('summary.2.value', 246.94)->where('summary.7.value', 50));
        $issues = app(\App\Support\SystemIntegrityAuditor::class)->audit(['business' => $business->id, 'section' => 'sales'])['results']['sales'];
        $this->assertEmpty($issues, json_encode(array_column($issues, 'issue_type')) ?: '');
    }

    public function test_route_complement_is_collected_through_authorized_receivables_without_reposting_the_original_cash(): void
    {
        [$business, $branch, $admin, $seller, $preSale, $entry] = $this->correctionEntry(identifiedCustomer: true);
        $this->withoutVite();
        Http::fake();
        $original = $entry->sale;
        $product = $original->items()->sole()->product;
        $captured = app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'route-complement-original');
        $collection = RoutePostConversionCollection::query()->findOrFail($captured->resultId);
        $payment = $original->payments()->sole();
        $originalPayment = $payment->getAttributes();
        $store = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $preview = route('routes.delivery-entries.commercial-corrections.preview', $entry);
        $payload = [
            'sale_id' => $original->id, 'reason' => 'Unidad adicional', 'idempotency_key' => 'route-complement-disabled',
            'confirm_financial' => true, 'finance_difference' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'additional_origin' => 'branch_stock']],
        ];
        $this->actingAs($admin)->postJson($store, $payload)->assertUnprocessable();
        $this->assertSame('completed', $original->refresh()->status);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'credits', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantSetting::query()->where('business_id', $business->id)->update(['enable_credit_sales' => true]);
        $quote = $this->postJson($preview, $payload)->assertOk()
            ->assertJsonPath('financial.can_finance_difference', true)->assertJsonPath('financial.pending_after', '123.47');
        $account = AccountsReceivable::accountFor($preSale->customer, $branch->id);
        $account->update(['credit_limit' => 100]);
        $this->postJson($store, [...$payload, 'idempotency_key' => 'route-complement-over-limit', 'quote' => $quote->json('quote')])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_condition');
        $this->assertSame('0.00', $account->refresh()->current_balance);
        $this->assertSame($original->id, $entry->refresh()->sale_id);
        $this->assertDatabaseCount('route_commercial_corrections', 0);
        $account->update(['credit_limit' => null]);
        $payload['idempotency_key'] = 'route-complement-authorized';
        $payload['quote'] = $quote->json('quote');
        $saved = $this->postJson($store, $payload)->assertOk()->assertJsonPath('financial.credit_difference', true);
        $this->postJson($store, $payload)->assertOk()->assertJsonPath('sale_id', $saved->json('sale_id'));
        $this->assertSame('123.47', AccountsReceivable::accountFor($preSale->customer)->current_balance);
        $this->get(route('routes.delivery-entries.commercial-corrections.show', $entry))
            ->assertInertia(fn ($page) => $page->where('editor.statement_url', route('credits.accounts.statement', $preSale->customer_id)));

        $this->post(route('credits.payments.store'), [
            'customer_id' => $preSale->customer_id, 'amount' => '50.00', 'payment_method' => 'transfer',
            'idempotency_key' => 'route-complement-receivable-payment',
        ])->assertSessionHasNoErrors();
        $paymentOnDifference = \App\Models\CustomerCreditPayment::query()->where('customer_id', $preSale->customer_id)->sole();
        $this->assertSame($saved->json('sale_id'), $paymentOnDifference->allocations()->sole()->sale_id);
        $next = [
            ...$payload, 'sale_id' => $saved->json('sale_id'), 'idempotency_key' => 'route-complement-successive',
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'additional_origin' => 'branch_stock']],
        ];
        unset($next['quote'], $next['finance_difference']);
        $replacement = $this->postJson($store, $next)->assertOk()
            ->assertJsonPath('financial.paid', '296.94')->assertJsonPath('financial.pending_after', '196.94')->json('sale_id');
        $this->assertSame('196.94', AccountsReceivable::accountFor($preSale->customer)->current_balance);
        AccountsReceivable::cancelPayment($paymentOnDifference, $admin);
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'credit_balance' => 246.94, 'amount_paid' => 246.94]);
        $this->assertSame($originalPayment, $payment->refresh()->getAttributes());
        $this->assertSame('held_by_collector', $collection->refresh()->custody_status);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseHas('product_branch_stocks', ['business_id' => $business->id, 'product_id' => $product->id, 'stock' => 6]);

        $decrease = [
            ...$next, 'sale_id' => $replacement, 'idempotency_key' => 'route-excess-held-blocked',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'returned_quantity' => 3]],
        ];
        $this->postJson($preview, $decrease)->assertOk()
            ->assertJsonPath('financial.excess', '123.47')->assertJsonPath('financial.custody_status', 'held_by_collector');
        $this->postJson($store, $decrease)->assertUnprocessable()->assertJsonValidationErrors('financial');
        $this->postJson(route('routes.post-conversion-collections.reversals.store', $collection), [
            'idempotency_key' => 'route-origin-reversal-blocked', 'reason_code' => 'other',
            'explanation' => 'Cobro anterior a la sustitución', 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('sale');

        $draft = app(RouteCashSettlementDraftService::class)->create($admin, $seller->id, [
            ['origin' => 'post_conversion_collection', 'collection_id' => $collection->id],
        ], 'route-complement-cash-draft');
        $settlement = RouteCashSettlement::query()->findOrFail($draft->resultId);
        app(RouteCashSettlementService::class)->confirm($settlement, $admin, $admin->id, $original->total, null, 'route-complement-cash-settlement');
        $this->postJson($preview, $decrease)->assertOk()
            ->assertJsonPath('financial.excess', '123.47')->assertJsonPath('financial.settled', true);
        $this->postJson($store, [...$decrease, 'idempotency_key' => 'route-excess-settled-blocked'])
            ->assertUnprocessable()->assertJsonValidationErrors('financial');
        $this->assertSame($replacement, $entry->refresh()->sale_id);
        $this->assertSame('246.94', $account->refresh()->current_balance);
        $this->assertDatabaseCount('cash_movements', 1);
        Http::assertNothingSent();
    }

    public function test_route_complement_serializes_with_customer_payments_on_the_existing_account(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $schema = 'route_complement_race_'.bin2hex(random_bytes(6));
        $original = config('database.connections.'.DB::getDefaultConnection());
        $config = array_replace($original, ['search_path' => $schema]);
        config([
            'database.connections.complement_admin' => $original,
            'database.connections.complement_primary' => $config,
            'database.connections.complement_contender' => $config,
        ]);
        DB::connection('complement_admin')->statement('CREATE SCHEMA "'.$schema.'"');

        try {
            DB::usingConnection('complement_primary', function (): void {
                $this->artisan('migrate', ['--database' => 'complement_primary'])->assertExitCode(0);
                Permissions::syncDefaults();
                $contender = DB::connection('complement_contender');
                $contender->statement("SET lock_timeout = '350ms'");
                $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
                $this->withoutExceptionHandling([ValidationException::class]);

                [$business, $branch, $admin, $seller, $preSale, $entry] = $this->correctionEntry(identifiedCustomer: true);
                TenantModule::query()->create(['business_id' => $business->id, 'module' => 'credits', 'is_enabled' => true, 'enabled_at' => now()]);
                TenantSetting::query()->where('business_id', $business->id)->update(['enable_credit_sales' => true]);
                app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'route-race-original-cash');
                $productId = $entry->sale->items()->sole()->product_id;
                $customer = $preSale->customer;
                $account = AccountsReceivable::accountFor($customer, $branch->id);
                $correct = fn () => $this->actingAs($admin)->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
                    'sale_id' => $entry->sale_id, 'reason' => 'Unidad entregada',
                    'idempotency_key' => 'route-complement-race', 'confirm_financial' => true, 'finance_difference' => true,
                    'items' => [['product_id' => $productId, 'quantity' => 3, 'additional_origin' => 'branch_stock']],
                ]);
                $pay = fn () => AccountsReceivable::recordPayment($customer, $branch->id, 25, 'transfer', null, null, $admin);
                DB::transaction(function () use ($account, $correct): void {
                    $account->newQuery()->lockForUpdate()->findOrFail($account->id);
                    $this->assertComplementWaitsForAccount($correct);
                });
                $saleId = DB::transaction(function () use ($correct, $pay): int {
                    $saleId = $correct()->assertOk()->json('sale_id');
                    $this->assertComplementWaitsForAccount($pay);

                    return $saleId;
                });
                $payment = DB::usingConnection('complement_contender', $pay);
                $this->assertSame($saleId, $payment->allocations()->sole()->sale_id);
                $this->assertSame('98.47', $account->refresh()->current_balance);
                $this->assertDatabaseCount('route_commercial_corrections', 1);
                $this->assertDatabaseCount('sale_payments', 1);
                $this->assertDatabaseCount('cash_movements', 0);
            });
        } finally {
            DB::purge('complement_contender');
            DB::purge('complement_primary');
            DB::connection('complement_admin')->statement('DROP SCHEMA "'.$schema.'" CASCADE');
            DB::purge('complement_admin');
        }
    }

    private function assertComplementWaitsForAccount(callable $operation): void
    {
        try {
            DB::usingConnection('complement_contender', $operation);
            $this->fail('La operación competidora debía esperar la cuenta de crédito.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->errorInfo[0]);
            $this->assertStringContainsString('from "customer_credit_accounts"', strtolower($exception->getSql()));
        }
    }

    public function test_paid_route_corrections_serialize_with_receivables_and_preserve_concurrent_settlement(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $schema = 'paid_route_race_'.bin2hex(random_bytes(6));
        $original = config('database.connections.'.DB::getDefaultConnection());
        $config = array_replace($original, ['search_path' => $schema]);
        config([
            'database.connections.paid_route_admin' => $original,
            'database.connections.paid_route_primary' => $config,
            'database.connections.paid_route_contender' => $config,
        ]);
        DB::connection('paid_route_admin')->statement('CREATE SCHEMA "'.$schema.'"');

        try {
            DB::usingConnection('paid_route_primary', function (): void {
                $this->artisan('migrate', ['--database' => 'paid_route_primary'])->assertExitCode(0);
                Permissions::syncDefaults();
                $contender = DB::connection('paid_route_contender');
                $contender->statement("SET lock_timeout = '350ms'");
                $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
                $this->withoutExceptionHandling([ValidationException::class]);

                [, $branch, $admin, , $preSale, $entry] = $this->correctionEntry();
                $sale = $entry->sale;
                $sale->update(['payment_method' => 'credit', 'is_credit_sale' => true, 'credit_balance' => $sale->total]);
                AccountsReceivable::createCharge($sale, $admin->id);
                $payload = [...$this->correctionPayload($entry, 'paid-route-race-credit'), 'confirm_financial' => true];
                $correct = fn () => $this->actingAs($admin)->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload);
                DB::transaction(function () use ($branch, $admin, $preSale, $correct): void {
                    AccountsReceivable::recordPayment($preSale->customer, $branch->id, 60, 'transfer', null, null, $admin);
                    try {
                        DB::usingConnection('paid_route_contender', $correct);
                        $this->fail('La corrección debe esperar la cuenta de cartera.');
                    } catch (QueryException $exception) {
                        $this->assertSame('55P03', $exception->errorInfo[0]);
                        $this->assertStringContainsString('from "customer_credit_accounts"', strtolower($exception->getSql()));
                    }
                });
                DB::usingConnection('paid_route_contender', $correct)->assertOk()->assertJsonPath('financial.pending_after', '63.47');
                $this->assertSame('63.47', AccountsReceivable::accountFor($preSale->customer)->current_balance);

                [$business, $branch, $admin, $seller, , $entry] = $this->correctionEntry();
                $sale = $entry->sale;
                $product = $sale->items()->sole()->product;
                $other = $product->replicate()->fill(['code' => 'RACE-EXCHANGE-'.uniqid(), 'stock' => 10]);
                $other->save();
                ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $other->id, 'stock' => 10]);
                $capture = app(RoutePostConversionCollectionService::class)->collect($entry, ['payment_method' => 'cash'], $seller, 'paid-route-race-cash');
                $draft = app(RouteCashSettlementDraftService::class)->create($admin, $seller->id, [
                    ['origin' => 'post_conversion_collection', 'collection_id' => $capture->resultId],
                ], 'paid-route-race-draft');
                $settlement = RouteCashSettlement::query()->findOrFail($draft->resultId);
                $payload = [
                    'sale_id' => $sale->id, 'reason' => 'Sustitución equivalente', 'idempotency_key' => 'paid-route-race-correction',
                    'confirm_financial' => true, 'items' => [
                        ['product_id' => $product->id, 'quantity' => 0, 'returned_quantity' => 2],
                        ['product_id' => $other->id, 'quantity' => 2, 'additional_origin' => 'branch_stock'],
                    ],
                ];
                DB::transaction(function () use ($settlement, $admin, $seller, $sale, $entry, $payload): void {
                    app(RouteCashSettlementService::class)->confirm($settlement, $admin, $seller->id, $sale->total, null, 'paid-route-race-settle');
                    DB::usingConnection('paid_route_contender', fn () => $this->actingAs($admin)
                        ->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload))
                        ->assertOk()->assertJsonPath('financial.pending_after', '0.00');
                });
                $this->assertSame('confirmed', $settlement->refresh()->status);
                $this->assertNotSame($sale->id, $entry->refresh()->sale_id);
                $this->assertDatabaseCount('sale_payments', 1);
                $this->assertDatabaseCount('cash_movements', 1);
            });
        } finally {
            DB::purge('paid_route_contender');
            DB::purge('paid_route_primary');
            DB::connection('paid_route_admin')->statement('DROP SCHEMA "'.$schema.'" CASCADE');
            DB::purge('paid_route_admin');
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
