<?php

namespace Tests\Feature;

use App\Models\ElectronicDocument;
use App\Models\CustomerCreditAccount;
use App\Models\FelCancellationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\RouteFelCorrectionPlan;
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
use App\Support\Permissions;
use App\Support\AccountsReceivable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Concerns\CreatesRoutePendingCollectionFixture;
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
        $lookup = Mockery::mock(DigifactReconciliationService::class);
        $lookup->shouldReceive('findByInternalReference')->once()->withArgs(fn ($business, $reference, $date) =>
            $business->id === $sale->business_id && $reference === $intent->internal_reference && $date === '2026-10-30T15:33:25-06:00')
            ->andReturn(['found' => true, 'authNumber' => self::REPLACEMENT, 'raw' => ['GUID' => self::REPLACEMENT]]);
        $this->app->instance(DigifactReconciliationService::class, $lookup);
        $this->postJson($resume)->assertOk()->assertJsonPath('complete', true);
        $this->postJson($resume)->assertOk()->assertJsonPath('complete', true);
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

    public function test_a_legacy_non_fact_document_and_a_sale_with_payment_are_blocked_before_fel(): void
    {
        [$actor, $entry, $sale, $document] = $this->certifiedRoute();
        $url = route('routes.delivery-entries.commercial-corrections.preview', $entry);
        $item = $sale->items()->sole();
        $payload = ['sale_id' => $sale->id, 'items' => [['product_id' => $item->product_id, 'quantity' => 4]]];
        $document->update(['request_payload' => ['Header' => ['DocType' => 'FCAM']]]);
        $this->actingAs($actor)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $document->update(['request_payload' => ['Header' => ['DocType' => 'FACT']]]);
        $sale->payments()->create(['business_id' => $sale->business_id, 'method' => 'transfer', 'amount' => 60]);
        $sale->update(['payment_status' => 'paid', 'amount_paid' => 60]);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $this->assertDatabaseCount('route_fel_correction_plans', 0);
        $this->assertDatabaseCount('fel_cancellation_requests', 0);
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
            'issuer_tax_id' => '5888492', 'username' => 'demo', 'password' => 'demo', 'cancel_contingency_enabled' => true,
        ]);
        $document = ElectronicDocument::query()->create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact', 'environment' => 'test',
            'document_type' => 'invoice', 'uuid' => self::ORIGINAL, 'status' => 'certified', 'issued_at' => '2026-10-01 15:30:00',
            'request_payload' => ['Header' => ['DocType' => 'FACT']],
        ]);
        $sale->update(['document_type' => 'invoice', 'certification_status' => 'certified', 'fel_status' => 'CERTIFIED',
            'fel_uuid' => self::ORIGINAL, 'electronic_document_id' => $document->id]);

        return [$actor, $entry, $sale, $document];
    }

    private function proposal(User $actor, $entry, Sale $sale): array
    {
        $payload = ['sale_id' => $sale->id, 'items' => [['product_id' => $sale->items()->sole()->product_id,
            'quantity' => 4, 'additional_origin' => 'branch_stock']]];
        $quote = $this->actingAs($actor)->postJson(route('routes.delivery-entries.commercial-corrections.preview', $entry), $payload)
            ->assertOk()->json('quote');

        return [...$payload, 'quote' => $quote, 'reason' => 'Una unidad adicional entregada', 'idempotency_key' => 'route-fel-correction-test'];
    }

    private function provider(bool $uncertainCertification = false, string $cancellationStatus = FelCancellationRequest::CONFIRMED, bool $expectCancellation = true): void
    {
        $invoice = Mockery::mock(DigifactInvoiceService::class)->makePartial();
        $invoice->shouldReceive('buildCancellationPayload')->andReturn([
            'Taxid' => '5888492', 'Autorizacion' => self::ORIGINAL, 'IdReceptor' => 'CF',
            'FechaEmisionDocumentoAnular' => '2026-10-01T09:30:00', 'MotivoAnulacion' => 'Una unidad adicional entregada', 'Username' => 'demo',
        ]);
        $invoice->shouldReceive('buildIntentPayload')->andReturnUsing(fn ($sale, $reference) => [
            'Header' => ['IssuedDateTime' => '2026-10-30T15:33:25-06:00'], 'Seller' => ['TaxID' => '5888492'],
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
        } else {
            $certification->andReturn(['identifiers' => [], 'response_payload' => ['GUID' => self::REPLACEMENT]]);
        }
        $this->app->instance(DigifactInvoiceService::class, $invoice);
    }
}
