<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Customer;
use App\Models\FelIncident;
use App\Models\FiscalDocumentIntent;
use App\Models\OperationIdempotencyKey;
use App\Models\Product;
use App\Models\ProductBranchStock;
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
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Services\Credits\CreditReservationInvoicePlanService;
use App\Services\Fel\FelProviderRejectedException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Services\Fiscal\ProvisionalCertificationRetry;
use App\Services\Fel\FelException;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DigifactRecoveryEvidence;
use Tests\TestCase;

class FiscalDocumentIntentDurabilityTest extends TestCase
{
    // Unlike RefreshDatabase, DatabaseTruncation does not keep the fixture in
    // a wrapping transaction. A separate pgsql connection can therefore prove
    // what another PHP worker would observe while Digifact is still waiting.
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        Permissions::syncDefaults();
    }

    protected function tearDown(): void
    {
        DB::purge('pgsql_fel_observer');
        Mockery::close();

        parent::tearDown();
    }

    /**
     * Two independent PostgreSQL sessions exercise the same snapshot line.
     * The second session cannot lock it while the first allocation is open;
     * after commit it must revalidate and reject the exhausted quantity.
     * This tests the services and row-lock boundary, not an HTTP/worker race.
     */
    public function test_independent_postgresql_sessions_serialize_discounted_reservation_consumption(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente concurrencia',
            'country' => 'GT',
            'doc_type' => 'NIT',
            'doc_number' => '1234567',
        ]);
        $receipt = CreditReceipt::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_type' => $customer->doc_type,
            'customer_doc_number' => $customer->doc_number,
            'receipt_number' => 1,
            'status' => 'pending',
            'subtotal' => '58.45',
            'discount_amount' => '0.45',
            'discount_type' => 'fixed',
            'discount_value' => '0.45',
            'snapshot_version' => 1,
            'total' => '58.00',
            'pending_total' => '58.00',
            'created_by' => $user->id,
        ]);
        $line = CreditReceiptLine::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'credit_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => '1.0000',
            'qty_reserved' => '1.0000',
            'qty_invoiced' => '0.0000',
            'qty_cancelled' => '0.0000',
            'qty_pending' => '1.0000',
            'unit_price' => '58.45',
            'discount_amount' => '0.45',
            'subtotal_before_discount' => '58.45',
            'line_discount_amount' => '0.00',
            'general_discount_amount' => '0.45',
            'total_after_discount' => '58.00',
            'line_total' => '58.00',
            'pending_total' => '58.00',
            'status' => 'pending',
        ]);
        $observer = $this->independentObserverConnection();
        $this->assertNotSame(DB::connection()->getPdo(), $observer->getPdo());

        DB::transaction(function () use ($business, $user, $product, $branch, $line, $observer): void {
            $plan = app(CreditReservationInvoicePlanService::class)->prepare(
                $business->id,
                $branch->id,
                [['credit_line_id' => $line->id, 'quantity' => '1.0000']],
                lockForUpdate: true,
            );
            $this->assertSame('58.00', $plan['totals']['net']);

            // An independent checkout cannot obtain the locked reservation
            // line before the first transaction has committed its allocation.
            try {
                $observer->transaction(function () use ($observer, $line): void {
                    $observer->select('SELECT id FROM credit_receipt_lines WHERE id = ? FOR UPDATE NOWAIT', [$line->id]);
                });
                $this->fail('La segunda conexión adquirió la reserva mientras estaba bloqueada.');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) ($exception->errorInfo[0] ?? $exception->getCode()));
            }

            $sale = Sale::query()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'customer_id' => $line->receipt->customer_id,
                'customer_name' => $line->receipt->customer_name,
                'total' => '58.00',
                'payment_method' => 'cash',
                'payment_status' => 'paid',
                'amount_paid' => '58.00',
                'is_credit_sale' => false,
                'document_type' => 'receipt',
                'status' => 'completed',
                'created_by' => $user->id,
            ]);
            $item = SaleItem::query()->create([
                'business_id' => $business->id,
                'sale_id' => $sale->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => '1.0000',
                'unit_price' => '58.45',
                'unit_cost' => '0.00',
                'total' => '58.00',
                'total_before_discount' => '58.45',
                'line_discount_amount' => '0.00',
                'general_discount_amount' => '0.45',
                'total_after_discount' => '58.00',
            ]);
            app(CreditReservationInvoiceAllocationService::class)->persist($sale, $item, $line, $plan['lines'][0]);
        });

        // The second connection now sees committed quantities, not a stale
        // preview or an uncommitted allocation from the first connection.
        $this->assertSame('0.0000', (string) $observer->table('credit_receipt_lines')->where('id', $line->id)->value('qty_pending'));
        $this->assertSame(1, $observer->table('credit_receipt_line_invoice')->where('credit_receipt_line_id', $line->id)->whereNull('reversed_at')->count());

        $defaultConnection = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_fel_observer');
        try {
            try {
                $observer->transaction(fn () => app(CreditReservationInvoicePlanService::class)->prepare(
                    $business->id,
                    $branch->id,
                    [['credit_line_id' => $line->id, 'quantity' => '1.0000']],
                    lockForUpdate: true,
                ));
                $this->fail('La segunda conexión volvió a consumir una reserva agotada.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('lines', $exception->errors());
            }
        } finally {
            DB::setDefaultConnection($defaultConnection);
        }

        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_items', 1);
        $this->assertDatabaseCount('credit_receipt_line_invoice', 1);
        $this->assertSame('58.00', (string) CreditReceiptLineInvoice::query()->sole()->total_after_discount);
        $this->assertSame('0.0000', (string) $line->fresh()->qty_pending);
    }

    public function test_pending_intent_is_visible_to_an_independent_postgresql_connection_before_digifact_returns(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $key = 'durable-intent-'.uniqid();
        $observer = $this->independentObserverConnection();
        $observed = false;

        Http::fake([
            '*v2/transform/nuc_json*' => function () use ($business, $user, $product, $branch, $key, $observer, &$observed) {
                $this->assertNotSame(DB::connection()->getPdo(), $observer->getPdo());
                $intent = $observer->table('fiscal_document_intents')
                    ->where('business_id', $business->id)
                    ->where('idempotency_key', $key)
                    ->first();

                $this->assertNotNull($intent);
                $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
                $this->assertNotNull($intent->certification_dispatched_at);
                $this->assertNotEmpty(json_decode($intent->certification_dispatch, true)['reference']);
                $this->assertSame(0, DB::connection()->transactionLevel());
                DB::usingConnection('pgsql_fel_observer', function () use ($intent): void {
                    $competing = FiscalDocumentIntent::query()->findOrFail($intent->id);
                    $service = app(FiscalDocumentIntentService::class);
                    $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->certify($competing)->status);
                    $this->assertSame('dispatch_reserved', $service->reconcile($competing)->last_reconciliation_result['outcome']);
                    $this->assertFalse($competing->fresh()->canAcceptProvisional());
                    try {
                        $service->acceptProvisionalCommercialFinalization($competing, $competing->created_by);
                        $this->fail('Un envío activo no autoriza el cierre provisional por reloj.');
                    } catch (ValidationException $exception) {
                        $this->assertArrayHasKey('intent', $exception->errors());
                    }
                });
                $this->assertNotEmpty($intent->fiscal_payload);
                $this->assertNotEmpty($intent->operation_payload);
                $this->assertSame(1, $observer->table('operation_idempotency_keys')
                    ->where('business_id', $business->id)
                    ->where('branch_id', $branch->id)
                    ->where('user_id', $user->id)
                    ->where('operation_type', 'pos_sale')
                    ->where('idempotency_key', $key)
                    ->count());
                $this->assertSame(1, $observer->table('stock_reservations')
                    ->where('business_id', $business->id)
                    ->where('source_type', 'fiscal_document_intent')
                    ->where('source_id', $intent->id)
                    ->where('product_id', $product->id)
                    ->where('status', 'active')
                    ->count());
                $this->assertSame(0, $observer->table('sales')->where('business_id', $business->id)->count());
                $this->assertSame(0, $observer->table('sale_payments')->count());
                $this->assertSame(0, $observer->table('stock_movements')->count());
                $this->assertSame(0, $observer->table('cash_movements')->count());
                $observed = true;

                throw new ConnectionException('Simulated Digifact timeout after durable intent commit.');
            },
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, $key))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHas('warning');

        $this->assertTrue($observed, 'The controlled Digifact request was not reached.');
        $this->assertDatabaseHas('fiscal_document_intents', [
            'business_id' => $business->id,
            'idempotency_key' => $key,
            'status' => FiscalDocumentIntent::UNKNOWN,
        ]);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_pos_fel_budget_is_shared_by_authentication_and_certification(): void
    {
        [$business, $user, $product] = $this->context();
        $business->tenantFelSetting->update(['token' => null, 'token_expires_at' => null]);
        config(['digifact.token_timeout' => 10, 'digifact.certification_timeout' => 20, 'digifact.connect_timeout' => 9]);
        $timeouts = [];
        Http::fake(function ($request, $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];
            $this->assertLessThanOrEqual($options['timeout'], $options['connect_timeout']);

            return str_contains($request->url(), 'login/get_token')
                ? Http::response(['Token' => 'synthetic-token'])
                : Http::response(['Codigo' => 1, 'GUID' => DigifactRecoveryEvidence::UUID, 'Serie' => 'A', 'Numero' => '42']);
        });
        $this->actingAs($user)->post(route('sales.store'), $this->invoicePayload($product, 'fel-budget-'.uniqid()))
            ->assertSessionHas('fel_print_url');
        $this->assertCount(2, $timeouts);
        $this->assertLessThanOrEqual(7, $timeouts[0]);
        $this->assertLessThan($timeouts[0], $timeouts[1]);
        $intent = FiscalDocumentIntent::sole();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->post(route('fiscal-intents.provisional-receipt.accept', $intent))
            ->assertSessionHas('fel_print_sale_id', $intent->finalized_sale_id)
            ->assertSessionMissing('provisional_receipt_url');
        $this->assertNull($intent->fresh()->provisional_accepted_at);
        $this->assertProvisionalRetryCommerce($intent);
        Http::assertSentCount(2);
    }

    public function test_pos_fel_exhausted_budget_skips_provider_and_preserves_the_original_intent(): void
    {
        [, $user, $product, $branch] = $this->context();
        config(['digifact.pos_certification_budget_ms' => 0]);
        Http::fake();
        $key = 'fel-expired-budget-'.uniqid();
        $this->actingAs($user)->post(route('sales.store'), $this->invoicePayload($product, $key))->assertSessionHas('warning');
        $intent = FiscalDocumentIntent::sole();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $this->assertSame($key, $intent->idempotency_key);
        $this->assertNotNull($intent->certification_dispatched_at);
        $this->getJson(route('operation-drafts.pos-sale-status', ['idempotency_key' => $key, 'branch_id' => $branch->id]))
            ->assertJsonPath('can_accept_provisional', true);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        Http::assertNothingSent();
    }

    public function test_pos_fel_late_recovery_serializes_provisional_acceptance_and_reuses_the_original_sale(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $key = 'fel-late-'.uniqid();
        $posts = 0;
        Http::fake(function () use (&$posts) {
            $posts++;
            throw new ConnectionException('Simulated transport timeout');
        });
        $this->actingAs($user)->post(route('sales.store'), $this->invoicePayload($product, $key))->assertSessionHas('warning');
        $intent = FiscalDocumentIntent::sole();
        $status = route('operation-drafts.pos-sale-status', ['idempotency_key' => $key, 'branch_id' => $branch->id]);
        $this->getJson($status)->assertJsonPath('can_accept_provisional', true);
        $this->independentObserverConnection();
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->once()->andReturnUsing(function () use ($intent, $user, $status) {
            DB::usingConnection('pgsql_fel_observer', function () use ($intent, $user) {
                $current = FiscalDocumentIntent::findOrFail($intent->id);
                app(FiscalDocumentIntentService::class)->acceptProvisionalCommercialFinalization($current, $user->id);
            });
            $this->post(route('fiscal-intents.provisional-receipt.accept', $intent))->assertSessionHas('provisional_receipt_url');
            $this->getJson($status)->assertJsonPath('provisional_accepted', true)
                ->assertJsonPath('provisional_receipt_url', route('fiscal-intents.provisional-receipt', $intent));

            return DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference,
                ['GUID' => DigifactRecoveryEvidence::UUID, 'Serie' => 'A', 'Numero' => '42']);
        });
        $service = new FiscalDocumentIntentService(app(DigifactInvoiceService::class), $lookup);
        $result = $service->reconcile($intent);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $result->status);
        $this->assertSame($result->finalized_sale_id, $service->reconcile($result)->finalized_sale_id);
        $this->getJson($status)->assertJsonPath('status', 'finalized')->assertJsonPath('sale_id', $result->finalized_sale_id)
            ->assertJsonStructure(['document_url']);
        $this->assertSame(1, $posts);
        $this->assertDatabaseCount('fiscal_document_intents', 1);
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertProvisionalRetryCommerce($result);
    }

    public function test_reserved_dispatch_survives_worker_exit_before_sending_and_historical_pending_is_never_sent(): void
    {
        [$business, $user, , $branch] = $this->context();
        [$pending] = $this->convertedRouteCertificationFixture($business, $user, $branch, status: FiscalDocumentIntent::PENDING, sendReady: true);
        [$legacy] = $this->convertedRouteCertificationFixture($business, $user, $branch, status: FiscalDocumentIntent::PENDING);
        Http::fake();
        $service = app(FiscalDocumentIntentService::class);
        // Simulate process termination at the committed claim, before entering the HTTP client.
        $claim = new \ReflectionMethod($service, 'claimForCertification');
        $this->assertNotNull($claim->invoke($service, $pending)->certification_dispatched_at);
        $this->travel(6)->minutes();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->certify($pending)->status);
        $this->assertSame('legacy_dispatch_unverified', $service->certify($legacy)->last_reconciliation_result['outcome']);
        $this->assertNull($legacy->fresh()->certification_dispatched_at);
        $this->assertSame(0, DB::connection()->transactionLevel());
        Http::assertNothingSent();
    }

    public function test_recovery_after_response_persistence_failure_consults_original_reference_and_finalizes_once(): void
    {
        [$business, $user, , $branch] = $this->context();
        [$intent, $sale] = $this->convertedRouteCertificationFixture($business, $user, $branch, status: FiscalDocumentIntent::PENDING, sendReady: true);
        $payload = $intent->fiscal_payload;
        $payload['Seller']['Name'] = 'Emisor antes del cambio';
        $intent->update(['fiscal_payload' => $payload]);
        $uuid = '00000000-0000-4000-8000-000000000042';
        $xml = base64_encode('<GTDocumento><DTE><DatosDTE><DatosEmision><DatosGenerales Tipo="FACT"/>'
            .'<Emisor NITEmisor="1234567"/><Receptor IDReceptor="CF"/><Totales><GranTotal>100.00</GranTotal></Totales>'
            .'</DatosEmision><Certificacion><NumeroAutorizacion>'.$uuid.'</NumeroAutorizacion></Certificacion></DatosDTE></DTE></GTDocumento>');
        $verifiedXml = base64_encode(str_replace(
            ['NITEmisor="1234567"', '<DatosGenerales Tipo="FACT"/>'],
            ['NITEmisor="5888492"', '<DatosGenerales Tipo="FACT" CodigoMoneda="GTQ" FechaHoraEmision="2026-10-30T15:33:25-06:00"/>'],
            base64_decode($xml),
        ));
        $invoice = Mockery::mock(DigifactInvoiceService::class)->makePartial();
        $invoice->shouldReceive('certifyIntent')->once()->andReturn(['response_payload' => ['GUID' => $uuid], 'identifiers' => ['uuid' => $uuid, 'xml_base64' => $xml]]);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->twice()
            ->withArgs(fn (Business $scope, string $reference, string $date) => $scope->is($business)
                && $reference === $intent->internal_reference && $date === '2026-10-30T15:33:25-06:00')
            ->andReturn(
                DigifactRecoveryEvidence::candidate($payload, $intent->internal_reference, ['GUID' => $uuid, 'ResponseData1' => $xml], $xml),
                DigifactRecoveryEvidence::candidate($payload, $intent->internal_reference, ['GUID' => $uuid, 'ResponseData1' => $verifiedXml], $verifiedXml),
            );
        $service = new FiscalDocumentIntentService($invoice, $reconciliation);

        DB::statement("ALTER TABLE fiscal_document_intents ADD CONSTRAINT test_no_certification_write CHECK (status <> 'certified') NOT VALID");
        try {
            $service->certify($intent);
            $this->fail('The provider response could not be saved in this scenario.');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->errorInfo[0]);
        } finally {
            DB::statement('ALTER TABLE fiscal_document_intents DROP CONSTRAINT test_no_certification_write');
        }

        $original = $intent->fresh()->certification_dispatch;
        $this->assertSame($intent->internal_reference, $original['reference']);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->certify($intent)->status);
        TenantFelSetting::query()->where('business_id', $business->id)->update(['issuer_name' => null]);
        $this->app->instance(FiscalDocumentIntentService::class, $service);
        $this->travel(6)->minutes();
        $this->artisan('fel:reconcile-unknown-intents')->assertExitCode(0);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->fresh()->status);
        $this->assertSame('reconciliation_identity_mismatch', $intent->fresh()->last_reconciliation_result['outcome']);
        $this->assertSame(0, $intent->fresh()->negative_reconciliation_count);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->travel(6)->minutes();
        $this->artisan('fel:reconcile-unknown-intents')->assertExitCode(0);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->fresh()->status);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $service->reconcile($intent)->status);
        $this->assertSame($original, $intent->fresh()->certification_dispatch);
        $this->assertDatabaseHas('electronic_documents', ['sale_id' => $sale->id, 'uuid' => $uuid]);
        $normalize = static function (array $value) use (&$normalize): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn ($entry) => is_array($entry) ? $normalize($entry) : $entry, $value);
        };
        $this->assertSame($normalize($payload), $normalize($intent->fresh()->fiscal_payload));
        $this->assertSame('Emisor antes del cambio', $sale->fresh()->electronicDocument->fiscal_identity['issuer_name']);
        $document = $sale->fresh()->electronicDocument;
        $this->assertSame([], $document->fiscal_identity['conflicts']);
        $this->assertSame($verifiedXml, $document->xml_base64);
        $this->assertSame($xml, $intent->fresh()->last_reconciliation_result['identity_conflict']['xml']);
        $this->assertArrayNotHasKey('xml_base64', $document->toArray());
        $this->assertArrayNotHasKey('ResponseData1', $document->response_payload);
        $this->assertArrayNotHasKey('ResponseData1', $sale->fresh()->fel_raw_response);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $service->certify($intent)->status);
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_independent_provider_lock_serializes_reconciliation_retry_and_terminal_intents_stay_closed(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $intent = $this->unresolvedSaleIntent($business, $branch, $user, $product, $session);
        $observer = $this->independentObserverConnection();
        $key = 'fel-certification:'.$intent->id;
        $observer->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$key]);
        $service = app(FiscalDocumentIntentService::class);
        Http::fake();

        try {
            $this->assertNotSame(DB::connection()->getPdo(), $observer->getPdo());
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->reconcile($intent)->status);
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->retry($intent)->status);
            $actor = User::factory()->create(['role' => 'super_admin', 'is_super_admin' => true]);
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->cancelProvisionalCashSale(
                $intent, $actor, 'Cierre concurrente de prueba', 'Evidencia sintética del portal', now(),
                app(\App\Services\Fiscal\ProvisionalCashSaleCancellation::class),
            )->status);
            $this->assertSame(0, $intent->fresh()->negative_reconciliation_count);
            $this->assertNull($intent->fresh()->last_reconciliation_at);
        } finally {
            $observer->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
        }

        $intent->update([
            'status' => FiscalDocumentIntent::CANCELLED_NO_DTE,
            'next_reconciliation_at' => null,
            'last_reconciliation_result' => ['administrative_resolution' => ['source' => 'historical_fixture']],
        ]);
        $this->artisan('fel:reconcile-unknown-intents')->assertExitCode(0);
        $this->assertSame(FiscalDocumentIntent::CANCELLED_NO_DTE, $service->certify($intent)->status);
        $this->assertSame(FiscalDocumentIntent::CANCELLED_NO_DTE, $service->retry($intent)->status);
        $this->assertSame(['source' => 'historical_fixture'], $intent->fresh()->last_reconciliation_result['administrative_resolution']);
        Http::assertNothingSent();

        try {
            $observer->table('fiscal_document_intents')->where('id', $intent->id)->update(['status' => FiscalDocumentIntent::UNKNOWN]);
            $this->fail('A closed fiscal intent must remain closed.');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->errorInfo[0]);
        }
    }

    public function test_repeated_negative_reference_lookups_never_authorize_emission(): void
    {
        [$business, $user, , $branch] = $this->context();
        [$intent] = $this->convertedRouteCertificationFixture($business, $user, $branch, status: FiscalDocumentIntent::RETRYABLE);
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldNotReceive('certifyIntent');
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->times(4)->andReturn(['found' => false, 'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE, 'raw' => []]);
        $service = new FiscalDocumentIntentService($invoice, $reconciliation);
        foreach (range(1, 4) as $round) {
            $current = $service->retry($intent);
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $current->status);
            $this->assertSame(min($round, 3), $current->negative_reconciliation_count);
            $this->travel(5)->minutes();
        }
        $this->assertSame('manual_review_required', $current->last_reconciliation_result['outcome']);
        $this->assertNull($current->next_reconciliation_at);
        $this->assertDatabaseCount('electronic_documents', 0);
    }

    public function test_certification_http_401_does_not_repeat_the_post_and_schedules_reconciliation(): void
    {
        [$business, $user, $product] = $this->context();
        $key = 'pos-fel-unauthorized-'.uniqid();
        Http::preventStrayRequests();
        Http::fake(['*v2/transform/nuc_json*' => Http::response(['Codigo' => 401, 'Mensaje' => 'No autorizado'], 401)]);
        $this->actingAs($user)->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, $key))
            ->assertRedirect(route('sales.create'))->assertSessionHas('warning');
        Http::assertSentCount(1);
        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->where('idempotency_key', $key)->sole();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $this->assertNotNull($intent->certification_dispatched_at);
        $this->assertNotNull($intent->next_reconciliation_at);
        $this->assertSame($intent->provider_response, $intent->certification_dispatch_response);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_initial_certification_records_success_or_explicit_rejection_without_resending(): void
    {
        [$business, $user, , $branch] = $this->context();
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldNotReceive('findByInternalReference');
        $uuid = '00000000-0000-4000-8000-000000000042';
        foreach ([FiscalDocumentIntent::FINALIZED, FiscalDocumentIntent::REJECTED] as $expected) {
            [$intent] = $this->convertedRouteCertificationFixture($business, $user, $branch, status: FiscalDocumentIntent::PENDING, sendReady: true);
            $invoice = Mockery::mock(DigifactInvoiceService::class)->makePartial();
            $response = $invoice->shouldReceive('certifyIntent')->once();
            if ($expected === FiscalDocumentIntent::FINALIZED) {
                $response->andReturn(['response_payload' => ['GUID' => $uuid], 'identifiers' => []]);
            } else {
                $response->andThrow(new FelProviderRejectedException('Rechazo de datos fiscales', responsePayload: ['Codigo' => 2]));
            }
            $service = new FiscalDocumentIntentService($invoice, $reconciliation);
            $resolved = $service->certify($intent);
            $this->assertSame($expected, $resolved->status);
            $this->assertSame($resolved->provider_response, $resolved->certification_dispatch_response);
            $this->assertSame($expected, $service->certify($intent)->status);
        }
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_explicit_late_rejection_after_provisional_acceptance_preserves_sale_and_creates_a_critical_incident(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'cash_register_session_id' => $session->id,
            'created_by' => $user->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => 'PROVISIONAL-'.uniqid(),
            'idempotency_key' => 'provisional-'.uniqid(),
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => $this->operationPayload($business, $branch, $user, $product, $session),
            'fiscal_payload' => ['Header' => ['DocType' => 'FACT']],
        ]);
        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'source_type' => 'fiscal_document_intent',
            'source_id' => $intent->id,
            'quantity' => 1,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $service = app(FiscalDocumentIntentService::class);
        $accepted = $service->acceptProvisionalCommercialFinalization($intent, $user->id);
        $sale = $accepted->finalizedSale()->firstOrFail();
        $this->assertSame('completed', $sale->status);

        $before = [
            'sales' => Sale::query()->count(),
            'items' => SaleItem::query()->count(),
            'payments' => SalePayment::query()->count(),
            'stock' => StockMovement::query()->count(),
            'cash' => CashMovement::query()->count(),
            'documents' => DB::table('electronic_documents')->count(),
        ];

        $outcome = new \ReflectionMethod($service, 'recordCertificationFailure');
        $result = $outcome->invoke($service, $accepted->fresh(),
            new FelProviderRejectedException('Explicit provider rejection.', responsePayload: ['code' => 'REJECTED']));

        $this->assertSame(FiscalDocumentIntent::REJECTED, $result->status);
        $this->assertSame($sale->id, $result->finalized_sale_id);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'internal_reference' => $result->internal_reference,
            'type' => 'provisional_certification_rejected',
            'severity' => 'critical',
            'status' => 'open',
        ]);
        $this->assertSame($before['sales'], Sale::query()->count());
        $this->assertSame($before['items'], SaleItem::query()->count());
        $this->assertSame($before['payments'], SalePayment::query()->count());
        $this->assertSame($before['stock'], StockMovement::query()->count());
        $this->assertSame($before['cash'], CashMovement::query()->count());
        $this->assertSame($before['documents'], DB::table('electronic_documents')->count());
        $this->assertSame('consumed', StockReservation::query()->where('source_id', $intent->id)->sole()->status);
    }

    public function test_reconciliation_never_reconstructs_a_missing_commercial_sale_after_certification(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $intent = $this->unresolvedSaleIntent($business, $branch, $user, $product, $session);

        $raw = ['UUID' => DigifactRecoveryEvidence::UUID];

        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn(DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference, $raw));

        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldNotReceive('certifyIntent');
        $invoice->shouldReceive('extractCertificationIdentifiers')
            ->once()
            ->with($raw)
            ->andReturn(['uuid' => $raw['UUID']]);

        $result = (new FiscalDocumentIntentService(
            $invoice,
            $reconciliation,
        ))->reconcile($intent);

        $this->assertSame(
            $raw['UUID'],
            data_get($result->fiscal_identity_context, 'snapshot.authorization')
        );

        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $result->status);
        $this->assertNull($result->finalized_sale_id);
        $this->assertNotNull($result->last_finalization_error);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_items', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseHas('stock_reservations', [
            'source_id' => $intent->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => null,
            'internal_reference' => $intent->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
            'severity' => 'critical',
            'status' => 'open',
        ]);

        // The intent lock must make retries idempotently block the same
        // operation rather than creating a late sale or a second incident.
        $repeat = app(FiscalDocumentIntentService::class)->retryFinalization($result);
        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $repeat->status);
        $this->assertSame(1, FelIncident::query()
            ->where('business_id', $business->id)
            ->whereNull('sale_id')
            ->where('internal_reference', $intent->internal_reference)
            ->where('type', 'late_commercial_finalization_blocked')
            ->count());
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_route_pre_sale_reconciliation_never_creates_a_late_commercial_sale(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $intent = $this->unresolvedSaleIntent($business, $branch, $user, $product, $session, 'route_pre_sale_invoice');

        $raw = ['UUID' => DigifactRecoveryEvidence::UUID];

        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn(DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference, $raw));

        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldNotReceive('certifyIntent');
        $invoice->shouldReceive('extractCertificationIdentifiers')
            ->once()
            ->with($raw)
            ->andReturn(['uuid' => $raw['UUID']]);

        $result = (new FiscalDocumentIntentService(
            $invoice,
            $reconciliation,
        ))->reconcile($intent);

        $this->assertSame(
            $raw['UUID'],
            data_get($result->fiscal_identity_context, 'snapshot.authorization')
        );

        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $result->status);
        $this->assertNull($result->finalized_sale_id);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => null,
            'internal_reference' => $intent->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
            'severity' => 'critical',
        ]);
    }

    public function test_inconsistent_provisional_sale_is_not_completed_again_during_local_retry(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        $session = CashRegisterSession::query()->where('business_id', $business->id)->sole();
        $intent = $this->unresolvedSaleIntent($business, $branch, $user, $product, $session);
        $accepted = app(FiscalDocumentIntentService::class)
            ->acceptProvisionalCommercialFinalization($intent, $user->id);
        $sale = $accepted->finalizedSale()->firstOrFail();
        $before = [
            'sales' => Sale::query()->count(),
            'items' => SaleItem::query()->count(),
            'payments' => SalePayment::query()->count(),
            'stock' => StockMovement::query()->count(),
            'cash' => CashMovement::query()->count(),
        ];

        $sale->update(['status' => 'fiscal_pending']);
        $accepted->update(['status' => FiscalDocumentIntent::CERTIFIED]);

        $result = app(FiscalDocumentIntentService::class)->retryFinalization($accepted);

        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $result->status);
        $this->assertSame($sale->id, $result->finalized_sale_id);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'internal_reference' => $accepted->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
            'severity' => 'critical',
        ]);
        $this->assertSame($before['sales'], Sale::query()->count());
        $this->assertSame($before['items'], SaleItem::query()->count());
        $this->assertSame($before['payments'], SalePayment::query()->count());
        $this->assertSame($before['stock'], StockMovement::query()->count());
        $this->assertSame($before['cash'], CashMovement::query()->count());
    }

    public function test_manual_provisional_retry_persists_before_sending_and_finalizes_the_same_sale_once(): void
    {
        $observer = $this->independentObserverConnection();
        $uuid = DigifactRecoveryEvidence::UUID;
        [$intent, $admin, $data] = $this->provisionalRetryFixture(function ($request) use ($observer, $uuid) {
            $row = $observer->table('fiscal_document_intents')->sole();
            $history = json_decode($row->last_reconciliation_result, true, flags: JSON_THROW_ON_ERROR);
            $attempt = $history['manual_retries'][0];
            $this->assertSame('dispatched', $attempt['status']);
            $this->assertSame($row->internal_reference, $attempt['reference']);
            $this->assertSame(json_decode($row->fiscal_payload, true), $request->data());
            $this->assertSame(hash('sha256', json_encode($request->data(), JSON_THROW_ON_ERROR)), $attempt['payload_sha256']);
            $this->assertSame(0, DB::transactionLevel());
            DB::usingConnection('pgsql_fel_observer', function () use ($row, $attempt) {
                $current = FiscalDocumentIntent::findOrFail($row->id);
                $service = app(FiscalDocumentIntentService::class);
                $actor = User::findOrFail($attempt['actor_id']);
                $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->retryProvisionalCertification(
                    $current, $actor, $attempt['token'], $attempt['reason'],
                )->status);
                $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->certify($current)->status);
                $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->reconcile($current)->status);
                $this->assertSame(FiscalDocumentIntent::UNKNOWN, $service->cancelProvisionalCashSale(
                    $current, $actor, 'Cierre concurrente de prueba', 'Evidencia sintética del portal', now(),
                    app(\App\Services\Fiscal\ProvisionalCashSaleCancellation::class),
                )->status);
            });
            $issued = $request->data()['Header']['IssuedDateTime'];
            $xml = '<GTDocumento><DTE><DatosEmision><DatosGenerales Tipo="FACT" CodigoMoneda="GTQ" FechaHoraEmision="'.$issued.'"/>'
                .'<Emisor NITEmisor="5888492"/><Receptor IDReceptor="CF"/><Totales><GranTotal>100.00</GranTotal></Totales>'
                .'</DatosEmision><Certificacion><NumeroAutorizacion Serie="A" Numero="42">'.$uuid.'</NumeroAutorizacion>'
                .'</Certificacion></DTE></GTDocumento>';

            return Http::response(['Codigo' => 1, 'GUID' => $uuid, 'Serie' => 'A', 'Numero' => '42', 'ResponseDATA1' => base64_encode($xml)]);
        });
        $this->mockRetryLookup($intent, $this->negativeLookup());
        $url = route('super-admin.fel-incidents.intents.retry-certification', $intent);
        $this->actingAs($intent->createdBy)->post($url, $data)->assertForbidden();
        $this->actingAs($admin)->post($url, array_replace($data, ['confirm_send' => false]))->assertSessionHasErrors('confirm_send');
        $this->post($url, array_replace($data, ['reason' => '']))->assertSessionHasErrors('reason');
        $this->post($url, $data)->assertSessionHas('success');
        $this->post($url, $data)->assertSessionHas('success');
        $current = $intent->fresh();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $current->status);
        $this->assertSame($intent->finalized_sale_id, $current->finalized_sale_id);
        $this->assertSame($intent->certification_dispatch, $current->certification_dispatch);
        $this->assertSame($intent->certification_dispatch_response, $current->certification_dispatch_response);
        $this->assertSame($intent->fiscal_payload, $current->fiscal_payload);
        $this->assertSame($uuid, $current->finalizedSale->fel_uuid);
        $this->assertSame('certified', $current->last_reconciliation_result['manual_retries'][0]['status']);
        $this->assertSame($admin->id, $current->last_reconciliation_result['manual_retries'][0]['actor_id']);
        $this->assertSame($data['reason'], $current->last_reconciliation_result['manual_retries'][0]['reason']);
        $this->assertCount(1, $current->last_reconciliation_result['manual_retries']);
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertProvisionalRetryCommerce($intent);
    }

    #[DataProvider('provisionalRetryOutcomes')]
    public function test_manual_provisional_retry_never_sends_twice_or_infers_certification(string $scenario): void
    {
        [$intent, $admin, $data] = $this->provisionalRetryFixture(fn () => match ($scenario) {
            'duplicate' => Http::response(['message' => 'Referencia interna duplicada'], 400),
            'timeout' => throw new ConnectionException('timeout'),
            'rejected' => Http::response(['code' => 400, 'message' => 'El contenido del mensaje en formato JSON no coincide con el esquema NUC'], 400),
            'unknown' => Http::response(['message' => 'Respuesta no concluyente'], 200),
            default => $this->fail('El escenario no permite un segundo POST.'),
        });
        $candidate = DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference, [
            'GUID' => DigifactRecoveryEvidence::UUID, 'Serie' => 'A', 'Numero' => '42',
        ]);
        $this->mockRetryLookup($intent, ...match ($scenario) {
            'existing' => [$candidate],
            'duplicate' => [$this->negativeLookup(), $candidate],
            'conflict' => [array_replace($candidate, ['receiverTaxID' => '1234567'])],
            'ambiguous', 'unavailable' => [['found' => false, 'outcome' => $scenario]],
            default => [$this->negativeLookup()],
        });
        $url = route('super-admin.fel-incidents.intents.retry-certification', $intent);
        $response = $this->actingAs($admin)->post($url, $data);
        $current = $intent->fresh();
        $this->assertProvisionalRetryCommerce($intent);
        if (in_array($scenario, ['duplicate', 'existing'], true)) {
            $response->assertSessionHas('success');
            $this->assertSame(FiscalDocumentIntent::FINALIZED, $current->status);
            $this->assertSame(DigifactRecoveryEvidence::UUID, $current->finalizedSale->fel_uuid);
            $this->assertDatabaseCount('electronic_documents', 1);
        } else {
            $response->assertSessionHas('warning');
            $this->assertSame(FiscalDocumentIntent::UNKNOWN, $current->status);
            $this->assertDatabaseCount('electronic_documents', 0);
        }
        $attempts = $current->last_reconciliation_result['manual_retries'] ?? [];
        $this->assertCount(in_array($scenario, ['existing', 'conflict', 'ambiguous', 'unavailable'], true) ? 0 : 1, $attempts);
        if ($attempts && $current->status === FiscalDocumentIntent::UNKNOWN) {
            $this->assertSame($scenario === 'rejected' ? 'rejected' : 'unknown', $attempts[0]['status']);
            $this->post($url, $data)->assertSessionHasErrors('retry');
            $this->assertCount(1, $intent->fresh()->last_reconciliation_result['manual_retries']);
        }
    }

    public static function provisionalRetryOutcomes(): array
    {
        return array_map(fn ($scenario) => [$scenario], ['existing', 'duplicate', 'conflict', 'ambiguous', 'unavailable', 'timeout', 'rejected', 'unknown']);
    }

    public function test_manual_provisional_retry_checks_the_fiscal_window_again_after_lookup(): void
    {
        [$intent, $admin, $data] = $this->provisionalRetryFixture(fn () => $this->fail('No debe reenviar.'));
        $issued = DigifactReconciliationService::fiscalTimestamp($intent->fiscal_payload['Header']['IssuedDateTime']);
        $guard = app(ProvisionalCertificationRetry::class);
        $this->travelTo($issued->copy()->addHours(120)->subSecond());
        $this->assertNotNull($guard->options($intent)['token']);
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->once()->andReturnUsing(function () use ($issued) {
            $this->travelTo($issued->copy()->addHours(120));

            return $this->negativeLookup();
        });
        $this->app->instance(DigifactReconciliationService::class, $lookup);
        $this->actingAs($admin)->post(route('super-admin.fel-incidents.intents.retry-certification', $intent), $data)
            ->assertSessionHasErrors('retry');
        $this->assertNull($guard->options($intent->fresh())['token']);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->fresh()->status);
        $this->assertProvisionalRetryCommerce($intent);
        $this->mockRetryLookup($intent, DigifactRecoveryEvidence::candidate($intent->fiscal_payload, $intent->internal_reference, [
            'GUID' => DigifactRecoveryEvidence::UUID, 'Serie' => 'A', 'Numero' => '42',
        ]));
        $this->post(route('super-admin.fel-incidents.intents.reconcile', $intent))->assertSessionHas('success');
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->fresh()->status);
        $this->assertProvisionalRetryCommerce($intent);
        $this->travelBack();
    }

    public function test_manual_provisional_retry_rechecks_expiry_immediately_before_the_post(): void
    {
        [$intent, $admin, $data] = $this->provisionalRetryFixture(fn () => $this->fail('No debe reenviar.'));
        $issued = DigifactReconciliationService::fiscalTimestamp($intent->fiscal_payload['Header']['IssuedDateTime']);
        $this->travelTo($issued->copy()->addHours(120)->subSecond());
        $this->mockRetryLookup($intent, $this->negativeLookup());
        $invoice = Mockery::mock(DigifactInvoiceService::class)->makePartial();
        $invoice->shouldReceive('certifyIntent')->once()->andReturnUsing(function ($current, $traceId, $beforeSend) use ($issued) {
            $this->travelTo($issued->copy()->addHours(120));
            $beforeSend();
            $this->fail('El plazo venció antes del envío.');
        });
        $this->app->instance(DigifactInvoiceService::class, $invoice);
        $this->actingAs($admin)->post(route('super-admin.fel-incidents.intents.retry-certification', $intent), $data)
            ->assertSessionHas('warning');
        $this->assertSame('not_sent', $intent->fresh()->last_reconciliation_result['manual_retries'][0]['status']);
        $this->assertProvisionalRetryCommerce($intent);
        $this->travelBack();
    }

    public function test_manual_provisional_retry_blocks_invalid_dates_payload_scope_and_closed_sales(): void
    {
        [$intent, $admin, $data] = $this->provisionalRetryFixture(fn () => $this->fail('No debe reenviar.'));
        $guard = app(ProvisionalCertificationRetry::class);
        $copy = clone $intent;
        $payload = $copy->fiscal_payload;
        $payload['Header']['IssuedDateTime'] = '2026-10-30T15:33:25';
        $copy->fiscal_payload = $payload;
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-04T21:33:24Z'));
        $guard->assertWindow($copy);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-04T21:33:25Z'));
        $this->assertNull($guard->options($copy)['token']);
        $this->travelBack();
        foreach (['', '2026-02-31T12:00:00', now()->addDay()->toIso8601String()] as $date) {
            $copy = clone $intent;
            $payload = $copy->fiscal_payload;
            $payload['Header']['IssuedDateTime'] = $date;
            $copy->fiscal_payload = $payload;
            $this->assertNull($guard->options($copy)['token']);
        }
        foreach (['Items', 'Buyer.TaxID', 'AdditionalDocumentInfo.AdditionalInfo.0.Code',
            'AdditionalDocumentInfo.AdditionalInfo.0.AditionalInfo.0.Value', 'AdditionalDocumentInfo.AdditionalInfo.0.AditionalInfo.1.Value'] as $path) {
            $copy = clone $intent;
            $payload = $copy->fiscal_payload;
            data_set($payload, $path, null);
            $copy->fiscal_payload = $payload;
            $this->assertNull($guard->options($copy)['token']);
            $copy->certification_dispatch = array_replace($copy->certification_dispatch, ['payload_sha256' => hash('sha256', json_encode($payload))]);
            $this->assertNull($guard->options($copy)['token']);
        }
        foreach (['provider' => 'other', 'environment' => 'production', 'issuer_tax_id' => '1234567'] as $key => $value) {
            $settings = $intent->business->tenantFelSetting;
            $previous = $settings->{$key};
            $settings->update([$key => $value]);
            $this->assertNull($guard->options($intent->fresh())['token']);
            $settings->update([$key => $previous]);
        }
        [$foreign, , , $branch] = $this->context();
        foreach (['business_id' => $foreign->id, 'branch_id' => $branch->id] as $key => $value) {
            $copy = clone $intent;
            $copy->{$key} = $value;
            $this->assertNull($guard->options($copy)['token']);
        }
        $intent->update(['status' => FiscalDocumentIntent::CANCELLED_NO_DTE]);
        $this->actingAs($admin)->post(route('super-admin.fel-incidents.intents.retry-certification', $intent), $data)
            ->assertSessionHasErrors('retry');
        $this->assertSame(FiscalDocumentIntent::CANCELLED_NO_DTE, $intent->fresh()->status);
        $this->assertProvisionalRetryCommerce($intent);
    }

    private function provisionalRetryFixture(\Closure $retryResponse): array
    {
        [$business, $user, $product] = $this->context();
        $posts = 0;
        Http::fake(['*v2/transform/nuc_json*' => function ($request) use (&$posts, $retryResponse) {
            if (++$posts === 1) {
                throw new ConnectionException('Simulated original timeout.');
            }
            $this->assertSame(2, $posts);

            return $retryResponse($request);
        }]);
        $this->actingAs($user)->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, 'manual-retry-'.uniqid()))->assertSessionHas('warning');
        $intent = FiscalDocumentIntent::where('business_id', $business->id)->sole();
        $this->post(route('fiscal-intents.provisional-receipt.accept', $intent))->assertSessionHasNoErrors();
        $intent->refresh();
        $admin = User::factory()->create(['is_super_admin' => true, 'is_active' => true, 'role' => 'super_admin']);
        $options = app(ProvisionalCertificationRetry::class)->options($intent);
        $this->assertNotNull($options['token'], $options['reason'] ?? '');

        return [$intent, $admin, ['token' => $options['token'], 'reason' => 'Revisión manual de la venta provisional', 'confirm_send' => true]];
    }

    private function negativeLookup(): array
    {
        return ['found' => false, 'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE,
            'raw' => ['REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]], 'RESPONSE' => []]];
    }

    private function mockRetryLookup(FiscalDocumentIntent $intent, array ...$outcomes): void
    {
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->times(count($outcomes))
            ->withArgs(fn (Business $scope, string $reference, string $date) => $scope->id === $intent->business_id
                && $reference === $intent->internal_reference && $date === $intent->fiscal_payload['Header']['IssuedDateTime'])
            ->andReturn(...$outcomes);
        $this->app->instance(DigifactReconciliationService::class, $lookup);
    }

    private function assertProvisionalRetryCommerce(FiscalDocumentIntent $intent): void
    {
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertSame($intent->finalized_sale_id, $intent->fresh()->finalized_sale_id);
        $this->assertSame($intent->finalizedSale->business_number, $intent->fresh()->finalizedSale->business_number);
    }

    public function test_replayed_unconfirmed_pos_invoice_never_resends_fel_to_provider(): void
    {
        [$business, $user, $product] = $this->context();
        $key = 'pos-pending-replay-'.uniqid();

        $sent = 0;
        Http::fake(['*v2/transform/nuc_json*' => function () use (&$sent) {
            $sent++;
            throw new ConnectionException('Simulated original timeout.');
        }]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, $key))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHas('warning');

        $intent = FiscalDocumentIntent::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $key)
            ->sole();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, $key))
            ->assertSessionHas('warning');

        $this->assertSame(1, $sent);
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->fresh()->status);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_replayed_pos_invoice_cannot_finalize_late_certified_intent(): void
    {
        [$business, $user, $product] = $this->context();
        $key = 'pos-certified-replay-'.uniqid();

        Http::fake([
            '*v2/transform/nuc_json*' => fn () => throw new ConnectionException('Simulated original timeout.'),
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, $key))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHas('warning');

        $intent = FiscalDocumentIntent::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $key)
            ->sole();
        $intent->update([
            'status' => FiscalDocumentIntent::CERTIFIED,
            'certified_at' => now(),
            'provider_response' => ['UUID' => '00000000-0000-4000-8000-000000000001'],
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->invoicePayload($product, $key))
            ->assertSessionHasErrors('document_type');

        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $intent->fresh()->status);
        $this->assertNull($intent->fresh()->finalized_sale_id);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_payments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => null,
            'internal_reference' => $intent->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
            'severity' => 'critical',
        ]);
    }

    public function test_late_route_certification_only_attaches_evidence_to_its_completed_sale(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        [$intent, $sale, $preSale] = $this->convertedRouteCertificationFixture($business, $user, $branch);

        $sale->payments()->create([
            'business_id' => $business->id,
            'method' => 'cash',
            'amount' => 100,
            'status' => 'captured',
        ]);
        $before = [
            'sales' => Sale::query()->count(),
            'payments' => SalePayment::query()->count(),
            'stock' => StockMovement::query()->count(),
            'cash' => CashMovement::query()->count(),
        ];

        $finalized = app(FiscalDocumentIntentService::class)->retryFinalization($intent);

        $this->assertSame(FiscalDocumentIntent::FINALIZED, $finalized->status);
        $this->assertSame($sale->id, $finalized->finalized_sale_id);
        $this->assertSame($sale->id, $preSale->fresh()->converted_sale_id);
        $this->assertDatabaseHas('electronic_documents', [
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'internal_reference' => $intent->internal_reference,
            'uuid' => '00000000-0000-4000-8000-000000000042',
            'status' => 'certified',
        ]);
        $this->assertSame('certified', $sale->fresh()->certification_status);
        $this->assertSame($before['sales'], Sale::query()->count());
        $this->assertSame($before['payments'], SalePayment::query()->count());
        $this->assertSame($before['stock'], StockMovement::query()->count());
        $this->assertSame($before['cash'], CashMovement::query()->count());

        $replayed = app(FiscalDocumentIntentService::class)->retryFinalization($finalized);
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $replayed->status);
        $this->assertDatabaseCount('electronic_documents', 1);
        $this->assertSame($before['sales'], Sale::query()->count());
        $this->assertSame($before['payments'], SalePayment::query()->count());
        $this->assertSame($before['stock'], StockMovement::query()->count());
        $this->assertSame($before['cash'], CashMovement::query()->count());
    }

    public function test_late_route_certification_rejects_a_different_sale_fiscal_reference(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        [$intent, $sale] = $this->convertedRouteCertificationFixture($business, $user, $branch);
        $sale->update(['fel_internal_reference' => 'OTHER-ROUTE-'.uniqid()]);

        $result = app(FiscalDocumentIntentService::class)->retryFinalization($intent);

        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $result->status);
        $this->assertSame($sale->id, $result->finalized_sale_id);
        $this->assertNotNull($result->last_finalization_error);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'internal_reference' => $intent->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
            'severity' => 'critical',
        ]);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_late_route_certification_never_adopts_an_unlinked_converted_sale(): void
    {
        [$business, $user, $product, $branch] = $this->context();
        [$intent, $sale, $preSale] = $this->convertedRouteCertificationFixture($business, $user, $branch);
        $intent->update(['finalized_sale_id' => null]);

        $result = app(FiscalDocumentIntentService::class)->retryFinalization($intent->fresh());

        $this->assertSame(FiscalDocumentIntent::CERTIFIED, $result->status);
        $this->assertNull($result->finalized_sale_id);
        $this->assertSame($sale->id, $preSale->fresh()->converted_sale_id);
        $this->assertDatabaseHas('fel_incidents', [
            'business_id' => $business->id,
            'sale_id' => null,
            'internal_reference' => $intent->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
            'severity' => 'critical',
        ]);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    /** Sets up a converted route and a certified DTE, without executing commercial finalization. */
    private function convertedRouteCertificationFixture(Business $business, User $user, $branch, string $status = FiscalDocumentIntent::CERTIFIED, bool $sendReady = false): array
    {
        $customer = \App\Models\Customer::getOrCreateGenericFinalConsumer($business);
        $reference = 'ROUTE-LINKED-'.uniqid();
        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'total' => 100,
            'document_type' => 'invoice',
            'status' => 'completed',
            'fel_internal_reference' => $reference,
            'created_by' => $user->id,
        ]);
        $preSale = \App\Models\PreSale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'seller_id' => $user->id,
            'status' => \App\Models\PreSale::STATUS_CONVERTED,
            'subtotal' => 100,
            'total' => 100,
            'converted_sale_id' => $sale->id,
            'converted_at' => now(),
            'converted_by' => $user->id,
        ]);
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'finalized_sale_id' => $sale->id,
            'created_by' => $user->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'route_pre_sale_invoice',
            'internal_reference' => $reference,
            'idempotency_key' => 'converted-route-'.uniqid(),
            'status' => $status,
            'certification_send_ready' => $sendReady,
            'operation_payload' => ['route_pre_sale' => ['pre_sale_id' => $preSale->id]],
            'fiscal_payload' => DigifactRecoveryEvidence::payload(),
            'provider_response' => $status === FiscalDocumentIntent::CERTIFIED ? ['UUID' => '00000000-0000-4000-8000-000000000042'] : null,
            'certified_at' => $status === FiscalDocumentIntent::CERTIFIED ? now() : null,
        ]);

        return [$intent, $sale, $preSale];
    }

    private function independentObserverConnection()
    {
        config(['database.connections.pgsql_fel_observer' => config('database.connections.pgsql')]);
        DB::purge('pgsql_fel_observer');
        $observer = DB::connection('pgsql_fel_observer');

        $this->assertSame('pgsql', $observer->getDriverName());
        $this->assertSame('blunk_test', $observer->getDatabaseName());

        return $observer;
    }

    private function context(): array
    {
        $business = Business::query()->create([
            'name' => 'FEL durability test',
            'slug' => 'fel-durability-'.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);
        TenantSetting::query()->create([
            'business_id' => $business->id,
            'max_users' => 10,
            'use_branches' => false,
            'products_shared_across_branches' => true,
            'pricing_scope' => 'global',
            'allow_manual_price' => false,
            'remember_last_customer_product_price' => false,
            'enable_credit_sales' => false,
            'enable_credit_reservations' => false,
            'allow_negative_stock' => false,
            'allow_receipts' => true,
            'allow_invoices' => true,
        ]);
        foreach (['pos', 'cash_register', 'fel_gt'] as $module) {
            TenantModule::query()->create([
                'business_id' => $business->id,
                'module' => $module,
                'is_enabled' => true,
                'enabled_at' => now(),
            ]);
        }
        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_active' => true,
            'all_branches_access' => true,
        ]);
        Permissions::assignRole($user, 'cashier');

        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'department' => 'Huehuetenango',
            'municipality' => 'Huehuetenango',
            'fel_establishment_code' => '1',
            'fel_establishment_name' => 'Casa Matriz',
            'fel_address' => 'Ciudad',
            'fel_postal_code' => '13001',
            'fel_municipality' => 'Huehuetenango',
            'fel_department' => 'Huehuetenango',
            'fel_country' => 'GT',
        ]);
        $settings = TenantFelSetting::query()->create([
            'business_id' => $business->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'enabled' => true,
            'issuer_tax_id' => '5888492', 'issuer_name' => 'Razón Social de Prueba, S.A.',
            'username' => 'TESTUSER',
            'password' => 'secret',
            'test_base_url' => 'https://testnucgt.digifact.com/api',
            'establishment_code' => '1',
            'establishment_name' => 'Casa Matriz',
            'establishment_address' => 'Ciudad',
            'establishment_postal_code' => '13001',
            'establishment_municipality' => 'Huehuetenango',
            'establishment_department' => 'Huehuetenango',
            'establishment_country' => 'GT',
            'affiliate_type' => 'GEN',
            'token' => 'cached-token',
            'token_expires_at' => now()->addHour(),
        ]);
        TenantFelPhrase::query()->create([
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
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Producto FEL',
            'code' => 'FEL-'.uniqid(),
            'cost_price' => 50,
            'sale_price' => 100,
            'stock' => 10,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        ProductBranchStock::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'stock' => 10,
        ]);
        CashRegisterSession::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'opening_amount' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);

        return [$business, $user, $product, $branch];
    }

    private function invoicePayload(Product $product, string $idempotencyKey): array
    {
        return [
            'idempotency_key' => $idempotencyKey,
            'document_type' => 'invoice',
            'customer' => [
                'name' => 'Consumidor Final',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'country' => 'GT',
                'consumidor_final' => true,
            ],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 100]],
        ];
    }

    private function operationPayload(Business $business, $branch, User $user, Product $product, CashRegisterSession $session): array
    {
        return [
            'sale' => [
                'business_id' => $business->id,
                'branch_id' => $branch->id,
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
        ];
    }

    private function unresolvedSaleIntent(
        Business $business,
        $branch,
        User $user,
        Product $product,
        CashRegisterSession $session,
        string $operationType = 'sale',
    ): FiscalDocumentIntent {
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'cash_register_session_id' => $session->id,
            'created_by' => $user->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => $operationType,
            'internal_reference' => 'LATE-FINALIZATION-'.uniqid(),
            'idempotency_key' => 'late-finalization-'.uniqid(),
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => $this->operationPayload($business, $branch, $user, $product, $session),
            'fiscal_payload' => DigifactRecoveryEvidence::payload(),
        ]);

        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'source_type' => 'fiscal_document_intent',
            'source_id' => $intent->id,
            'quantity' => 1,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        return $intent;
    }
}
