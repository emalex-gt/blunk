<?php

namespace App\Services\Fel;

use App\Models\ElectronicDocument;
use App\Models\FiscalDocumentIntent;
use App\Models\Sale;
use App\Models\TenantFelSetting;
use App\Services\Fel\Providers\Digifact\DigifactNit;
use App\Support\FelPhraseRenderer;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

final class FelPrintIdentity
{
    public static function context(?TenantFelSetting $settings): array
    {
        return array_filter([
            'certifier_nit' => $settings?->certifier_tax_id,
            'certifier_name' => $settings?->provider === 'digifact' ? 'DIGIFACT SERVICIOS, SOCIEDAD ANONIMA' : null,
        ], fn ($value) => filled($value));
    }

    public static function forIntent(FiscalDocumentIntent $intent, array $identifiers, ?ElectronicDocument $document = null): array
    {
        $authorization = (string) ($document?->uuid ?: ($identifiers['uuid'] ?? ''));
        $context = $intent->fiscal_identity_context ?? [];
        $snapshot = $context['snapshot'] ?? null;
        if ($snapshot && strcasecmp((string) ($snapshot['authorization'] ?? ''), $authorization) === 0) {
            return $snapshot;
        }

        return self::capture(
            $document?->request_payload ?? $intent->fiscal_payload ?? [],
            ($document?->metadata ?? []) + $context,
            $authorization,
            $document?->xml_base64 ?? $identifiers['xml_base64'] ?? null,
        );
    }

    public static function forDocument(?ElectronicDocument $document, string $authorization): array
    {
        if (filled($document?->uuid) && strcasecmp($document->uuid, $authorization) !== 0) {
            return ['xml_status' => 'conflict', 'conflicts' => ['authorization']];
        }
        $snapshot = $document?->fiscal_identity;
        if ($snapshot) {
            $identity = strcasecmp((string) ($snapshot['authorization'] ?? ''), $authorization) === 0
                ? $snapshot + ['xml_status' => 'unclassified']
                : ['xml_status' => 'conflict', 'conflicts' => ['authorization']];
            self::classifyHistoricalIssueDate($identity, $document->request_payload ?? []);
            $needsRetainedXml = in_array($identity['xml_status'], ['invalid', 'unclassified', 'unavailable'], true)
                || ($identity['xml_status'] === 'matched' && blank($identity['certification_date'] ?? null) && isset($identity['xml_sha256']));
            if ($needsRetainedXml && filled($document->xml_base64)) {
                $identity = self::reassessRetainedXml($document, $authorization, $identity);
                if ($identity['xml_status'] === 'conflict') {
                    return $identity;
                }
            }
        } else {
            $identity = self::capture($document?->request_payload ?? [], $document?->metadata ?? [], $authorization, $document?->xml_base64);
        }

        if ($document?->exists) {
            foreach ($document->fiscalIdentityEvidence()->select(['id', 'identity'])->orderBy('id')->cursor() as $record) {
                $supplement = $record->identity;
                self::classifyHistoricalIssueDate($supplement, $document->request_payload ?? []);
                if (strcasecmp((string) ($supplement['authorization'] ?? ''), $authorization) !== 0
                    || ($supplement['xml_status'] ?? null) !== 'matched' || ! self::usable($supplement)) {
                    continue;
                }
                $conflicts = self::verifiedConflicts($identity, $supplement);
                if ($conflicts !== []) {
                    $identity['supplement_conflicts'] = array_values(array_unique([...($identity['supplement_conflicts'] ?? []), ...$conflicts]));
                    continue;
                }
                $identity = self::completeFromSupplement($identity, $supplement);
            }
        }

        return $identity;
    }

