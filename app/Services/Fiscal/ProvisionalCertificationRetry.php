<?php

namespace App\Services\Fiscal;

use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\FiscalDocumentIntent;
use App\Services\Fel\FelException;
use App\Services\Fel\FelFiscalTotal;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNit;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class ProvisionalCertificationRetry
{
    public function __construct(private readonly DigifactInvoiceService $invoice) {}

    public function options(FiscalDocumentIntent $intent): ?array
    {
        if (! $intent->provisional_accepted_at || $intent->status !== FiscalDocumentIntent::UNKNOWN) {
            return null;
        }

        $issued = $this->issuedAt($intent);
        $reason = null;
        try {
            $this->assertEligible($intent);
        } catch (FelException $exception) {
            $reason = $exception->getMessage();
        }

        return [
            'issued_at' => $issued?->toIso8601String(),
            'expires_at' => $issued?->copy()->addHours(120)->toIso8601String(),
            'age_seconds' => $issued ? (int) $issued->diffInSeconds(now(), false) : null,
            'reason' => $reason,
            'token' => $reason === null ? $this->token($intent) : null,
        ];
    }

    public function token(FiscalDocumentIntent $intent): string
    {
        // A form can authorize only the next attempt, even after a lost response.
        return hash('sha256', implode(':', [
            $intent->id, $intent->business_id, $intent->finalized_sale_id, $intent->internal_reference,
            count($intent->last_reconciliation_result['manual_retries'] ?? []),
        ]));
    }

    private function issuedAt(FiscalDocumentIntent $intent): ?Carbon
    {
        $date = data_get($intent->fiscal_payload, 'Header.IssuedDateTime');

        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))?$/D', $date)
            ? DigifactReconciliationService::fiscalTimestamp($date) : null;
    }

    public function assertWindow(FiscalDocumentIntent $intent): void
    {
        $issued = $this->issuedAt($intent);
        $now = now();
        if (! $issued || $issued->gt($now)) {
            throw new FelException('La emisión fiscal original falta, es inválida o está en el futuro.');
        }
        if ($issued->addHours(120)->lte($now)) {
            throw new FelException('Venció el plazo de 120 horas. Puedes consultar el DTE original.');
        }
    }

    public function assertEligible(FiscalDocumentIntent $intent): void
    {
        $this->assertWindow($intent);
        $sale = $intent->finalizedSale;
        $business = $intent->business;
        $branch = $intent->branch;
        $settings = $business?->tenantFelSetting;
        $payload = $intent->fiscal_payload ?? [];
        $dispatch = $intent->certification_dispatch ?? [];
        $result = $intent->last_reconciliation_result ?? [];
        $reference = $intent->internal_reference;
        if ($intent->status !== FiscalDocumentIntent::UNKNOWN || $intent->operation_type !== 'sale'
            || $intent->document_type !== 'invoice' || ! $intent->provisional_accepted_at || ! $intent->provisional_accepted_by
            || ! $intent->certification_dispatched_at || $intent->certification_send_ready
            || $intent->certified_at || $intent->finalized_at || ! $sale || $sale->status !== 'completed'
            || $sale->document_type !== 'invoice' || $sale->certification_status !== 'unknown'
            || $sale->cancelled_at || $sale->electronic_document_id || $sale->fel_uuid || $sale->fel_certified_at
            || $sale->fel_internal_reference !== $reference || $sale->fel_series || $sale->fel_number
            || (int) $sale->business_id !== (int) $intent->business_id || (int) $sale->branch_id !== (int) $intent->branch_id
            || ! $branch?->is_active || (int) $branch->business_id !== (int) $intent->business_id
            || ! $business?->is_active || $business->country !== 'GT' || $intent->country !== 'GT'
            || ! module_enabled('fel_gt', (int) $intent->business_id)) {
            throw new FelException('La intención y la venta provisional deben estar vigentes y pertenecer al mismo negocio y sucursal.');
        }
        if ($intent->provider !== 'digifact' || ! in_array($intent->environment, ['test', 'production'], true)
            || ! $settings?->isConfigured() || $settings->provider !== $intent->provider || $settings->environment !== $intent->environment
            || ($dispatch['provider'] ?? null) !== $intent->provider || ($dispatch['environment'] ?? null) !== $intent->environment
            || ! is_string(data_get($payload, 'Seller.TaxID')) || blank($dispatch['issuer'] ?? null)
            || ($dispatch['issuer'] ?? null) !== DigifactNit::clean(data_get($payload, 'Seller.TaxID'))
            || DigifactNit::normalizeIssuerTaxId($dispatch['issuer']) !== DigifactNit::normalizeIssuerTaxId($settings->issuer_tax_id)) {
            throw new FelException('El emisor, proveedor o ambiente no coincide con el envío original.');
        }
        if (! Str::isUuid($reference) || ($dispatch['reference'] ?? null) !== $reference
            || ($dispatch['issued_date'] ?? null) !== data_get($payload, 'Header.IssuedDateTime')
            || ! is_string($dispatch['payload_sha256'] ?? null)
            || ! hash_equals($dispatch['payload_sha256'], hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)))
            || data_get($payload, 'CountryCode') !== 'GT' || data_get($payload, 'Header.DocType') !== 'FACT'
            || data_get($payload, 'Header.Currency') !== 'GTQ' || $business->currency !== 'GTQ'
            || ! FelFiscalTotal::exact(data_get($payload, 'Totals.GrandTotal.InvoiceTotal'), $sale->total)
            || ! FelFiscalTotal::exact(data_get($intent->operation_payload, 'sale.total'), $sale->total)
            || (int) data_get($intent->operation_payload, 'sale.business_id') !== (int) $intent->business_id
            || (int) data_get($intent->operation_payload, 'sale.branch_id') !== (int) $intent->branch_id
            || ! is_string(data_get($payload, 'Buyer.TaxID')) || blank(data_get($payload, 'Buyer.TaxID'))
            || DigifactNit::cleanReceiverNit(data_get($payload, 'Buyer.TaxID')) !== DigifactNit::cleanReceiverNit($sale->customer_doc_number)) {
            throw new FelException('El payload, la huella o la identidad de la venta no coincide con el envío original.');
        }
        try {
            $this->invoice->validateInvoicePayload($payload, $settings);
        } catch (\TypeError|FelException) {
            throw new FelException('El payload fiscal original está incompleto o no es válido.');
        }
        $adenda = data_get($payload, 'AdditionalDocumentInfo.AdditionalInfo.0');
        $fields = collect($adenda['AditionalInfo'] ?? [])->pluck('Value', 'Name');
        if (($adenda['Type'] ?? null) !== 'ADENDA' || ($adenda['Code'] ?? null) !== $reference
            || $fields->get('NoReferencia') !== 'BLUNK-INTENT-'.$reference
            || $fields->get('VALIDAR_REFERENCIA_INTERNA') !== 'VALIDAR') {
            throw new FelException('La adenda original no acredita la protección de la referencia interna.');
        }
        $lastAttempt = last($result['manual_retries'] ?? []);
        if (isset($result['administrative_resolution']) || isset($result['identity_conflict'])
            || isset($intent->fiscal_identity_context['snapshot']) || isset($intent->fiscal_identity_context['review_xml_base64'])
            || in_array($result['outcome'] ?? null, ['found', 'multiple_matches', 'invalid_document', 'authorization_mismatch',
                'reconciliation_identity_mismatch', 'reconciliation_authorization_mismatch', 'reconciliation_authorization_already_linked'], true)
            || in_array($lastAttempt['status'] ?? null, ['rejected', 'conflict', 'certified'], true)
            || filled(data_get($result, 'response.authNumber')) || filled(data_get($result, 'primary.authNumber'))
            || filled($lastAttempt['xml_base64'] ?? null)
            || ElectronicDocument::query()->where(fn ($query) => $query->where('sale_id', $sale->id)
                ->orWhere(fn ($same) => $same->where('business_id', $intent->business_id)->where('internal_reference', $reference)))->exists()
            || FelCancellationRequest::query()->where('sale_id', $sale->id)->exists()) {
            throw new FelException('Existe evidencia fiscal, una anulación o una contradicción que requiere revisión.');
        }
        foreach ([$intent->provider_response, $intent->certification_dispatch_response, $sale->fel_raw_response,
            data_get($result, 'response.raw'), data_get($result, 'primary.raw'), $lastAttempt['response'] ?? null] as $response) {
            if (is_array($response) && $response !== []) {
                $ids = $this->invoice->extractCertificationIdentifiers($response);
                if (filled($ids['uuid'] ?? null) || filled($ids['xml_base64'] ?? null)) {
                    throw new FelException('Hay una posible autorización fiscal. Consulta el documento original.');
                }
            }
        }
    }
}
