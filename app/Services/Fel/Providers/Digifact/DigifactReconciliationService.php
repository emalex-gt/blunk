<?php

namespace App\Services\Fel\Providers\Digifact;

use App\Models\Business;
use App\Models\ElectronicDocument;
use App\Services\Fel\FelCertifiedXmlParser;
use App\Services\Fel\FelException;
use App\Services\Fel\FelFiscalTotal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DigifactReconciliationService
{
    public const CONFIRMED_ABSENCE = 'confirmed_absence';

    public function __construct(
        private readonly DigifactInvoiceService $invoiceService,
    ) {
    }

    public function findByInternalReference(Business $business, string $internalReference, Carbon|string $issuedDate): array
    {
        $settings = $business->tenantFelSetting;
        $client = DigifactClient::forBusiness($business, $settings);

        try {
            $raw = $client->findDocumentByInternalReference($settings, $internalReference, $issuedDate, preserveEmptyEnvelope: true);
        } catch (FelException $exception) {
            return [
                'found' => false,
                'outcome' => $exception->responsePayload() === null ? 'unavailable' : 'ambiguous',
                'raw' => $exception->responsePayload(),
            ];
        }

        if ($client->isConfirmedInternalReferenceNotFound($raw)) {
            return ['found' => false, 'outcome' => self::CONFIRMED_ABSENCE, 'raw' => $raw];
        }

        return $this->normalize($raw, $internalReference);
    }

    public function findInDailyReport(Business $business, string $reference, string $issuedDate, ?string $requestedUuid = null): array
    {
        $date = self::fiscalTimestamp($issuedDate);
        if (! $date) {
            return ['found' => false, 'outcome' => 'daily_date_unverified'];
        }

        $settings = $business->tenantFelSetting;
        $client = DigifactClient::forBusiness($business, $settings);
        $report = $client->dailyAcknowledgements($settings, $date->timezone('America/Guatemala')->toDateString());
        $matches = array_values(array_filter($report['RESPONSE'], fn ($row) => is_array($row)
            && self::sameReference($row['REFERENCIA_INTERNA'] ?? null, $reference)));
        $summary = [
            'document_count' => count($report['RESPONSE']),
            'reference_matches' => count($matches),
            'reported_count' => data_get($report, 'REQUEST_DATA.0.Descripcion'),
        ];

        if (count($matches) !== 1) {
            return ['found' => false, 'outcome' => $matches === [] ? 'daily_no_match' : 'multiple_matches', 'daily' => $summary];
        }

        $row = $matches[0];
        $uuid = $row['GUID'] ?? null;
        if (! is_string($uuid) || ! Str::isUuid($uuid)) {
            return ['found' => false, 'outcome' => 'invalid_document', 'daily' => $summary, 'raw' => $row];
        }
        if ($requestedUuid !== null && strcasecmp($uuid, $requestedUuid) !== 0) {
            return ['found' => false, 'outcome' => 'authorization_mismatch', 'daily' => $summary, 'raw' => $row];
        }

        $document = $client->getDocument(new ElectronicDocument(['uuid' => $uuid]), 'XML');
        $xml = $this->invoiceService->extractRecoveredXml($document);
        if (! $xml) {
            return ['found' => false, 'outcome' => 'invalid_document', 'daily' => $summary, 'raw' => $row];
        }

        return $this->normalize(['RESPONSE' => [$row + ['DTE' => $xml]]], $reference) + ['daily' => $summary];
    }

    private function normalize(array $raw, string $reference): array
    {
        $row = $raw['RESPONSE'] ?? $raw;
        if (is_array($row) && array_is_list($row)) {
            if (count($row) !== 1) {
                return ['found' => false, 'outcome' => 'multiple_matches', 'raw' => $raw];
            }
            $row = $row[0];
        }
        if (! is_array($row)) {
            return ['found' => false, 'outcome' => 'invalid_document', 'raw' => $raw];
        }

        $ids = $this->invoiceService->extractCertificationIdentifiers($row);
        $actualReference = $row['ReferenciaInterna'] ?? $row['REFERENCIA_INTERNA'] ?? $row['InternalReference'] ?? $row['internalReference'] ?? null;
        if (! is_string($ids['uuid']) || ! Str::isUuid($ids['uuid'])) {
            return ['found' => false, 'outcome' => 'invalid_document', 'raw' => $raw];
        }
        if ($actualReference !== null && ! self::sameReference($actualReference, $reference)) {
            return ['found' => false, 'outcome' => 'reconciliation_identity_mismatch', 'raw' => $raw];
        }
        $envelopeUuid = $this->invoiceService->extractCertificationIdentifiers($raw)['uuid'];
        if (! is_string($envelopeUuid) || strcasecmp($envelopeUuid, $ids['uuid']) !== 0) {
            return ['found' => false, 'outcome' => 'reconciliation_identity_mismatch', 'raw' => $raw];
        }

        $xml = $ids['xml_base64'];
        $decoded = is_string($xml) ? base64_decode($xml, true) : false;
        $xmlIdentity = $decoded ? app(FelCertifiedXmlParser::class)->parseIdentity($decoded) : [];

        return [
            'found' => true,
            'outcome' => 'document_candidate',
            'authNumber' => $ids['uuid'],
            'serial' => $ids['number'],
            'batch' => $ids['series'],
            'issuedTimeStamp' => self::fiscalTimestamp($row['FECHA_DE_EMISION'] ?? null)?->toIso8601String()
                ?? $ids['issued_at']?->toIso8601String(),
            'certificationTimeStamp' => $ids['certification_date']?->toIso8601String()
                ?? self::fiscalTimestamp($xmlIdentity['certification_date'] ?? null)?->toIso8601String(),
            'totalAmount' => $row['TOTAL'] ?? $row['totalAmount'] ?? $row['TotalAmount'] ?? $row['GrandTotal'] ?? null,
            'receiverTaxID' => $row['NIT_COMPRADOR'] ?? $row['receiverTaxID'] ?? $row['ReceiverTaxID'] ?? $row['NITReceptor'] ?? null,
            'receiverName' => $row['NOMBRE_COMPRADOR'] ?? $row['receiverName'] ?? $row['ReceiverName'] ?? $row['NombreReceptor'] ?? null,
            'issuerTaxID' => $row['NIT_EMISOR'] ?? null,
            'documentType' => $row['TIPO_DTE'] ?? null,
            'currency' => $row['MONEDA'] ?? null,
            'reference' => $actualReference,
            'status' => $row['ESTATUS'] ?? null,
            'satAcknowledgement' => $row['ACUSE_RECIBO_SAT_DTE'] ?? $row['ACUSE_RECEPCION_ESTADO'] ?? null,
            'cancellationAcknowledgement' => $row['ACUSE_RECIBO_ANULACION'] ?? null,
            'xml' => $xml,
            'raw' => $raw,
        ];
    }

    public static function fiscalTimestamp(mixed $value): ?Carbon
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        $timezone = 'America/Guatemala';
        $format = match (true) {
            preg_match('/^\d{2}\/\d{2}\/\d{4} \d{1,2}:\d{2}:\d{2} (?:AM|PM)$/D', $value) === 1 => '!m/d/Y g:i:s A',
            preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D', $value) === 1 => '!Y-m-d\TH:i:s',
            preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value) === 1 => '!Y-m-d\TH:i:sP',
            default => null,
        };
        if ($format === null) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat($format, $value, $timezone);
            $errors = Carbon::getLastErrors();

            return $date && ! ($errors['warning_count'] ?? 0) && ! ($errors['error_count'] ?? 0) ? $date->utc() : null;
        } catch (\Exception) {
            return null;
        }
    }

    public static function sameReference(mixed $actual, string $expected): bool
    {
        if (! is_string($actual) || trim($actual) === '') {
            return false;
        }
        $actual = trim($actual);
        $expected = trim($expected);

        return hash_equals($expected, $actual)
            || (Str::isUuid($expected) && Str::isUuid($actual) && strcasecmp($expected, $actual) === 0);
    }

    public static function verifiesFrozenDocument(array $result, array $original, string $reference): bool
    {
        return self::recoveredDocumentOutcome($result, $original, $reference) === 'verified_document';
    }

    public static function withoutFiscalXml(array $response): array
    {
        foreach ($response as $key => $value) {
            $field = strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $key));
            if ($field === 'responsedata1' || (is_string($value) && in_array($field, ['dte', 'xml', 'xmlbase64'], true))) {
                unset($response[$key]);
            } elseif (is_array($value)) {
                $response[$key] = self::withoutFiscalXml($value);
            }
        }

        return $response;
    }

    public static function recoveredDocumentOutcome(array $result, array $original, string $reference): string
    {
        if (! is_string($result['authNumber'] ?? null) || ! Str::isUuid($result['authNumber'])) {
            return 'invalid_document';
        }
        if (filled($result['reference'] ?? null) && ! self::sameReference($result['reference'], $reference)) {
            return 'reconciliation_identity_mismatch';
        }

        $status = strtoupper(trim((string) ($result['status'] ?? '')));
        if (filled($result['cancellationAcknowledgement'] ?? null) || in_array($status, ['ANULADO', 'CANCELADO'], true)) {
            return 'document_cancelled';
        }
        if ($status !== '' && ! in_array($status, ['VIGENTE', 'ACTIVO', 'CERTIFICADO'], true)) {
            return 'document_status_unverified';
        }
        $acknowledgedWithoutCancellation = ($result['cancellationAcknowledgement'] ?? null) === ''
            && filled($result['satAcknowledgement'] ?? null);
        $incomplete = ! filled($result['reference'] ?? null) || ($status === '' && ! $acknowledgedWithoutCancellation);

        $xml = $result['xml'] ?? null;
        $identity = [];
        if (filled($xml)) {
            $decoded = is_string($xml) ? base64_decode($xml, true) : false;
            $identity = $decoded ? app(FelCertifiedXmlParser::class)->parseIdentity($decoded) : [];
            if ($identity === []) {
                return 'invalid_document';
            }
            if (strcasecmp((string) ($identity['xml_authorization'] ?? ''), $result['authNumber']) !== 0) {
                return 'reconciliation_identity_mismatch';
            }
        }

        $fiscalFields = [
            ['Seller.TaxID', 'issuerTaxID', 'nit', 'nit'],
            ['Buyer.TaxID', 'receiverTaxID', 'receiver', 'nit'],
            ['Header.DocType', 'documentType', 'document_type', 'code'],
            ['Header.Currency', 'currency', 'currency', 'code'],
            ['Header.IssuedDateTime', 'issuedTimeStamp', 'issued_at', 'timestamp'],
            ['Totals.GrandTotal.InvoiceTotal', 'totalAmount', 'total', 'decimal'],
        ];

        foreach ($fiscalFields as [$path, $field, $xmlField, $type]) {
            $frozen = data_get($original, $path);
            // NUC uses JSON numbers. Compare the frozen decimal representation, never floats.
            if ($type === 'decimal' && is_float($frozen) && is_finite($frozen)) {
                $frozen = json_encode($frozen);
            }
            $expected = self::comparable($frozen, $type);
            $external = $result[$field] ?? null;
            $fromXml = $identity[$xmlField] ?? null;
            if ($expected === null || (! filled($external) && ! filled($fromXml))) {
                $incomplete = true;
                continue;
            }
            if ($type === 'decimal' && filled($fromXml)) {
                if (! FelFiscalTotal::matchesCertified($expected, $fromXml)
                    || (filled($external) && ! FelFiscalTotal::exact($expected, $external) && ! FelFiscalTotal::exact($fromXml, $external))) {
                    return 'reconciliation_identity_mismatch';
                }

                continue;
            }
            foreach ([$external, $fromXml] as $evidence) {
                if (filled($evidence) && self::comparable($evidence, $type) !== $expected) {
                    return 'reconciliation_identity_mismatch';
                }
            }
        }

        return $incomplete ? 'incomplete_document' : 'verified_document';
    }

    private static function comparable(mixed $value, string $type): ?string
    {
        if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
            return null;
        }
        $value = trim((string) $value);

        return match ($type) {
            'nit' => DigifactNit::normalizeIssuerTaxId($value),
            'timestamp' => self::fiscalTimestamp($value)?->toIso8601String(),
            'decimal' => preg_match('/^\d+(?:\.\d+)?$/D', $value)
                ? (str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value)
                : null,
            default => strtoupper($value),
        };
    }
}