    public static function forPrinting(Sale $sale, string $authorization): array
    {
        $document = $sale->electronicDocument;
        if ($document && ((int) $document->business_id !== (int) $sale->business_id
            || (int) $document->sale_id !== (int) $sale->id
            || (int) $sale->electronic_document_id !== (int) $document->id)) {
            return ['xml_status' => 'conflict', 'conflicts' => ['document_scope']];
        }

        $snapshot = $document?->fiscal_identity ?? [];
        if (($snapshot['xml_status'] ?? null) !== 'conflict' || ! in_array('total', $snapshot['conflicts'] ?? [], true)) {
            return self::forDocument($document, $authorization);
        }
        if ($snapshot['conflicts'] !== ['total'] || ! filled($authorization)
            || strcasecmp((string) $document->uuid, $authorization) !== 0
            || ! in_array($document->status, ['certified', 'cancelled'], true)) {
            return $snapshot;
        }

        $xml = $document->xml_base64;
        if (blank($xml)) {
            if (blank($document->internal_reference)
                || (filled($sale->fel_internal_reference) && $sale->fel_internal_reference !== $document->internal_reference)) {
                return $snapshot;
            }
            $intent = $sale->fiscalDocumentIntent()
                ->where('business_id', $document->business_id)
                ->where('provider', $document->provider)
                ->where('environment', $document->environment)
                ->where('internal_reference', $document->internal_reference)
                ->where('status', FiscalDocumentIntent::FINALIZED)
                ->first();
            $context = $intent?->fiscal_identity_context ?? [];
            $xml = $context['review_xml_base64'] ?? null;
            $intentSnapshot = $context['snapshot'] ?? [];
            if (! self::verifiedTotalConflict($intentSnapshot, $intent?->fiscal_payload ?? [], $context, $authorization, $xml)) {
                return $snapshot;
            }
        }

        $identity = self::verifiedTotalConflict($snapshot, $document->request_payload ?? [], $document->metadata ?? [], $authorization, $xml);
        if ($identity === null || ! FelFiscalTotal::exact($snapshot['total'] ?? null, $sale->total)) {
            return $snapshot;
        }
        foreach (['series', 'number'] as $field) {
            foreach ([$document->{$field}, $sale->{'fel_'.$field}] as $expected) {
                if (filled($expected) && self::fiscalText($expected) !== self::fiscalText($identity[$field] ?? null)) {
                    return $snapshot;
                }
            }
        }

        return $identity;
    }

    private static function verifiedTotalConflict(array $snapshot, array $payload, array $metadata, string $authorization, mixed $encodedXml): ?array
    {
        $xml = is_string($encodedXml) ? base64_decode($encodedXml, true) : false;
        if (! $xml || ($snapshot['xml_status'] ?? null) !== 'conflict' || ($snapshot['conflicts'] ?? []) !== ['total']
            || strcasecmp((string) ($snapshot['authorization'] ?? ''), $authorization) !== 0
            || ! is_string($snapshot['xml_sha256'] ?? null) || ! hash_equals($snapshot['xml_sha256'], hash('sha256', $xml))
            || ! FelFiscalTotal::exact($snapshot['total'] ?? null, data_get($payload, 'Totals.GrandTotal.InvoiceTotal'))) {
            return null;
        }

        $verified = self::capture($payload, $metadata, $authorization, $encodedXml);
        if ($verified['xml_status'] !== 'matched' || ! self::usable($verified) || self::verifiedConflicts($snapshot, $verified)) {
            return null;
        }
        foreach (['nit' => 'Seller.TaxID', 'receiver' => 'Buyer.TaxID', 'currency' => 'Header.Currency', 'document_type' => 'Header.DocType'] as $field => $path) {
            if (blank(data_get($payload, $path)) || blank($verified[$field] ?? null) || ($verified['sources'][$field] ?? null) !== 'certified_xml') {
                return null;
            }
        }

        return $verified;
    }

    private static function reassessRetainedXml(ElectronicDocument $document, string $authorization, array $identity): array
    {
        $payload = $document->request_payload ?? [];
        foreach (['Seller.TaxID', 'Buyer.TaxID', 'Header.DocType', 'Totals.GrandTotal.InvoiceTotal'] as $field) {
            if (blank(data_get($payload, $field))) {
                return $identity;
            }
        }

        $retained = self::capture($payload, $document->metadata ?? [], $authorization, $document->xml_base64);
        $conflicts = $retained['conflicts'];
        if (isset($identity['xml_sha256']) && ! hash_equals($identity['xml_sha256'], $retained['xml_sha256'])) {
            $conflicts[] = 'xml_sha256';
        }
        foreach (['series', 'number'] as $field) {
            if (! self::matches($document->{$field}, $retained[$field] ?? null, self::fiscalText(...))) {
                $conflicts[] = $field;
            }
        }
        $conflicts = array_unique([...$conflicts, ...self::verifiedConflicts($identity, $retained)]);
        if ($conflicts) {
            return array_replace($identity, ['xml_status' => 'conflict', 'conflicts' => array_values($conflicts)]);
        }

        return $retained['xml_status'] === 'matched' && self::usable($retained)
            ? self::completeFromSupplement($identity, $retained)
            : $identity;
    }

