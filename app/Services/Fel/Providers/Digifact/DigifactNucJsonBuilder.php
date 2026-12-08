<?php

namespace App\Services\Fel\Providers\Digifact;

use App\Models\Branch;
use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Models\TenantFelSetting;
use App\Models\TenantSetting;
use App\Services\Fel\FelException;
use App\Support\BranchInventory;
use App\Support\CustomerIdentity;
use App\Support\FelPhraseRenderer;
use App\Support\GuatemalaLocations;
use App\Support\GuatemalaPostalCodes;
use App\Support\Inventory\ProductQuantityPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DigifactNucJsonBuilder
{
    public function buildInvoicePayload(Sale $sale, TenantFelSetting $settings): array
    {
        $sale->loadMissing(['business.tenantSetting', 'branch', 'customer', 'items.product']);
        $settings->loadMissing('phrases');
        FelPhraseRenderer::validate($settings->phrases);
        $internalReference = $sale->fel_internal_reference ?: $this->internalReference($sale);

        if (! $this->isProviderInternalReference($internalReference)) {
            throw new FelException('La referencia interna FEL debe ser un UUID válido de 36 caracteres.');
        }
        $issuerName = $settings->requireIssuerName();
        $felBranch = $this->felBranch($sale);
        $this->validateFelBranch($felBranch);
        $customer = $sale->customer;
        $buyerDocType = CustomerIdentity::normalizeGuatemalaDocType($sale->customer_doc_type ?: $customer?->doc_type);
        $buyerDocument = $sale->customer_doc_number ?: $customer?->doc_number ?: 'CF';

        if ($buyerDocType === CustomerIdentity::CUI) {
            $buyerTaxId = CustomerIdentity::normalizeCui($buyerDocument);

            if (! CustomerIdentity::isValidCui($buyerTaxId)) {
                throw new FelException('El CUI/DPI del comprador debe tener 13 dígitos para certificar FEL.');
            }
        } else {
            $buyerTaxId = DigifactNit::cleanReceiverNit($buyerDocument);
        }
        $buyerName = $buyerTaxId === 'CF'
            ? ($sale->customer_name ?: $customer?->name ?: 'Consumidor Final')
            : (string) ($sale->customer_name ?: $customer?->name);
        $buyerAddress = trim((string) (
            $sale->customer_address
            ?: $customer?->address
            ?: ''
        )) ?: 'Ciudad';
        [$buyerDepartment, $buyerMunicipality] = $this->buyerLocation($sale, $customer, $felBranch);
        $buyerPostalCode = GuatemalaPostalCodes::forLocation($buyerDepartment, $buyerMunicipality);

        if ($buyerPostalCode === null) {
            throw new FelException('No se pudo determinar un código postal de Guatemala para el receptor. Configura un departamento y municipio con código postal confirmado en el cliente o la sucursal FEL.');
        }

        $buyerCountry = trim((string) (
            $sale->customer_country
            ?: $customer?->country
            ?: $felBranch->fel_country
            ?: $settings->establishment_country
            ?: ''
        )) ?: 'GT';

        $buyer = [
            'TaxID' => $buyerTaxId,
            'Name' => $buyerName ?: 'Consumidor Final',
            'AddressInfo' => [
                'Address' => $buyerAddress,
                'City' => $buyerPostalCode,
                'District' => $buyerMunicipality,
                'State' => $buyerDepartment,
                'Country' => $buyerCountry,
            ],
        ];

        if ($buyerDocType === CustomerIdentity::CUI) {
            $buyer['TaxIDType'] = 'CUI';
        }

        $items = [];
        $grandTotal = '0';
        $grandTax = '0';

        foreach ($sale->items as $index => $item) {
            $canonicalQuantity = ProductQuantityPolicy::canonical($item->quantity);
            // Digifact's NUC contract uses JSON numbers for Qty. Keep the exact
            // canonical value through snapshots and cross this boundary only here.
            $quantity = (float) $canonicalQuantity;
            $unitPrice = $this->roundDecimal((string) $item->unit_price, 2);
            $lineSubtotal = $item->total_before_discount !== null
                ? $this->roundDecimal((string) $item->total_before_discount, 2)
                : $this->roundDecimal(bcmul($unitPrice, $canonicalQuantity, 8), 2);
            $lineDiscount = $this->roundDecimal((string) ($item->discount_amount ?? 0), 2);
            $lineTotal = $item->total_after_discount !== null
                ? $this->roundDecimal((string) $item->total_after_discount, 2)
                : $this->roundDecimal(bcsub($lineSubtotal, $lineDiscount, 8), 2);
            $taxable = $this->roundDecimal(bcdiv($lineTotal, '1.12', 8), 4);
            $tax = $this->roundDecimal(bcsub($lineTotal, $taxable, 8), 4);
            $grandTotal = bcadd($grandTotal, $lineTotal, 2);
            $grandTax = bcadd($grandTax, $tax, 4);

            if (config('app.debug') && app()->environment('local')) {
                Log::debug('DIGIFACT FEL item payload values', [
                    'business_id' => $sale->business_id,
                    'sale_id' => $sale->id,
                    'product' => $item->product_name,
                    'qty' => $canonicalQuantity,
                    'unit_price' => $unitPrice,
                    'line_subtotal' => $lineSubtotal,
                    'line_discount' => $lineDiscount,
                    'line_total' => $lineTotal,
                    'payload_price' => (float) $unitPrice,
                    'payload_total_item' => (float) $lineTotal,
                ]);
            }

            $items[] = [
                'Number' => $index + 1,
                'Type' => 'B',
                'Description' => $item->product_name,
                'Qty' => $quantity,
                'UnitOfMeasure' => 'UNI',
                'Price' => (float) $unitPrice,
                'Discounts' => [
                    'Discount' => [
                        [
                            'Amount' => (float) $lineDiscount,
                        ],
                    ],
                ],
                'Taxes' => [
                    'Tax' => [
                        [
                            'Code' => '1',
                            'Description' => 'IVA',
                            'TaxableAmount' => (float) $taxable,
                            'Amount' => (float) $tax,
                        ],
                    ],
                ],
                'Totals' => [
                    'TotalItem' => (float) $lineTotal,
                ],
            ];
        }

        // TODO: Adjust for special GT regimes and non-IVA items when tax settings exist.
        $payload = [
            'Version' => '1.00',
            'CountryCode' => 'GT',
            'Header' => [
                'DocType' => 'FACT',
                'IssuedDateTime' => $sale->created_at?->copy()->timezone('America/Guatemala')->format('Y-m-d\TH:i:sP')
                    ?? now('America/Guatemala')->format('Y-m-d\TH:i:sP'),
                'Currency' => 'GTQ',
            ],
            'Seller' => [
                'TaxID' => DigifactNit::cleanIssuerNitForPayload($settings->issuer_tax_id),
                'TaxIDAdditionalInfo' => [
                    [
                        'Name' => 'AfiliacionIVA',
                        'Data' => null,
                        'Value' => $settings->affiliate_type ?: 'GEN',
                    ],
                ],
                'AdditionlInfo' => $this->buildSellerAdditionlInfo($settings),
                'Name' => $issuerName,
                'BranchInfo' => [
                    'Code' => (string) $felBranch->fel_establishment_code,
                    'Name' => $felBranch->fel_establishment_name ?: $felBranch->name,
                    'AddressInfo' => [
                        'Address' => $felBranch->fel_address,
                        'City' => $felBranch->fel_postal_code,
                        'District' => $felBranch->fel_municipality,
                        'State' => $felBranch->fel_department,
                        'Country' => $felBranch->fel_country ?: 'GT',
                    ],
                ],
            ],
            'Buyer' => $buyer,
            'Items' => $items,
            'Totals' => [
                'TotalTaxes' => [
                    'TotalTax' => [
                        [
                            'Description' => 'IVA',
                            'Amount' => (float) $this->roundDecimal($grandTax, 2),
                        ],
                    ],
                ],
                'GrandTotal' => [
                    'InvoiceTotal' => (float) $this->roundDecimal($grandTotal, 2),
                ],
            ],
            'AdditionalDocumentInfo' => [
                'AdditionalInfo' => [
                    [
                        'Code' => $internalReference,
                        'Type' => 'ADENDA',
                        'AditionalInfo' => [
                            [
                                'Name' => 'VALIDAR_REFERENCIA_INTERNA',
                                'Data' => null,
                                'Value' => 'VALIDAR',
                            ],
                            [
                                'Name' => 'NoReferencia',
                                'Data' => null,
                                'Value' => $this->readableReference($sale, $internalReference),
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return $payload;
    }

    public function internalReference(Sale $sale): string
    {
        return Str::uuid()->toString();
    }

    /** Rounds a non-negative fiscal amount without cumulative binary floats. */
    private function roundDecimal(string $amount, int $scale): string
    {
        $increment = '0.'.str_repeat('0', $scale).'5';

        return bcdiv(bcadd($amount, $increment, $scale + 6), '1', $scale);
    }

    public function isProviderInternalReference(string $reference): bool
    {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $reference,
        ) === 1;
    }

    private function readableReference(Sale $sale, string $internalReference): string
    {
        if ($sale->business_id && $sale->getKey()) {
            return 'BLUNK-'.$sale->business_id.'-'.$sale->getKey();
        }

        return 'BLUNK-INTENT-'.$internalReference;
    }

    public function felMetadataFromPayload(array $payload, TenantFelSetting $settings): array
    {
        $branchInfo = $payload['Seller']['BranchInfo'] ?? [];
        $addressInfo = $branchInfo['AddressInfo'] ?? [];

        return [
            'fel_establishment' => [
                'code' => $branchInfo['Code'] ?? null,
                'name' => $branchInfo['Name'] ?? null,
                'address' => $addressInfo['Address'] ?? null,
                'postal_code' => $addressInfo['City'] ?? null,
                'municipality' => $addressInfo['District'] ?? null,
                'department' => $addressInfo['State'] ?? null,
                'country' => $addressInfo['Country'] ?? null,
            ],
            'fel_visible_phrases' => FelPhraseRenderer::visiblePhrases($settings->phrases),
        ];
    }

    private function felBranch(Sale $sale): Branch
    {
        $business = $sale->business;

        if ($sale->branch && (int) $sale->branch->business_id === (int) $sale->business_id) {
            return $sale->branch;
        }

        if (! $business) {
            throw new FelException('No se pudo resolver la empresa para certificar FEL.');
        }

        return BranchInventory::felBranchForBusiness($business, auth()->user());
    }

    private function validateFelBranch(Branch $branch): void
    {
        foreach ([
            'fel_establishment_code',
            'fel_establishment_name',
            'fel_address',
            'fel_postal_code',
            'fel_municipality',
            'fel_department',
            'fel_country',
        ] as $field) {
            if (! filled($branch->{$field})) {
                throw new FelException('Faltan datos del establecimiento FEL. Configura código, nombre y dirección del establecimiento.');
            }
        }

    }

    /** @return array{string, string} */
    private function buyerLocation(Sale $sale, ?\App\Models\Customer $customer, Branch $felBranch): array
    {
        foreach ([
            [$sale->customer_department, $sale->customer_municipality],
            [$customer?->department, $customer?->municipality],
        ] as [$department, $municipality]) {
            $department = trim((string) $department);
            $municipality = trim((string) $municipality);

            if ($department !== ''
                && $municipality !== ''
                && GuatemalaLocations::isValidDepartment($department)
                && GuatemalaLocations::isValidMunicipality($department, $municipality)) {
                return [(string) GuatemalaLocations::canonicalDepartment($department), $municipality];
            }
        }

        $branchDepartment = (string) GuatemalaLocations::canonicalDepartment($felBranch->fel_department);
        $branchMunicipality = (string) $felBranch->fel_municipality;

        if (GuatemalaLocations::isValidDepartment($branchDepartment)
            && GuatemalaLocations::isValidMunicipality($branchDepartment, $branchMunicipality)) {
            return [$branchDepartment, $branchMunicipality];
        }

        return ['Guatemala', 'Guatemala'];
    }

    private function buildSellerAdditionlInfo(TenantFelSetting $settings): array
    {
        $phrases = $settings->phrases->isNotEmpty()
            ? $settings->phrases
            : collect([(object) [
                'data_identifier' => '1',
                'phrase_type' => '1',
                'scenario_code' => '2',
                'resolution_number' => null,
                'resolution_date' => null,
                'type_data' => null,
                'type_value' => null,
                'scenario_data' => null,
                'scenario_value' => null,
            ]]);

        $items = $phrases->flatMap(function ($phrase): array {
            $data = (string) (
                $phrase->data_identifier
                ?: $phrase->type_data
                ?: $phrase->scenario_data
                ?: '1'
            );
            $phraseType = (string) ($phrase->phrase_type ?: $phrase->type_value ?: '1');
            $scenarioCode = (string) ($phrase->scenario_code ?: $phrase->scenario_value ?: '2');

            $items = [
                [
                    'Name' => 'TipoFrase',
                    'Data' => $data,
                    'Value' => $phraseType,
                ],
                [
                    // Digifact's FACT example and live GT validator require Escenario.
                    // The public field table's CodigoEscenario label is not accepted here.
                    'Name' => 'Escenario',
                    'Data' => $data,
                    'Value' => $scenarioCode,
                ],
            ];

            if (filled($phrase->resolution_number ?? null)) {
                $items[] = [
                    'Name' => 'NumeroResolucion',
                    'Data' => $data,
                    'Value' => (string) $phrase->resolution_number,
                ];
            }

            if (filled($phrase->resolution_date ?? null)) {
                $items[] = [
                    'Name' => 'FechaResolucion',
                    'Data' => $data,
                    'Value' => $phrase->resolution_date instanceof \DateTimeInterface
                        ? $phrase->resolution_date->format('Y-m-d')
                        : Carbon::parse($phrase->resolution_date)->format('Y-m-d'),
                ];
            }

            return $items;
        })->values()->all();

        $hasRequiredFactPhrase = collect($items)
            ->where('Name', 'TipoFrase')
            ->where('Value', '1')
            ->contains(fn (array $typeInfo) => collect($items)
                ->where('Name', 'Escenario')
                ->where('Data', $typeInfo['Data'])
                ->where('Value', '2')
                ->isNotEmpty());

        if (! $hasRequiredFactPhrase) {
            array_unshift(
                $items,
                [
                    'Name' => 'Escenario',
                    'Data' => '1',
                    'Value' => '2',
                ],
            );
            array_unshift(
                $items,
                [
                    'Name' => 'TipoFrase',
                    'Data' => '1',
                    'Value' => '1',
                ],
            );
        }

        return $items;
    }

    public function buildCancellationPayload(ElectronicDocument $document, string $reason): array
    {
        $document->loadMissing(['sale', 'business.tenantFelSetting']);
        $settings = $document->business?->tenantFelSetting;
        $sale = $document->sale;
        $identity = \App\Services\Fel\FelPrintIdentity::forDocument($document, (string) $document->uuid);
        if (in_array($identity['xml_status'] ?? null, ['invalid', 'conflict', 'unclassified'], true)
            || ($identity['issue_date_status'] ?? null) === 'invalid') {
            throw new FelException('La evidencia fiscal del DTE requiere reconciliación antes del envío.');
        }
        $issuedAt = isset($identity['issued_at'])
            ? \App\Services\Fel\FelPrintIdentity::parseIssueDate($identity['issued_at'])
            : $this->originalIssuedAtForCancellation($document, $sale);

        if (! filled($document->uuid) || ! \App\Services\Fel\FelPrintIdentity::usable($identity) || ! $issuedAt || ! filled($settings?->username)) {
            throw new FelException('No se puede preparar la anulación FEL porque faltan datos fiscales originales.');
        }
        $issuerTaxId = DigifactNit::cleanIssuerNitForPayload((string) $identity['nit']);
        self::assertCancellationIssuer($issuerTaxId, $settings?->issuer_tax_id);

        return [
            'Taxid' => $issuerTaxId,
            'Autorizacion' => $document->uuid,
            'IdReceptor' => DigifactNit::cleanReceiverNit((string) $identity['receiver']),
            'FechaEmisionDocumentoAnular' => $issuedAt->copy()->timezone('America/Guatemala')->format('Y-m-d\TH:i:s'),
            'MotivoAnulacion' => $reason,
            'Username' => $settings->username,
        ];
    }

    public static function assertCancellationIssuer(string $issuer, ?string $authenticationIssuer): void
    {
        if (blank($issuer) || blank($authenticationIssuer)
            || DigifactNit::normalizeIssuerTaxId($issuer) !== DigifactNit::normalizeIssuerTaxId($authenticationIssuer)) {
            throw new FelException('El emisor histórico del DTE no coincide con la autenticación fiscal actual. Requiere revisión.');
        }
    }

    private function originalIssuedAtForCancellation(ElectronicDocument $document, ?Sale $sale): ?Carbon
    {
        foreach ([[$document, 'issued_at'], [$sale, 'fel_issued_at']] as [$model, $attribute]) {
            if (! $model) {
                continue;
            }

            $rawTimestamp = $model->getRawOriginal($attribute);

            if (filled($rawTimestamp)) {
                // Legacy Laravel timestamps are stored without an offset. For FEL,
                // the persisted clock value represents Guatemala's fiscal issue time.
                return Carbon::parse((string) $rawTimestamp, 'America/Guatemala');
            }
        }

        return null;
    }
}
