<?php

namespace App\Services\Fel;

use App\Models\ElectronicDocument;
use App\Models\FelFiscalIdentityEvidence;
use App\Models\User;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNucJsonBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class FelFiscalIdentityReconciler
{
    public function __construct(private DigifactInvoiceService $invoice) {}

    public function reconcileFromProvider(int $businessId, int $documentId, User $actor): FelFiscalIdentityEvidence
    {
        abort_unless(User::query()->whereKey($actor->id)->where('is_active', true)->where('is_super_admin', true)->exists(), 403);
        $document = $this->scopedDocument($businessId, $documentId);
        $settings = $document->business?->tenantFelSetting;
        if (! $document->sale || (int) $document->sale->business_id !== $businessId
            || (int) $document->sale->electronic_document_id !== $documentId
            || ! in_array($document->status, ['certified', 'cancelled'], true)
            || ! filled($document->uuid) || $document->provider !== 'digifact'
            || $settings?->provider !== $document->provider || $settings?->environment !== $document->environment) {
            throw new FelException('El alcance o ambiente del DTE requiere revisión.');
        }
        $issuer = data_get($document->request_payload, 'Seller.TaxID') ?? data_get($document->fiscal_identity, 'nit');
        if (filled($issuer)) {
            DigifactNucJsonBuilder::assertCancellationIssuer((string) $issuer, $settings->issuer_tax_id);
        }

        $result = $this->invoice->getDocumentContent($document->sale->setRelation('electronicDocument', $document), 'XML');
        $xml = $result['content'];

        return DB::transaction(function () use ($businessId, $documentId, $actor, $document, $xml) {
            $locked = $this->scopedDocument($businessId, $documentId, lock: true);
            if ($locked->uuid !== $document->uuid || $locked->sale_id !== $document->sale_id
                || $locked->provider !== $document->provider || $locked->environment !== $document->environment
                || ! in_array($locked->status, ['certified', 'cancelled'], true)
                || (int) $locked->sale?->electronic_document_id !== $documentId
                || (int) $locked->sale?->business_id !== $businessId) {
                throw new FelException('La referencia del DTE cambió durante la consulta.');
            }
            $previous = FelPrintIdentity::forDocument($locked, (string) $locked->uuid);
            $encodedXml = base64_encode($xml);
            $digest = hash('sha256', $xml);
            $identity = FelPrintIdentity::capture($locked->request_payload ?? [], $locked->metadata ?? [], (string) $locked->uuid, $encodedXml);
            $conflicts = array_values(array_unique([...$identity['conflicts'], ...FelPrintIdentity::verifiedConflicts($previous, $identity)]));
            if ($conflicts !== []) {
                Log::warning('FEL identity evidence conflicts with historical evidence', [
                    'business_id' => $businessId, 'electronic_document_id' => $documentId,
                    'actor_id' => $actor->id, 'xml_sha256' => $digest, 'fields' => $conflicts,
                ]);
                throw new FelException('El XML recuperado contradice evidencia fiscal histórica. Requiere revisión.');
            }
            if ($identity['xml_status'] !== 'matched' || ! FelPrintIdentity::usable($identity)) {
                throw new FelException('El XML recuperado no acredita la identidad del DTE.');
            }
            $settings = $locked->business?->tenantFelSetting;
            if ($settings?->provider !== $locked->provider || $settings?->environment !== $locked->environment
                || ! User::query()->whereKey($actor->id)->where('is_active', true)->where('is_super_admin', true)->exists()) {
                throw new FelException('El ambiente fiscal cambió durante la consulta.');
            }
            DigifactNucJsonBuilder::assertCancellationIssuer((string) $identity['nit'], $settings?->issuer_tax_id);

            return $locked->fiscalIdentityEvidence()->firstOrCreate(['xml_sha256' => $digest], [
                'source' => 'digifact_get_document', 'recorded_by' => $actor->id, 'xml_base64' => $encodedXml,
                'identity' => $identity, 'recorded_at' => now(),
            ]);
        });
    }

    private function scopedDocument(int $businessId, int $documentId, bool $lock = false): ElectronicDocument
    {
        return ElectronicDocument::query()->where('business_id', $businessId)->with(['business.tenantFelSetting', 'sale'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($documentId);
    }
}