    public static function capture(array $payload, array $metadata, string $authorization, ?string $encodedXml = null): array
    {
        $identity = ['authorization' => $authorization, 'sources' => [], 'field_states' => [], 'xml_status' => 'unavailable', 'conflicts' => []];
        $set = function (array $fields, string $source) use (&$identity): void {
            foreach ($fields as $key => $value) {
                if ($key === 'phrases') {
                    $value = is_array($value) ? array_values(array_filter($value, 'is_string')) : null;
                }
                if (filled($value) && (is_string($value) || is_numeric($value) || ($key === 'phrases' && is_array($value)))) {
                    $identity['field_states'][$key] = 'provided';
                    $identity[$key] = $value;
                    $identity['sources'][$key] = $source;
                } elseif ($value !== null && ($source === 'certified_xml' || ! isset($identity[$key]))) {
                    $identity['field_states'][$key] = 'empty';
                    if ($source === 'certified_xml') {
                        $identity[$key] = $value;
                        $identity['sources'][$key] = $source;
                    }
                }
            }
        };
        $set([
            'code' => data_get($metadata, 'fel_establishment.code'), 'trade_name' => data_get($metadata, 'fel_establishment.name'),
            'address' => data_get($metadata, 'fel_establishment.address'), 'postal_code' => data_get($metadata, 'fel_establishment.postal_code'),
            'municipality' => data_get($metadata, 'fel_establishment.municipality'), 'department' => data_get($metadata, 'fel_establishment.department'),
            'country' => data_get($metadata, 'fel_establishment.country'), 'phrases' => $metadata['fel_visible_phrases'] ?? null,
            'certifier_name' => $metadata['certifier_name'] ?? null, 'certifier_nit' => $metadata['certifier_nit'] ?? null,
        ], 'frozen_metadata');
        $set([
            'nit' => data_get($payload, 'Seller.TaxID'), 'issuer_name' => data_get($payload, 'Seller.Name'),
            'trade_name' => data_get($payload, 'Seller.BranchInfo.Name'), 'code' => data_get($payload, 'Seller.BranchInfo.Code'),
            'address' => data_get($payload, 'Seller.BranchInfo.AddressInfo.Address'), 'postal_code' => data_get($payload, 'Seller.BranchInfo.AddressInfo.City'),
            'municipality' => data_get($payload, 'Seller.BranchInfo.AddressInfo.District'), 'department' => data_get($payload, 'Seller.BranchInfo.AddressInfo.State'),
            'country' => data_get($payload, 'Seller.BranchInfo.AddressInfo.Country'), 'receiver' => data_get($payload, 'Buyer.TaxID'),
            'total' => data_get($payload, 'Totals.GrandTotal.InvoiceTotal'), 'document_type' => data_get($payload, 'Header.DocType'),
            'currency' => data_get($payload, 'Header.Currency'),
            'phrases' => is_array($phrases = data_get($payload, 'Seller.AdditionlInfo')) ? self::payloadPhrases($phrases) : null,
        ], 'request_payload');
        foreach (['nit', 'receiver', 'issuer_name', 'trade_name', 'code', 'address', 'postal_code',
            'municipality', 'department', 'country', 'total', 'document_type', 'phrases', 'certifier_name', 'certifier_nit'] as $field) {
            $identity['field_states'][$field] ??= 'missing';
        }
        $payloadDate = data_get($payload, 'Header.IssuedDateTime');
        self::captureIssueDate($identity, $payloadDate);
        if ($encodedXml === null) {
            return $identity;
        }
        $xml = base64_decode($encodedXml, true);
        $data = $xml ? app(FelCertifiedXmlParser::class)->parseIdentity($xml) : [];
        $identity['xml_sha256'] = hash('sha256', $xml ?: $encodedXml);
        $identity['xml_status'] = 'invalid';
        if ($data === []) {
            return $identity;
        }
        $dateEvidence = ['sources' => [], 'field_states' => []];
        self::captureIssueDate($dateEvidence, $payloadDate, $data['issued_at']);
        $checks = [
            'authorization' => ! filled($data['xml_authorization']) || strcasecmp($data['xml_authorization'], $authorization) === 0,
            'nit' => self::matches($identity['nit'] ?? null, $data['nit'], self::nit(...)),
            'receiver' => self::matches($identity['receiver'] ?? null, $data['receiver'], self::nit(...)),
            'document_type' => self::matches($identity['document_type'] ?? null, $data['document_type'], strtoupper(...)),
            'currency' => self::matches($identity['currency'] ?? null, $data['currency'], strtoupper(...)),
            'total' => ! isset($identity['total']) || ! filled($data['total']) || FelFiscalTotal::matchesCertified($identity['total'], $data['total']),
            'issued_at' => $dateEvidence['issue_date_status'] !== 'conflict',
        ];
        $identity['issue_date_sources'] = $dateEvidence['issue_date_sources'];
        $identity['issue_date_status'] = $dateEvidence['issue_date_status'];
        $identity['conflicts'] = array_keys(array_filter($checks, fn ($matches) => ! $matches));
        if ($identity['conflicts'] !== []) {
            $identity['xml_status'] = 'conflict';
        } elseif ($identity['issue_date_status'] !== 'invalid' && filled($authorization) && filled($data['xml_authorization']) && filled($data['nit'])
            && filled($data['receiver']) && filled($data['document_type']) && filled($data['total'])
            && FelFiscalTotal::cents($data['total']) !== null) {
            $identity['xml_status'] = 'matched';
            $identity['field_states']['issued_at'] = $dateEvidence['field_states']['issued_at'];
            if (isset($dateEvidence['issued_at'])) {
                $identity['issued_at'] = $dateEvidence['issued_at'];
                $identity['sources']['issued_at'] = $dateEvidence['sources']['issued_at'];
            }
            unset($data['xml_authorization'], $data['issued_at']);
            if (! self::parseIssueDate($data['certification_date'])) {
                unset($data['certification_date']);
            }
            if ($data['phrases'] !== null) {
                $data['phrases'] = self::renderPhrases($data['phrases']);
            }
            $set($data, 'certified_xml');
        }

        return $identity;
    }

