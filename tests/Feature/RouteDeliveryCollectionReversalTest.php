<?php

namespace Tests\Feature;

use App\Models\RouteDeliveryCollection;
use App\Models\RoutePendingCollectionCase;
use App\Models\User;
use App\Services\Routes\RouteDeliveryCollectionReversalService;
use App\Services\Routes\RouteCashSettlementDraftService;
use App\Services\Routes\RoutePendingCollectionService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CreatesRoutePendingCollectionFixture;
use Tests\TestCase;

class RouteDeliveryCollectionReversalTest extends TestCase
{
    use CreatesRoutePendingCollectionFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Permissions::syncDefaults();
    }

    public function test_transfer_reversal_uses_the_service_ledger_and_replays_idempotently(): void
    {
        [, , $item] = $this->externalDeliveredUnpaidFixture();
        $actor = User::query()->findOrFail($item->reconciled_by);
        $case = RoutePendingCollectionCase::query()->where('sale_id', $item->sale_id)->firstOrFail();
        $collection = RouteDeliveryCollection::query()->findOrFail(
            app(RoutePendingCollectionService::class)->collect($case, ['amount' => 60, 'payment_method' => 'transfer'], $actor, 'reversal-service-capture-0001')->resultId
        );
        $payload = ['reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'El banco confirmó que no recibió el pago.', 'confirmed' => true];
        $service = app(RouteDeliveryCollectionReversalService::class);
        $first = $service->reverse($collection, $payload, $actor, 'reversal-service-0001');
        $replay = $service->reverse($collection, $payload, $actor, 'reversal-service-0001');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $this->assertFalse($first->replayed);
        $this->assertTrue($replay->replayed);
        $this->assertSame($first->resultId, $replay->resultId);
        $this->assertSame('reversed', $collection->fresh()->status);
        $this->assertSame('reversed', $collection->salePayment->fresh()->status);
        $this->assertSame('unpaid', $collection->sale->fresh()->payment_status);
        $this->assertDatabaseCount('route_delivery_collection_reversals', 1);
    }

    public function test_delivered_route_complement_preserves_the_original_case_and_collection(): void
    {
        [, , $item] = $this->externalDeliveredUnpaidFixture();
        $actor = User::query()->findOrFail($item->reconciled_by);
        $entry = $item->entry;
        $original = $entry->sale;
        $product = $original->items()->sole()->product;
        $case = RoutePendingCollectionCase::query()->where('sale_id', $item->sale_id)->firstOrFail();
        $collection = RouteDeliveryCollection::query()->findOrFail(
            app(RoutePendingCollectionService::class)->collect($case, ['amount' => 60, 'payment_method' => 'transfer'], $actor, 'delivery-complement-original')->resultId
        );
        $priorCase = $case->refresh()->getAttributes();
        $priorCollection = $collection->getAttributes();
        $saleId = $this->actingAs($actor)->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
            'sale_id' => $original->id, 'reason' => 'Se entregó una unidad adicional', 'idempotency_key' => 'delivery-complement-correction',
            'confirm_financial' => true, 'items' => [['product_id' => $product->id, 'quantity' => 4, 'additional_origin' => 'branch_stock']],
        ])->assertOk()->assertJsonPath('financial.pending_after', '20.00')->json('sale_id');
        $url = route('routes.delivery-entries.commercial-corrections.collections.store', $entry);
        $payment = ['expected_sale_id' => $saleId, 'amount' => '20.00', 'payment_method' => 'transfer', 'confirmed' => true,
            'idempotency_key' => 'delivery-complement-payment'];
        $newCollection = $this->postJson($url, $payment)->assertOk()->json('collection_id');
        $this->postJson($url, $payment)->assertOk()->assertJsonPath('collection_id', $newCollection);
        $this->assertDatabaseHas('route_delivery_collections', ['id' => $newCollection, 'sale_id' => $saleId,
            'route_external_delivery_reconciliation_item_id' => $item->id, 'is_complementary' => true, 'amount' => 20]);
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'payment_status' => 'paid', 'amount_paid' => 80]);
        $this->assertSame($priorCase, $case->refresh()->getAttributes());
        $this->assertSame($priorCollection, $collection->refresh()->getAttributes());
        $this->assertDatabaseCount('cash_movements', 0);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_reversing_an_original_delivery_receipt_recalculates_the_current_sale_and_preserves_its_resolved_case(): void
    {
        $this->withoutVite();
        [$actor, $entry, $original, $case, $collection, $replacement] = $this->correctedDeliveredPayment(recapture: true);
        $historicalCase = $case->getAttributes();
        $historicalSale = $original->refresh()->getAttributes();
        $service = app(RouteDeliveryCollectionReversalService::class);
        $data = ['reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'El banco no recibió el pago', 'confirmed' => true];
        $result = $service->reverse($collection, $data, $actor, 'commercial-origin-reversal');
        $this->assertTrue($service->reverse($collection, $data, $actor, 'commercial-origin-reversal')->replayed);
        $this->assertSame($historicalCase, $case->refresh()->getAttributes());
        $this->assertSame($historicalSale, $original->refresh()->getAttributes());
        $this->assertDatabaseHas('route_delivery_collection_reversals', ['id' => $result->resultId,
            'route_pending_collection_case_id' => $case->id, 'applied_sale_id' => $replacement, 'amount_paid_before' => 60, 'amount_paid_after' => 0]);
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'payment_status' => 'unpaid', 'amount_paid' => 0]);
        $this->assertDatabaseCount('route_delivery_collection_reversals', 2);
        $this->assertDatabaseCount('cash_movements', 0);
        $replacement = $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
            'sale_id' => $replacement, 'reason' => 'Otra unidad entregada', 'idempotency_key' => 'commercial-origin-second-correction',
            'items' => [['product_id' => $original->items()->sole()->product_id, 'quantity' => 5, 'additional_origin' => 'branch_stock']],
        ])->assertOk()->json('sale_id');
        $queue = app(\App\Services\Routes\RoutePendingCollectionEligibility::class)->queue($actor->business_id, $actor->current_branch_id);
        $this->assertFalse($queue->contains(fn (array $candidate) => (int) $candidate['sale_id'] === $replacement));
        $this->postJson(route('routes.delivery-entries.commercial-corrections.collections.store', $entry), [
            'expected_sale_id' => $replacement, 'amount' => '100.00', 'payment_method' => 'transfer', 'confirmed' => true,
            'idempotency_key' => 'commercial-origin-recollection',
        ])->assertOk();
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'payment_status' => 'paid', 'amount_paid' => 100]);
        $this->assertSame($historicalCase, $case->refresh()->getAttributes());
        $this->assertDatabaseCount('route_pending_collection_cases', 1);
        $this->get(route('routes.pending-collections.show', $case))->assertOk()->assertInertia(fn ($page) => $page
            ->where('commercial_url', route('routes.delivery-entries.commercial-corrections.show', $entry))
            ->where('resolution_collection.status', 'reversed'));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $issues = app(\App\Support\SystemIntegrityAuditor::class)->audit(['business' => $actor->business_id, 'section' => 'sales'])['results']['sales'];
        $this->assertEmpty($issues, json_encode(array_column($issues, 'issue_type')) ?: '');
    }

    public function test_original_delivery_reversal_serializes_with_a_supplemental_payment(): void
    {
        $this->assertSame('testing', app()->environment());
        $database = DB::connection();
        $this->assertSame('blunk_test', $database->getDatabaseName());
        $this->assertSame('pgsql', $database->getDriverName());
        $schema = 'delivery_b4_'.bin2hex(random_bytes(6));
        $original = config('database.connections.'.DB::getDefaultConnection());
        $config = array_replace($original, ['search_path' => $schema]);
        config([
            'database.connections.delivery_b4_admin' => $original,
            'database.connections.delivery_b4_primary' => $config,
            'database.connections.delivery_b4_contender' => $config,
        ]);
        DB::connection('delivery_b4_admin')->statement('CREATE SCHEMA "'.$schema.'"');
        try {
            DB::usingConnection('delivery_b4_primary', function (): void {
                $this->artisan('migrate', ['--database' => 'delivery_b4_primary'])->assertExitCode(0);
                Permissions::syncDefaults();
                $contender = DB::connection('delivery_b4_contender');
                $contender->statement("SET lock_timeout = '350ms'");
                $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
                [$actor, $entry, , $case, $collection, $replacement] = $this->correctedDeliveredPayment();
                $caseBefore = $case->getAttributes();
                $this->withoutExceptionHandling([\Illuminate\Validation\ValidationException::class]);
                $url = route('routes.delivery-entries.commercial-corrections.collections.store', $entry);
                $fund = fn (string $amount, string $key) => $this->postJson($url, [
                    'expected_sale_id' => $replacement, 'amount' => $amount, 'payment_method' => 'transfer',
                    'confirmed' => true, 'idempotency_key' => $key,
                ]);
                DB::transaction(function () use ($actor, $collection, $fund): void {
                    app(RouteDeliveryCollectionReversalService::class)->reverse($collection, [
                        'reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'Confirmación bancaria', 'confirmed' => true,
                    ], $actor, 'commercial-origin-race-reverse');
                    try {
                        DB::usingConnection('delivery_b4_contender', fn () => $fund('20.00', 'commercial-origin-race-stale'));
                        $this->fail('El abono debe esperar el bloqueo de la entrega.');
                    } catch (QueryException $exception) {
                        $this->assertSame('55P03', $exception->errorInfo[0]);
                        $this->assertStringContainsString('from "route_delivery_batches"', strtolower($exception->getSql()));
                    }
                });
                DB::usingConnection('delivery_b4_contender', fn () => $fund('20.00', 'commercial-origin-race-stale'))
                    ->assertUnprocessable()->assertJsonValidationErrors('amount');
                DB::usingConnection('delivery_b4_contender', fn () => $fund('80.00', 'commercial-origin-race-current'))->assertOk();
                $this->assertDatabaseCount('sale_payments', 2);
                $this->assertDatabaseCount('route_delivery_collection_reversals', 1);
                $this->assertDatabaseCount('cash_movements', 0);
                $this->assertSame($caseBefore, $case->refresh()->getAttributes());
            });
        } finally {
            DB::purge('delivery_b4_contender');
            DB::purge('delivery_b4_primary');
            DB::connection('delivery_b4_admin')->statement('DROP SCHEMA "'.$schema.'" CASCADE');
            DB::purge('delivery_b4_admin');
        }
    }

    private function correctedDeliveredPayment(bool $recapture = false): array
    {
        [, , $item] = $this->externalDeliveredUnpaidFixture();
        $actor = User::query()->findOrFail($item->reconciled_by);
        $entry = $item->entry;
        $original = $entry->sale;
        $case = RoutePendingCollectionCase::query()->where('sale_id', $original->id)->firstOrFail();
        $capture = app(RoutePendingCollectionService::class)->collect($case, ['amount' => 60, 'payment_method' => 'transfer'], $actor, 'commercial-origin-payment');
        $collection = RouteDeliveryCollection::query()->findOrFail($capture->resultId);
        if ($recapture) {
            app(RouteDeliveryCollectionReversalService::class)->reverse($collection, [
                'reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'Registro original incorrecto', 'confirmed' => true,
            ], $actor, 'ordinary-reversal-before-commercial');
            $capture = app(RoutePendingCollectionService::class)
                ->collect($case->refresh(), ['amount' => 60, 'payment_method' => 'transfer'], $actor, 'commercial-origin-recapture');
            $collection = RouteDeliveryCollection::query()->findOrFail($capture->resultId);
        }
        $replacement = $this->actingAs($actor)->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
            'sale_id' => $original->id, 'reason' => 'Unidad entregada', 'idempotency_key' => 'commercial-origin-correction',
            'confirm_financial' => true, 'items' => [['product_id' => $original->items()->sole()->product_id, 'quantity' => 4, 'additional_origin' => 'branch_stock']],
        ])->assertOk()->json('sale_id');

        return [$actor, $entry, $original, $case->refresh(), $collection, $replacement];
    }

    public function test_delivery_agent_cannot_reverse_a_delivery_collection_without_the_administrative_permission(): void
    {
        [$business, $branch, $item] = $this->externalDeliveredUnpaidFixture();
        $manager = User::query()->findOrFail($item->reconciled_by);
        $case = RoutePendingCollectionCase::query()->where('sale_id', $item->sale_id)->firstOrFail();
        $collection = RouteDeliveryCollection::query()->findOrFail(
            app(RoutePendingCollectionService::class)->collect($case, ['amount' => 60, 'payment_method' => 'transfer'], $manager, 'reversal-service-denied-capture-0001')->resultId
        );
        $deliveryAgent = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'is_active' => true]);
        Permissions::assignRole($deliveryAgent, 'delivery_agent');

        $this->expectException(HttpException::class);
        app(RouteDeliveryCollectionReversalService::class)->reverse($collection, [
            'reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'No autorizado.', 'confirmed' => true,
        ], $deliveryAgent, 'reversal-service-denied-0001');
    }

    public function test_closed_in_app_delivery_can_be_reversed_then_recaptured_against_the_same_stop(): void
    {
        [$business, , $stop] = $this->closedInAppDeliveredUnpaidFixture();
        $actor = User::query()->findOrFail($stop->run->delivery_user_id);
        Permissions::assignRole($actor, 'owner');
        $case = RoutePendingCollectionCase::query()->where('sale_id', $stop->sale_id)->firstOrFail();
        $collections = app(RoutePendingCollectionService::class);
        $first = RouteDeliveryCollection::query()->findOrFail(
            $collections->collect($case, ['amount' => 60, 'payment_method' => 'card'], $actor, 'reversal-in-app-capture-0001')->resultId
        );
        app(RouteDeliveryCollectionReversalService::class)->reverse($first, [
            'reason_code' => 'wrong_customer', 'explanation' => 'El cobro se atribuyó a otro cliente.', 'confirmed' => true,
        ], $actor, 'reversal-in-app-0001');
        $second = $collections->collect($case->fresh(), ['amount' => 60, 'payment_method' => 'card'], $actor, 'reversal-in-app-recapture-0001');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $this->assertDatabaseHas('route_delivery_collections', ['id' => $first->id, 'route_delivery_stop_id' => $stop->id, 'status' => 'reversed']);
        $this->assertDatabaseHas('route_delivery_collections', ['id' => $second->resultId, 'route_delivery_stop_id' => $stop->id, 'status' => 'captured']);
        $issues = collect(app(\App\Support\SystemIntegrityAuditor::class)->audit(['business' => $business->id, 'section' => 'sales'])['results']['sales'])->pluck('issue_type');
        $this->assertFalse($issues->contains('delivery_collection_reversal_financial_mismatch'));
        $this->assertFalse($issues->contains('delivery_collection_reversal_case_mismatch'));

        $duplicate = RouteDeliveryCollection::query()->findOrFail($second->resultId)->replicate();
        $this->expectException(QueryException::class);
        $duplicate->save();
    }

    public function test_external_recapture_is_allowed_once_after_reversal_and_a_second_captured_row_hits_the_partial_indexes(): void
    {
        [, , $item] = $this->externalDeliveredUnpaidFixture();
        $actor = User::query()->findOrFail($item->reconciled_by);
        $case = RoutePendingCollectionCase::query()->where('sale_id', $item->sale_id)->firstOrFail();
        $collections = app(RoutePendingCollectionService::class);
        $first = RouteDeliveryCollection::query()->findOrFail(
            $collections->collect($case, ['amount' => 60, 'payment_method' => 'transfer'], $actor, 'reversal-external-capture-0001')->resultId
        );
        app(RouteDeliveryCollectionReversalService::class)->reverse($first, [
            'reason_code' => 'wrong_amount', 'explanation' => 'El importe se digitó contra la venta equivocada.', 'confirmed' => true,
        ], $actor, 'reversal-external-0001');
        $second = $collections->collect($case->fresh(), ['amount' => 60, 'payment_method' => 'transfer'], $actor, 'reversal-external-recapture-0001');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $this->assertDatabaseHas('route_delivery_collections', ['id' => $second->resultId, 'route_external_delivery_reconciliation_item_id' => $item->id, 'status' => 'captured']);
        $duplicate = RouteDeliveryCollection::query()->findOrFail($second->resultId)->replicate();
        $this->expectException(QueryException::class);
        $duplicate->save();
    }

    public function test_active_draft_settlement_blocks_reversal_before_any_financial_mutation(): void
    {
        [, , $item] = $this->externalDeliveredUnpaidFixture();
        $actor = User::query()->findOrFail($item->reconciled_by);
        $case = RoutePendingCollectionCase::query()->where('sale_id', $item->sale_id)->firstOrFail();
        $collection = RouteDeliveryCollection::query()->findOrFail(
            app(RoutePendingCollectionService::class)->collect($case, ['amount' => 60, 'payment_method' => 'cash'], $actor, 'reversal-settlement-capture-0001')->resultId
        );
        app(RouteCashSettlementDraftService::class)->create($actor, $actor->id, [['origin' => 'delivery_collection', 'collection_id' => $collection->id]], 'reversal-settlement-draft-0001');

        try {
            app(RouteDeliveryCollectionReversalService::class)->reverse($collection, [
                'reason_code' => 'duplicate_collection', 'explanation' => 'No debe cambiar cobro reservado.', 'confirmed' => true,
            ], $actor, 'reversal-settlement-blocked-0001');
            $this->fail('A draft settlement must block the reversal.');
        } catch (\Illuminate\Validation\ValidationException) {
        }

        $this->assertSame('captured', $collection->fresh()->status);
        $this->assertSame('paid', $collection->sale->fresh()->payment_status);
        $this->assertDatabaseCount('route_delivery_collection_reversals', 0);
    }
}
