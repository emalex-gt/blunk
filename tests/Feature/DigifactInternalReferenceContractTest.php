<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\ElectronicDocument;
use App\Models\FiscalDocumentIntent;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\TenantFelPhrase;
use App\Models\TenantFelSetting;
use App\Models\TenantSetting;
use App\Services\Fel\FelException;
use App\Services\Fel\Providers\Digifact\DigifactClient;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNucJsonBuilder;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Support\BranchInventory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\DigifactRecoveryEvidence;
use Tests\TestCase;

class DigifactInternalReferenceContractTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_REFERENCE = '550e8400-e29b-41d4-a716-446655440000';

    public function test_new_guatemala_payload_uses_the_nuc_adenda_contract(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $sale->update(['fel_internal_reference' => self::PROVIDER_REFERENCE]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings);

        $this->assertSame([
            'AdditionalInfo' => [[
                'Code' => self::PROVIDER_REFERENCE,
                'Type' => 'ADENDA',
                'AditionalInfo' => [
                    ['Name' => 'VALIDAR_REFERENCIA_INTERNA', 'Data' => null, 'Value' => 'VALIDAR'],
                    ['Name' => 'NoReferencia', 'Data' => null, 'Value' => 'BLUNK-'.$sale->business_id.'-'.$sale->id],
                ],
            ]],
        ], $payload['AdditionalDocumentInfo']);

        $serialized = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $adenda = $serialized['AdditionalDocumentInfo']['AdditionalInfo'][0];

        $this->assertIsArray($adenda['AditionalInfo']);
        $this->assertTrue(array_is_list($adenda['AditionalInfo']));
        $this->assertArrayNotHasKey('Info', $adenda['AditionalInfo']);
        $this->assertArrayHasKey('Number', $serialized['Items'][0]);
        $this->assertArrayNotHasKey('NumberLine', $serialized['Items'][0]);
    }

    public function test_fel_buyer_location_uses_the_historical_sale_branch_as_a_complete_pair_when_customer_location_is_missing(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $branch = BranchInventory::defaultBranch($sale->business_id);
        $branch->update([
            'fel_department' => 'Quiché',
            'fel_municipality' => 'Chichicastenango',
        ]);
        $sale->update([
            'customer_department' => null,
            'customer_municipality' => 'Guatemala',
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('El Quiche', $payload['Buyer']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Buyer']['AddressInfo']['City']);
        $this->assertNull($sale->fresh()->customer_department);
        $this->assertSame('Guatemala', $sale->fresh()->customer_municipality);
    }

    public function test_fel_buyer_location_preserves_a_valid_complete_customer_pair(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $sale->update([
            'customer_department' => 'Quiché',
            'customer_municipality' => 'Chichicastenango',
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('El Quiche', $payload['Buyer']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Buyer']['AddressInfo']['City']);
    }

    public function test_fel_buyer_location_uses_a_complete_persisted_customer_pair_without_mixing_a_partial_snapshot(): void
    {
        [$business, $sale, $settings] = $this->saleFixture();
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente con ubicación',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'country' => 'GT',
            'is_final_consumer' => true,
            'department' => 'Quiché',
            'municipality' => 'Chichicastenango',
        ]);
        $sale->update([
            'customer_id' => $customer->id,
            'customer_department' => 'Guatemala',
            'customer_municipality' => null,
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('El Quiche', $payload['Buyer']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Buyer']['AddressInfo']['City']);
    }

    public function test_fel_buyer_location_ignores_an_invalid_customer_pair_and_uses_the_issuing_branch_pair(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $branch = BranchInventory::defaultBranch($sale->business_id);
        $branch->update([
            'fel_department' => 'Quiché',
            'fel_municipality' => 'Chichicastenango',
        ]);
        $sale->update([
            'customer_department' => 'Departamento inexistente',
            'customer_municipality' => 'Municipio inexistente',
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('El Quiche', $payload['Buyer']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Buyer']['AddressInfo']['City']);
    }

    public function test_fel_buyer_location_uses_the_historical_sale_branch_even_when_branches_are_currently_disabled(): void
    {
        [$business, $sale, $settings] = $this->saleFixture();
        $historicalBranch = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal histórica',
            'code' => 'HIST',
            'is_active' => true,
            'fel_establishment_code' => '2',
            'fel_establishment_name' => 'Sucursal histórica FEL',
            'fel_address' => 'Dirección histórica',
            'fel_postal_code' => '14006',
            'fel_department' => 'Quiché',
            'fel_municipality' => 'Chichicastenango',
            'fel_country' => 'GT',
        ]);
        $sale->update([
            'branch_id' => $historicalBranch->id,
            'customer_department' => null,
            'customer_municipality' => null,
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('2', $payload['Seller']['BranchInfo']['Code']);
        $this->assertSame('El Quiche', $payload['Buyer']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Buyer']['AddressInfo']['City']);
    }

    public function test_fel_preserves_configured_fiscal_branch_location_without_applying_the_operational_catalog(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $branch = BranchInventory::defaultBranch($sale->business_id);
        $branch->update([
            'fel_department' => 'El Quiche',
            'fel_municipality' => 'Chichicastenango',
            'fel_postal_code' => '14006',
        ]);
        $sale->update([
            'customer_department' => null,
            'customer_municipality' => null,
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('El Quiche', $payload['Seller']['BranchInfo']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Seller']['BranchInfo']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Seller']['BranchInfo']['AddressInfo']['City']);
        $this->assertSame('El Quiche', $payload['Buyer']['AddressInfo']['State']);
        $this->assertSame('Chichicastenango', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('14006', $payload['Buyer']['AddressInfo']['City']);
    }

    public function test_fel_buyer_postal_code_comes_from_the_complete_mixco_location_pair(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $sale->update([
            'customer_department' => 'Guatemala',
            'customer_municipality' => 'Mixco',
            'customer_postal_code' => '01001',
        ]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());

        $this->assertSame('01057', $payload['Buyer']['AddressInfo']['City']);
        $this->assertSame('Mixco', $payload['Buyer']['AddressInfo']['District']);
        $this->assertSame('Guatemala', $payload['Buyer']['AddressInfo']['State']);
    }

    public function test_fel_buyer_without_a_confirmed_postal_code_is_rejected_without_an_emitter_fallback(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $sale->update([
            'customer_address' => null,
            'customer_postal_code' => '01001',
            'customer_department' => 'Guatemala',
            'customer_municipality' => 'Guatemala',
        ]);

        $this->expectException(FelException::class);
        app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings->fresh());
    }

    public function test_offset_fiscal_issue_time_is_persisted_as_a_utc_derivative(): void
    {
        $this->travelTo('2026-10-30T21:33:25+00:00');

        try {
            [, $sale] = $this->saleFixture();
            $sale->update(['fel_internal_reference' => self::PROVIDER_REFERENCE]);
            Http::fake(['*' => Http::response([
                'RESPONSE' => [[
                    'UUID' => self::PROVIDER_REFERENCE,
                    'Serie' => 'A',
                    'Numero' => '1',
                ]],
            ])]);

            $document = app(DigifactInvoiceService::class)->certifySale($sale->fresh(), []);

            $this->assertSame('2026-10-30T15:33:25-06:00', $document->request_payload['Header']['IssuedDateTime']);
            $this->assertSame('2026-10-30 21:33:25', $document->getRawOriginal('issued_at'));
            $this->assertSame('2026-10-30 21:33:25', $sale->fresh()->getRawOriginal('fel_issued_at'));
        } finally {
            $this->travelBack();
        }
    }

    public function test_provider_timestamps_without_offsets_are_not_silently_interpreted_as_utc(): void
    {
        $identifiers = app(DigifactInvoiceService::class)->extractCertificationIdentifiers([
            'issuedTimeStamp' => '2026-10-30T15:33:25',
            'enrolledTimeStamp' => '2026-10-30T15:33:26',
        ]);

        $this->assertNull($identifiers['issued_at']);
        $this->assertNull($identifiers['certification_date']);
    }

    public function test_reconciliation_accepts_a_lowercase_guid_that_matches_the_persisted_authorization_uuid(): void
    {
        [$business, $sale] = $this->saleFixture();
        $authorizationUuid = '998E20C0-73D2-481B-B15A-13259EE06B68';
        $document = ElectronicDocument::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'internal_reference' => self::PROVIDER_REFERENCE,
            'status' => 'unknown',
            'uuid' => $authorizationUuid,
        ]);
        $sale->update([
            'electronic_document_id' => $document->id,
            'fel_uuid' => $authorizationUuid,
            'certification_status' => 'unknown',
        ]);
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'branch_id' => $sale->branch_id,
            'finalized_sale_id' => $sale->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'certify_existing_sale',
            'internal_reference' => self::PROVIDER_REFERENCE,
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => ['existing_sale_id' => $sale->id],
            'fiscal_payload' => DigifactRecoveryEvidence::payload(),
        ]);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()->andReturn(DigifactRecoveryEvidence::candidate($intent->fiscal_payload, self::PROVIDER_REFERENCE,['GUID' => strtolower($authorizationUuid), 'ReferenciaInterna' => self::PROVIDER_REFERENCE]));

        $resolved = (new FiscalDocumentIntentService(
            app(DigifactInvoiceService::class),
            $reconciliation,
        ))->reconcile($intent);

        $this->assertSame(FiscalDocumentIntent::FINALIZED, $resolved->status);
        $this->assertSame($authorizationUuid, $document->refresh()->uuid);
        $this->assertSame($authorizationUuid, $sale->refresh()->fel_uuid);
    }

    public function test_serialized_payload_matches_the_versioned_nuc_v203_adenda_and_item_contract(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $sale->update(['fel_internal_reference' => self::PROVIDER_REFERENCE]);

        $serialized = json_decode(
            json_encode(
                app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings),
                JSON_THROW_ON_ERROR,
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $schema = json_decode(
            file_get_contents(base_path('tests/Fixtures/Digifact/GT/NUCSchema-v2.0.3.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $adendaInfoSchema = data_get(
            $schema,
            'properties.AdditionalDocumentInfo.properties.AdditionalInfo.items.properties.AditionalInfo',
        );

        $this->assertSame('http://json-schema.org/draft-04/schema', $schema['$schema']);
        $this->assertSame(['array', 'null'], $adendaInfoSchema['type']);
        $this->assertArrayHasKey('Number', data_get($schema, 'properties.Items.items.properties'));
        $this->assertTrue(array_is_list($serialized['AdditionalDocumentInfo']['AdditionalInfo'][0]['AditionalInfo']));
        $this->assertSame('VALIDAR', $serialized['AdditionalDocumentInfo']['AdditionalInfo'][0]['AditionalInfo'][0]['Value']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $serialized['AdditionalDocumentInfo']['AdditionalInfo'][0]['Code'],
        );
        $this->assertArrayHasKey('Number', $serialized['Items'][0]);
        $this->assertContains('Escenario', collect($serialized['Seller']['AdditionlInfo'])->pluck('Name')->all());
    }

    public function test_local_invoice_validation_rejects_legacy_adenda_wrapper_and_number_line(): void
    {
        [$business, $sale, $settings] = $this->saleFixture();
        $sale->update(['fel_internal_reference' => self::PROVIDER_REFERENCE]);
        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings);

        $legacyAdenda = $payload;
        $legacyAdenda['AdditionalDocumentInfo']['AdditionalInfo'][0]['AditionalInfo'] = [
            'Info' => $payload['AdditionalDocumentInfo']['AdditionalInfo'][0]['AditionalInfo'],
        ];
        $this->assertIntentPayloadIsRejectedLocally($business, $legacyAdenda, 'AdditionalInfo.AditionalInfo debe ser un arreglo');

        $legacyLineNumber = $payload;
        $legacyLineNumber['Items'][0]['NumberLine'] = $legacyLineNumber['Items'][0]['Number'];
        unset($legacyLineNumber['Items'][0]['Number']);
        $this->assertIntentPayloadIsRejectedLocally($business, $legacyLineNumber, 'Items[0].Number');
    }

    public function test_versioned_official_fact_example_uses_the_same_serialized_contract(): void
    {
        $example = json_decode(
            file_get_contents(base_path('tests/Fixtures/Digifact/GT/fact-cf-v2.0.3.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $adenda = $example['AdditionalDocumentInfo']['AdditionalInfo'][0];

        $this->assertSame('FACT', $example['Header']['DocType']);
        $this->assertTrue(array_is_list($adenda['AditionalInfo']));
        $this->assertArrayHasKey('Number', $example['Items'][0]);
        $this->assertArrayNotHasKey('NumberLine', $example['Items'][0]);
    }

    public function test_new_guatemala_payload_uses_the_operational_nuc_phrase_field_name(): void
    {
        [, $sale, $settings] = $this->saleFixture();
        $sale->update(['fel_internal_reference' => self::PROVIDER_REFERENCE]);

        $payload = app(DigifactNucJsonBuilder::class)->buildInvoicePayload($sale->fresh(), $settings);
        $phraseNames = collect($payload['Seller']['AdditionlInfo'] ?? [])->pluck('Name')->all();

        $this->assertContains('TipoFrase', $phraseNames);
        // The public table labels this CodigoEscenario, but Digifact's FACT example
        // and the TEST validator require the serialized Name to be Escenario.
        $this->assertContains('Escenario', $phraseNames);
        $this->assertNotContains('CodigoEscenario', $phraseNames);
    }

    public function test_fiscal_intent_persists_one_uuid_before_any_provider_call_and_reuses_it_for_the_same_key(): void
    {
        [, $sale] = $this->saleFixture();
        $frozenReference = null;
        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('buildIntentPayload')
            ->once()
            ->withArgs(function (Sale $candidate, string $reference) use ($sale): bool {
                return $candidate->is($sale)
                    && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $reference) === 1;
            })
            ->andReturnUsing(function (Sale $_sale, string $reference) use (&$frozenReference): array {
                $frozenReference = $reference;

                return [
                    'Header' => ['IssuedDateTime' => '2026-10-29T09:30:00-06:00'],
                    'AdditionalDocumentInfo' => [
                        'AdditionalInfo' => [[
                            'Code' => $reference,
                            'Type' => 'ADENDA',
                            'AditionalInfo' => [],
                        ]],
                    ],
                ];
            });
        $this->app->instance(DigifactInvoiceService::class, $invoice);

        $service = app(FiscalDocumentIntentService::class);
        $first = $service->createForDraftSale(
            $sale,
            ['environment' => 'test'],
            'internal-reference-contract-key',
            null,
        );
        $second = $service->createForDraftSale(
            $sale,
            ['environment' => 'test'],
            'internal-reference-contract-key',
            null,
        );

        $this->assertSame($first->id, $second->id);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $first->internal_reference,
        );
        $this->assertSame($first->internal_reference, $frozenReference);
        $this->assertSame($first->internal_reference, $first->fiscal_payload['AdditionalDocumentInfo']['AdditionalInfo'][0]['Code'] ?? null);
    }

    public function test_reconciliation_uses_the_frozen_provider_uuid_and_issue_datetime(): void
    {
        [$business] = $this->saleFixture();
        $issuedAt = '2026-10-29T09:30:00-06:00';
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => self::PROVIDER_REFERENCE,
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => [],
            'fiscal_payload' => [
                'Header' => ['IssuedDateTime' => $issuedAt],
                'AdditionalDocumentInfo' => [
                    'AdditionalInfo' => [['Code' => self::PROVIDER_REFERENCE]],
                ],
            ],
        ]);

        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')
            ->once()
            ->withArgs(fn (Business $actualBusiness, string $reference, string $actualIssuedAt): bool =>
                $actualBusiness->is($business)
                && $reference === self::PROVIDER_REFERENCE
                && $actualIssuedAt === $issuedAt,
            )
            ->andThrow(new FelException('Consulta ambigua.'));
        $this->app->instance(DigifactReconciliationService::class, $reconciliation);

        $resolved = app(FiscalDocumentIntentService::class)->reconcile($intent);

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $resolved->status);
        $this->assertSame(0, $resolved->negative_reconciliation_count);
    }

    public function test_legacy_reference_is_not_rebuilt_or_certified_as_a_new_uuid(): void
    {
        [, $sale] = $this->saleFixture();
        $sale->update(['fel_internal_reference' => 'BLUNK-'.$sale->business_id.'-'.$sale->id]);

        $this->expectException(FelException::class);
        app(DigifactInvoiceService::class)->buildIntentPayload(
            $sale->fresh(),
            (string) $sale->fel_internal_reference,
        );
    }

    public function test_historical_reference_remains_queryable_without_being_reinterpreted_as_a_uuid(): void
    {
        [$business] = $this->saleFixture();
        $issuedAt = '2026-09-01T09:30:00-06:00';
        $legacyReference = 'FIS-LEGACY-REFERENCE';
        $intent = FiscalDocumentIntent::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => $legacyReference,
            'status' => FiscalDocumentIntent::UNKNOWN,
            'operation_payload' => [],
            'fiscal_payload' => ['Header' => ['IssuedDateTime' => $issuedAt]],
        ]);

        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')
            ->once()
            ->withArgs(fn (Business $actualBusiness, string $reference, string $actualIssuedAt): bool =>
                $actualBusiness->is($business)
                && $reference === $legacyReference
                && $actualIssuedAt === $issuedAt,
            )
            ->andThrow(new FelException('Consulta ambigua.'));
        $this->app->instance(DigifactReconciliationService::class, $reconciliation);

        $resolved = app(FiscalDocumentIntentService::class)->reconcile($intent);

        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $resolved->status);
        $this->assertSame($legacyReference, $resolved->internal_reference);
    }

    public function test_legacy_sale_retry_uses_the_original_reference_without_emitting_on_an_empty_lookup(): void
    {
        [$business, $sale] = $this->saleFixture();
        $reference = 'BLUNK-'.$sale->business_id.'-'.$sale->id;
        $sale->update(['fel_internal_reference' => $reference, 'fel_issued_at' => '2026-09-01 15:30:00']);
        $reconciliation = Mockery::mock(DigifactReconciliationService::class);
        $reconciliation->shouldReceive('findByInternalReference')->once()
            ->withArgs(fn (Business $scope, string $actual, mixed $date) => $scope->is($business)
                && $actual === $reference && $date->equalTo($sale->fel_issued_at))
            ->andReturn(['found' => false, 'outcome' => DigifactReconciliationService::CONFIRMED_ABSENCE, 'raw' => []]);
        $this->app->instance(DigifactReconciliationService::class, $reconciliation);
        Http::fake();

        try {
            app(DigifactInvoiceService::class)->retryCertification($sale);
            $this->fail('A lookup without a DTE must require manual review.');
        } catch (FelException $exception) {
            $this->assertStringContainsString('revisión fiscal', $exception->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame($reference, $sale->fresh()->fel_internal_reference);
        $this->assertDatabaseHas('fel_certification_attempts', ['sale_id' => $sale->id, 'internal_reference' => $reference, 'status' => 'unknown']);
    }

    public function test_internal_reference_is_unique_within_business_provider_and_environment(): void
    {
        [$business] = $this->saleFixture();
        $attributes = [
            'business_id' => $business->id,
            'country' => 'GT',
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'operation_type' => 'sale',
            'internal_reference' => self::PROVIDER_REFERENCE,
            'status' => FiscalDocumentIntent::PENDING,
            'operation_payload' => [],
            'fiscal_payload' => [],
        ];

        FiscalDocumentIntent::query()->create($attributes + ['idempotency_key' => 'reference-unique-a']);

        $this->expectException(QueryException::class);
        FiscalDocumentIntent::query()->create($attributes + ['idempotency_key' => 'reference-unique-b']);
    }

    public function test_only_a_confirmed_empty_provider_response_is_a_valid_negative_lookup(): void
    {
        [$business] = $this->saleFixture();
        Http::fake(['*Shared*' => Http::response([
            'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]],
            'RESPONSE' => [],
        ])]);

        $result = DigifactClient::forBusiness($business)->findDocumentByInternalReference(
            $business->tenantFelSetting,
            self::PROVIDER_REFERENCE,
            '2026-10-29T09:30:00-06:00',
        );

        $this->assertSame([], $result);
        Http::assertSent(fn (Request $request): bool =>
            str_contains($request->url(), 'SHARED_GETDTEINFO_BY_INTERNALID')
            && str_contains($request->url(), self::PROVIDER_REFERENCE),
        );
    }

    public function test_ambiguous_empty_internal_reference_lookup_is_not_treated_as_a_valid_negative(): void
    {
        [$business] = $this->saleFixture();
        Http::fake(['*Shared*' => Http::response([
            'REQUEST_DATA' => [['Respuesta' => 0, 'Codigo' => 0, 'Mensaje' => 'Temporal']],
            'RESPONSE' => [],
        ])]);

        try {
            DigifactClient::forBusiness($business)->findDocumentByInternalReference(
                $business->tenantFelSetting,
                self::PROVIDER_REFERENCE,
                '2026-10-29T09:30:00-06:00',
            );
            $this->fail('Expected an ambiguous empty lookup to be rejected.');
        } catch (FelException) {
            // The provider did not prove that no DTE exists, so reconciliation remains blocked.
        }

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'SHARED_GETDTEINFO_BY_INTERNALID'));
    }

    public function test_nested_recovery_response_preserves_the_original_reference_and_guatemala_timestamps(): void
    {
        [$business] = $this->saleFixture();
        $xml = $this->recoveryXml();
        Http::fake(['*Shared*' => Http::response([
            'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]],
            'RESPONSE' => [[
                'GUID' => DigifactRecoveryEvidence::UUID, 'SERIE' => 'A', 'NUMERO' => '13',
                'ReferenciaInterna' => self::PROVIDER_REFERENCE, 'NIT_EMISOR' => '5888492',
                'NIT_COMPRADOR' => 'CF', 'NOMBRE_COMPRADOR' => 'Cliente sintético',
                'TIPO_DTE' => 'FACT', 'TOTAL' => '100.000000',
                'FECHA_DE_EMISION' => '10/30/2026 03:33:25 PM',
                'FECHA_DE_CERTIFICACION' => '10/30/2026 03:33:26 PM',
                'ESTATUS' => '', 'ACUSE_RECIBO_SAT_DTE' => 'acuse-sintético',
                'ACUSE_RECIBO_ANULACION' => '', 'DTE' => $xml,
            ]],
        ])]);

        $result = app(DigifactReconciliationService::class)
            ->findByInternalReference($business, self::PROVIDER_REFERENCE, '2026-10-30T15:33:25-06:00');
        $frozen = DigifactRecoveryEvidence::payload();

        $this->assertSame('document_candidate', $result['outcome']);
        $this->assertSame(DigifactRecoveryEvidence::UUID, $result['authNumber']);
        $this->assertSame('A', $result['batch']);
        $this->assertSame('13', $result['serial']);
        $this->assertSame('Cliente sintético', $result['receiverName']);
        $this->assertSame('100.000000', $result['totalAmount']);
        $this->assertSame('2026-10-30T21:33:25+00:00', $result['issuedTimeStamp']);
        $this->assertSame('2026-10-30T21:33:26+00:00', $result['certificationTimeStamp']);
        $this->assertSame($xml, $result['xml']);
        $this->assertTrue(DigifactReconciliationService::verifiesFrozenDocument($result, $frozen, self::PROVIDER_REFERENCE));
        foreach ([
            'totalAmount' => '100.000001', 'issuerTaxID' => '1234567', 'receiverTaxID' => '1234567',
            'reference' => 'another-reference', 'authNumber' => self::PROVIDER_REFERENCE,
            'currency' => 'USD', 'documentType' => 'FCAM', 'cancellationAcknowledgement' => 'anulado',
        ] as $field => $mismatch) {
            $this->assertFalse(DigifactReconciliationService::verifiesFrozenDocument(
                array_replace($result, [$field => $mismatch]), $frozen, self::PROVIDER_REFERENCE,
            ), $field);
        }
    }

    public function test_http_200_with_int_002_5024_keeps_the_provider_evidence_without_counting_a_negative(): void
    {
        [$business] = $this->saleFixture();
        $payload = ['REQUEST_DATA' => [[
            'Respuesta' => 1, 'Codigo' => 1, 'CodeError' => 'INT-002', 'DescriptionGlobal' => '[INT-002][5024]',
        ]], 'RESPONSE' => []];
        Http::fake(['*Shared*' => Http::response($payload)]);

        $result = app(DigifactReconciliationService::class)->findByInternalReference(
            $business, self::PROVIDER_REFERENCE, '2026-10-30T15:33:25-06:00',
        );

        $this->assertSame('ambiguous', $result['outcome']);
        $this->assertFalse($result['found']);
        $this->assertSame($payload, $result['raw']);
    }

    public function test_lookup_does_not_count_an_empty_envelope_invalid_json_or_incomplete_rows_as_absence(): void
    {
        [$business] = $this->saleFixture();
        Http::fake(['*Shared*' => Http::sequence()
            ->push([], 200)
            ->push('{"RESPONSE":', 200, ['Content-Type' => 'application/json'])
            ->push(['RESPONSE' => [['TOTAL' => '100', 'ReferenciaInterna' => self::PROVIDER_REFERENCE]]])
            ->push(['RESPONSE' => [['GUID' => DigifactRecoveryEvidence::UUID], ['GUID' => self::PROVIDER_REFERENCE]]])
            ->push(['REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]], 'RESPONSE' => []])]);
        $service = app(DigifactReconciliationService::class);

        foreach (['unavailable', 'unavailable', 'invalid_document', 'multiple_matches', DigifactReconciliationService::CONFIRMED_ABSENCE] as $expected) {
            $result = $service->findByInternalReference($business, self::PROVIDER_REFERENCE, '2026-10-30T15:33:25-06:00');
            $this->assertSame($expected, $result['outcome']);
            $this->assertFalse($result['found']);
        }
        $this->assertSame([['Respuesta' => 1, 'Codigo' => 1]], $result['raw']['REQUEST_DATA']);
    }

    public function test_lookup_logs_allow_only_technical_fields_and_keep_raw_document_evidence_private(): void
    {
        [$business] = $this->saleFixture();
        $evidence = [
            'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]],
            'RESPONSE' => [['GUID' => DigifactRecoveryEvidence::UUID, 'DTE' => 'xml-marker', 'NOMBRE_COMPRADOR' => 'buyer-marker']],
            'Authorization' => 'secret-marker',
        ];
        Log::spy();
        Http::fake(['*Shared*' => Http::response($evidence)]);

        $result = app(DigifactReconciliationService::class)->findByInternalReference(
            $business, self::PROVIDER_REFERENCE, '2026-10-30T15:33:25-06:00',
        );

        $this->assertSame($evidence, $result['raw']);
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool =>
            $message === 'Digifact internal reference reconciliation response'
                && $context['parsed_json'] === ['business_code' => '1', 'has_response' => true, 'technical_error' => false, 'technical_codes' => []],
        )->once();
    }

    public function test_daily_report_queries_the_frozen_local_day_and_never_treats_an_amount_match_as_a_reference_match(): void
    {
        [$business, , $settings] = $this->saleFixture();
        Http::fake(['*Shared*' => Http::response([
            'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1, 'Descripcion' => '1 ITEMS']],
            'RESPONSE' => [['GUID' => DigifactRecoveryEvidence::UUID, 'REFERENCIA_INTERNA' => 'OTHER', 'TOTAL' => '100']],
        ])]);

        $service = app(DigifactReconciliationService::class);
        $result = $service->findInDailyReport($business, self::PROVIDER_REFERENCE, '2026-10-31T02:30:00+00:00');
        $this->assertSame('daily_no_match', $result['outcome']);
        $this->assertSame(1, $result['daily']['document_count']);
        $this->assertSame(0, $result['daily']['reference_matches']);
        Http::assertSent(function (Request $request) use ($settings): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return $query['DATA1'] === 'SHARED_GETREPORTDAILYACUSES'
                && $query['DATA2'] === 'FECHA|2026-10-30' && $query['COUNTRY'] === 'GT'
                && $query['USERNAME'] === $settings->username && $request->hasHeader('Authorization');
        });
        Http::assertSentCount(1);
    }

    public function test_daily_report_retrieves_the_exact_uuid_and_checks_the_xml_before_recovery(): void
    {
        [$business] = $this->saleFixture();
        $xml = $this->recoveryXml();
        Http::fake(fn (Request $request) => str_contains($request->url(), 'SHARED_GETREPORTDAILYACUSES')
            ? Http::response([
                'REQUEST_DATA' => [['Respuesta' => 1, 'Codigo' => 1]],
                'RESPONSE' => [[
                    'GUID' => DigifactRecoveryEvidence::UUID, 'REFERENCIA_INTERNA' => self::PROVIDER_REFERENCE,
                    'TOTAL' => '100', 'ESTATUS' => 'VIGENTE', 'ACUSE_RECEPCION_ESTADO' => 'ACEPTADO_SAT',
                ]],
            ])
            : Http::response(base64_decode($xml), 200, ['Content-Type' => 'application/xml']));

        $result = app(DigifactReconciliationService::class)->findInDailyReport(
            $business, self::PROVIDER_REFERENCE, '2026-10-30T15:33:25-06:00', DigifactRecoveryEvidence::UUID,
        );
        $this->assertSame($xml, $result['xml']);
        $this->assertTrue(DigifactReconciliationService::verifiesFrozenDocument(
            $result, DigifactRecoveryEvidence::payload(), self::PROVIDER_REFERENCE,
        ));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'AUTHNUMBER='.DigifactRecoveryEvidence::UUID));
        Http::assertSentCount(2);
    }

    private function recoveryXml(): string
    {
        return base64_encode('<?xml version="1.0"?><GTDocumento><DTE><DatosDTE><DatosEmision>'
            .'<DatosGenerales Tipo="FACT" CodigoMoneda="GTQ" FechaHoraEmision="2026-10-30T15:33:25-06:00"/>'
            .'<Emisor NITEmisor="5888492"/><Receptor IDReceptor="CF"/><Totales><GranTotal>100.00</GranTotal></Totales>'
            .'</DatosEmision><Certificacion><NumeroAutorizacion>'.DigifactRecoveryEvidence::UUID.'</NumeroAutorizacion>'
            .'</Certificacion></DatosDTE></DTE></GTDocumento>');
    }

    /** @return array{Business, Sale, TenantFelSetting} */
    private function saleFixture(): array
    {
        $business = Business::query()->create([
            'name' => 'Digifact Internal Reference Test',
            'slug' => 'digifact-internal-reference-'.uniqid(),
            'country' => 'GT',
            'currency' => 'GTQ',
            'timezone' => 'America/Guatemala',
            'is_active' => true,
        ]);
        TenantSetting::query()->create([
            'business_id' => $business->id,
            'max_users' => 10,
            'use_branches' => false,
            'products_shared_across_branches' => true,
        ]);
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $branch->update([
            'fel_establishment_code' => '1',
            'fel_establishment_name' => 'Casa Matriz',
            'fel_address' => 'Ciudad',
            'fel_postal_code' => '14006',
            'fel_municipality' => 'Chichicastenango',
            'fel_department' => 'Quiché',
            'fel_country' => 'GT',
        ]);
        $settings = TenantFelSetting::query()->create([
            'business_id' => $business->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'enabled' => true,
            'issuer_tax_id' => '5888492', 'issuer_name' => 'Razón Social de Prueba, S.A.',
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
        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'business_number' => 1,
            'customer_name' => 'Consumidor Final',
            'customer_doc_type' => 'CF',
            'customer_doc_number' => 'CF',
            'customer_address' => 'Ciudad',
            'customer_postal_code' => '14006',
            'customer_municipality' => 'Chichicastenango',
            'customer_department' => 'Quiché',
            'customer_country' => 'GT',
            'subtotal_before_discount' => 100,
            'total' => 100,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'status' => 'completed',
            'document_type' => 'invoice',
        ]);
        SaleItem::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => 100,
            'unit_cost' => 50,
            'total_before_discount' => 100,
            'total_after_discount' => 100,
            'total' => 100,
            'discount_amount' => 0,
        ]);

        return [$business, $sale->fresh(), $settings];
    }

    private function assertIntentPayloadIsRejectedLocally(Business $business, array $payload, string $expectedMessage): void
    {
        $intent = new FiscalDocumentIntent([
            'business_id' => $business->id,
            'fiscal_payload' => $payload,
        ]);

        try {
            app(DigifactInvoiceService::class)->certifyIntent($intent);
            $this->fail('Expected local NUC validation to reject the payload before an HTTP call.');
        } catch (FelException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
        }
    }
}