    public static function parseIssueDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?$/D', trim($value), $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), 'America/Guatemala');
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private static function captureIssueDate(array &$identity, mixed $payload, mixed $xml = null): void
    {
        $payloadDate = self::parseIssueDate($payload);
        $xmlDate = self::parseIssueDate($xml);
        $identity['issue_date_sources'] = [
            'request_payload' => $payloadDate ? 'valid' : ($payload === null ? 'missing' : 'invalid'),
            'certified_xml' => $xmlDate ? 'valid' : ($xml === null ? 'missing' : 'invalid'),
        ];
        $identity['issue_date_status'] = match (true) {
            $payloadDate && $xmlDate && ! $payloadDate->equalTo($xmlDate) => 'conflict',
            $identity['issue_date_sources']['certified_xml'] === 'invalid' => 'invalid',
            $payloadDate !== null || $xmlDate !== null => 'valid',
            $identity['issue_date_sources']['request_payload'] === 'invalid' => 'invalid',
            default => 'missing',
        };
        unset($identity['issued_at'], $identity['sources']['issued_at']);
        $identity['field_states']['issued_at'] = $identity['issue_date_status'];
        if ($identity['issue_date_status'] === 'valid') {
            $identity['issued_at'] = $xmlDate ? $xml : $payload;
            $identity['sources']['issued_at'] = $xmlDate ? 'certified_xml' : 'request_payload';
            $identity['field_states']['issued_at'] = 'provided';
        }
    }

    private static function classifyHistoricalIssueDate(array &$identity, array $payload): void
    {
        if (! isset($identity['authorization']) || isset($identity['issue_date_status'])) {
            return;
        }
        self::captureIssueDate($identity, data_get($payload, 'Header.IssuedDateTime'),
            ($identity['sources']['issued_at'] ?? null) === 'certified_xml' ? ($identity['issued_at'] ?? null) : null);
        if ($identity['issue_date_status'] === 'conflict') {
            $identity['xml_status'] = 'conflict';
            $identity['conflicts'] = array_values(array_unique([...($identity['conflicts'] ?? []), 'issued_at']));
        }
    }

    public static function verifiedConflicts(array $identity, array $supplement): array
    {
        $conflicts = [];
        if (in_array('issued_at', $identity['conflicts'] ?? [], true)
            && ($supplement['sources']['issued_at'] ?? null) !== 'certified_xml') {
            $conflicts[] = 'issued_at';
        }
        foreach ($supplement['sources'] ?? [] as $field => $source) {
            if ($source !== 'certified_xml' || ($identity['sources'][$field] ?? null) !== 'certified_xml') {
                continue;
            }
            $original = $identity[$field] ?? null;
            $new = $supplement[$field] ?? null;
            $same = match ($field) {
                'nit', 'receiver', 'certifier_nit' => self::nit($original) === self::nit($new),
                'total' => FelFiscalTotal::exact($original, $new),
                'issued_at', 'certification_date' => ($date = self::parseIssueDate($original)) && ($other = self::parseIssueDate($new)) && $date->equalTo($other),
                'phrases' => self::phraseSet($original) === self::phraseSet($new),
                default => self::fiscalText($original) === self::fiscalText($new),
            };
            if (! $same) {
                $conflicts[] = $field;
            }
        }

        return $conflicts;
    }

