<?php

namespace Tests\Feature;

use App\Models\ElectronicDocument;
use App\Models\CustomerCreditAccount;
use App\Models\FelCancellationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\RouteFelCorrectionPlan;
use App\Models\RoutePendingCollectionCase;
use App\Models\RouteDeliveryCollection;
use App\Models\RouteCashSettlement;
use App\Models\CashRegisterSession;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantFelSetting;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Services\Fel\FelProviderRejectedException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use App\Services\Routes\RouteCommercialCorrectionService;
use App\Services\Routes\RoutePendingCollectionService;
use App\Services\Routes\RouteDeliveryCollectionReversalService;
use App\Services\Routes\RouteCashSettlementDraftService;
use App\Services\Routes\RouteCashSettlementService;
use App\Services\Routes\RouteCashSettlementReversalService;
use App\Support\Permissions;
use App\Support\AccountsReceivable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\CreatesRoutePendingCollectionFixture;
use Tests\Support\DigifactRecoveryEvidence;
use Tests\TestCase;

class RouteFelCommercialCorrectionTest extends TestCase
{
    use CreatesRoutePendingCollectionFixture;
    use DatabaseTruncation;

    private const ORIGINAL = '5B5BA194-22C5-4377-99D4-B8F86820533D';

    private const REPLACEMENT = '00000000-0000-4000-8000-000000000042';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        Permissions::syncDefaults();
        config(['digifact.cancel_invoice_enabled' => true]);
        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_confirmed_route_correction_applies_only_the_difference_and_certifies_once(): void
    {
        [$actor, $entry, $sale, $document] = $this->certifiedRoute();
        $this->provider();
        $payload = $this->proposal($actor, $entry, $sale);
        $before = DB::table('stock_movements')->count();
        $url = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $result = $this->postJson($url, $payload)->assertOk()->assertJsonPath('complete', true);
        $replacement = Sale::findOrFail($result->json('sale_id'));
        $this->assertSame('80.00', $replacement->total);
        $this->assertSame('certified', $replacement->certification_status);
        $this->assertSame('cancelled', $document->refresh()->status);
        $this->assertSame(self::ORIGINAL, $document->uuid);
        $this->assertSame($replacement->id, $entry->refresh()->sale_id);
        $this->assertSame($before + 1, DB::table('stock_movements')->count());
        $this->assertDatabaseMissing('stock_movements', ['type' => 'sale_cancel']);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('route_commercial_corrections', 1);
        $this->assertDatabaseCount('route_fel_correction_plans', 1);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('sale_id', $replacement->id);
        $this->assertSame($before + 1, DB::table('stock_movements')->count());
    }

