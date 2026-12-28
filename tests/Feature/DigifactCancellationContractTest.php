<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashRegisterSession;
use App\Models\Customer;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\FelIncident;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantFelPhrase;
use App\Models\TenantFelSetting;
use App\Models\User;
use App\Services\Fel\FelCancellationDiagnostics;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Services\Fel\Providers\Digifact\DigifactClient;
use App\Services\Fel\Providers\Digifact\DigifactNucJsonBuilder;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class DigifactCancellationContractTest extends TestCase
{
    use RefreshDatabase;

    private const UUID = '5B5BA194-22C5-4377-99D4-B8F86820533D';

    private const REVIEW_NOTE = 'Comprobé el DTE y contrasté el resultado con la fuente registrada.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['digifact.cancel_invoice_enabled' => true, 'digifact.cancel_invoice_require_second_admin' => false]);
    }

    public function test_cancellation_uses_the_cancel_fel_gt_endpoint_and_rest_payload(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $payload = app(DigifactNucJsonBuilder::class)->buildCancellationPayload($document, 'Error en datos del receptor');

        Http::fake(['*CancelFelGT' => Http::response([
            'Codigo' => '1',
            'Autorizacion' => self::UUID,
        ])]);

        DigifactClient::forBusiness($business)->cancel($payload);

        $this->assertSame([
            'Taxid' => '5888492',
            'Autorizacion' => self::UUID,
            'IdReceptor' => 'CF',
            'FechaEmisionDocumentoAnular' => '2026-10-01T09:30:00',
            'MotivoAnulacion' => 'Error en datos del receptor',
            'Username' => 'TESTUSER',
        ], $payload);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://testnucgt.digifact.com/api/CancelFelGT'
                && $request->data() === [
                    'Taxid' => '5888492',
                    'Autorizacion' => self::UUID,
                    'IdReceptor' => 'CF',
                    'FechaEmisionDocumentoAnular' => '2026-10-01T09:30:00',
                    'MotivoAnulacion' => 'Error en datos del receptor',
                    'Username' => 'TESTUSER',
                ]
                && $request->hasHeader('Authorization', 'cached-token');
        });
    }

    public function test_a_401_authentication_challenge_is_audited_separately_from_a_fiscal_response(): void
    {
        [, $document] = $this->certifiedDocument();
        $posts = 0;
        Http::fake(function (Request $http) use (&$posts) {
            if (str_ends_with($http->url(), '/login/get_token')) {
                return Http::response(['Token' => 'refreshed-token']);
            }
            if (++$posts === 1) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }
            $this->assertTrue($http->hasHeader('Authorization', 'refreshed-token'));

            return Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID]);
        });
        $request = $this->requestCancellation($document);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->status);
        $this->assertSame([401, 200], array_column($request->events()->where('kind', 'attempt_result')->sole()->data['transport_posts'], 'http_status'));
        Http::assertSentCount(3);
    }

    public function test_a_401_with_fiscal_data_does_not_send_another_post(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID], 401)]);
        $uncertain = $this->requestCancellation($document);
        $this->assertSame(FelCancellationRequest::UNKNOWN, $uncertain->status);
        $this->assertSame([401], array_column($uncertain->events()->where('kind', 'attempt_result')->sole()->data['transport_posts'], 'http_status'));
        Http::assertSentCount(1);
    }

    public function test_cancellation_preserves_the_original_guatemala_issue_time_after_the_document_is_reloaded(): void
    {
        [, $document] = $this->certifiedDocument();
        $document = $document->fresh(['sale.customer', 'business.tenantFelSetting']);

        $payload = app(DigifactNucJsonBuilder::class)->buildCancellationPayload($document, 'Error en datos del receptor');

        $this->assertSame('2026-10-01T09:30:00', $payload['FechaEmisionDocumentoAnular']);
    }

    public function test_cancellation_prefers_the_frozen_issue_datetime_over_the_utc_derivative(): void
    {
        [, $document] = $this->certifiedDocument();
        $document->update([
            'issued_at' => '2026-10-01 15:30:00',
            'request_payload' => [
                'Header' => ['IssuedDateTime' => '2026-10-01T09:30:00-06:00'],
                'Seller' => ['TaxID' => '5888492'],
                'Buyer' => ['TaxID' => 'CF'],
            ],
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildCancellationPayload(
            $document->fresh(['sale.customer', 'business.tenantFelSetting']),
            'Error en datos del receptor',
        );

        $this->assertSame('2026-10-01T09:30:00', $payload['FechaEmisionDocumentoAnular']);
    }

    public function test_cancellation_request_is_persisted_before_the_provider_is_called_and_confirmed_only_for_the_same_uuid(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(function () use ($document) {
            $this->assertDatabaseHas('fel_cancellation_requests', [
                'electronic_document_id' => $document->id,
                'status' => FelCancellationRequest::PENDING,
            ]);

            return Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID]);
        });

        $request = $this->requestCancellation($document);

        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->status);
        $this->assertNotNull($request->confirmed_at);
        $this->assertSame('certified', $document->refresh()->status);
    }

    public function test_cancellation_with_a_different_uuid_is_uncertain_not_confirmed(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => 'OTHER-UUID'])]);

        $request = $this->requestCancellation($document);

        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertSame('certified', $document->refresh()->status);
    }

    public function test_explicit_cancellation_rejection_is_recorded_as_rejected(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '0', 'Mensaje' => 'Anulación rechazada'])]);

        $request = $this->requestCancellation($document);

        $this->assertSame(FelCancellationRequest::REJECTED, $request->status);
        $this->assertSame('certified', $document->refresh()->status);
    }

    public function test_success_http_without_fiscal_confirmation_is_uncertain(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1'])]);

        $this->assertCancellationIsUncertain($document);
    }

    public function test_timeout_during_cancellation_is_uncertain(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(fn () => throw new ConnectionException('cancellation timeout'));

        $this->assertCancellationIsUncertain($document);
        $result = FelCancellationRequest::query()->sole()->events()->where('kind', 'attempt_result')->sole()->data;
        $this->assertSame('timeout', $result['kind']);
        $this->assertSame(ConnectionException::class, $result['exception_class']);
        $this->assertSame('cancellation timeout', $result['exception_message']);
        $this->assertNull($result['http_status']);
    }

    public function test_9019_is_audited_as_a_rejection_without_automatic_retry(): void
    {
        [, $document] = $this->certifiedDocument();
        $message = 'Verifique que el documento a anular existe y se encuentre en el rango de fechas aceptado por SAT para su anulación.';
        Http::preventStrayRequests();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => 9019, 'Mensaje' => $message, 'Token' => 'fake-secret'])]);
        $request = $this->requestCancellation($document);
        $this->requestCancellation($document);
        $result = $request->events()->where('kind', 'attempt_result')->sole()->data;
        $this->assertSame(FelCancellationRequest::REJECTED, $request->status);
        $this->assertSame(9019, $result['provider_code']);
        $this->assertSame($message, $result['provider_message']);
        $this->assertSame('rejection', $result['kind']);
        $this->assertSame(200, $result['http_status']);
        $this->assertArrayNotHasKey('Token', $request->response_payload);
        $this->assertArrayNotHasKey('Token', $result['response']);
        Http::assertSentCount(1);
    }

    public function test_real_http_400_cancellation_notice_keeps_original_evidence_and_offers_only_reconciliation(): void
    {
        [, $document] = $this->certifiedDocument();
        $payload = $this->realCancellationNotice();
        Http::fake(['*CancelFelGT' => Http::response($payload, 400, ['Content-Type' => 'application/json'])]);
        $request = $this->requestCancellation($document);
        $result = $request->events()->where('kind', 'attempt_result')->sole();
        $report = $result->data['already_cancelled_report'];
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertNull($request->confirmed_at);
        $this->assertSame(400, $result->data['http_status']);
        $this->assertSame('already_cancelled_notice', $result->data['kind']);
        $this->assertSame(9019, $result->data['provider_code']);
        $this->assertTrue($report['complete_marker']);
        $this->assertNull($report['fcid']);
        $this->assertSame('', $result->data['response']['Autorizacion']);
        $this->assertSame('2026-12-04T13:43:10', $report['reported_cancelled_at']);
        $this->assertEquals($payload, $result->data['response']);
        $this->assertEquals($payload, $request->response_payload);
        $this->assertSame('completed', $document->sale->fresh()->status);

        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin)->get(route('super-admin.fel-incidents.index', ['cancellation' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cancellation.retry_token', null)
                ->where('cancellation.provider_cancellation_notice.reported_cancelled_at', '2026-12-04T13:43:10')
                ->where('cancellation.provider_cancellation_notice.recorded_at', $result->created_at->copy()->utc()->toIso8601String()));
        Http::assertSentCount(1);
    }

    #[DataProvider('technicalNoticeVariants')]
    public function test_technical_cancellation_notice_with_incomplete_or_conflicting_fields_remains_open(
        array $changes,
        ?string $reportedDate,
        bool $completeMarker,
    ): void {
        [, $document] = $this->certifiedDocument();
        $payload = array_replace($this->realCancellationNotice(), $changes);
        Http::fake(['*CancelFelGT' => Http::response($payload, 200)]);

        $request = $this->requestCancellation($document);
        $report = $request->events()->where('kind', 'attempt_result')->sole()->data['already_cancelled_report'];
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertNull($request->confirmed_at);
        $this->assertSame($completeMarker, $report['complete_marker']);
        $this->assertSame($reportedDate, $report['reported_cancelled_at']);
        $this->assertEquals($payload, $request->response_payload);
        $service = app(FelCancellationRequestService::class);
        $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
        Http::assertSentCount(1);
    }

    public static function technicalNoticeVariants(): array
    {
        return [
            'marcador sin contexto técnico' => [['ResponseDATA1' => 'DocumentoYaCancelado'], '2026-12-04T13:43:10', false],
            'código contradictorio' => [['Codigo' => 1, 'Autorizacion' => self::UUID], '2026-12-04T13:43:10', false],
            'UUID ajeno' => [['Autorizacion' => '9457E2CD-FF14-4E3D-915C-F83D5073574C'], '2026-12-04T13:43:10', true],
            'fecha inválida' => [['ResponseDATA2' => 'Fecha de marca de cancelado=2026-02-31T13:43:10'], null, true],
            'fecha vacía' => [['ResponseDATA2' => ''], null, true],
        ];
    }

    #[DataProvider('transportFailuresWithProviderCode')]
    public function test_http_status_is_required_to_treat_generic_9019_as_a_retryable_rejection(int $httpStatus, bool $canRetry): void
    {
        [, $document] = $this->certifiedDocument();
        $payload = ['Codigo' => 9019, 'Mensaje' => 'Verifique los datos', 'ResponseDATA1' => 'DOCUMENTO CANCELADO'];
        Http::fake(['*CancelFelGT' => Http::response($payload, $httpStatus)]);

        $request = $this->requestCancellation($document);
        $this->assertSame($canRetry ? FelCancellationRequest::REJECTED : FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertEquals($payload, $request->response_payload);
        $result = $request->events()->where('kind', 'attempt_result')->sole()->data;
        $this->assertSame($httpStatus, $result['http_status']);
        $this->assertNull($result['already_cancelled_report']);
        $service = app(FelCancellationRequestService::class);
        $this->assertSame($canRetry, $service->retryToken($request, $service->attemptContext($request)) !== null);
        Http::assertSentCount(1);
    }

    public static function transportFailuresWithProviderCode(): array
    {
        return [[400, true], [408, false], [429, false], [500, false], [503, false]];
    }

    public function test_timeout_followed_by_the_real_notice_can_be_reconciled_without_another_send(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $payload = $this->realCancellationNotice();
        $calls = 0;
        Http::fake(function () use ($payload, &$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('cancellation timeout');
            }

            return Http::response($payload, 400);
        });
        $request = $this->requestCancellation($document);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $active = $this->recoveryEvidence('active') + ['prior_attempt_closed' => true];
        $evidence = $service->recordEvidence($request, $admin, $active, $this->evidenceFile());
        $uncertain = $service->approveEvidence($request, $admin, $evidence->id, $active['reference'], self::REVIEW_NOTE);
        $this->assertSame(FelCancellationRequest::UNKNOWN, $uncertain->status);
        $this->assertNull($uncertain->response_payload);
        $this->assertNull($service->retryToken($uncertain, $service->attemptContext($uncertain)));
        try {
            $service->recordEvidence($uncertain, $admin, $active, $this->evidenceFile());
            $this->fail('El aviso fiscal impide registrar otra autorización basada en la vigencia del DTE.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('aclaración verificable', $exception->getMessage());
        }

        $cancelled = $this->recoveryEvidence('cancelled') + ['cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i')];
        $proof = $service->recordEvidence($uncertain, $admin, $cancelled, $this->evidenceFile());
        $confirmed = $service->approveEvidence($uncertain, $admin, $proof->id, $cancelled['reference'], self::REVIEW_NOTE);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);
        $this->assertEquals($payload, $confirmed->events()->where('kind', 'attempt_result')->latest('id')->firstOrFail()->data['response']);
        $finalizer = app(FelCancellationFinalizer::class);
        $finalizer->finalize($confirmed, $admin, $business->id, 'technical-notice-reconciliation');
        $finalizer->finalize($confirmed, $admin, $business->id, 'technical-notice-reconciliation');
        $this->assertSame('cancelled', $document->sale->fresh()->status);
        $this->assertSame($proof->id, $document->fresh()->cancellation_reconciliation['evidence_event_id']);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(2, $calls);
    }

    public function test_an_existing_approval_cannot_send_after_a_technical_notice_is_recovered_from_history(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(function () {
            throw new ConnectionException('cancellation timeout');
        });
        $request = $this->requestCancellation($document);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $active = $this->recoveryEvidence('active') + ['prior_attempt_closed' => true];
        $evidence = $service->recordEvidence($request, $admin, $active, $this->evidenceFile());
        $request->update(['response_payload' => $this->realCancellationNotice()]);

        try {
            $service->approveEvidence($request, $admin, $evidence->id, $active['reference'], self::REVIEW_NOTE);
            $this->fail('La evidencia anterior de vigencia no puede prevalecer sobre el aviso recuperado.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('aclaración verificable', $exception->getMessage());
        }
        $this->assertSame(0, $request->events()->where('kind', 'evidence_approved')->count());
        $this->assertSame(1, $request->events()->where('kind', 'attempt_started')->count());
    }

    public function test_a_late_technical_notice_is_retained_without_overwriting_the_recorded_timeout(): void
    {
        [, $document] = $this->certifiedDocument();
        $payload = $this->realCancellationNotice();
        Http::fake(function () use ($document, $payload) {
            $request = $document->cancellationRequest()->sole();
            $attempt = $request->events()->where('kind', 'attempt_started')->sole();
            $request->events()->create(['kind' => 'attempt_result', 'data' => [
                'attempt_id' => $attempt->id, 'status' => FelCancellationRequest::UNKNOWN, 'kind' => 'timeout',
            ]]);
            $request->update(['status' => FelCancellationRequest::UNKNOWN, 'last_error' => 'cancellation timeout']);

            return Http::response($payload, 400);
        });

        $request = $this->requestCancellation($document);
        $late = $request->events()->where('kind', 'attempt_late_result')->sole();
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertSame('cancellation timeout', $request->last_error);
        $this->assertNull($request->response_payload);
        $this->assertTrue($late->data['late']);
        $this->assertEquals($payload, $late->data['response']);
        $this->assertSame($late->created_at->toIso8601String(), app(FelCancellationRequestService::class)
            ->attemptContext($request)['technical_notice']['recorded_at']->toIso8601String());
        Http::assertSentCount(1);
    }

    private function realCancellationNotice(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/Digifact/GT/cancel-fel-gt-documento-ya-cancelado.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    #[DataProvider('contingencyProviderOutcomes')]
    public function test_contingency_reverses_commerce_and_promotes_one_incident_without_changing_fiscal_state(string $outcome): void
    {
        [$business, $document] = $this->certifiedDocument();
        $xml = base64_encode($this->issuerEvidenceXml(self::UUID));
        $document->update(['xml_base64' => $xml]);
        $certification = $document->fresh()->certification_date->toIso8601String();
        $actor = $this->contingencyActor($business);
        $sale = $document->sale;
        $origin = $this->historicalSession(Branch::query()->findOrFail($sale->branch_id), $actor);
        $this->historicalPayment($sale, $origin, 'transfer', '100.00');
        $calls = 0;
        Http::fake(function () use ($outcome, &$calls) {
            $calls++;
            if ($outcome === 'timeout') {
                throw new ConnectionException('cancellation timeout');
            }

            return $outcome === 'notice'
                ? Http::response($this->realCancellationNotice(), 400)
                : Http::response(['Codigo' => 9019, 'Mensaje' => 'Rechazo de prueba.']);
        });
        $request = $this->requestCancellation($document);
        $this->assertSame($outcome === 'rejected' ? FelCancellationRequest::REJECTED : FelCancellationRequest::UNKNOWN, $request->status);
        $incident = $request->incident()->sole();
        $this->assertSame('warning', $incident->severity);
        $original = $request->response_payload;
        $fiscalStatuses = [$sale->certification_status, $sale->fel_status];
        $finalizer = app(FelCancellationFinalizer::class);
        $this->assertSame($request->id, $finalizer->offer($request, $sale, $actor)['request_id']);
        $reason = 'Reversión comercial sintética';
        $finalizer->cancelInternally($sale, $request, $actor, $reason);
        $finalizer->cancelInternally($sale, $request, $actor, $reason);
        $current = $request->fresh();
        $this->assertSame($request->status, $current->status);
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame($fiscalStatuses, [$sale->fresh()->certification_status, $sale->fresh()->fel_status]);
        $this->assertSame('certified', $document->fresh()->status);
        $this->assertSame($document->uuid, $document->fresh()->uuid);
        $this->assertSame($xml, $document->fresh()->xml_base64);
        $this->assertSame($certification, $document->fresh()->certification_date->toIso8601String());
        $this->assertSame($original, $current->response_payload);
        $this->assertTrue($current->hasContingencyReversal());
        $this->assertSame($actor->id, $current->commercial_reversed_by);
        $this->assertSame($reason, $current->commercial_reversal_reason);
        $this->assertNull($current->confirmed_at);
        $this->assertNull($current->finalized_at);
        $this->assertSame(1, $current->events()->where('kind', 'commercial_reversed')->count());
        $this->assertDatabaseCount('fel_incidents', 1);
        $this->assertDatabaseHas('fel_incidents', ['id' => $incident->id, 'severity' => 'P0', 'status' => 'open']);
        $this->assertDatabaseHas('cash_register_closing_corrections', [
            'sale_id' => $sale->id, 'original_cash_register_session_id' => $origin->id, 'branch_id' => $sale->branch_id, 'amount' => -100,
        ]);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->actingAs($actor)->post(route('super-admin.fel-incidents.resolve', $incident))->assertSessionHasErrors('incident');
        $this->actingAs($actor)->post(route('super-admin.fel-incidents.review', $incident))->assertSessionHasNoErrors();
        $this->assertSame('review', $incident->fresh()->status);
        if ($outcome === 'notice') {
            $this->post(route('super-admin.fel-incidents.cancellations.evidence', $current), $this->recoveryEvidence('unresolvable') + [
                'document' => $this->evidenceFile(),
            ])->assertSessionHasNoErrors();
            $this->assertSame('unresolvable', $current->events()->where('kind', 'evidence_recorded')->sole()->data['outcome']);
            $this->assertSame('review', $incident->fresh()->status);
            $this->assertSame('certified', $document->fresh()->status);
        }
        $this->assertSame(1, $calls);
    }

    public static function contingencyProviderOutcomes(): array
    {
        return [['rejected'], ['timeout'], ['notice']];
    }

    public function test_contingency_rolls_back_commercial_effects_and_marker_if_the_urgent_incident_cannot_be_saved(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $actor = $this->contingencyActor($business);
        $sale = $document->sale;
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Producto para rollback', 'code' => 'R2-ROLLBACK',
            'sale_price' => '100.00', 'cost_price' => '10.00', 'stock' => '7.0000', 'is_active' => true,
        ]);
        $stock = ProductBranchStock::query()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'branch_id' => $sale->branch_id, 'stock' => '7.0000',
        ]);
        $sale->items()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => '1.0000', 'unit_price' => '100.00', 'unit_cost' => '10.00', 'total' => '100.00',
        ]);
        $branch = Branch::query()->findOrFail($sale->branch_id);
        $origin = $this->historicalSession($branch, $actor);
        $open = $this->historicalSession($branch, $actor);
        $open->update(['status' => 'open', 'closed_at' => null]);
        $this->historicalPayment($sale, $origin, 'cash', '100.00');
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => 9019])]);
        $request = $this->requestCancellation($document);
        DB::statement("ALTER TABLE fel_incidents ADD CONSTRAINT test_disallow_urgent CHECK (severity <> 'P0')");

        try {
            app(FelCancellationFinalizer::class)->cancelInternally($document->sale, $request, $actor, 'Prueba de rollback');
            $this->fail('La incidencia urgente debe formar parte de la transacción.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
            $this->assertStringContainsString('test_disallow_urgent', $exception->getMessage());
        } finally {
            DB::statement('ALTER TABLE fel_incidents DROP CONSTRAINT test_disallow_urgent');
        }

        $this->assertSame('completed', $document->sale->fresh()->status);
        $this->assertNull($request->fresh()->commercial_reversed_at);
        $this->assertSame(0, $request->events()->where('kind', 'commercial_reversed')->count());
        $this->assertSame('warning', $request->incident()->sole()->severity);
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame('7.0000', $stock->fresh()->stock);
        Http::assertSentCount(1);
    }

    #[DataProvider('contingencyFiscalRecoveryCases')]
    public function test_contingency_fiscal_recovery_closes_the_incident_without_repeating_commerce(bool $retry): void
    {
        [$business, $document] = $this->certifiedDocument();
        $actor = $this->contingencyActor($business);
        Http::fake(['*CancelFelGT' => Http::sequence()->push(['Codigo' => 9019])->push(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $request = $this->requestCancellation($document);
        $service = app(FelCancellationRequestService::class);
        $finalizer = app(FelCancellationFinalizer::class);
        $sale = $document->sale;
        $branch = Branch::query()->findOrFail($sale->branch_id);
        $session = $this->historicalSession($branch, $actor);
        $this->historicalPayment($sale, $session, 'cash', '100.00');
        $open = $this->historicalSession($branch, $actor);
        $open->update(['status' => 'open', 'closed_at' => null]);
        $finalizer->cancelInternally($sale, $request, $actor, 'Prueba de recuperación fiscal');
        $open->update(['status' => 'closed', 'closed_at' => now()]);
        $business->tenantFelSetting()->update(['cancel_contingency_enabled' => false]);
        $pending = $request->fresh();
        if ($retry) {
            $token = $service->retryToken($pending, $service->attemptContext($pending));
            $this->assertNotNull($token);
            $confirmed = $service->retry($pending, $actor, $token, self::REVIEW_NOTE);
        } else {
            $proof = $service->recordEvidence($pending, $actor, $this->recoveryEvidence('cancelled') + [
                'cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i'),
            ], $this->evidenceFile());
            $confirmed = $service->approveEvidence($pending, $actor, $proof->id, $proof->data['reference'], self::REVIEW_NOTE);
        }
        $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);
        $this->assertNotNull($confirmed->finalized_at);
        $this->assertSame('P0', $confirmed->incident()->sole()->severity);
        $finalizer->finalize($confirmed, $actor, $business->id);
        $finalizer->finalize($confirmed, $actor, $business->id);
        $this->assertSame('cancelled', $document->fresh()->status);
        $this->assertNotNull($confirmed->fresh()->finalized_at);
        $this->assertSame('resolved', $confirmed->incident()->sole()->status);
        $this->assertSame($request->response_payload, $confirmed->fresh()->response_payload);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        Http::assertSentCount($retry ? 2 : 1);
    }

    public static function contingencyFiscalRecoveryCases(): array
    {
        return ['reintento autorizado' => [true], 'conciliación documental' => [false]];
    }

    public function test_contingency_reverses_a_receivable_charge_once_before_fiscal_recovery(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $actor = $this->contingencyActor($business);
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente sintético de cartera', 'country' => 'GT']);
        $sale = $document->sale;
        $sale->update([
            'customer_id' => $customer->id, 'is_credit_sale' => true, 'credit_balance' => '100.00',
            'amount_paid' => '0.00', 'payment_status' => 'unpaid',
        ]);
        $charge = AccountsReceivable::createCharge($sale, $actor->id);
        $this->assertSame('100.00', $charge->account()->sole()->current_balance);
        Http::fake(['*CancelFelGT' => Http::sequence()->push(['Codigo' => 9019])
            ->push(['Codigo' => 1, 'Autorizacion' => self::UUID])]);
        $request = $this->requestCancellation($document);
        $finalizer = app(FelCancellationFinalizer::class);
        $reason = 'Reversión sintética de cartera';
        $finalizer->cancelInternally($sale, $request, $actor, $reason);
        $finalizer->cancelInternally($sale, $request, $actor, $reason);
        $this->assertSame('0.00', $charge->account()->sole()->current_balance);
        $this->assertSame('0.00', $sale->fresh()->credit_balance);
        $this->assertDatabaseHas('customer_account_movements', [
            'sale_id' => $sale->id, 'type' => 'cancellation', 'amount' => '100.00', 'branch_id' => $sale->branch_id,
        ]);
        $this->assertDatabaseCount('customer_account_movements', 2);

        $service = app(FelCancellationRequestService::class);
        $request->refresh();
        $token = $service->retryToken($request, $service->attemptContext($request));
        $this->assertNotNull($token);
        $confirmed = $service->retry($request, $actor, $token, self::REVIEW_NOTE);
        $this->assertNotNull($confirmed->finalized_at);
        $this->assertSame('0.00', $charge->account()->sole()->current_balance);
        $this->assertDatabaseCount('customer_account_movements', 2);
        $this->assertDatabaseCount('cash_movements', 0);
        Http::assertSentCount(2);
    }

    public function test_contingency_keeps_fiscal_confirmation_if_the_incident_cannot_be_closed(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $actor = $this->contingencyActor($business);
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => 9019])]);
        $request = $this->requestCancellation($document);
        $finalizer = app(FelCancellationFinalizer::class);
        $finalizer->cancelInternally($document->sale, $request, $actor, 'Prueba de cierre fiscal');
        $service = app(FelCancellationRequestService::class);
        $proof = $service->recordEvidence($request, $actor, $this->recoveryEvidence('cancelled') + [
            'cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i'),
        ], $this->evidenceFile());
        DB::statement("ALTER TABLE fel_incidents ADD CONSTRAINT test_disallow_resolution CHECK (status <> 'resolved')");
        try {
            $this->actingAs($actor)->post(route('super-admin.fel-incidents.cancellations.approve', $request), [
                'evidence_id' => $proof->id, 'reference' => $proof->data['reference'], 'review_note' => self::REVIEW_NOTE,
                'independently_verified' => '1',
            ])->assertSessionHasNoErrors()->assertSessionHas('warning', FelCancellationRequest::CONTINGENCY_CLOSURE_PENDING);
        } finally {
            DB::statement('ALTER TABLE fel_incidents DROP CONSTRAINT test_disallow_resolution');
        }
        $request->refresh();
        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->status);
        $this->assertNotNull($request->confirmed_at);
        $this->assertNotNull($request->finalization_error);
        $this->assertStringContainsString('23514', $request->finalization_error);
        $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
        $this->assertNull($request->finalized_at);
        $this->assertSame('certified', $document->fresh()->status);
        $this->assertSame('open', $request->incident()->sole()->status);

        $finalizer->finalize($request, $actor, $business->id);
        $this->assertSame('resolved', $request->incident()->sole()->status);
        $this->assertSame('cancelled', $document->fresh()->status);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        Http::assertSentCount(1);
    }

    public function test_fiscal_response_survives_a_failed_incident_insert_and_is_recovered_without_resending(): void
    {
        [, $document] = $this->certifiedDocument();
        $payload = $this->realCancellationNotice();
        Http::fake(['*CancelFelGT' => Http::response($payload, 400)]);
        DB::statement("ALTER TABLE fel_incidents ADD CONSTRAINT test_disallow_registration CHECK (type <> 'fel_cancellation')");
        try {
            $request = $this->requestCancellation($document);
            $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
            $this->assertEquals($payload, $request->response_payload);
            $this->assertEquals($payload, $request->events()->where('kind', 'attempt_result')->sole()->data['response']);
            $this->assertStringContainsString('23514', $request->incident_sync_error);
            $this->assertFalse($request->incident()->exists());
            $service = app(FelCancellationRequestService::class);
            $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
        } finally {
            DB::statement('ALTER TABLE fel_incidents DROP CONSTRAINT test_disallow_registration');
        }

        $admin = User::factory()->create(['is_super_admin' => true]);
        $url = route('super-admin.fel-incidents.cancellations.restore-incident', $request);
        $this->actingAs($admin)->post($url)->assertSessionHas('success', 'Incidencia registrada.');
        $this->post($url)->assertSessionHas('success', 'Incidencia registrada.');
        $this->assertNull($request->fresh()->incident_sync_error);
        $this->assertSame('warning', $request->incident()->sole()->severity);
        $this->assertSame(1, $request->events()->where('kind', 'attempt_result')->count());
        Http::assertSentCount(1);
    }

    public function test_documented_impossibility_blocks_retry_until_a_new_digifact_clarification_is_approved(): void
    {
        [, $document] = $this->certifiedDocument();
        $admin = User::factory()->create(['is_super_admin' => true]);
        Http::fake(['*CancelFelGT' => Http::sequence()->push(['Codigo' => 9019])->push(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $request = $this->requestCancellation($document);
        $service = app(FelCancellationRequestService::class);
        $context = $service->attemptContext($request);
        $this->assertNotNull($service->retryToken($request, $context));
        $impossibility = $service->recordEvidence($request, $admin, $this->recoveryEvidence('unresolvable'), $this->evidenceFile());
        $this->assertSame($context['id'], $impossibility->data['attempt_id']);
        $this->assertSame(self::UUID, $impossibility->data['uuid']);
        $this->assertSame($admin->id, $impossibility->actor_id);
        $this->assertSame('open', $request->incident()->sole()->status);
        $service->recordEvidence($request, $admin, $this->recoveryEvidence('inconclusive'), $this->evidenceFile());
        $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
        try {
            $service->recordEvidence($request, $admin, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
            $this->fail('La evidencia de vigencia debe aclarar la imposibilidad documentada.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('aclaración posterior', $exception->getMessage());
        }
        Http::assertSentCount(1);

        $this->travel(1)->minute();
        try {
            $clarification = $service->recordEvidence($request, $admin, $this->recoveryEvidence('active') + [
                'prior_attempt_closed' => true, 'clarifies_event_id' => $impossibility->id,
            ], UploadedFile::fake()->createWithContent('aclaracion.pdf', "%PDF-1.4\n% aclaración sintética\n%%EOF"));
            $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
            $confirmed = $service->approveEvidence($request, $admin, $clarification->id, $clarification->data['reference'], self::REVIEW_NOTE);
            $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);
            $this->assertSame($impossibility->id, $clarification->data['clarifies_event_id']);
        } finally {
            $this->travelBack();
        }
        Http::assertSentCount(2);
    }

    public function test_contingency_requires_permission_configuration_and_commercial_preconditions(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $actor = $this->contingencyActor($business);
        $withoutPermission = User::factory()->create(['is_super_admin' => true]);
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => 9019])]);
        $request = $this->requestCancellation($document);
        $sale = $document->sale;
        $finalizer = app(FelCancellationFinalizer::class);
        $reason = 'Prueba de requisitos comerciales';
        $this->assertNull($finalizer->offer($request, $sale, $withoutPermission));
        try {
            $finalizer->cancelInternally($sale, $request, $withoutPermission, $reason);
            $this->fail('El permiso excepcional debe ser explícito.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $business->tenantFelSetting()->update(['cancel_contingency_enabled' => false]);
        $this->assertNull($finalizer->offer($request, $sale, $actor));
        try {
            $finalizer->cancelInternally($sale, $request, $actor, $reason);
            $this->fail('La configuración impide una contingencia nueva.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('no admite', $exception->getMessage());
        }
        $business->tenantFelSetting()->update(['cancel_contingency_enabled' => true]);
        $sale->update(['is_credit_sale' => true, 'amount_paid' => 10]);
        try {
            $finalizer->cancelInternally($sale, $request, $actor, $reason);
            $this->fail('Una venta con abonos no puede anularse.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('abonos registrados', $exception->getMessage());
        }
        $sale->update(['is_credit_sale' => false]);
        $origin = $this->historicalSession(Branch::query()->findOrFail($sale->branch_id), $actor);
        $this->historicalPayment($sale, $origin, 'cash', '100.00');
        $this->assertNull($finalizer->offer($request, $sale, $actor));
        try {
            $finalizer->cancelInternally($sale, $request, $actor, $reason);
            $this->fail('La contingencia de efectivo requiere caja abierta.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cash_register', $exception->errors());
        }
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertNull($request->fresh()->commercial_reversed_at);
        $this->assertSame('warning', $request->incident()->sole()->severity);
        Http::assertSentCount(1);
    }

    private function contingencyActor(Business $business): User
    {
        $business->tenantFelSetting()->update(['cancel_contingency_enabled' => true]);
        $actor = User::factory()->create(['is_super_admin' => true]);
        Permissions::assignDirectPermissions($actor, [Permissions::SALES_CANCEL_FEL_CONTINGENCY]);

        return $actor;
    }

    public function test_contingency_requires_access_to_the_historical_branch_and_tenant(): void
    {
        Permissions::syncDefaults();
        [$business, $document] = $this->certifiedDocument(withBranch: false);
        $business->tenantFelSetting()->update(['cancel_contingency_enabled' => true]);
        $default = BranchInventory::defaultBranchForBusiness($business);
        $origin = Branch::query()->create(['business_id' => $business->id, 'name' => 'Origen', 'code' => 'R2-ORIG', 'is_active' => true]);
        $actor = User::factory()->create(['business_id' => $business->id, 'all_branches_access' => false, 'role' => 'cashier']);
        Permissions::assignDirectPermissions($actor, [Permissions::SALES_CANCEL, Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
        app(\App\Services\BranchAccessService::class)->replaceAccess($actor, false, [$default->id]);
        $otherBusiness = Business::query()->create(['name' => 'Negocio de prueba no autorizado', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
        $other = User::factory()->create(['business_id' => $otherBusiness->id, 'role' => 'cashier']);
        Permissions::assignDirectPermissions($other, [Permissions::SALES_CANCEL, Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
        $withoutSalesCancel = User::factory()->create(['business_id' => $business->id, 'all_branches_access' => false, 'role' => 'cashier']);
        Permissions::assignDirectPermissions($withoutSalesCancel, [Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
        app(\App\Services\BranchAccessService::class)->replaceAccess($withoutSalesCancel, false, [$origin->id]);
        Permissions::syncDefaults();
        $this->assertTrue(Permissions::userHas($actor, Permissions::SALES_CANCEL));
        $this->assertTrue(Permissions::userHas($actor, Permissions::SALES_CANCEL_FEL_CONTINGENCY));
        $this->assertTrue(Permissions::userHas($withoutSalesCancel, Permissions::SALES_CANCEL_FEL_CONTINGENCY));
        $this->assertFalse(Permissions::userHas($withoutSalesCancel, Permissions::SALES_CANCEL));
        $sale = $document->sale;
        $this->historicalPayment($sale, $this->historicalSession($origin, $actor), 'transfer', '100.00');
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => 9019])]);
        $request = $this->requestCancellation($document);
        $finalizer = app(FelCancellationFinalizer::class);
        foreach ([$actor, $other, $withoutSalesCancel] as $unauthorized) {
            $this->assertNull($finalizer->offer($request, $sale, $unauthorized));
            try {
                $finalizer->cancelInternally($sale, $request, $unauthorized, 'Contingencia no autorizada');
                $this->fail('Se requiere acceso a la sucursal y al negocio de origen.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertNull($request->fresh()->commercial_reversed_at);
        app(\App\Services\BranchAccessService::class)->replaceAccess($actor, false, [$origin->id]);
        $finalizer->cancelInternally($sale, $request, $actor->refresh(), 'Contingencia autorizada');
        $this->assertSame($origin->id, $request->fresh()->commercial_branch_id);
        $this->assertNull($sale->fresh()->branch_id);
        app(\App\Services\BranchAccessService::class)->replaceAccess($actor, false, [$default->id]);
        try {
            $finalizer->cancelInternally($sale, $request, $actor->refresh(), 'Contingencia autorizada');
            $this->fail('La repetición necesita acceso a la sucursal histórica registrada.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        $this->assertSame($origin->id, $request->fresh()->commercial_branch_id);
        Http::assertSentCount(1);
    }

    public function test_contingency_keeps_history_in_review_when_the_branch_cannot_be_resolved(): void
    {
        [$business, $document] = $this->certifiedDocument(withBranch: false);
        $actor = $this->contingencyActor($business);
        $request = $this->historicalCancellationRequest($document, FelCancellationRequest::UNKNOWN);
        $sale = $document->sale;
        $finalizer = app(FelCancellationFinalizer::class);
        Http::fake();

        $this->assertNull($finalizer->offer($request, $sale, $actor));
        try {
            $finalizer->cancelInternally($sale, $request, $actor, 'Contingencia sin sucursal histórica');
            $this->fail('La contingencia requiere una sucursal histórica inequívoca.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('Falta evidencia histórica', $exception->getMessage());
        }
        $this->assertNull($sale->fresh()->branch_id);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->fresh()->status);
        $this->assertNull($request->fresh()->commercial_reversed_at);
        $this->assertNull($request->fresh()->commercial_branch_id);
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        Http::assertNothingSent();
    }

    public function test_fiscal_only_recovery_requires_a_marker_or_a_historical_finalization(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $sale = $document->sale;
        $sale->update(['status' => 'cancelled']);
        $confirmed = $this->historicalCancellationRequest($document, FelCancellationRequest::CONFIRMED);
        $actor = User::factory()->create(['is_super_admin' => true]);
        Http::fake();
        $finalizer = app(FelCancellationFinalizer::class);
        try {
            $finalizer->finalize($confirmed, $actor, $business->id);
            $this->fail('El estado de venta por sí solo no acredita una reversión comercial.');
        } catch (FelException) {
            $this->assertNull($confirmed->fresh()->finalized_at);
            $this->assertSame('certified', $document->fresh()->status);
        }
        $confirmed->update(['finalized_at' => now(), 'finalized_by' => $actor->id]);
        $finalizer->finalize($confirmed, $actor, $business->id);
        $this->assertNull($confirmed->fresh()->commercial_reversed_at);
        $this->assertSame('cancelled', $document->fresh()->status);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('previouslyCancelledReplies')]
    public function test_a_previously_cancelled_reply_requires_the_requested_uuid_in_the_authorization_field(
        ?string $fcid,
        ?string $authorization,
        string $expectedStatus,
        int $httpStatus,
    ): void {
        [, $document] = $this->certifiedDocument();
        $message = $this->previouslyCancelledMessage($fcid);
        $reply = ['Codigo' => 9019, 'Descripcion' => $message, 'Token' => 'fake-secret'];
        if ($authorization !== null) {
            $reply['Autorizacion'] = $authorization;
        }
        Http::fake(['*CancelFelGT' => Http::response($reply, $httpStatus)]);

        $request = $this->requestCancellation($document);
        $result = $request->events()->where('kind', 'attempt_result')->sole()->data;
        $this->assertSame($expectedStatus, $request->status);
        $this->assertSame($expectedStatus === FelCancellationRequest::CONFIRMED, $request->confirmed_at !== null);
        $this->assertSame($message, $result['already_cancelled_report']['message']);
        $this->assertSame($fcid, $result['already_cancelled_report']['fcid']);
        $this->assertSame(9019, $result['provider_code']);
        $this->assertArrayNotHasKey('Token', $request->response_payload);
        $this->assertSame('completed', $document->sale->fresh()->status);
        Http::assertSentCount(1);
    }

    public static function previouslyCancelledReplies(): array
    {
        return [
            'FCID independiente y DTE inequívoco' => ['FCID-TEST-459', self::UUID, FelCancellationRequest::CONFIRMED, 200],
            'sin FCID, con autorización coincidente' => [null, self::UUID, FelCancellationRequest::CONFIRMED, 200],
            'sin FCID ni autorización' => [null, null, FelCancellationRequest::UNKNOWN, 200],
            'FCID nunca reemplaza la autorización' => [self::UUID, null, FelCancellationRequest::UNKNOWN, 200],
            'autorización de otro DTE' => ['FCID-TEST-459', '9457E2CD-FF14-4E3D-915C-F83D5073574C', FelCancellationRequest::UNKNOWN, 200],
            'respuesta HTTP contradictoria' => ['FCID-TEST-459', self::UUID, FelCancellationRequest::UNKNOWN, 422],
        ];
    }

    public function test_an_incomplete_previously_cancelled_reply_never_offers_a_direct_retry(): void
    {
        [, $document] = $this->certifiedDocument();
        $message = 'El Documento ya se ha marcado como Anulado FCID[FCID-TEST-459]';
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '9019', 'Mensaje' => $message, 'Autorizacion' => self::UUID])]);
        $request = $this->requestCancellation($document);
        $service = app(FelCancellationRequestService::class);
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertSame($message, $request->response_payload['Mensaje']);
        $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
        Http::assertSentCount(1);
    }

    public function test_rejected_9019_can_be_retried_explicitly_without_external_evidence(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::sequence()
            ->push(['Codigo' => '9019', 'Mensaje' => 'El intento fue rechazado.'])
            ->push(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $request = $this->requestCancellation($document);
        $original = $request->response_payload;
        $frozen = $request->request_payload;
        $document->sale->update(['customer_doc_number' => '9876543']);
        $document->update(['xml_base64' => base64_encode($this->issuerEvidenceXml(self::UUID, '2026-10-01T15:30:00Z'))]);
        $service = app(FelCancellationRequestService::class);
        $token = $service->retryToken($request, $service->attemptContext($request));
        $this->assertNotNull($token);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $tenantUser = User::factory()->create(['business_id' => $document->business_id]);
        $url = route('super-admin.fel-incidents.cancellations.retry', $request);
        $data = ['retry_token' => $token, 'review_note' => self::REVIEW_NOTE];
        $this->actingAs($admin)->get(route('super-admin.fel-incidents.index', ['cancellation' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cancellation.retry_token', $token)
                ->where('cancellation.can_finalize', false));
        $this->actingAs($admin)->post($url, $data)->assertSessionHasErrors('confirm_send');
        $this->actingAs($tenantUser)->post($url, $data + ['confirm_send' => '1'])->assertForbidden();
        Http::assertSentCount(1);
        $this->actingAs($admin)->post($url, $data + ['confirm_send' => '1'])->assertSessionHasNoErrors();
        $request->refresh();
        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->status);
        $this->assertSame($original, $request->response_payload);
        $this->assertSame($frozen, $request->request_payload);
        $this->assertSame('2026-10-01T09:30:00', $request->request_payload['FechaEmisionDocumentoAnular']);
        Http::assertSent(fn (Request $http) => $http->data() === $frozen);
        $this->assertSame('1', $request->recovery_confirmation['response']['Codigo']);
        $attempt = $request->events()->where('kind', 'attempt_started')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $attempt->actor_id);
        $this->assertSame('explicit_rejection', $attempt->data['retry_basis']);
        $this->assertSame(self::REVIEW_NOTE, $attempt->data['review_note']);
        $this->assertSame(0, $request->events()->where('kind', 'evidence_recorded')->count());
        $this->post($url, $data + ['confirm_send' => '1'])->assertSessionHasErrors();
        Http::assertSentCount(2);
        $this->assertSame('open', $request->incident()->sole()->status);
        $finalize = route('super-admin.fel-incidents.cancellations.finalize', $request);
        $this->post($finalize)->assertSessionHas('success');
        $this->post($finalize)->assertSessionHas('success');
        $this->assertSame('resolved', $request->incident()->sole()->status);
        $this->assertSame('cancelled', $document->sale->fresh()->status);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
        Http::assertSentCount(2);
    }

    public function test_retry_basis_survives_sanitization_while_credentials_are_removed_at_every_level(): void
    {
        $payload = [
            'retry_basis' => 'explicit_rejection',
            'Authorization' => 'fake-header',
            'Token' => 'fake-token',
            'Password' => 'fake-password',
            'attempts' => [[
                'retry_basis' => 'verified_external_evidence',
                'Authorization' => 'nested-header',
                'Token' => 'nested-token',
                'Password' => 'nested-password',
            ]],
        ];

        $this->assertSame([
            'retry_basis' => 'explicit_rejection',
            'attempts' => [['retry_basis' => 'verified_external_evidence']],
        ], FelCancellationDiagnostics::sanitize($payload));
    }

    public function test_timeout_requires_external_verification_before_a_confirmed_previously_cancelled_reply(): void
    {
        [, $document] = $this->certifiedDocument();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('cancellation timeout');
            }

            return Http::response(['Codigo' => '9019', 'Mensaje' => $this->previouslyCancelledMessage('FCID-TEST-500'), 'Autorizacion' => self::UUID]);
        });
        $request = $this->requestCancellation($document);
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $service = app(FelCancellationRequestService::class);
        $this->assertNull($service->retryToken($request, $service->attemptContext($request)));
        $admin = User::factory()->create(['is_super_admin' => true]);
        $evidence = $service->recordEvidence($request, $admin, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
        $confirmed = $service->approveEvidence($request, $admin, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);
        $this->assertNull($confirmed->response_payload);
        $this->assertSame('9019', $confirmed->recovery_confirmation['response']['Codigo']);
        $retry = $confirmed->events()->where('kind', 'attempt_started')->latest('id')->firstOrFail();
        $this->assertSame('verified_external_evidence', $retry->data['retry_basis']);
        $this->assertSame(2, $calls);
    }

    #[DataProvider('directPendingRetries')]
    public function test_pending_attempt_without_a_result_can_only_be_replaced_when_it_was_never_dispatched(
        bool $dispatched,
        bool $tracked,
        bool $canRetry,
    ): void {
        [, $document] = $this->certifiedDocument();
        $request = $this->historicalCancellationRequest($document, FelCancellationRequest::PENDING);
        $request->update(['request_payload' => app(DigifactNucJsonBuilder::class)->buildCancellationPayload($document, $request->reason)]);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $attempt = $request->events()->create(['kind' => 'attempt_started', 'actor_id' => $admin->id,
            'data' => ['recovery' => false, 'tracks_dispatch' => $tracked]]);
        if ($dispatched) {
            $request->events()->create(['kind' => 'attempt_dispatched', 'actor_id' => $admin->id, 'data' => ['attempt_id' => $attempt->id]]);
        }
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $service = app(FelCancellationRequestService::class);
        $token = $service->retryToken($request, $service->attemptContext($request));
        $url = route('super-admin.fel-incidents.cancellations.retry', $request);
        $response = $this->actingAs($admin)->post($url, [
            'retry_token' => $token ?? str_repeat('0', 64), 'review_note' => self::REVIEW_NOTE, 'confirm_send' => '1',
        ]);
        if ($canRetry) {
            $response->assertSessionHasNoErrors();
            $this->assertSame(FelCancellationRequest::CONFIRMED, $request->fresh()->status);
            $this->assertSame($attempt->id, $request->events()->where('kind', 'attempt_superseded')->sole()->data['attempt_id']);
            $retry = $request->events()->where('kind', 'attempt_started')->latest('id')->firstOrFail();
            $this->assertSame('undispatched_attempt', $retry->data['retry_basis']);
            Http::assertSentCount(1);
        } else {
            $response->assertSessionHasErrors('retry');
            $this->assertNull($token);
            $this->assertSame(FelCancellationRequest::PENDING, $request->fresh()->status);
            Http::assertNothingSent();
        }
    }

    public static function directPendingRetries(): array
    {
        return [
            'reserva sin despacho' => [false, true, true],
            'despacho sin resultado' => [true, true, false],
            'historial sin garantía de registrar despachos' => [false, false, false],
        ];
    }

    private function previouslyCancelledMessage(?string $fcid): string
    {
        return 'El Documento ya se ha marcado como Anulado'.($fcid === null ? '' : " FCID[{$fcid}]").', ANULADO, Fecha emision [2026-10-01]';
    }

    public function test_two_administrators_can_conciliate_a_cancellation_after_timeout_without_resending(): void
    {
        config(['digifact.cancel_invoice_require_second_admin' => true]);
        [$business, $document] = $this->certifiedDocument();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cancellation timeout');
        });
        $request = $this->requestCancellation($document);
        $original = $request->request_payload;
        $reporter = User::factory()->create(['is_super_admin' => true]);
        $reviewer = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $evidence = $service->recordEvidence($request, $reporter, $this->recoveryEvidence('cancelled') + [
            'cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i'),
        ], $this->evidenceFile());
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->fresh()->status);
        $result = $service->approveEvidence($request, $reviewer, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $result->status);
        $this->assertSame($original, $result->request_payload);
        $this->assertNull($result->response_payload);
        $this->assertSame('completed', $document->sale->fresh()->status);

        $actor = User::factory()->create(['business_id' => $business->id]);
        app(FelCancellationFinalizer::class)->finalize($result, $actor, $business->id);
        $this->assertSame('cancelled', $document->fresh()->status);
        $this->assertSame($evidence->id, $document->fresh()->cancellation_reconciliation['evidence_event_id']);
        $this->assertNull($document->fresh()->cancellation_response_payload);
        $this->assertSame(1, $calls);
    }

    public function test_recovery_reuses_one_logical_request_and_blocks_concurrent_approval_while_provider_is_pending(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        [, $document] = $this->certifiedDocument();
        $reporter = User::factory()->create(['is_super_admin' => true]);
        $reviewer = User::factory()->create(['is_super_admin' => true]);
        $contender = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $request = $evidence = null;
        $calls = 0;
        Http::fake(function (Request $http) use (&$calls, &$request, &$evidence, $service, $contender) {
            if (++$calls === 1) {
                return Http::response(['Codigo' => '9019', 'Mensaje' => 'Solicitar verificación al proveedor.']);
            }
            $this->assertSame(FelCancellationRequest::PENDING, $request->fresh()->status);
            try {
                $service->approveEvidence($request, $contender, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
                $this->fail('Otro administrador no puede consumir la misma evidencia durante el envío.');
            } catch (ValidationException) {
                $this->assertSame(2, $calls);
            }
            $this->assertEquals($request->request_payload, $http->data());

            return Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID]);
        });
        $request = $this->requestCancellation($document);
        $originalResponse = $request->response_payload;
        $evidence = $service->recordEvidence($request, $reporter, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
        $result = $service->approveEvidence($request, $reviewer, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $result->status);
        $this->assertSame($originalResponse, $result->response_payload);
        $this->assertSame(self::UUID, $result->recovery_confirmation['response']['Autorizacion']);
        $this->assertDatabaseCount('fel_cancellation_requests', 1);
        $this->assertSame(2, $result->events()->where('kind', 'attempt_result')->count());
        Http::assertSentCount(2);
    }

    public function test_inconclusive_or_unverified_cancellation_evidence_never_allows_a_send(): void
    {
        config(['digifact.cancel_invoice_require_second_admin' => true]);
        [$business, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '0', 'Mensaje' => 'Anulación rechazada'])]);
        $request = $this->requestCancellation($document);
        $reporter = User::factory()->create(['is_super_admin' => true]);
        $reviewer = User::factory()->create(['is_super_admin' => true]);
        $tenantUser = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        $this->actingAs($tenantUser)->post(route('super-admin.fel-incidents.cancellations.evidence', $request), $this->recoveryEvidence('inconclusive'))->assertForbidden();

        $service = app(FelCancellationRequestService::class);
        $inconclusive = $service->recordEvidence($request, $reporter, $this->recoveryEvidence('inconclusive'), $this->evidenceFile());
        $this->actingAs($reviewer)->post(route('super-admin.fel-incidents.cancellations.approve', $request), [
            'evidence_id' => $inconclusive->id, 'reference' => $inconclusive->data['reference'], 'independently_verified' => '1', 'review_note' => self::REVIEW_NOTE,
        ])->assertSessionHasErrors('evidence');
        $this->post(route('super-admin.fel-incidents.cancellations.evidence', $request), array_replace(
            $this->recoveryEvidence('active'), ['issuer' => '99999999', 'prior_attempt_closed' => true, 'document' => $this->evidenceFile()],
        ))->assertSessionHasErrors('evidence');
        $active = $service->recordEvidence($request, $reporter, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
        $this->actingAs($reporter)->post(route('super-admin.fel-incidents.cancellations.approve', $request), [
            'evidence_id' => $active->id, 'reference' => $active->data['reference'], 'independently_verified' => '1', 'review_note' => self::REVIEW_NOTE,
        ])->assertSessionHasErrors('evidence');
        $this->assertSame(FelCancellationRequest::REJECTED, $request->fresh()->status);
        Http::assertSentCount(1);
    }

    private function recoveryEvidence(string $outcome): array
    {
        return [
            'source' => 'digifact_support', 'reference' => 'DIGIFACT-TEST-018', 'outcome' => $outcome,
            'uuid' => self::UUID, 'issuer' => '5888492', 'receiver' => 'CF', 'environment' => 'test',
            'total' => '100.00', 'notes' => 'Respuesta de prueba verificada en el caso de soporte.',
            'observed_at' => now('America/Guatemala')->format('Y-m-d\TH:i:s'),
        ];
    }

    private function evidenceFile(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('evidencia.pdf', "%PDF-1.4\n%%EOF");
    }

    #[DataProvider('interruptedAttempts')]
    public function test_a_single_admin_can_conciliate_interrupted_attempts_from_private_evidence(string $phase): void
    {
        [, $document] = $this->certifiedDocument();
        $document->update(['request_payload' => [
            'Seller' => ['TaxID' => '5888492'], 'Buyer' => ['TaxID' => 'CF'],
            'Header' => ['IssuedDateTime' => '2026-10-01T09:30:00-06:00'],
        ]]);
        $request = $this->historicalCancellationRequest($document, FelCancellationRequest::PENDING);
        $admin = User::factory()->create(['is_super_admin' => true]);
        if ($phase !== 'legacy_uncertain') {
            $attempt = $request->events()->create(['kind' => 'attempt_started', 'actor_id' => $admin->id, 'data' => ['recovery' => false]]);
            if ($phase === 'dispatched') {
                $request->events()->create(['kind' => 'attempt_dispatched', 'actor_id' => $admin->id, 'data' => ['attempt_id' => $attempt->id]]);
            }
        }
        Http::fake();
        $evidenceUrl = route('super-admin.fel-incidents.cancellations.evidence', $request);
        $this->actingAs($admin)->post($evidenceUrl, $this->recoveryEvidence('cancelled') + [
            'cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i'),
            'document' => $this->evidenceFile(),
        ])->assertSessionHasNoErrors();
        $evidence = $request->events()->where('kind', 'evidence_recorded')->sole();
        $this->assertSame($phase, $evidence->data['attempt_phase']);
        $downloadUrl = route('super-admin.fel-incidents.cancellations.evidence.document', ['cancellation' => $request, 'event' => $evidence->id]);
        $this->get($downloadUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertContent("%PDF-1.4\n%%EOF");
        $tenantUser = User::factory()->create(['business_id' => $document->business_id]);
        $this->actingAs($tenantUser)->get($downloadUrl)->assertForbidden();
        $this->actingAs($admin)->post(route('super-admin.fel-incidents.cancellations.approve', $request), [
            'evidence_id' => $evidence->id, 'reference' => $evidence->data['reference'],
            'independently_verified' => '1', 'review_note' => self::REVIEW_NOTE,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($request->events()->where('kind', 'evidence_approved')->sole()->data['self_review']);
        $this->assertSame($phase === 'reserved', $request->events()->where('kind', 'attempt_superseded')->exists());
        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->fresh()->status);
        $this->assertNull($request->fresh()->response_payload);
        Http::assertNothingSent();
    }

    public static function interruptedAttempts(): array
    {
        return [['reserved'], ['dispatched'], ['legacy_uncertain']];
    }

    public function test_obsolete_evidence_and_disabled_cancellation_cannot_send_or_consume_an_approval(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '9019', 'Mensaje' => 'Revisión requerida'])]);
        config(['digifact.cancel_invoice_enabled' => false]);
        try {
            $this->requestCancellation($document);
            $this->fail('El interruptor impide iniciar una anulación.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('desactivado', $exception->getMessage());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('fel_cancellation_requests', 0);

        config(['digifact.cancel_invoice_enabled' => true]);
        $request = $this->requestCancellation($document);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $evidence = $service->recordEvidence($request, $admin, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
        config(['digifact.cancel_invoice_enabled' => false]);
        try {
            $service->approveEvidence($request, $admin, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
            $this->fail('El interruptor también impide un reintento.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('desactivado', $exception->getMessage());
        }
        config(['digifact.cancel_invoice_enabled' => true]);
        $this->travel(16)->minutes();
        try {
            $service->approveEvidence($request, $admin, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
            $this->fail('Una consulta de vigencia de hace más de quince minutos no autoriza el envío.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('obsoleta', $exception->getMessage());
        } finally {
            $this->travelBack();
        }
        $this->assertSame(0, $request->events()->where('kind', 'evidence_approved')->count());
        Http::assertSentCount(1);
    }

    public function test_a_late_confirmation_is_kept_for_its_attempt_without_replacing_the_original_response(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(function () use ($document) {
            $request = $document->cancellationRequest()->sole();
            $attempt = $request->events()->where('kind', 'attempt_started')->sole();
            $request->events()->create(['kind' => 'attempt_result', 'data' => [
                'attempt_id' => $attempt->id, 'status' => FelCancellationRequest::UNKNOWN,
            ]]);
            $request->update(['status' => FelCancellationRequest::UNKNOWN, 'response_payload' => ['Codigo' => '9019']]);

            return Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID]);
        });
        $confirmed = $this->requestCancellation($document);
        $late = $confirmed->events()->where('kind', 'attempt_late_result')->sole();
        $this->assertTrue($late->data['late']);
        $this->assertSame(self::UUID, $late->data['response']['Autorizacion']);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);
        $this->assertSame(['Codigo' => '9019'], $confirmed->response_payload);
        Http::assertSentCount(1);
    }

    public function test_evidence_from_an_earlier_attempt_cannot_be_uploaded_again_to_authorize_another_send(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '9019', 'Mensaje' => 'Revisión requerida'])]);
        $request = $this->requestCancellation($document);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $service = app(FelCancellationRequestService::class);
        $evidence = $service->recordEvidence($request, $admin, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
        $retried = $service->approveEvidence($request, $admin, $evidence->id, $evidence->data['reference'], self::REVIEW_NOTE);
        $this->assertSame(FelCancellationRequest::REJECTED, $retried->status);

        try {
            $service->recordEvidence($request, $admin, $this->recoveryEvidence('active') + ['prior_attempt_closed' => true], $this->evidenceFile());
            $this->fail('El mismo comprobante no autoriza un segundo reintento.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('autorización anterior', $exception->getMessage());
        }
        $this->assertSame(1, $request->events()->where('kind', 'evidence_approved')->count());
        Http::assertSentCount(2);
    }

    public function test_historical_branch_access_is_checked_before_http_and_an_inactive_origin_requires_an_admin(): void
    {
        [$business, $document] = $this->certifiedDocument(withBranch: false);
        $current = BranchInventory::defaultBranchForBusiness($business);
        $origin = Branch::query()->create(['business_id' => $business->id, 'name' => 'Origen', 'code' => 'FEL-03', 'is_active' => true]);
        $actor = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $current->id, 'all_branches_access' => false]);
        Permissions::syncDefaults();
        Permissions::assignDirectPermissions($actor, [Permissions::SALES_CANCEL]);
        app(\App\Services\BranchAccessService::class)->replaceAccess($actor, false, [$current->id], $current->id);
        $session = $this->historicalSession($origin, $actor);
        $this->historicalPayment($document->sale, $session, 'transfer', '100.00');
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        try {
            app(FelCancellationRequestService::class)->request($document, 'Falta acceso a la sucursal histórica', $actor->id);
            $this->fail('La venta histórica pertenece a otra sucursal.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('fel_cancellation_requests', 0);
        $origin->update(['is_active' => false]);
        $confirmed = $this->requestCancellation($document);
        $admin = User::factory()->create(['is_super_admin' => true]);
        app(FelCancellationFinalizer::class)->finalize($confirmed, $admin, $business->id);
        $this->assertDatabaseHas('cash_register_closing_corrections', ['sale_id' => $document->sale_id, 'branch_id' => $origin->id]);
        $this->assertFalse($origin->fresh()->is_active);
        Http::assertSentCount(1);
    }

    public function test_server_error_during_cancellation_is_uncertain(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['message' => 'upstream unavailable'], 503)]);

        $this->assertCancellationIsUncertain($document);
    }

    public function test_html_or_malformed_json_cancellation_response_is_uncertain(): void
    {
        [, $htmlDocument] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response('<html>upstream unavailable</html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertCancellationIsUncertain($htmlDocument);

        [, $jsonDocument] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response('{"Codigo":', 200, ['Content-Type' => 'application/json'])]);
        $this->assertCancellationIsUncertain($jsonDocument);
    }

    public function test_super_admin_conciliates_unknown_cancellation_with_evidence_and_closes_once_without_resending(): void
    {
        $this->withoutVite();
        [, $document] = $this->certifiedDocument();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cancellation timeout');
        });
        $request = $this->requestCancellation($document);
        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin);
        $index = route('super-admin.fel-incidents.index', ['cancellation' => $request->id]);
        $this->get($index)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.retry_token', null)
            ->where('cancellation.can_finalize', false));
        $this->post(route('super-admin.fel-incidents.cancellations.retry', $request), [
            'retry_token' => str_repeat('a', 64), 'review_note' => self::REVIEW_NOTE, 'confirm_send' => '1',
        ])->assertSessionHasErrors('retry');
        $this->post(route('super-admin.fel-incidents.cancellations.evidence', $request), $this->recoveryEvidence('cancelled') + [
            'cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i'),
            'document' => $this->evidenceFile(),
        ])->assertSessionHas('success');
        $evidence = $request->events()->where('kind', 'evidence_recorded')->sole();
        $this->post(route('super-admin.fel-incidents.cancellations.approve', $request), [
            'evidence_id' => $evidence->id, 'reference' => $evidence->data['reference'],
            'independently_verified' => '1', 'review_note' => self::REVIEW_NOTE,
        ])->assertSessionHas('success');
        $this->assertSame('completed', $document->sale->fresh()->status);
        $this->get($index)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.status', FelCancellationRequest::CONFIRMED)
            ->where('cancellation.can_finalize', true)
            ->where('cancellation.retry_token', null));
        $finalize = route('super-admin.fel-incidents.cancellations.finalize', $request);
        $this->post($finalize)->assertSessionHas('success');
        $this->post($finalize)->assertSessionHas('success');
        $this->assertSame(1, $calls);
        $this->assertSame('resolved', $request->incident()->sole()->status);
        $this->assertSame('cancelled', $document->sale->fresh()->status);
        $this->assertSame($evidence->id, $document->fresh()->cancellation_reconciliation['evidence_event_id']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_unknown_cancellation_is_not_sent_again_automatically(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['message' => 'upstream unavailable'], 503)]);

        $first = $this->requestCancellation($document);
        $second = $this->requestCancellation($document);

        $this->assertSame(FelCancellationRequest::UNKNOWN, $first->status);
        $this->assertSame($first->id, $second->id);
        Http::assertSentCount(1);
    }

    public function test_confirmed_cancellation_is_not_sent_again_and_leaves_commercial_effects_untouched(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);

        $first = $this->requestCancellation($document);
        $second = $this->requestCancellation($document);

        $this->assertSame(FelCancellationRequest::CONFIRMED, $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertSame('completed', $document->sale->refresh()->status);
        Http::assertSentCount(1);
    }

    public function test_confirmed_cancellation_can_be_retained_for_manual_resolution_without_another_provider_call(): void
    {
        [, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);

        $confirmed = $this->requestCancellation($document);
        $manual = app(FelCancellationRequestService::class)->markManualResolutionRequired(
            $confirmed,
            'La reversión comercial local requiere atención manual.',
        );

        $this->assertSame(FelCancellationRequest::MANUAL_RESOLUTION_REQUIRED, $manual->status);
        $this->assertNotNull($manual->confirmed_at);
        $this->assertSame('completed', $document->sale->refresh()->status);
        Http::assertSentCount(1);

        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->assertTrue($manual->canFinalizeLocally());
        $this->actingAs($admin)->post(route('super-admin.fel-incidents.cancellations.finalize', $manual))->assertSessionHasNoErrors();
        $this->assertNotNull($manual->fresh()->finalized_at);
        $this->assertSame('cancelled', $document->sale->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_confirmed_cancellation_finalizes_local_effects_once_without_another_provider_call(): void
    {
        [$business, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $confirmed = $this->requestCancellation($document);
        $actor = User::factory()->create(['business_id' => $business->id]);

        $first = app(FelCancellationFinalizer::class)->finalize($confirmed, $actor, $business->id);
        $second = app(FelCancellationFinalizer::class)->finalize($confirmed->refresh(), $actor, $business->id);

        $this->assertSame('cancelled', $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertNotNull($confirmed->refresh()->finalized_at);
        $this->assertNotNull($confirmed->commercial_reversed_at);
        $this->assertSame('normal', $confirmed->commercial_reversal_source);
        $this->assertSame($actor->id, $confirmed->commercial_reversed_by);
        $this->assertSame('cancelled', $document->refresh()->status);
        $this->assertNotNull($document->cancelled_at);
        $this->assertSame('cancelled', $first->refresh()->certification_status);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        Http::assertSentCount(1);
    }

    public function test_historical_fel_cancellation_records_the_closing_correction_in_the_payment_session_branch(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        [$business, $document] = $this->certifiedDocument(withBranch: false);
        $sale = $document->sale;
        $this->assertNull($sale->branch_id);
        $defaultBranch = BranchInventory::defaultBranchForBusiness($business);
        $origin = Branch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal histórica', 'code' => 'HIST-FEL', 'is_active' => true,
        ]);
        $actor = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $defaultBranch->id, 'all_branches_access' => true]);
        $session = CashRegisterSession::query()->create([
            'business_id' => $business->id, 'branch_id' => $origin->id, 'opened_by' => $actor->id,
            'status' => 'closed', 'opening_amount' => 0,
            'opened_at' => $sale->created_at->copy()->subHour(), 'closed_at' => $sale->created_at->copy()->addHour(),
        ]);
        $sale->payments()->create([
            'business_id' => $business->id, 'method' => 'transfer', 'amount' => '100.00', 'status' => 'captured',
            'cash_register_session_id' => $session->id,
        ]);
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Producto histórico', 'code' => 'FEL-HIST',
            'sale_price' => '50.00', 'cost_price' => '10.00', 'stock' => '9.0000', 'is_active' => true,
        ]);
        $defaultStock = ProductBranchStock::query()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'branch_id' => $defaultBranch->id, 'stock' => '2.0000',
        ]);
        $originStock = ProductBranchStock::query()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'branch_id' => $origin->id, 'stock' => '7.0000',
        ]);
        $sale->items()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => '2.0000', 'unit_price' => '50.00', 'unit_cost' => '10.00', 'total' => '100.00',
        ]);
        Http::preventStrayRequests();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $confirmed = $this->requestCancellation($document);

        $finalizer = app(FelCancellationFinalizer::class);
        $finalizer->finalize($confirmed, $actor, $business->id);
        $finalizer->finalize($confirmed->refresh(), $actor, $business->id);

        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertNull($sale->fresh()->branch_id);
        $this->assertNotNull($confirmed->fresh()->finalized_at);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        $this->assertDatabaseHas('cash_register_closing_corrections', [
            'business_id' => $business->id,
            'branch_id' => $origin->id,
            'original_cash_register_session_id' => $session->id,
            'sale_id' => $sale->id,
            'payment_method' => 'transfer',
            'amount' => '-100.00',
        ]);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame('2.0000', $defaultStock->fresh()->stock);
        $this->assertSame('9.0000', $originStock->fresh()->stock);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_movements', ['branch_id' => $origin->id, 'product_id' => $product->id, 'type' => 'sale_cancel']);
        Http::assertSentCount(1);
    }

    #[DataProvider('unusableBranchEvidence')]
    public function test_historical_fel_cancellation_keeps_confirmation_when_branch_evidence_is_unusable(string $scenario, string $reason): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        [$business, $document] = $this->certifiedDocument(withBranch: $scenario === 'explicit_conflict');
        $sale = $document->sale;
        $actor = User::factory()->create(['business_id' => $business->id]);
        if (in_array($scenario, ['conflicting', 'explicit_conflict'], true)) {
            $firstBranch = BranchInventory::defaultBranchForBusiness($business);
            $secondBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Segunda', 'code' => 'FEL-02', 'is_active' => true]);
            $this->historicalPayment($sale, $this->historicalSession($firstBranch, $actor), 'transfer', '50.00');
            $this->historicalPayment($sale, $this->historicalSession($secondBranch, $actor), 'transfer', '50.00');
        } elseif ($scenario === 'other_tenant') {
            $other = Business::query()->create(['name' => 'Otro tenant FEL', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
            $otherBranch = BranchInventory::defaultBranchForBusiness($other);
            $otherActor = User::factory()->create(['business_id' => $other->id]);
            $this->historicalPayment($sale, $this->historicalSession($otherBranch, $otherActor), 'transfer', '100.00');
        }

        Http::preventStrayRequests();
        Http::fake();
        $confirmed = $this->historicalCancellationRequest($document, FelCancellationRequest::CONFIRMED);
        $originalBranch = $sale->branch_id;
        try {
            app(FelCancellationFinalizer::class)->finalize($confirmed, $actor, $business->id, 'historical-branch-check');
            $this->fail('Se esperaba revisión de la evidencia de sucursal.');
        } catch (FelException $exception) {
            $this->assertStringContainsString($reason, $exception->getMessage());
        }
        $confirmed->refresh();
        $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);
        $this->assertNotNull($confirmed->confirmed_at);
        $this->assertNull($confirmed->finalized_at);
        $this->assertStringContainsString($reason, $confirmed->finalization_error);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame($originalBranch, $sale->fresh()->branch_id);
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        Http::assertNothingSent();
    }

    public static function unusableBranchEvidence(): array
    {
        return [
            'ausente' => ['missing', 'Falta evidencia histórica'],
            'contradictoria' => ['conflicting', 'sucursales contradictorias'],
            'otro tenant' => ['other_tenant', 'no pertenece al mismo negocio'],
            'sucursal explícita contradictoria' => ['explicit_conflict', 'sucursales contradictorias'],
        ];
    }

    public function test_finalization_diagnostic_survives_the_idempotency_rollback_and_retry_does_not_send_again(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        [$business, $document] = $this->certifiedDocument();
        $sale = $document->sale;
        $actor = User::factory()->create(['business_id' => $business->id]);
        $branch = Branch::query()->findOrFail($sale->branch_id);
        $origin = $this->historicalSession($branch, $actor);
        $this->historicalPayment($sale, $origin, 'cash', '100.00');
        Http::preventStrayRequests();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $confirmed = $this->requestCancellation($document);
        $finalizer = app(FelCancellationFinalizer::class);
        try {
            $finalizer->finalize($confirmed, $actor, $business->id, 'finalization-rollback-test');
            $this->fail('La finalización en efectivo requiere caja abierta.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cash_register', $exception->errors());
        }
        $this->assertStringContainsString('Debes abrir caja', $confirmed->fresh()->finalization_error);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->fresh()->status);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertDatabaseCount('cash_register_closing_corrections', 0);
        $open = $this->historicalSession($branch, $actor);
        $open->update(['status' => 'open', 'closed_at' => null]);
        $finalizer->finalize($confirmed, $actor, $business->id, 'finalization-rollback-test');
        $finalizer->finalize($confirmed, $actor, $business->id, 'finalization-rollback-test');
        $this->assertNull($confirmed->fresh()->finalization_error);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('cash_register_closing_corrections', 1);
        Http::assertSentCount(1);
    }

    public function test_finalizing_an_already_finalized_cancellation_repairs_only_the_electronic_document(): void
    {
        [$business, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $confirmed = $this->requestCancellation($document);
        $actor = User::factory()->create(['business_id' => $business->id]);

        app(FelCancellationFinalizer::class)->finalize($confirmed, $actor, $business->id, 'fiscal-repair-completed');
        $document->update(['status' => 'certified', 'cancelled_at' => null]);
        $document->sale->update(['branch_id' => null, 'certification_status' => 'certified', 'fel_status' => 'CERTIFIED']);

        $repaired = app(FelCancellationFinalizer::class)->finalize($confirmed->refresh(), $actor, $business->id, 'fiscal-repair-completed');

        $this->assertSame('cancelled', $repaired->status);
        $this->assertSame('cancelled', $document->refresh()->status);
        $this->assertNotNull($document->cancelled_at);
        $this->assertSame('cancelled', $repaired->refresh()->certification_status);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        Http::assertSentCount(1);
    }

    public function test_finalization_failure_preserves_fiscal_confirmation_and_records_the_error(): void
    {
        [$business, $document] = $this->certifiedDocument();
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);
        $confirmed = $this->requestCancellation($document);
        $confirmed->update(['uuid' => 'MISMATCHED-UUID']);
        $actor = User::factory()->create(['business_id' => $business->id]);

        try {
            app(FelCancellationFinalizer::class)->finalize($confirmed->refresh(), $actor, $business->id);
            $this->fail('Expected local finalization to reject mismatched fiscal identity.');
        } catch (FelException) {
            $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->refresh()->status);
            $this->assertNull($confirmed->finalized_at);
            $this->assertNotEmpty($confirmed->finalization_error);
            $this->assertSame('completed', $document->sale->refresh()->status);
            Http::assertSentCount(1);
        }
    }

    private function assertCancellationIsUncertain(ElectronicDocument $document): void
    {
        $request = $this->requestCancellation($document);

        $this->assertSame(FelCancellationRequest::UNKNOWN, $request->status);
        $this->assertNull($request->confirmed_at);
        $this->assertSame('certified', $document->refresh()->status);
    }

    public function test_cancellation_keeps_historical_issuer_buyer_and_issue_time_after_configuration_changes(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $document->update(['request_payload' => [
            'Seller' => ['TaxID' => '5888492', 'Name' => 'Emisor original', 'BranchInfo' => ['Name' => 'Local original']],
            'Buyer' => ['TaxID' => '1234567'], 'Header' => ['IssuedDateTime' => '2026-10-01T09:30:00-06:00'],
        ]]);
        $business->tenantFelSetting->update(['issuer_name' => 'Emisor actual']);
        Branch::findOrFail($document->sale->branch_id)->update(['fel_establishment_name' => 'Local actual']);
        $buyer = \App\Models\Customer::query()->create([
            'business_id' => $business->id, 'name' => 'Cliente de prueba', 'country' => 'GT',
            'doc_type' => 'NIT', 'doc_number' => '1234567',
        ]);
        $document->sale->update(['customer_id' => $buyer->id, 'customer_doc_number' => '9999999']);
        $buyer->update(['doc_number' => '5555555']);
        Http::fake(['*CancelFelGT' => Http::response(['Codigo' => '1', 'Autorizacion' => self::UUID])]);

        $request = $this->requestCancellation($document);
        $document->sale->update(['customer_doc_number' => '7777777']);
        $this->assertSame($request->id, $this->requestCancellation($document)->id);
        $this->assertSame(FelCancellationRequest::CONFIRMED, $request->status);
        $this->assertSame('1234567', $request->request_payload['IdReceptor']);
        Http::assertSent(fn (Request $http) => $http['Taxid'] === '5888492'
            && $http['IdReceptor'] === '1234567'
            && $http['FechaEmisionDocumentoAnular'] === '2026-10-01T09:30:00');
        Http::assertSentCount(1);
    }

    public function test_cancellation_blocks_incompatible_authentication_and_missing_history_before_dispatch(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $settings = $business->tenantFelSetting;
        Http::fake();
        foreach (['incompatible' => 'no coincide con la autenticación', 'missing' => 'faltan datos fiscales originales'] as $case => $reason) {
            $settings->update(['issuer_tax_id' => $case === 'incompatible' ? '1234567' : '5888492']);
            if ($case === 'missing') {
                $document->update(['request_payload' => null]);
            }
            try {
                $this->requestCancellation($document);
                $this->fail('El envío debe permanecer bloqueado.');
            } catch (FelException $exception) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('fel_cancellation_requests', 0);
        Http::assertNothingSent();
    }

    public function test_authorized_fel_identity_reconciliation_appends_immutable_scoped_evidence(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $payload = $document->request_payload;
        $payload['Seller']['Name'] = 'Nombre del payload sin verificar';
        $document->update(['request_payload' => $payload]);
        $original = \App\Services\Fel\FelPrintIdentity::capture($document->request_payload, [], self::UUID, base64_encode('<DTE'));
        $document->update(['fiscal_identity' => $original]);
        $admin = User::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        $tenantUser = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        $xml = $this->issuerEvidenceXml(self::UUID);
        $this->mock(\App\Services\Fel\Providers\Digifact\DigifactInvoiceService::class)
            ->shouldReceive('getDocumentContent')->twice()
            ->withArgs(fn (Sale $sale, string $format) => $sale->id === $document->sale_id && $format === 'XML')
            ->andReturn(['content' => $xml]);
        $service = app(\App\Services\Fel\FelFiscalIdentityReconciler::class);
        try {
            $service->reconcileFromProvider($business->id, $document->id, $tenantUser);
            $this->fail('La conciliación requiere autorización de Super Admin.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        try {
            $service->reconcileFromProvider($business->id + 1, $document->id, $admin);
            $this->fail('El DTE debe pertenecer al tenant indicado.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            $this->assertSame(ElectronicDocument::class, $exception->getModel());
        }
        $evidence = $service->reconcileFromProvider($business->id, $document->id, $admin);
        $this->assertSame($evidence->id, $service->reconcileFromProvider($business->id, $document->id, $admin)->id);
        $this->assertSame($admin->id, $evidence->recorded_by);
        $this->assertEquals($original, $document->fresh()->fiscal_identity);
        $identity = \App\Services\Fel\FelPrintIdentity::forDocument($document->fresh(), self::UUID);
        $this->assertSame('matched', $identity['xml_status']);
        $this->assertSame('Emisor histórico', $identity['issuer_name']);
        $this->assertSame('certified_xml', $identity['sources']['issuer_name']);
        $this->assertDatabaseCount('fel_fiscal_identity_evidence', 1);
        foreach ([
            fn () => $document->update(['fiscal_identity' => ['authorization' => 'changed']]),
            fn () => $evidence->delete(),
        ] as $mutation) {
            try {
                DB::transaction($mutation);
                $this->fail('La evidencia fiscal debe permanecer inmutable.');
            } catch (QueryException $exception) {
                $this->assertSame('P0001', $exception->errorInfo[0]);
            }
        }
    }

    public function test_supplemental_fel_evidence_completes_missing_fields_and_preserves_verified_values(): void
    {
        [$business, $document] = $this->certifiedDocument();
        $firstXml = $this->issuerEvidenceXml(self::UUID, '2026-10-01T09:30:00-06:00');
        $first = \App\Services\Fel\FelPrintIdentity::capture($document->request_payload, [], self::UUID, base64_encode($firstXml));
        $document->update(['fiscal_identity' => $first]);
        $admin = User::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        $compatible = str_replace(
            ['Emisor histórico', '2026-10-01T09:30:00-06:00', '/><Receptor'],
            ['Emisor  hist&#243;rico', '2026-10-01T15:30:00Z', '><DireccionEmisor><Direccion>Dirección original</Direccion></DireccionEmisor></Emisor><Receptor'],
            $firstXml,
        );
        $contradictory = str_replace('Dirección original', 'Otra dirección', $compatible);
        $this->mock(\App\Services\Fel\Providers\Digifact\DigifactInvoiceService::class)
            ->shouldReceive('getDocumentContent')->times(3)
            ->andReturn(['content' => $compatible], ['content' => $contradictory], ['content' => $compatible]);
        $service = app(\App\Services\Fel\FelFiscalIdentityReconciler::class);
        $included = $service->reconcileFromProvider($business->id, $document->id, $admin);
        try {
            $service->reconcileFromProvider($business->id, $document->id, $admin);
            $this->fail('El XML contradictorio debe quedar en revisión.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('contradice evidencia fiscal histórica', $exception->getMessage());
        }
        $this->assertSame($included->id, $service->reconcileFromProvider($business->id, $document->id, $admin)->id);
        $effective = \App\Services\Fel\FelPrintIdentity::forDocument($document->fresh(), self::UUID);
        $this->assertSame('Dirección original', $effective['address']);
        $this->assertSame('Emisor histórico', $effective['issuer_name']);
        $this->assertSame('2026-10-01T09:30:00-06:00', $effective['issued_at']);
        $this->assertEquals($first, $document->fresh()->fiscal_identity);
        $this->assertDatabaseCount('fel_fiscal_identity_evidence', 1);
        $this->assertSame('certified', $document->fresh()->status);
    }

    public function test_a_conflicting_issue_date_blocks_a_new_fel_cancellation_before_dispatch(): void
    {
        [, $document] = $this->certifiedDocument();
        $document->update([
            'request_payload' => $document->request_payload + ['Header' => ['IssuedDateTime' => '2026-10-01T09:30:00-06:00']],
            'xml_base64' => base64_encode($this->issuerEvidenceXml(self::UUID, '2026-10-01T16:30:00Z')),
        ]);
        Http::fake();
        try {
            $this->requestCancellation($document);
            $this->fail('La fecha contradictoria debe bloquear el envío.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('requiere reconciliación', $exception->getMessage());
        }
        $this->assertSame('certified', $document->fresh()->status);
        $this->assertDatabaseCount('fel_cancellation_requests', 0);
        Http::assertNothingSent();
    }

    private function issuerEvidenceXml(string $authorization, ?string $issuedAt = null): string
    {
        $date = $issuedAt === null ? '' : ' FechaHoraEmision="'.$issuedAt.'"';

        return '<GTDocumento><DTE><DatosDTE><DatosEmision><DatosGenerales Tipo="FACT"'.$date.'/>'
            .'<Emisor NITEmisor="5888492" NombreEmisor="Emisor histórico"/><Receptor IDReceptor="CF"/>'
            .'<Totales><GranTotal>100.00</GranTotal></Totales></DatosEmision>'
            .'<Certificacion><NumeroAutorizacion>'.$authorization.'</NumeroAutorizacion></Certificacion></DatosDTE></DTE></GTDocumento>';
    }

    private function requestCancellation(ElectronicDocument $document): FelCancellationRequest
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        return app(FelCancellationRequestService::class)->request($document, 'Error en datos del receptor', $admin->id);
    }

    private function historicalCancellationRequest(ElectronicDocument $document, string $status): FelCancellationRequest
    {
        return FelCancellationRequest::query()->create([
            'business_id' => $document->business_id, 'sale_id' => $document->sale_id, 'electronic_document_id' => $document->id,
            'provider' => $document->provider, 'environment' => $document->environment, 'uuid' => $document->uuid,
            'reason' => 'Solicitud histórica', 'status' => $status,
            'confirmed_at' => $status === FelCancellationRequest::CONFIRMED ? now() : null,
            'response_payload' => $status === FelCancellationRequest::CONFIRMED ? ['Codigo' => '1', 'Autorizacion' => self::UUID] : null,
        ]);
    }

    /** @return array{Business, ElectronicDocument} */
    private function certifiedDocument(bool $withBranch = true): array
    {
        $business = Business::query()->create([
            'name' => 'Cancellation Contract Test',
            'country' => 'GT',
            'currency' => 'GTQ',
            'timezone' => 'America/Guatemala',
            'is_active' => true,
        ]);

        $settings = TenantFelSetting::query()->create([
            'business_id' => $business->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'enabled' => true,
            'issuer_tax_id' => '5888492',
            'username' => 'TESTUSER',
            'password' => 'test-password',
            'token' => 'cached-token',
            'token_expires_at' => now()->addHour(),
            'test_base_url' => 'https://testnucgt.digifact.com/api',
            'affiliate_type' => 'GEN',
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

        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $withBranch ? BranchInventory::defaultBranchForBusiness($business)->id : null,
            'business_number' => Sale::query()->count() + 1,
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
            'fel_uuid' => self::UUID,
            'fel_issued_at' => now('America/Guatemala')->setDate(2026, 10, 1)->setTime(9, 30),
        ]);

        $document = ElectronicDocument::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'status' => 'certified',
            'uuid' => self::UUID,
            'issued_at' => now('America/Guatemala')->setDate(2026, 10, 1)->setTime(9, 30),
            'certification_date' => now('America/Guatemala'),
            'request_payload' => ['Seller' => ['TaxID' => '5888492'], 'Buyer' => ['TaxID' => 'CF']],
        ]);

        $sale->update(['electronic_document_id' => $document->id]);

        return [$business, $document];
    }

    private function historicalSession(Branch $branch, User $actor): CashRegisterSession
    {
        return CashRegisterSession::query()->create([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'opened_by' => $actor->id,
            'status' => 'closed', 'opening_amount' => 0, 'opened_at' => now()->subHour(), 'closed_at' => now(),
        ]);
    }

    private function historicalPayment(Sale $sale, CashRegisterSession $session, string $method, string $amount): void
    {
        $sale->payments()->create([
            'business_id' => $sale->business_id, 'method' => $method, 'amount' => $amount, 'status' => 'captured',
            'cash_register_session_id' => $session->id,
        ]);
    }
}