    private static function completeFromSupplement(array $identity, array $supplement): array
    {
        if (($identity['xml_status'] ?? null) !== 'matched') {
            foreach ($identity['sources'] ?? [] as $field => $source) {
                if ($source === 'certified_xml') {
                    $supplement[$field] = $identity[$field];
                    $supplement['sources'][$field] = $source;
                    $supplement['field_states'][$field] = $identity['field_states'][$field] ?? 'provided';
                }
            }

            return $supplement;
        }
        foreach ($supplement['sources'] ?? [] as $field => $source) {
            if ($source === 'certified_xml' && ($identity['sources'][$field] ?? null) !== 'certified_xml') {
                $identity[$field] = $supplement[$field];
                $identity['sources'][$field] = $source;
                $identity['field_states'][$field] = $supplement['field_states'][$field];
                if ($field === 'issued_at') {
                    $identity['issue_date_status'] = 'valid';
                    $identity['issue_date_sources']['certified_xml'] = 'valid';
                }
            }
        }

        return $identity;
    }

    private static function fiscalText(mixed $value): string
    {
        $text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text) ?: $text) : $text;

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 'UTF-8');
    }

    private static function phraseSet(mixed $value): array
    {
        $phrases = array_map(self::fiscalText(...), (array) $value);
        sort($phrases, SORT_STRING);

        return $phrases;
    }

    public static function headings(array $identity, array $payload): array
    {
        $tradeName = filled($identity['trade_name'] ?? null) ? $identity['trade_name'] : null;
        $issuerName = filled($identity['issuer_name'] ?? null) ? $identity['issuer_name'] : null;
        if (self::nit($identity['nit'] ?? '') === '116806982'
            && self::nit(data_get($payload, 'Seller.TaxID', '')) === '116806982'
            && data_get($payload, 'Seller.Name') === 'Ferrymas') {
            return ['FERRYMAS', $tradeName];
        }

        return [$tradeName ?? $issuerName ?? 'Identidad fiscal no disponible', $tradeName !== null ? $issuerName : null];
    }

    public static function usable(array $identity): bool
    {
        return in_array($identity['xml_status'] ?? null, ['unavailable', 'matched'], true)
            && ! in_array($identity['issue_date_status'] ?? null, ['conflict', 'invalid'], true)
            && preg_match('/^[0-9]+K?$/D', self::nit($identity['nit'] ?? ''))
            && DigifactNit::clean((string) ($identity['receiver'] ?? '')) !== '';
    }

    public static function hasAdditionalCertifiedTotalPrecision(array $identity): bool
    {
        return ($identity['sources']['total'] ?? null) === 'certified_xml'
            && ! FelFiscalTotal::exact($identity['total'], FelFiscalTotal::cents($identity['total']));
    }

    private static function matches(mixed $expected, mixed $received, callable $normalize): bool
    {
        return blank($expected) || blank($received) || $normalize($expected) === $normalize($received);
    }

    private static function nit(mixed $value): string
    {
        return ltrim(DigifactNit::clean((string) $value), '0');
    }

    private static function payloadPhrases(array $entries): array
    {
        $phrases = [];
        $scenarioIndex = [];
        foreach (array_filter($entries, 'is_array') as $entry) {
            $data = is_scalar($entry['Data'] ?? null) ? (string) $entry['Data'] : '';
            $value = $entry['Value'] ?? null;
            if (! is_scalar($value)) {
                continue;
            }
            switch ($entry['Name'] ?? '') {
                case 'TipoFrase': $phrases[$data][] = ['phrase_type' => $value]; break;
                case 'Escenario':
                    $index = $scenarioIndex[$data] ?? 0;
                    $phrases[$data][$index]['scenario_code'] = $value;
                    $scenarioIndex[$data] = $index + 1;
                    break;
                case 'NumeroResolucion': $phrases[$data][max(0, ($scenarioIndex[$data] ?? 1) - 1)]['resolution_number'] = $value; break;
                case 'FechaResolucion': $phrases[$data][max(0, ($scenarioIndex[$data] ?? 1) - 1)]['resolution_date'] = $value; break;
            }
        }

        return self::renderPhrases(array_merge(...array_values($phrases)));
    }

    private static function renderPhrases(array $phrases): array
    {
        try {
            return FelPhraseRenderer::visiblePhrases($phrases);
        } catch (\Exception) {
            return [];
        }
    }
}