    public function test_confirmation_survives_local_failure_and_uncertain_certification_is_recovered_by_reference(): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $this->provider(uncertainCertification: true);
        $payload = $this->proposal($actor, $entry, $sale);
        $plan = app(RouteCommercialCorrectionService::class)->prepareFiscal($entry, $payload, $actor);
        $request = app(FelCancellationRequestService::class)->requestForRouteCorrection($plan, $actor);
        $this->assertTrue($request->canFinalizeLocally());
        $this->assertNull($plan->refresh()->replacement_sale_id);
        $this->assertSame('completed', $sale->refresh()->status);
        $before = DB::table('stock_movements')->count();
        DB::statement('ALTER TABLE route_commercial_corrections ADD CONSTRAINT test_route_unavailable CHECK (false) NOT VALID');
        try {
            app(FelCancellationFinalizer::class)->finalize($request, $actor, $sale->business_id);
            $this->fail('Se esperaba el fallo de persistencia local.');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->errorInfo[0]);
        } finally {
            DB::statement('ALTER TABLE route_commercial_corrections DROP CONSTRAINT test_route_unavailable');
        }
        $this->assertNotNull($request->refresh()->confirmed_at);
        $this->assertNotNull($request->finalization_error);
        $this->assertNull($request->finalized_at);
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame($before, DB::table('stock_movements')->count());

        $resume = route('routes.delivery-entries.commercial-corrections.fiscal-resume', $entry);
        $this->postJson($resume)->assertOk()->assertJsonPath('certification_status', FiscalDocumentIntent::UNKNOWN)
            ->assertJsonPath('commercial_applied', true)->assertJsonPath('complete', false);
        $intent = $plan->refresh()->intent;
        $xml = base64_encode(
            '<GTDocumento><DTE><DatosDTE><DatosEmision>'
            .'<DatosGenerales Tipo="FACT" CodigoMoneda="GTQ" FechaHoraEmision="2026-10-30T15:33:25-06:00"/>'
            .'<Emisor NITEmisor="5888492"/><Receptor IDReceptor="CF"/><Totales><GranTotal>80.00</GranTotal></Totales>'
            .'</DatosEmision><Certificacion><NumeroAutorizacion>'.self::REPLACEMENT.'</NumeroAutorizacion></Certificacion>'
            .'</DatosDTE></DTE></GTDocumento>',
        );
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->once()->withArgs(fn ($business, $reference, $date) =>
            $business->id === $sale->business_id && $reference === $intent->internal_reference && $date === '2026-10-30T15:33:25-06:00')
            ->andReturn(DigifactRecoveryEvidence::candidate(
                DigifactRecoveryEvidence::payload('80.00'),
                $intent->internal_reference,
                ['GUID' => self::REPLACEMENT, 'ResponseData1' => $xml],
                $xml,
            ));
        $this->app->instance(DigifactReconciliationService::class, $lookup);
        $this->postJson($resume)->assertOk()->assertJsonPath('complete', true);
        $this->postJson($resume)->assertOk()->assertJsonPath('complete', true);
        $document = $intent->fresh()->finalizedSale->electronicDocument()->sole();
        $this->assertSame(self::REPLACEMENT, $document->uuid);
        $this->assertSame($intent->internal_reference, $document->internal_reference);
        $this->assertSame($xml, $document->xml_base64);
        $this->assertDatabaseCount('fel_cancellation_requests', 1);
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('sales', 2);
        $this->assertSame($before + 1, DB::table('stock_movements')->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unconfirmedOutcomes')]
    public function test_rejected_or_unknown_cancellation_keeps_the_plan_and_disables_contingency(string $status): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $this->provider(cancellationStatus: $status);
        Permissions::assignDirectPermissions($actor, [Permissions::SALES_CANCEL, Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
        $payload = $this->proposal($actor, $entry, $sale);
        $url = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $before = DB::table('stock_movements')->count();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('cancellation_status', $status)->assertJsonPath('complete', false);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('cancellation_status', $status);
        $request = FelCancellationRequest::query()->sole();
        $this->assertNull(app(FelCancellationFinalizer::class)->offer($request, $sale, $actor));
        try {
            app(FelCancellationFinalizer::class)->cancelInternally($sale, $request, $actor, 'Contingencia simulada');
            $this->fail('La contingencia debe seguir bloqueada para este propósito.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('corrección fiscal de rutas', $exception->getMessage());
        }
        $this->assertNull($request->refresh()->commercial_reversed_at);
        $this->assertSame('completed', $sale->refresh()->status);
        $this->assertSame($before, DB::table('stock_movements')->count());
        $this->assertDatabaseCount('fiscal_document_intents', 0);
    }

    public static function unconfirmedOutcomes(): array
    {
        return [[FelCancellationRequest::REJECTED], [FelCancellationRequest::UNKNOWN]];
    }

    public function test_active_plan_serializes_stock_payment_and_competing_correction(): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $this->provider(expectCancellation: false);
        $payload = $this->proposal($actor, $entry, $sale);
        $stockId = DB::table('product_branch_stocks')->where('business_id', $sale->business_id)->value('id');
        $config = config('database.connections.'.DB::getDefaultConnection());
        config(['database.connections.route_fel_contender' => $config]);
        $contender = DB::connection('route_fel_contender');
        $contender->statement("SET lock_timeout = '250ms'");
        $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
        $prepare = fn (array $data) => app(RouteCommercialCorrectionService::class)->prepareFiscal($entry, $data, $actor);
        $consume = fn () => DB::table('product_branch_stocks')->where('id', $stockId)->update(['stock' => 0]);
        $pay = fn () => DB::table('sale_payments')->insert(['sale_id' => $sale->id,
            'business_id' => $sale->business_id, 'method' => 'transfer', 'amount' => 60]);

        try {
            DB::transaction(function () use ($prepare, $payload, $consume, $pay): void {
                $prepare($payload);
                foreach ([$consume, $pay, fn () => $prepare($payload)] as $competing) {
                    try {
                        DB::usingConnection('route_fel_contender', $competing);
                        $this->fail('La segunda sesión debía esperar la transacción que guarda el plan.');
                    } catch (QueryException $error) {
                        $this->assertSame('55P03', $error->errorInfo[0]);
                    }
                }
            });
            foreach ([$consume, $pay] as $competing) {
                try {
                    DB::usingConnection('route_fel_contender', $competing);
                    $this->fail('La corrección activa debía proteger sus existencias y cobros.');
                } catch (QueryException $error) {
                    $this->assertSame('P0001', $error->errorInfo[0]);
                }
            }
            $this->assertSame($prepare($payload)->id, DB::usingConnection('route_fel_contender', fn () => $prepare($payload))->id);
            $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), [
                ...$payload, 'idempotency_key' => 'another-route-correction',
            ])->assertUnprocessable();
            $foreign = User::factory()->create(['is_active' => true]);
            $this->actingAs($foreign)->postJson(route('routes.delivery-entries.commercial-corrections.fiscal-resume', $entry))->assertForbidden();
            $this->assertDatabaseCount('route_fel_correction_plans', 1);
            $this->assertDatabaseCount('sale_payments', 0);
        } finally {
            DB::purge('route_fel_contender');
        }
    }

    public function test_credit_route_correction_preserves_the_original_charge_and_posts_the_net_change_once(): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        TenantModule::query()->create(['business_id' => $sale->business_id, 'module' => 'credits', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantSetting::query()->where('business_id', $sale->business_id)->update(['enable_credit_sales' => true]);
        $customer = $sale->customer;
        $customer->update(['doc_type' => 'NIT', 'doc_number' => '1234567']);
        $sale->update(['payment_method' => 'credit', 'is_credit_sale' => true, 'credit_balance' => 60]);
        $charge = AccountsReceivable::createCharge($sale, $actor->id);
        $evidence = $charge->refresh()->getAttributes();
        $this->provider();
        $payload = $this->proposal($actor, $entry, $sale);
        $response = $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload)
            ->assertOk()->assertJsonPath('complete', true);
        $replacement = Sale::findOrFail($response->json('sale_id'));
        $this->assertSame('80.00', $replacement->credit_balance);
        $this->assertSame($evidence, $charge->refresh()->getAttributes());
        $this->assertSame('80.00', CustomerCreditAccount::findOrFail($charge->customer_credit_account_id)->current_balance);
        $this->assertDatabaseCount('customer_account_movements', 3);
        $this->assertDatabaseHas('customer_account_movements', ['sale_id' => $sale->id, 'type' => 'cancellation', 'amount' => 60]);
        $this->assertDatabaseHas('customer_account_movements', ['sale_id' => $replacement->id, 'type' => 'charge', 'amount' => 80]);
        $this->assertDatabaseCount('customer_credit_payment_allocations', 0);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('creditPayments')]
    public function test_c2_keeps_credit_allocations_and_reverses_the_payment_only_on_the_final_replacement(int $paid): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $customer = $this->enableCredit($sale);
        $sale->update(['payment_method' => 'credit', 'is_credit_sale' => true, 'credit_balance' => 60]);
        $charge = AccountsReceivable::createCharge($sale, $actor->id);
        $payment = AccountsReceivable::recordPayment($customer, $sale->branch_id, $paid, 'transfer', null, null, $actor);
        $allocation = $payment->allocations()->sole();
        $original = $allocation->getAttributes();
        $this->provider();
        $payload = $this->proposal($actor, $entry, $sale);
        $store = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $this->postJson($store, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm_financial');
        $apply = fn () => AccountsReceivable::recordPayment($customer, $sale->branch_id, 5, 'transfer', null, null, $actor);
        $reverse = fn () => AccountsReceivable::cancelPayment($payment, $actor, 'Reversa durante ajuste FEL');
        $operations = $paid < 60 ? [$apply, $reverse] : [$reverse];
        $plan = $this->prepareWhileFinancesContend($entry, [...$payload, 'confirm_financial' => true], $actor, $operations);
        $this->assertSame([$allocation->id], $plan->commercial_snapshot['financial']['payment']['allocation_ids']);
        $this->assertFinanceBlocked($reverse);
        if ($paid < 60) {
            $this->assertFinanceBlocked($apply);
        }
        $replacement = Sale::findOrFail($this->postJson($store, [...$payload, 'confirm_financial' => true])
            ->assertOk()->assertJsonPath('complete', true)->json('sale_id'));
        $pending = bcsub('80', (string) $paid, 2);
        $this->assertSame($pending, $replacement->credit_balance);
        $this->assertSame(bcadd('0', (string) $paid, 2), $replacement->amount_paid);
        $this->assertSame($original, $allocation->refresh()->getAttributes());
        $this->assertSame($pending, CustomerCreditAccount::findOrFail($charge->customer_credit_account_id)->current_balance);
        AccountsReceivable::cancelPayment($payment, $actor, 'Reversa después de certificar el reemplazo');
        $this->assertSame('80.00', $replacement->refresh()->credit_balance);
        $this->assertSame($original, $allocation->refresh()->getAttributes());
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('customer_credit_payments', 1);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public static function creditPayments(): array
    {
        return [[25], [60]];
    }

    public function test_c2_carries_a_closed_settlement_without_moving_cash_or_rewriting_history(): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $collection = $this->collectOriginal($sale, $actor);
        $draft = app(RouteCashSettlementDraftService::class)->create($actor, $actor->id, [
            ['origin' => 'delivery_collection', 'collection_id' => $collection->id],
        ], 'c2-draft-closed-settlement');
        $settlement = RouteCashSettlement::findOrFail($draft->resultId);
        app(RouteCashSettlementService::class)->confirm($settlement, $actor, $actor->id, 60, null, 'c2-confirm-closed-settlement');
        $before = $settlement->refresh()->getAttributes();
        $session = CashRegisterSession::findOrFail($settlement->cash_register_session_id);
        $session->update(['status' => 'closed', 'closed_at' => now()]);
        $sessionBefore = $session->refresh()->getAttributes();
        $payment = $sale->payments()->sole();
        $paymentBefore = $payment->getAttributes();
        $product = $sale->items()->sole()->product;
        $substitute = $product->replicate();
        $substitute->fill(['code' => $product->code.'-equiv'])->save();
        ProductBranchStock::query()->create(['business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'product_id' => $substitute->id, 'stock' => 5]);
        $payload = $this->proposal($actor, $entry, $sale, [
            ['product_id' => $product->id, 'quantity' => 2, 'returned_quantity' => 1],
            ['product_id' => $substitute->id, 'quantity' => 1, 'additional_origin' => 'branch_stock'],
        ]);
        $this->provider();
        $reverse = fn () => app(RouteCashSettlementReversalService::class)->reverse($settlement, [
            'reason_code' => 'cash_not_received_by_branch', 'explanation' => 'No modificar mientras se concilia FEL',
        ], $actor, 'c2-block-settlement-reversal');
        $plan = $this->prepareWhileFinancesContend($entry, [...$payload, 'confirm_financial' => true], $actor, [$reverse]);
        $this->assertFinanceBlocked($reverse);
        $request = app(FelCancellationRequestService::class)->requestForRouteCorrection($plan, $actor);
        DB::statement('ALTER TABLE route_commercial_corrections ADD CONSTRAINT test_settled_correction_unavailable CHECK (false) NOT VALID');
        try {
            app(FelCancellationFinalizer::class)->finalize($request, $actor, $sale->business_id);
            $this->fail('Se esperaba el fallo de persistencia local.');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->errorInfo[0]);
        } finally {
            DB::statement('ALTER TABLE route_commercial_corrections DROP CONSTRAINT test_settled_correction_unavailable');
        }
        $this->assertNotNull($request->refresh()->confirmed_at);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $replacement = $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry),
            [...$payload, 'confirm_financial' => true])->assertOk()->assertJsonPath('complete', true)->json('sale_id');
        $this->assertDatabaseHas('sales', ['id' => $replacement, 'total' => 60, 'amount_paid' => 60, 'payment_status' => 'paid']);
        $this->assertSame($paymentBefore, $payment->refresh()->getAttributes());
        $this->assertSame($sessionBefore, $session->refresh()->getAttributes());
        $this->assertSame($before, $settlement->refresh()->getAttributes());
        $this->assertDatabaseCount('cash_movements', 1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paidDifferences')]
    public function test_c2_preserves_paid_differences_and_enables_only_the_existing_financial_actions(string $scenario): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $collection = $this->collectOriginal($sale, $actor);
        if ($scenario === 'credit') {
            $this->enableCredit($sale);
        }
        $this->provider();
        $product = $sale->items()->sole()->product_id;
        $payload = $this->proposal($actor, $entry, $sale, $scenario === 'refund'
            ? [['product_id' => $product, 'quantity' => 2, 'returned_quantity' => 1]]
            : [['product_id' => $product, 'quantity' => 4, 'additional_origin' => 'branch_stock']]);
        $payload += ['confirm_financial' => true, 'finance_difference' => $scenario === 'credit'];
        $plan = app(RouteCommercialCorrectionService::class)->prepareFiscal($entry, $payload, $actor);
        $this->assertFinanceBlocked(fn () => app(RouteDeliveryCollectionReversalService::class)->reverse($collection, [
            'reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'Cobro en verificación', 'confirmed' => true,
        ], $actor, 'c2-block-delivery-reversal'));
        $this->assertFinanceBlocked(fn () => app(RouteCashSettlementDraftService::class)->create($actor, $actor->id, [
            ['origin' => 'delivery_collection', 'collection_id' => $collection->id],
        ], 'c2-block-new-draft'));
        $replacement = $this->postJson(route('routes.delivery-entries.commercial-corrections.store', $entry), $payload)
            ->assertOk()->assertJsonPath('complete', true)->json('sale_id');
        $this->assertSame($replacement, $plan->refresh()->replacement_sale_id);
        if ($scenario === 'complement') {
            $this->postJson(route('routes.delivery-entries.commercial-corrections.collections.store', $entry), [
                'expected_sale_id' => $replacement, 'amount' => '20.00', 'payment_method' => 'transfer', 'confirmed' => true,
                'idempotency_key' => 'c2-complement-after-certification',
            ])->assertOk();
            $this->assertDatabaseHas('sales', ['id' => $replacement, 'amount_paid' => 80]);
            $this->assertDatabaseCount('sale_payments', 2);
            app(RouteDeliveryCollectionReversalService::class)->reverse($collection, [
                'reason_code' => 'payment_recorded_by_mistake', 'explanation' => 'Revisión del cobro en custodia', 'confirmed' => true,
            ], $actor, 'c2-reverse-original-after-certification');
            $this->assertDatabaseHas('sales', ['id' => $replacement, 'amount_paid' => 20, 'payment_status' => 'partial']);
        } elseif ($scenario === 'refund') {
            $this->postJson(route('routes.delivery-entries.commercial-corrections.refunds.store', $entry), [
                'sale_id' => $replacement, 'payment_id' => $collection->salePayment->id, 'source' => 'custody', 'amount' => '10.00',
                'reason' => 'Devuelto al cliente', 'evidence' => 'Recibo firmado', 'confirmed' => true,
                'idempotency_key' => 'c2-refund-after-certification',
            ])->assertOk()->assertJsonPath('refund_due', '10.00');
            $this->assertDatabaseHas('sales', ['id' => $replacement, 'amount_paid' => 50]);
        } else {
            $this->assertDatabaseHas('sales', ['id' => $replacement, 'is_credit_sale' => true, 'amount_paid' => 60, 'credit_balance' => 20]);
            $this->assertDatabaseHas('customer_account_movements', ['sale_id' => $replacement, 'type' => 'charge', 'amount' => 20]);
        }
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public static function paidDifferences(): array
    {
        return [['complement'], ['refund'], ['credit']];
    }

    public function test_c2_keeps_a_rejected_replacement_and_opens_one_manual_incident(): void
    {
        [$actor, $entry, $sale] = $this->certifiedRoute();
        $this->collectOriginal($sale, $actor);
        $this->provider(rejectedCertification: true);
        $payload = $this->proposal($actor, $entry, $sale) + ['confirm_financial' => true];
        $url = route('routes.delivery-entries.commercial-corrections.store', $entry);
        $replacement = $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('certification_status', FiscalDocumentIntent::REJECTED)->assertJsonPath('complete', false)->json('sale_id');
        $this->postJson(route('routes.delivery-entries.commercial-corrections.fiscal-resume', $entry))
            ->assertOk()->assertJsonPath('sale_id', $replacement)->assertJsonPath('can_resume', false);
        $this->assertSame($replacement, $entry->refresh()->sale_id);
        $this->assertDatabaseCount('sales', 2);
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('fel_cancellation_requests', 1);
        $this->assertDatabaseHas('fel_incidents', ['sale_id' => $replacement, 'type' => 'route_fiscal_replacement_rejected', 'status' => 'open']);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_a_legacy_non_fact_document_and_an_unverified_payment_origin_are_blocked_before_fel(): void
    {
        [$actor, $entry, $sale, $document] = $this->certifiedRoute();
        $url = route('routes.delivery-entries.commercial-corrections.preview', $entry);
        $item = $sale->items()->sole();
        $payload = ['sale_id' => $sale->id, 'items' => [['product_id' => $item->product_id, 'quantity' => 4]]];
        $original = $document->request_payload;
        $document->update(['request_payload' => array_replace($original, ['Header' => ['DocType' => 'FCAM']])]);
        $this->actingAs($actor)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $document->update(['request_payload' => $original]);
        $sale->payments()->create(['business_id' => $sale->business_id, 'method' => 'transfer', 'amount' => 60]);
        $sale->update(['payment_status' => 'paid', 'amount_paid' => 60]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $this->assertDatabaseCount('route_fel_correction_plans', 0);
        $this->assertDatabaseCount('fel_cancellation_requests', 0);
        Http::assertNothingSent();
    }

    public function test_route_correction_prepares_cancellation_from_historical_issuer_and_buyer(): void
    {
        [$actor, , $sale, $document] = $this->certifiedRoute();
        $settings = TenantFelSetting::query()->where('business_id', $sale->business_id)->sole();
        $settings->update(['affiliate_type' => 'GEN', 'test_base_url' => 'https://testnucgt.digifact.com/api']);
        \App\Models\TenantFelPhrase::query()->create([
            'business_id' => $sale->business_id, 'tenant_fel_setting_id' => $settings->id,
            'data_identifier' => '1', 'phrase_type' => '1', 'scenario_code' => '2',
            'type_data' => '1', 'type_value' => '1', 'scenario_data' => '1', 'scenario_value' => '2',
        ]);
        $payload = $document->request_payload;
        $payload['Buyer']['TaxID'] = '1234567';
        $payload['Header']['IssuedDateTime'] = '2026-10-01T09:30:00-06:00';
        $document->update(['request_payload' => $payload]);
        $sale->update(['customer_doc_number' => '9999999']);
        TenantFelSetting::query()->where('business_id', $sale->business_id)->update(['issuer_name' => 'Emisor actual']);
        Http::fake();

        $cancellation = app(FelCancellationRequestService::class)
            ->validateRouteCorrectionOrigin($document->fresh(), $actor, 'Corrección de productos');
        $this->assertSame('5888492', $cancellation['Taxid']);
        $this->assertSame('1234567', $cancellation['IdReceptor']);
        $this->assertSame('2026-10-01T09:30:00', $cancellation['FechaEmisionDocumentoAnular']);
        $document->update(['xml_base64' => base64_encode('<GTDocumento><DTE><DatosDTE><DatosEmision>'
            .'<DatosGenerales Tipo="FACT" FechaHoraEmision="2026-10-01T16:30:00Z"/><Emisor NITEmisor="5888492"/>'
            .'<Receptor IDReceptor="1234567"/><Totales><GranTotal>60.00</GranTotal></Totales></DatosEmision>'
            .'<Certificacion><NumeroAutorizacion>'.self::ORIGINAL.'</NumeroAutorizacion></Certificacion></DatosDTE></DTE></GTDocumento>')]);
        try {
            app(FelCancellationRequestService::class)
                ->validateRouteCorrectionOrigin($document->fresh(), $actor, 'Corrección de productos');
            $this->fail('La fecha contradictoria debe bloquear la corrección FEL.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('requiere reconciliación', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    private function certifiedRoute(): array
    {
        [$business, , $item] = $this->externalDeliveredUnpaidFixture();
        $actor = User::findOrFail($item->reconciled_by);
        $entry = $item->entry;
        $sale = $entry->sale;
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'fel_gt', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantFelSetting::query()->create([
            'business_id' => $business->id, 'enabled' => true, 'provider' => 'digifact', 'environment' => 'test',
            'issuer_tax_id' => '5888492', 'issuer_name' => 'Razón Social de Prueba, S.A.', 'username' => 'demo', 'password' => 'demo', 'cancel_contingency_enabled' => true,
        ]);
        $document = ElectronicDocument::query()->create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact', 'environment' => 'test',
            'document_type' => 'invoice', 'uuid' => self::ORIGINAL, 'status' => 'certified', 'issued_at' => '2026-10-01 15:30:00',
            'request_payload' => [
                'Header' => ['DocType' => 'FACT', 'IssuedDateTime' => '2026-10-01T09:30:00-06:00'],
                'Seller' => ['TaxID' => '5888492'],
                'Buyer' => ['TaxID' => 'CF'],
            ],
        ]);
        $sale->update(['document_type' => 'invoice', 'certification_status' => 'certified', 'fel_status' => 'CERTIFIED',
            'fel_uuid' => self::ORIGINAL, 'electronic_document_id' => $document->id]);

        return [$actor, $entry, $sale, $document];
    }

    private function proposal(User $actor, $entry, Sale $sale, ?array $items = null): array
    {
        $payload = ['sale_id' => $sale->id, 'items' => $items ?? [['product_id' => $sale->items()->sole()->product_id,
            'quantity' => 4, 'additional_origin' => 'branch_stock']]];
        $quote = $this->actingAs($actor)->postJson(route('routes.delivery-entries.commercial-corrections.preview', $entry), $payload)
            ->assertOk()->json('quote');

        return [...$payload, 'quote' => $quote, 'reason' => 'Una unidad adicional entregada', 'idempotency_key' => 'route-fel-correction-test'];
    }

    private function enableCredit(Sale $sale): \App\Models\Customer
    {
        TenantModule::query()->create(['business_id' => $sale->business_id, 'module' => 'credits', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantSetting::query()->where('business_id', $sale->business_id)->update(['enable_credit_sales' => true]);
        $customer = $sale->customer;
        $customer->update(['doc_type' => 'NIT', 'doc_number' => '1234567']);

        return $customer;
    }

    private function collectOriginal(Sale $sale, User $actor): RouteDeliveryCollection
    {
        $case = RoutePendingCollectionCase::query()->where('sale_id', $sale->id)->firstOrFail();
        $receipt = app(RoutePendingCollectionService::class)->collect($case, ['amount' => 60, 'payment_method' => 'cash'],
            $actor, 'c2-original-delivery-collection');

        return RouteDeliveryCollection::findOrFail($receipt->resultId);
    }

    private function assertFinanceBlocked(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Se esperaba el bloqueo de la operación financiera.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('corrección fiscal', $error->getMessage());
        }
    }

    private function prepareWhileFinancesContend($entry, array $payload, User $actor, array $operations): RouteFelCorrectionPlan
    {
        $config = config('database.connections.'.DB::getDefaultConnection());
        config(['database.connections.c2_contender' => $config]);
        $contender = DB::connection('c2_contender');
        $contender->statement("SET lock_timeout = '250ms'");
        $this->assertNotSame(DB::scalar('SELECT pg_backend_pid()'), $contender->scalar('SELECT pg_backend_pid()'));
        try {
            return DB::transaction(function () use ($entry, $payload, $actor, $operations) {
                $plan = app(RouteCommercialCorrectionService::class)->prepareFiscal($entry, $payload, $actor);
                foreach ($operations as $operation) {
                    try {
                        DB::usingConnection('c2_contender', $operation);
                        $this->fail('El cambio financiero debía esperar la protección del plan.');
                    } catch (QueryException $error) {
                        $this->assertSame('55P03', $error->errorInfo[0]);
                    }
                }

                return $plan;
            });
        } finally {
            DB::purge('c2_contender');
        }
    }

    private function provider(bool $uncertainCertification = false, string $cancellationStatus = FelCancellationRequest::CONFIRMED, bool $expectCancellation = true, bool $rejectedCertification = false): void
    {
        $invoice = Mockery::mock(DigifactInvoiceService::class)->makePartial();
        $invoice->shouldReceive('buildCancellationPayload')->andReturn([
            'Taxid' => '5888492', 'Autorizacion' => self::ORIGINAL, 'IdReceptor' => 'CF',
            'FechaEmisionDocumentoAnular' => '2026-10-01T09:30:00', 'MotivoAnulacion' => 'Una unidad adicional entregada', 'Username' => 'demo',
        ]);
        $invoice->shouldReceive('buildIntentPayload')->andReturnUsing(fn ($sale, $reference) => [
            ...DigifactRecoveryEvidence::payload((string) $sale->total),
            'AdditionalDocumentInfo' => ['AdditionalInfo' => [['Code' => $reference]]],
        ]);
        $invoice->shouldReceive('sendCancellation')->times($expectCancellation ? 1 : 0)->andReturnUsing(function () use ($cancellationStatus) {
            $this->assertSame(0, DB::connection()->transactionLevel());
            $this->assertDatabaseCount('route_fel_correction_plans', 1);
            $this->assertDatabaseCount('route_commercial_corrections', 0);

            return match ($cancellationStatus) {
                FelCancellationRequest::REJECTED => throw new FelProviderRejectedException('Rechazo simulado.', responsePayload: ['Codigo' => 2]),
                FelCancellationRequest::UNKNOWN => throw new ConnectionException('Interrupción simulada durante la anulación.'),
                default => ['Codigo' => '1', 'Autorizacion' => self::ORIGINAL],
            };
        });
        $certification = $invoice->shouldReceive('certifyIntent')->times($expectCancellation && $cancellationStatus === FelCancellationRequest::CONFIRMED ? 1 : 0);
        if ($uncertainCertification) {
            $certification->andThrow(new ConnectionException('Interrupción simulada durante la certificación.'));
        } elseif ($rejectedCertification) {
            $certification->andThrow(new FelProviderRejectedException('Rechazo simulado del reemplazo', responsePayload: ['Codigo' => 2]));
        } else {
            $certification->andReturn(['identifiers' => [], 'response_payload' => ['GUID' => self::REPLACEMENT]]);
        }
        $this->app->instance(DigifactInvoiceService::class, $invoice);
    }
}
