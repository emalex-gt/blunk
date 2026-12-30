<?php

namespace App\Services\Fiscal;

use App\Models\Business;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\ElectronicDocument;
use App\Models\FelCertificationAttempt;
use App\Models\FelIncident;
use App\Models\FiscalDocumentIntent;
use App\Models\PreSale;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RouteFelCorrectionPlan;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Credits\CreditReservationFiscalHoldService;
use App\Services\Credits\CreditReservationCommercialInvoice;
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Services\Credits\CreditReservationInvoicePlanService;
use App\Services\Fel\FelException;
use App\Services\Fel\FelPrintIdentity;
use App\Services\Fel\FelProviderRejectedException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNit;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\BusinessCounter;
use App\Support\CashRegister;
use App\Support\Credits;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\StockAvailability;
use App\Support\Inventory\StockPolicy;
use App\Support\OperationsLog;
use App\Support\PosFelTrace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Durable, provider-neutral fiscal intent orchestration.
 *
 * It stores a frozen operation before any provider call. A Sale is created only
 * by finalize(), after certification is known.
 */
class FiscalDocumentIntentService
{
    private static array $activeDispatchLocks = [];

    public function __construct(
        private readonly DigifactInvoiceService $invoiceService,
        private readonly DigifactReconciliationService $reconciliationService,
    ) {
    }

    public function createForDraftSale(Sale $sale, array $operationPayload, string $idempotencyKey, ?int $userId, ?string $traceId = null): FiscalDocumentIntent
    {
        try {
            return DB::transaction(function () use ($sale, $operationPayload, $idempotencyKey, $userId) {
                Credits::lockInventoryConfiguration(
                    (int) $sale->business_id,
                    creditMutation: CreditReservationFiscalHoldService::lineIds($operationPayload) !== [],
                );

                $sale->loadMissing(['business', 'branch', 'customer', 'items.product']);
                // POS already owns its idempotency claim and product locks. An
                // existing intent can be read without waiting on its finalizer.
                $existing = FiscalDocumentIntent::query()
                    ->where('business_id', $sale->business_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    return $existing;
                }

                $operationPayload = $this->prepareCreditReservationFiscalPlan($sale, $operationPayload);
                $internalReference = Str::uuid()->toString();
                $snapshot = $this->snapshotSale($sale, $operationPayload);
                $operationFingerprint = $this->operationFingerprint($snapshot);
                $duplicate = $this->pendingDuplicate($sale->business_id, $userId, $operationFingerprint);
                if ($duplicate) {
                    $this->throwPendingDuplicate($duplicate);
                }
                // This builder is local. Certification only starts after the POS transaction commits.
                try {
                    $fiscalPayload = $this->invoiceService->buildIntentPayload($sale, $internalReference);
                } catch (FelException $exception) {
                    throw ValidationException::withMessages([
                        'document_type' => $exception->getMessage() ?: 'No se pudo preparar la factura FEL.',
                    ]);
                }
                if (data_get($operationPayload, 'credit_reservation_invoice_plan.version') === CreditReservationCommercialInvoice::VERSION) {
                    $this->assertReservationFiscalPayload($sale, $sale->items, $fiscalPayload);
                }
                $cashSessionId = $operationPayload['cash_register_session_id'] ?? null;
                $creditCustomerId = ! empty($snapshot['sale']['is_credit_sale']) ? ($snapshot['sale']['customer_id'] ?? null) : null;
                $creditHold = $creditCustomerId ? (float) ($snapshot['sale']['total'] ?? 0) : 0;

                $intent = FiscalDocumentIntent::query()->create([
                    'business_id' => $sale->business_id,
                    'branch_id' => $sale->branch_id,
                    'cash_register_session_id' => $cashSessionId,
                    'credit_customer_id' => $creditCustomerId,
                    'credit_hold_amount' => $creditHold,
                    'created_by' => $userId,
                    'country' => $sale->business?->country ?: 'GT',
                    'provider' => 'digifact',
                    'environment' => (string) ($operationPayload['environment'] ?? 'test'),
                    'document_type' => $sale->document_type,
                    'operation_type' => 'sale',
                    'internal_reference' => $internalReference,
                    'idempotency_key' => $idempotencyKey,
                    'operation_fingerprint' => $operationFingerprint,
                    'status' => FiscalDocumentIntent::PENDING,
                    'certification_send_ready' => true,
                    'operation_payload' => $snapshot,
                    'fiscal_payload' => $fiscalPayload,
                    'fiscal_identity_context' => FelPrintIdentity::context($sale->business?->tenantFelSetting),
                    'next_reconciliation_at' => now()->addMinutes(5),
                ]);

                $this->reserveStock($intent);

                OperationsLog::event('fel.intent.created', $intent->business_id, [
                    'branch_id' => $intent->branch_id,
                    'user_id' => $intent->created_by,
                    'intent_id' => $intent->id,
                    'document_type' => $intent->document_type,
                    'operation_type' => $intent->operation_type,
                    'status' => $intent->status,
                    'provider' => $intent->provider,
                    'environment' => $intent->environment,
                ]);

                return $intent;
            });
        } catch (\Illuminate\Database\QueryException $exception) {
            $snapshot = $this->snapshotSale($sale, $operationPayload);
            $duplicate = $this->pendingDuplicate($sale->business_id, $userId, $this->operationFingerprint($snapshot));
            if ($duplicate) {
                $this->throwPendingDuplicate($duplicate);
            }

            throw $exception;
        }
    }

    /**
     * A route pre-sale invoice already owns its stock reservation.  Unlike a
     * POS draft, creating the fiscal intent must not create a second hold or
     * consume anything before the provider has certified the document.
     */
    public function createForRoutePreSaleInvoice(Sale $sale, array $operationPayload, string $idempotencyKey, ?int $userId): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($sale, $operationPayload, $idempotencyKey, $userId) {
            $sale->loadMissing(['business', 'branch', 'customer', 'items.product']);
            // The caller holds the pre-sale. Finalization takes the intent first.
            $existing = FiscalDocumentIntent::query()
                ->where('business_id', $sale->business_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return $existing;
            }

            $reference = Str::uuid()->toString();
            $snapshot = [
                ...$this->snapshotSale($sale, $operationPayload),
                'route_pre_sale' => $operationPayload['route_pre_sale'] ?? [],
            ];

            return FiscalDocumentIntent::query()->create([
                'business_id' => $sale->business_id,
                'branch_id' => $sale->branch_id,
                'cash_register_session_id' => $operationPayload['cash_register_session_id'] ?? null,
                'created_by' => $userId,
                'country' => $sale->business?->country ?: 'GT',
                'provider' => 'digifact',
                'environment' => (string) ($operationPayload['environment'] ?? 'test'),
                'document_type' => 'invoice',
                'operation_type' => 'route_pre_sale_invoice',
                'internal_reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'status' => FiscalDocumentIntent::PENDING,
                'certification_send_ready' => true,
                'operation_payload' => $snapshot,
                'fiscal_payload' => $this->invoiceService->buildIntentPayload($sale, $reference),
                'fiscal_identity_context' => FelPrintIdentity::context($sale->business?->tenantFelSetting),
                'next_reconciliation_at' => now()->addMinutes(5),
            ]);
        });
    }

    /**
     * Legacy route conversion may already have a legitimate commercial Sale.
     * This intent certifies that exact operation; finalization only attaches
     * FEL evidence and never replays stock, cash, payments or CxC.
     */
    public function createForExistingSale(Sale $sale, string $idempotencyKey, ?int $userId, string $operationType = 'certify_existing_sale', ?RouteFelCorrectionPlan $routePlan = null): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($sale, $idempotencyKey, $userId, $operationType, $routePlan) {
            $sale = Sale::query()->with(['business', 'branch', 'customer', 'items.product'])->lockForUpdate()->findOrFail($sale->id);
            if ($sale->commercialCorrection()->whereNotNull('financial_snapshot')->exists()
                && (! $routePlan || ! RouteFelCorrectionPlan::allowsReplacementIntent($sale, $routePlan))) {
                throw ValidationException::withMessages(['sale' => 'Una venta corregida con pagos históricos requiere el procedimiento fiscal específico.']);
            }
            // The sale already serializes intent creation for this operation.
            $existing = FiscalDocumentIntent::query()
                ->where('business_id', $sale->business_id)
                ->where('finalized_sale_id', $sale->id)
                ->where('document_type', 'invoice')->orderBy('id')->first();
            if ($existing) {
                return $existing;
            }

            if ($sale->electronicDocument()->exists() || $sale->fel_uuid || $sale->fel_internal_reference
                || FelCertificationAttempt::query()->where('sale_id', $sale->id)->whereNotNull('request_payload')->exists()) {
                throw ValidationException::withMessages(['sale' => 'La venta tiene evidencia fiscal previa. Revisa la referencia original para recuperar la certificación.']);
            }

            $reference = $sale->fel_internal_reference ?: Str::uuid()->toString();
            $payload = $this->invoiceService->buildIntentPayload($sale, $reference);

            return FiscalDocumentIntent::query()->create([
                'business_id' => $sale->business_id,
                'branch_id' => $sale->branch_id,
                'finalized_sale_id' => $sale->id,
                'created_by' => $userId,
                'country' => $sale->business?->country ?: 'GT',
                'provider' => 'digifact',
                'environment' => (string) ($sale->electronicDocument?->environment ?: $sale->business?->tenantFelSetting?->environment ?: 'test'),
                'document_type' => 'invoice',
                'operation_type' => $operationType,
                'internal_reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'status' => FiscalDocumentIntent::PENDING,
                'certification_send_ready' => true,
                'operation_payload' => ['existing_sale_id' => $sale->id],
                'fiscal_payload' => $payload,
                'fiscal_identity_context' => FelPrintIdentity::context($sale->business?->tenantFelSetting),
                'next_reconciliation_at' => now()->addMinutes(5),
            ]);
        });
    }

    public function certify(FiscalDocumentIntent $intent, bool $allowCommercialFinalization = false, ?string $traceId = null, ?int $posDeadlineNs = null): FiscalDocumentIntent
    {
        return $this->withProviderLock($intent, function () use ($intent, $allowCommercialFinalization, $traceId, $posDeadlineNs) {
            $claimed = $this->claimForCertification($intent);
            if (! $claimed) {
                return $intent->refresh();
            }
            $intent = $claimed;

            OperationsLog::event('fel.certification.started', $intent->business_id, [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'document_type' => $intent->document_type,
                'operation_type' => $intent->operation_type,
                'status' => $intent->status,
                'provider' => $intent->provider,
                'environment' => $intent->environment,
            ]);

            $certificationStarted = microtime(true);
            try {
                $this->assertProviderIdentity($intent);
                $certification = $this->invoiceService->certifyIntent($intent, $traceId, posDeadlineNs: $posDeadlineNs);
            } catch (FelException $exception) {
                return $this->recordCertificationFailure($intent, $exception);
            } catch (\Throwable $exception) {
                return $this->markUnknown($intent, 'certification_exception', $exception->getMessage(), fromDispatch: true);
            }

            PosFelTrace::record($intent->business_id, $traceId, 'intent_certification_completed', [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'environment' => $intent->environment,
                'duration_ms' => round((microtime(true) - $certificationStarted) * 1000, 2),
            ]);

            $persistenceStarted = microtime(true);
            $intent = $this->persistCertification($intent, [
                'status' => FiscalDocumentIntent::CERTIFIED,
                'provider_response' => $certification['response_payload'],
                'certification_dispatch_response' => $certification['response_payload'],
                'fiscal_identity_context' => $this->certifiedIdentityContext($intent, $certification['identifiers'] ?? []),
                'certified_at' => $certification['identifiers']['certification_date'] ?? null,
                'last_reconciliation_error' => null,
            ]);

            PosFelTrace::record($intent->business_id, $traceId, 'intent_certification_persisted', [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'environment' => $intent->environment,
                'duration_ms' => round((microtime(true) - $persistenceStarted) * 1000, 2),
            ]);

            OperationsLog::event('fel.certification.certified', $intent->business_id, [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'document_type' => $intent->document_type,
                'operation_type' => $intent->operation_type,
                'status' => FiscalDocumentIntent::CERTIFIED,
                'provider' => $intent->provider,
                'environment' => $intent->environment,
            ]);

            return $this->finalizeSafely($intent, $allowCommercialFinalization, $traceId);
        });
    }

    public function reconcile(FiscalDocumentIntent $intent, bool $dailyFallback = false, ?array $administrativeReview = null): FiscalDocumentIntent
    {
        return $this->withProviderLock($intent, fn () => $this->reconcileLocked($intent->refresh(), $dailyFallback, $administrativeReview));
    }

    public function cancelProvisionalCashSale(
        FiscalDocumentIntent $intent,
        User $actor,
        string $reason,
        string $portalEvidence,
        Carbon $portalVerifiedAt,
        ProvisionalCashSaleCancellation $cancellation,
    ): FiscalDocumentIntent {
        abort_unless($actor->is_super_admin, 403);

        return $this->withProviderLock($intent, function () use ($intent, $actor, $reason, $portalEvidence, $portalVerifiedAt, $cancellation) {
            $intent->refresh();
            if ($intent->status === FiscalDocumentIntent::CANCELLED_NO_DTE) {
                if (data_get($intent->last_reconciliation_result, 'administrative_resolution.reason') !== $reason
                    || data_get($intent->last_reconciliation_result, 'administrative_resolution.portal_evidence') !== $portalEvidence) {
                    throw new FelException('La operación ya tiene un cierre administrativo registrado.');
                }

                return $intent;
            }
            if ($portalVerifiedAt->isFuture() || $portalVerifiedAt->lt(now()->subMinutes(15))) {
                throw new FelException('Registra una verificación del portal de Digifact realizada en los últimos 15 minutos.');
            }
            $cancellation->assertEligibleIntent($intent);
            $this->assertProviderIdentity($intent);
            $reference = $intent->certification_dispatch['reference'] ?? $this->providerInternalReference($intent);
            $issuedDate = $intent->certification_dispatch['issued_date'] ?? data_get($intent->fiscal_payload, 'Header.IssuedDateTime');
            if (blank($reference) || ! is_string($issuedDate) || ! DigifactReconciliationService::fiscalTimestamp($issuedDate)) {
                throw new FelException('Falta la referencia o fecha fiscal original.');
            }

            $primary = $this->reconciliationService->findByInternalReference($intent->business, $reference, $issuedDate);
            $outcome = $primary['outcome'] ?? null;
            $technical = $outcome === 'ambiguous'
                && data_get($primary, 'raw.REQUEST_DATA.0.CodeError') === 'INT-002'
                && preg_match('/\[5024\]/', (string) data_get($primary, 'raw.REQUEST_DATA.0.DescriptionGlobal')) === 1
                && data_get($primary, 'raw.RESPONSE') === [];
            if ($outcome !== DigifactReconciliationService::CONFIRMED_ABSENCE && ! $technical) {
                throw new FelException('La consulta individual no es compatible con un cierre administrativo sin DTE.');
            }
            $daily = $this->reconciliationService->findInDailyReport($intent->business, $reference, $issuedDate);
            $reported = $daily['daily']['reported_count'] ?? null;
            if (($daily['outcome'] ?? null) !== 'daily_no_match' || ! is_string($reported)
                || ! preg_match('/^(\d+) ITEMS$/iD', trim($reported), $counts)
                || (int) $counts[1] !== $daily['daily']['document_count']) {
                throw new FelException('El reporte diario no acredita cobertura suficiente o contiene la referencia.');
            }

            $evidence = [
                'checked_at' => now()->toIso8601String(), 'reference' => $reference, 'issued_date' => $issuedDate,
                'lookup' => $primary, 'daily' => $daily['daily'], 'portal_source' => 'portal_digifact',
                'portal_evidence' => $portalEvidence, 'portal_verified_at' => $portalVerifiedAt->toIso8601String(),
                'cash_refund_confirmed' => true, 'physical_return_confirmed' => true,
            ];
            DB::transaction(function () use ($intent, $actor, $reason, $evidence, $cancellation) {
                $current = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
                $cancellation->assertEligibleIntent($current);
                $current->update([
                    'last_reconciliation_at' => $evidence['checked_at'],
                    'last_reconciliation_result' => [
                        ...($current->last_reconciliation_result ?? []),
                        'administrative_check' => $evidence + ['actor_id' => $actor->id, 'reason' => $reason],
                    ],
                ]);
            });

            return $cancellation->apply($intent, $actor, $reason, $evidence);
        });
    }

    public function retryProvisionalCertification(FiscalDocumentIntent $intent, User $actor, string $token, string $reason): FiscalDocumentIntent
    {
        abort_unless($actor->is_super_admin && $actor->is_active, 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Indica el motivo del reintento.']);
        }

        return $this->withProviderLock($intent, function () use ($intent, $actor, $token, $reason) {
            $guard = new ProvisionalCertificationRetry($this->invoiceService);
            $intent->refresh();
            if ($intent->status === FiscalDocumentIntent::FINALIZED) {
                return $intent;
            }
            if (! hash_equals($guard->token($intent), $token)) {
                throw new FelException('La solicitud ya fue procesada. Actualiza la intención antes de continuar.');
            }
            $guard->assertEligible($intent);

            return $this->reconcileLocked($intent, false, null, function (FiscalDocumentIntent $current) use ($guard, $actor, $token, $reason) {
                $reserved = DB::transaction(function () use ($current, $guard, $actor, $token, $reason) {
                    $locked = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($current->id);
                    $locked->setRelation('finalizedSale', $locked->finalizedSale()->lockForUpdate()->first());
                    abort_unless(User::query()->whereKey($actor->id)->where('is_active', true)->where('is_super_admin', true)->exists(), 403);
                    $guard->assertEligible($locked);
                    $history = $locked->last_reconciliation_result;
                    if (! hash_equals($guard->token($locked), $token)
                        || data_get($history, 'response.outcome') !== DigifactReconciliationService::CONFIRMED_ABSENCE) {
                        throw new FelException('La evidencia o la solicitud cambió. Vuelve a consultar la intención.');
                    }
                    // The dispatch trigger freezes the original payload. Reference it by digest without copying it.
                    $history['manual_retries'][] = [
                        'token' => $token, 'actor_id' => $actor->id, 'reason' => $reason,
                        'started_at' => now()->toIso8601String(), 'status' => 'dispatched',
                        'reference' => $locked->certification_dispatch['reference'],
                        'issued_date' => $locked->certification_dispatch['issued_date'],
                        'payload_sha256' => $locked->certification_dispatch['payload_sha256'],
                        'lookup' => $history['response'],
                    ];
                    $locked->update(['last_reconciliation_result' => $history, 'next_reconciliation_at' => now()->addMinutes(5)]);

                    return $locked;
                });

                return $this->sendProvisionalRetry($reserved, $guard);
            });
        });
    }

    private function sendProvisionalRetry(FiscalDocumentIntent $intent, ProvisionalCertificationRetry $guard): FiscalDocumentIntent
    {
        $sendStarted = false;
        try {
            $result = $this->invoiceService->certifyIntent($intent, beforeSend: function () use ($intent, $guard, &$sendStarted) {
                $guard->assertEligible($intent->refresh());
                $guard->assertWindow($intent);
                $sendStarted = true;
            });
        } catch (\Throwable $exception) {
            $message = $exception instanceof FelException ? $exception->getMessage() : 'No se confirmó el resultado de la certificación.';
            $response = $exception instanceof FelException ? $exception->responsePayload() : null;
            $status = ! $sendStarted ? 'not_sent' : ($exception instanceof FelProviderRejectedException ? 'rejected' : 'unknown');
            $intent = $this->recordProvisionalRetry($intent, $status, $response, $message);
            if ($status === 'unknown' && preg_match('/\b(?:duplicad[ao]|duplicate|ya existe|ya fue certificad[ao])\b/iu', $message)) {
                // A duplicate notice only motivates another lookup. It never proves authorization.
                $uuid = $response ? ($this->invoiceService->extractCertificationIdentifiers($response)['uuid'] ?? null) : null;
                return $this->reconcileLocked($intent, false, is_string($uuid) && Str::isUuid($uuid)
                    ? ['uuid' => $uuid, 'reason' => 'Verificación de la respuesta del reintento',
                        'actor_id' => last($intent->last_reconciliation_result['manual_retries'])['actor_id']]
                    : null);
            }

            return $intent;
        }

        $ids = $result['identifiers'] ?? [];
        $uuid = $ids['uuid'] ?? null;
        $context = $this->certifiedIdentityContext($intent, $ids);
        $identity = $context['snapshot'];
        $response = $result['response_payload'] ?? [];
        if (! is_string($uuid) || ! Str::isUuid($uuid) || ! $this->verifiedRetryXml($identity, $ids)) {
            $conflict = ($identity['xml_status'] ?? null) === 'conflict'
                || (($identity['xml_status'] ?? null) === 'matched' && ! $this->retryIdentifiersMatch($identity, $ids));
            $intent = $this->recordProvisionalRetry($intent, $conflict ? 'conflict' : 'unknown', $response,
                'La respuesta requiere verificar la autorización original.', $ids['xml_base64'] ?? null);
            if (! $conflict && is_string($uuid) && Str::isUuid($uuid)) {
                return $this->reconcileLocked($intent, false, ['uuid' => $uuid, 'reason' => 'Verificación de la respuesta del reintento',
                    'actor_id' => last($intent->last_reconciliation_result['manual_retries'])['actor_id']]);
            }

            return $intent;
        }

        $context['certified_xml_base64'] = $ids['xml_base64'];
        $history = $this->retryResult($intent, 'certified', $response, null);
        $intent = $this->persistCertification($intent, [
            'status' => FiscalDocumentIntent::CERTIFIED,
            'provider_response' => $response, 'fiscal_identity_context' => $context,
            'certified_at' => $ids['certification_date'] ?? null,
            'last_reconciliation_at' => now(), 'last_reconciliation_error' => null,
            'last_reconciliation_result' => $history,
        ], $uuid);

        return $this->finalizeSafely($intent);
    }

    private function verifiedRetryXml(array $identity, array $ids): bool
    {
        if (($identity['xml_status'] ?? null) !== 'matched' || ! FelPrintIdentity::usable($identity)) {
            return false;
        }
        foreach (['nit', 'receiver', 'document_type', 'currency', 'issued_at', 'total'] as $field) {
            if (($identity['sources'][$field] ?? null) !== 'certified_xml' || blank($identity[$field] ?? null)) {
                return false;
            }
        }
        return $this->retryIdentifiersMatch($identity, $ids);
    }

    private function retryIdentifiersMatch(array $identity, array $ids): bool
    {
        foreach (['series', 'number'] as $field) {
            if (filled($ids[$field] ?? null) && (string) $ids[$field] !== (string) ($identity[$field] ?? '')) {
                return false;
            }
        }

        return true;
    }

    private function retryResult(FiscalDocumentIntent $intent, string $status, ?array $response, ?string $message): array
    {
        $history = $intent->last_reconciliation_result;
        $index = array_key_last($history['manual_retries']);
        $history['manual_retries'][$index] = array_replace($history['manual_retries'][$index], [
            'status' => $status, 'finished_at' => now()->toIso8601String(), 'response' => $response, 'error' => $message,
        ]);
        $history['outcome'] = 'manual_retry_'.$status;

        return $history;
    }

    private function recordProvisionalRetry(FiscalDocumentIntent $intent, string $status, ?array $response, string $message, ?string $xml = null): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($intent, $status, $response, $message, $xml) {
            $locked = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            $history = $this->retryResult($locked, $status, $response, $message);
            if ($xml !== null) {
                $history['manual_retries'][array_key_last($history['manual_retries'])]['xml_base64'] = $xml;
            }
            $locked->update(['last_reconciliation_result' => $history, 'last_reconciliation_error' => $message]);

            return $locked;
        });
    }

    private function reconcileLocked(FiscalDocumentIntent $intent, bool $dailyFallback, ?array $administrativeReview, ?\Closure $onConfirmedAbsence = null): FiscalDocumentIntent
    {
        $closed = $intent->status === FiscalDocumentIntent::CANCELLED_NO_DTE;
        if ($closed && $administrativeReview === null) {
            return $intent;
        }
        if ($intent->status === FiscalDocumentIntent::PENDING && ! $intent->certification_send_ready) {
            $intent = $this->markUnknown($intent, 'legacy_dispatch_unverified', 'No existe constancia del envío de esta intención histórica.');
        }
        if (! $closed && ! in_array($intent->status, [FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE], true)) {
            return $intent;
        }

        $reference = $intent->certification_dispatch['reference'] ?? $this->providerInternalReference($intent);
        $issuedDate = $intent->certification_dispatch['issued_date'] ?? data_get($intent->fiscal_payload, 'Header.IssuedDateTime');
        if (blank($reference) || ! is_string($issuedDate) || blank($issuedDate)) {
            if ($closed) {
                throw new FelException('Falta la evidencia original para verificar esta operación cerrada.');
            }
            return $this->requireManualReview($intent, 'Falta la referencia o fecha de emisión original para consultar Digifact.');
        }

        try {
            $this->assertProviderIdentity($intent);
        } catch (FelException $exception) {
            if ($closed) {
                throw $exception;
            }
            return $this->requireManualReview($intent, $exception->getMessage());
        }

        try {
            $result = $this->reconciliationService->findByInternalReference(
                $intent->business,
                $reference,
                $issuedDate,
            );
        } catch (\Throwable) {
            $result = ['outcome' => 'reconciliation_unavailable'];
        }

        $outcome = $result['outcome'] ?? 'invalid_document';
        $outcome = $outcome === 'document_candidate'
            ? DigifactReconciliationService::recoveredDocumentOutcome($result, $intent->fiscal_payload ?? [], $reference)
            : $outcome;
        $matches = $outcome === 'verified_document';
        $requestedUuid = $administrativeReview['uuid'] ?? null;
        if ($requestedUuid !== null && $matches && strcasecmp($result['authNumber'], $requestedUuid) !== 0) {
            $matches = false;
            $outcome = 'authorization_mismatch';
        }
        $primary = null;
        if (! $matches && in_array($outcome, [
            'ambiguous', 'incomplete_document', 'unavailable', 'reconciliation_unavailable', DigifactReconciliationService::CONFIRMED_ABSENCE,
        ], true) && ($requestedUuid !== null || ($dailyFallback && $outcome !== DigifactReconciliationService::CONFIRMED_ABSENCE))) {
            $primary = array_replace($result, ['outcome' => $outcome]);
            try {
                $result = $this->reconciliationService->findInDailyReport($intent->business, $reference, $issuedDate, $requestedUuid);
            } catch (\Throwable) {
                $result = ['outcome' => 'daily_unavailable'];
            }
            $outcome = $result['outcome'] ?? 'invalid_document';
            $outcome = $outcome === 'document_candidate'
                ? DigifactReconciliationService::recoveredDocumentOutcome($result, $intent->fiscal_payload ?? [], $reference)
                : $outcome;
            if ($outcome === 'verified_document' && isset($primary['authNumber'])
                && strcasecmp((string) $primary['authNumber'], $result['authNumber']) !== 0) {
                $outcome = 'reconciliation_identity_mismatch';
            }
            $matches = $outcome === 'verified_document';
        }
        $audit = $administrativeReview === null ? [] : ['last_uuid_review' => $administrativeReview + ['at' => now()->toIso8601String()]];

        if ($closed) {
            return $this->recordClosedIntentReview($intent, $result, $primary, $matches, $audit);
        }

        if ($matches) {
            if ($this->hasAuthorizationUuidDiscrepancy($intent, (string) ($result['authNumber'] ?? ''))) {
                return $this->markUnknown(
                    $intent,
                    'reconciliation_authorization_mismatch',
                    'Digifact devolvió una autorización distinta de la autorización fiscal local.',
                    details: ['response' => $result, 'primary' => $primary, ...$audit],
                );
            }
            $identifiers = $this->invoiceService->extractCertificationIdentifiers($result['raw']);
            $identifiers['xml_base64'] = $result['xml'] ?? null;
            $intent = $this->persistCertification($intent, [
                'status' => FiscalDocumentIntent::CERTIFIED,
                'provider_response' => DigifactReconciliationService::withoutFiscalXml($result['raw']),
                'fiscal_identity_context' => $this->certifiedIdentityContext($intent, $identifiers),
                'certified_at' => $result['certificationTimeStamp'] ?? null,
                'last_reconciliation_at' => now(),
                'last_reconciliation_result' => [
                    ...($intent->last_reconciliation_result ?? []),
                    'outcome' => 'found', 'response' => $result, 'primary' => $primary,
                    ...$audit,
                ],
                'last_reconciliation_error' => null,
            ], $result['authNumber']);

            return $this->finalizeSafely($intent);
        }

        if ($outcome === DigifactReconciliationService::CONFIRMED_ABSENCE) {
            $intent = $this->recordValidNegative($intent, $result);

            return $onConfirmedAbsence && $intent->status === FiscalDocumentIntent::UNKNOWN
                ? $onConfirmedAbsence($intent) : $intent;
        }

        return $this->markUnknown(
            $intent,
            $outcome,
            'La consulta no aportó evidencia suficiente para conciliar el DTE. Requiere revisión fiscal.',
            details: ['response' => $result, 'primary' => $primary, ...$audit,
                ...($outcome === 'reconciliation_identity_mismatch' ? ['identity_conflict' => $result] : [])],
        );
    }

    private function recordClosedIntentReview(FiscalDocumentIntent $intent, array $result, ?array $primary, bool $matches, array $audit): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($intent, $result, $primary, $matches, $audit) {
            $current = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if ($current->status !== FiscalDocumentIntent::CANCELLED_NO_DTE) {
                return $current;
            }
            if ($matches) {
                FelIncident::query()->firstOrCreate([
                    'business_id' => $current->business_id,
                    'sale_id' => $current->finalized_sale_id,
                    'internal_reference' => $current->internal_reference,
                    'type' => 'certification_found_after_internal_cancellation',
                ], [
                    'severity' => 'critical',
                    'status' => 'open',
                    'message' => 'Se encontró un DTE para una operación cerrada administrativamente. Requiere revisión fiscal.',
                    'metadata' => ['intent_id' => $current->id],
                    'created_by' => $audit['last_uuid_review']['actor_id'],
                ]);
            }
            $current->update([
                'last_reconciliation_at' => now(),
                'last_reconciliation_result' => [
                    ...($current->last_reconciliation_result ?? []), ...$audit,
                    'closed_intent_review' => ['matched' => $matches, 'response' => $result, 'primary' => $primary],
                ],
            ]);

            return $current;
        });
    }

    private function authorizationBelongsToAnotherSale(FiscalDocumentIntent $intent, string $authorization): bool
    {
        if (Sale::query()->where('business_id', $intent->business_id)
            ->whereRaw('upper(CAST(fel_uuid AS text)) = ?', [strtoupper($authorization)])
            ->when($intent->finalized_sale_id, fn ($query, $saleId) => $query->whereKeyNot($saleId))->exists()) {
            return true;
        }

        return ElectronicDocument::query()
            ->where('business_id', $intent->business_id)
            ->where('provider', $intent->provider)
            ->where('environment', $intent->environment)
            ->whereRaw('upper(CAST(uuid AS text)) = ?', [strtoupper($authorization)])
            ->when($intent->finalized_sale_id, fn ($query, $saleId) => $query
                ->where(fn ($other) => $other->where('sale_id', '!=', $saleId)->orWhereNull('sale_id')))
            ->exists();
    }

    /** Older clients can still request reconciliation from the former retry URL. */
    public function retry(FiscalDocumentIntent $intent): FiscalDocumentIntent
    {
        return $this->reconcile($intent);
    }

    private function certifiedIdentityContext(FiscalDocumentIntent $intent, array $identifiers): array
    {
        $context = $intent->fiscal_identity_context ?? [];
        $context['snapshot'] = FelPrintIdentity::capture($intent->fiscal_payload ?? [], $context,
            (string) ($identifiers['uuid'] ?? ''), $identifiers['xml_base64'] ?? null);
        if (in_array($context['snapshot']['xml_status'], ['invalid', 'conflict'], true)) {
            $context['review_xml_base64'] = $identifiers['xml_base64'];
        } elseif (FelPrintIdentity::hasAdditionalCertifiedTotalPrecision($context['snapshot'])) {
            $context['certified_xml_base64'] = $identifiers['xml_base64'];
        }

        return $context;
    }

    private function persistCertification(FiscalDocumentIntent $intent, array $evidence, ?string $recoveredUuid = null): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($intent, $evidence, $recoveredUuid) {
            if ($recoveredUuid !== null) {
                $key = implode(':', ['fel-recovered-uuid', $intent->business_id, $intent->environment, strtoupper($recoveredUuid)]);
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
            }
            $current = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if (in_array($current->status, [FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE], true)) {
                if ($recoveredUuid !== null && ($this->authorizationBelongsToAnotherSale($current, $recoveredUuid)
                    || FiscalDocumentIntent::query()->where('business_id', $current->business_id)
                        ->where('environment', $current->environment)->where('provider', $current->provider)
                        ->whereKeyNot($current->id)->whereIn('status', [FiscalDocumentIntent::CERTIFIED, FiscalDocumentIntent::FINALIZED])
                        ->whereRaw("upper(last_reconciliation_result->'response'->>'authNumber') = ?", [strtoupper($recoveredUuid)])->exists())) {
                    $details = $evidence['last_reconciliation_result'] ?? [];
                    unset($details['outcome']);

                    return $this->markUnknown($current, 'reconciliation_authorization_already_linked',
                        'La autorización ya está vinculada a otra operación.', details: $details);
                }
                $current->update($evidence);
            }

            return $current;
        });
    }

    public function finalize(FiscalDocumentIntent $intent, bool $allowCommercialFinalization = false, ?string $traceId = null): FiscalDocumentIntent
    {
        $businessId = $this->intentBusinessId($intent);

        return DB::transaction(function () use ($intent, $businessId, $allowCommercialFinalization, $traceId) {
            $this->lockInventoryConfiguration($businessId, (int) $intent->id);

            $finalizationStarted = microtime(true);
            $intent = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if ($intent->status === FiscalDocumentIntent::FINALIZED) {
                return $intent;
            }
            if ($intent->status !== FiscalDocumentIntent::CERTIFIED) {
                throw new \LogicException('Sólo una intención fiscal certificada puede finalizarse.');
            }

            if ($intent->operation_type === 'certify_existing_sale') {
                return $this->finalizeExistingSaleCertification($intent);
            }

            if ($intent->operation_type === 'route_pre_sale_invoice') {
                if (! $allowCommercialFinalization) {
                    return $this->finalizeCompletedRouteCertification($intent);
                }

                return app(RoutePreSaleInvoiceFiscalFinalizer::class)->finalize($intent);
            }

            $payload = $intent->operation_payload ?? [];
            $sale = $intent->finalizedSale()
                ->with('items')
                ->lockForUpdate()
                ->first();
            if (! $sale && ! $allowCommercialFinalization) {
                return $this->blockLateCommercialFinalization($intent, 'missing_completed_sale');
            }

            if (! $allowCommercialFinalization
                && $intent->operation_type === 'sale'
                && (! $intent->provisional_accepted_at || ! $intent->provisional_accepted_by)) {
                return $this->blockLateCommercialFinalization($intent, 'missing_explicit_provisional_acceptance', $sale);
            }

            if (! $sale) {
                $sale = $this->createFinalSale($intent, $payload);
                $intent->update(['finalized_sale_id' => $sale->id]);
                $sale->load('items');
            }

            if ($sale->status === 'cancelled' || ($sale->status !== 'completed' && ! $allowCommercialFinalization)) {
                return $this->blockLateCommercialFinalization($intent, 'sale_not_commercially_completed', $sale);
            }

            if ($sale->status !== 'completed') {
                $this->applyCommercialEffects($intent, $sale, $payload);
            }

            // The control is idempotent per sale and captures the product flags
            // only when commercial effects are finalized.
            app(\App\Services\ManualBillingControlService::class)->capture($sale->refresh());

            $this->attachCertificationToSale($intent, $sale);
            $intent->update(['status' => FiscalDocumentIntent::FINALIZED, 'finalized_at' => now(), 'last_finalization_error' => null]);

            OperationsLog::event('fel.finalization.completed', $intent->business_id, [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'sale_id' => $sale->id,
                'document_type' => $intent->document_type,
                'operation_type' => $intent->operation_type,
                'status' => FiscalDocumentIntent::FINALIZED,
            ]);

            PosFelTrace::record($intent->business_id, $traceId, 'commercial_finalization_completed', [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'sale_id' => $sale->id,
                'environment' => $intent->environment,
                'outcome' => $intent->status,
                'duration_ms' => round((microtime(true) - $finalizationStarted) * 1000, 2),
            ]);

            return $intent->refresh();
        });
    }

    /**
     * Completes the commercial side of an ambiguous POS invoice without
     * treating the fiscal result as certified. Reconciliation later attaches
     * the DTE to this same Sale.
     */
    public function acceptProvisionalCommercialFinalization(FiscalDocumentIntent $intent, int $acceptedBy): FiscalDocumentIntent
    {
        $businessId = $this->intentBusinessId($intent);

        return DB::transaction(function () use ($intent, $businessId, $acceptedBy) {
            $this->lockInventoryConfiguration($businessId, (int) $intent->id);

            $intent = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if ($intent->operation_type === 'sale' && $intent->finalized_sale_id
                && ($intent->status === FiscalDocumentIntent::FINALIZED
                    || ($intent->provisional_accepted_at && $intent->status === FiscalDocumentIntent::UNKNOWN))) {
                return $intent;
            }
            if (! $intent->canAcceptProvisional()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'intent' => 'La constancia provisional sólo puede aceptarse mientras la certificación FEL esté en verificación.',
                ]);
            }

            $payload = $intent->operation_payload ?? [];
            $sale = $intent->finalizedSale()->with('items')->lockForUpdate()->first();
            if (! $sale) {
                $sale = $this->createFinalSale($intent, $payload, 'unknown');
                $intent->update(['finalized_sale_id' => $sale->id]);
                $sale->load('items');
            }

            if ($sale->status !== 'completed') {
                $this->applyCommercialEffects($intent, $sale, $payload);
            }

            if (! $intent->provisional_accepted_at) {
                $intent->update([
                    'provisional_accepted_at' => now(),
                    'provisional_accepted_by' => $acceptedBy,
                ]);
            }

            return $intent->refresh();
        });
    }

    /** Replays local effects only; it never contacts the fiscal provider. */
    public function retryFinalization(FiscalDocumentIntent $intent): FiscalDocumentIntent
    {
        $intent->refresh();

        return $this->finalizeSafely(
            $intent,
            (bool) data_get($intent->operation_payload, 'commercial_finalization_authorized', false),
        );
    }

    private function intentBusinessId(FiscalDocumentIntent $intent): int
    {
        return (int) ($intent->getAttributes()['business_id']
            ?? FiscalDocumentIntent::query()->findOrFail($intent->id, ['business_id'])->business_id);
    }

    private function lockInventoryConfiguration(int $businessId, int $intentId): void
    {
        Credits::lockInventoryConfiguration($businessId);
        // Read the immutable payload before taking any intention or sale row lock.
        $intent = FiscalDocumentIntent::query()->where('business_id', $businessId)
            ->findOrFail($intentId, ['operation_type', 'operation_payload']);

        if (CreditReservationFiscalHoldService::canWriteAllocations($intent->operation_type, $intent->operation_payload)) {
            Credits::lockReservationMutation($businessId);
        }
    }

    private function finalizeSafely(FiscalDocumentIntent $intent, bool $allowCommercialFinalization = false, ?string $traceId = null): FiscalDocumentIntent
    {
        if ($intent->status !== FiscalDocumentIntent::CERTIFIED) {
            return $intent;
        }
        try {
            return $this->finalize($intent, $allowCommercialFinalization, $traceId);
        } catch (\Throwable $exception) {
            FiscalDocumentIntent::query()->whereKey($intent->id)->where('status', FiscalDocumentIntent::CERTIFIED)->update([
                'last_finalization_error' => $exception->getMessage(),
            ]);

            OperationsLog::event('fel.finalization.failed', $intent->business_id, [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'document_type' => $intent->document_type,
                'operation_type' => $intent->operation_type,
                'status' => $intent->status,
                'reason_code' => 'local_finalization_error',
            ]);

            return $intent->refresh();
        }
    }

    private function finalizeCompletedRouteCertification(FiscalDocumentIntent $intent): FiscalDocumentIntent
    {
        $preSaleId = (int) data_get($intent->operation_payload, 'route_pre_sale.pre_sale_id', 0);
        $preSale = $preSaleId > 0
            ? PreSale::query()
                ->where('business_id', $intent->business_id)
                ->where('branch_id', $intent->branch_id)
                ->lockForUpdate()
                ->find($preSaleId)
            : null;
        $sale = $intent->finalizedSale()
            ->with('electronicDocument')
            ->lockForUpdate()
            ->first();

        if (! $preSale || ! $sale
            || $preSale->status !== PreSale::STATUS_CONVERTED
            || (int) $preSale->converted_sale_id !== (int) $sale->id
            || (int) $sale->business_id !== (int) $intent->business_id
            || (int) $sale->branch_id !== (int) $intent->branch_id
            || $sale->status !== 'completed'
            || (string) $sale->fel_internal_reference !== (string) $intent->internal_reference
            || ($sale->electronicDocument
                && (string) $sale->electronicDocument->internal_reference !== (string) $intent->internal_reference)) {
            return $this->blockLateCommercialFinalization($intent, 'route_pre_sale_not_linked_to_completed_sale', $sale);
        }

        $ids = $this->invoiceService->extractCertificationIdentifiers($intent->certificationResponseForFinalization());
        $providerUuid = trim((string) ($ids['uuid'] ?? ''));
        $existingUuid = trim((string) ($sale->electronicDocument?->uuid ?: $sale->fel_uuid));
        if ($providerUuid === '' || ($existingUuid !== '' && ! $this->authorizationUuidsMatch($existingUuid, $providerUuid))) {
            return $this->blockLateCommercialFinalization($intent, 'route_pre_sale_authorization_mismatch', $sale);
        }

        $this->attachCertificationToSale($intent, $sale);
        $intent->update([
            'status' => FiscalDocumentIntent::FINALIZED,
            'finalized_at' => now(),
            'last_finalization_error' => null,
        ]);

        return $intent->refresh();
    }

    private function blockLateCommercialFinalization(FiscalDocumentIntent $intent, string $reasonCode, ?Sale $sale = null): FiscalDocumentIntent
    {
        $message = 'La certificación FEL fue encontrada, pero no existe una venta comercial completa autorizada para finalizarla localmente.';

        FelIncident::query()->firstOrCreate([
            'business_id' => $intent->business_id,
            'sale_id' => $sale?->id,
            'internal_reference' => $intent->internal_reference,
            'type' => 'late_commercial_finalization_blocked',
        ], [
            'severity' => 'critical',
            'status' => 'open',
            'message' => $message,
            'metadata' => [
                'intent_id' => $intent->id,
                'reason_code' => $reasonCode,
                'operation_type' => $intent->operation_type,
            ],
            'created_by' => $intent->created_by,
        ]);

        $intent->update(['last_finalization_error' => $message]);

        OperationsLog::event('fel.finalization.failed', $intent->business_id, [
            'branch_id' => $intent->branch_id,
            'intent_id' => $intent->id,
            'sale_id' => $sale?->id,
            'document_type' => $intent->document_type,
            'operation_type' => $intent->operation_type,
            'status' => $intent->status,
            'reason_code' => $reasonCode,
        ]);

        return $intent->refresh();
    }

    private function finalizeExistingSaleCertification(FiscalDocumentIntent $intent): FiscalDocumentIntent
    {
        $sale = $intent->finalizedSale()->lockForUpdate()->firstOrFail();
        if ($sale->status !== 'completed' || (int) $sale->business_id !== (int) $intent->business_id) {
            return $this->blockLateCommercialFinalization($intent, 'sale_not_commercially_completed', $sale);
        }
        $ids = $this->invoiceService->extractCertificationIdentifiers($intent->certificationResponseForFinalization());
        $document = $sale->electronicDocument ?: new ElectronicDocument([
            'business_id' => $sale->business_id,
            'sale_id' => $sale->id,
            'provider' => $intent->provider,
            'environment' => $intent->environment,
            'document_type' => 'invoice',
            'created_by' => $intent->created_by,
        ]);
        $document->fill([
            'internal_reference' => $intent->internal_reference,
            'status' => 'certified',
            'uuid' => $document->uuid ?: ($ids['uuid'] ?? null),
            'series' => $ids['series'] ?? $document->series,
            'number' => $ids['number'] ?? $document->number,
            'certification_date' => $ids['certification_date'] ?? $intent->certified_at,
            'issued_at' => $this->frozenIssuedAt($intent),
            'request_payload' => $document->request_payload ?? $intent->fiscal_payload,
            'fiscal_identity' => $document->fiscal_identity ?? FelPrintIdentity::forIntent($intent, $ids, $document),
            'xml_base64' => $intent->xmlForFinalization(
                $document->xml_base64,
                $ids['xml_base64'] ?? $intent->fiscal_identity_context['review_xml_base64'] ?? null,
            ),
            'response_payload' => $intent->provider_response,
            'error_message' => null,
        ])->save();
        $sale->update([
            'electronic_document_id' => $document->id,
            'certification_status' => 'certified',
            'fel_status' => 'CERTIFIED',
            'fel_internal_reference' => $intent->internal_reference,
            'fel_uuid' => $document->uuid,
            'fel_series' => $document->series,
            'fel_number' => $document->number,
            'fel_certified_at' => $document->certification_date,
            'fel_issued_at' => $document->issued_at,
            'fel_raw_response' => $intent->provider_response,
        ]);
        $intent->update(['status' => FiscalDocumentIntent::FINALIZED, 'finalized_at' => now(), 'last_finalization_error' => null]);

        return $intent->refresh();
    }

    private function snapshotSale(Sale $sale, array $operationPayload): array
    {
        $sale->loadMissing('items.product');
        $header = collect($sale->getAttributes())
            ->except(['id', 'created_at', 'updated_at', 'electronic_document_id', 'certification_status', 'fel_uuid', 'fel_series', 'fel_number', 'fel_xml_path', 'fel_html_path', 'fel_pdf_url', 'fel_pdf_path', 'fel_certified_at', 'fel_issued_at', 'fel_status', 'fel_raw_response', 'status'])
            ->all();

        return [
            'sale' => $header,
            'items' => $sale->items->map(fn (SaleItem $item) => collect($item->getAttributes())
                ->except(['id', 'sale_id', 'created_at', 'updated_at'])
                ->all())->values()->all(),
            'payments' => $operationPayload['payments'] ?? [],
            'cash_register_session_id' => $operationPayload['cash_register_session_id'] ?? null,
            // v4 records decimal consumption by item; v3 and credit_line_ids
            // remains only for payloads created before positional associations.
            'credit_line_associations' => $operationPayload['credit_line_associations'] ?? null,
            'credit_line_ids' => $operationPayload['credit_line_ids'] ?? [],
            'credit_reservation_invoice_plan' => $operationPayload['credit_reservation_invoice_plan'] ?? null,
            ...(data_get($operationPayload, 'credit_reservation_invoice_plan.version') === CreditReservationCommercialInvoice::VERSION
                ? ['reservation_invoice_version' => CreditReservationCommercialInvoice::VERSION] : []),
            'commercial_finalization_authorized' => (bool) ($operationPayload['commercial_finalization_authorized'] ?? false),
            'draft_id' => $operationPayload['draft_id'] ?? null,
        ];
    }

    /**
     * Rebuilds a credit-reservation plan under row locks before an external
     * certification can be started. The plan is then frozen in the intent,
     * rather than being reconstructed from current prices at finalization.
     */
    private function prepareCreditReservationFiscalPlan(Sale $sale, array $operationPayload): array
    {
        $supplied = $operationPayload['credit_reservation_invoice_plan'] ?? null;
        if ($supplied !== null && (! is_array($supplied) || ! isset($supplied['version']))) {
            throw ValidationException::withMessages(['items' => 'El plan fiscal de reserva no contiene una versión válida.']);
        }
        $version = $supplied['version'] ?? 1;
        if (! in_array($version, [1, CreditReservationCommercialInvoice::VERSION], true)) {
            throw ValidationException::withMessages(['items' => 'Versión del plan fiscal de reserva no admitida.']);
        }
        $v2 = $version === CreditReservationCommercialInvoice::VERSION;
        $byItemIndex = data_get($operationPayload, 'credit_line_associations.by_item_index');
        if (! is_array($byItemIndex)) {
            if ($v2) {
                throw ValidationException::withMessages(['items' => 'El plan fiscal v2 no contiene asociaciones de reserva.']);
            }
            return $operationPayload;
        }

        $requested = [];
        foreach ($byItemIndex as $index => $association) {
            if (! is_array($association) || ! filled($association['credit_line_id'] ?? null)) {
                continue;
            }

            $requested[] = [
                'credit_line_id' => $association['credit_line_id'],
                'quantity' => $association['quantity'] ?? null,
                'item_index' => (int) $index,
            ];
        }

        if ($requested === []) {
            if ($v2) {
                throw ValidationException::withMessages(['items' => 'El plan fiscal v2 no contiene reservas.']);
            }
            return $operationPayload;
        }
        $v2Lines = $v2 ? $this->indexedReservationV2Lines($supplied, count($requested)) : [];

        $plan = app(CreditReservationInvoicePlanService::class)->prepare(
            (int) $sale->business_id,
            (int) $sale->branch_id,
            collect($requested)->map(fn (array $line): array => [
                'credit_line_id' => $line['credit_line_id'],
                'quantity' => $line['quantity'],
            ])->all(),
            lockForUpdate: true,
        );
        $planByLine = collect($plan['lines'])->keyBy('credit_line_id');
        $items = $sale->items->values();
        $durableLines = [];

        foreach ($requested as $request) {
            $item = $items->get($request['item_index']);
            $line = $planByLine->get((int) $request['credit_line_id']);
            if (! $item || ! $line
                || (int) $line['product_id'] !== (int) $item->product_id
                || ProductQuantityPolicy::compare($line['quantity'], $item->quantity) !== 0) {
                throw ValidationException::withMessages([
                    'items' => 'La reserva cambió mientras se preparaba la factura FEL. Vuelve a intentarlo.',
                ]);
            }

            if ($v2 && $line['commercial_mode'] === 'snapshot') {
                $frozen = $v2Lines[$request['item_index']] ?? [];
                if (($frozen['commercial_contract_version'] ?? null) !== CreditReservationCommercialInvoice::VERSION
                    || (int) ($frozen['credit_line_id'] ?? 0) !== (int) $line['credit_line_id']
                    || (int) ($frozen['product_id'] ?? 0) !== (int) $item->product_id
                    || ProductQuantityPolicy::compare($frozen['quantity'] ?? null, $line['quantity']) !== 0) {
                    throw ValidationException::withMessages(['items' => 'La asociación del plan fiscal v2 no coincide con la reserva.']);
                }
                CreditReservationCommercialInvoice::assertOriginal($frozen, $line);
                CreditReservationCommercialInvoice::assertMatchesSaleItem($frozen, $item);
                $line = array_diff_key($line, array_flip(CreditReservationCommercialInvoice::ORIGINAL_FIELDS)) + [
                    'commercial_contract_version' => $version, 'original' => $frozen['original'], 'definitive' => $frozen['definitive'],
                ];
            } elseif ($line['commercial_mode'] === 'snapshot') {
                $this->assertSnapshotPlanMatchesSaleItem($line, $item);
            } elseif ($v2 && (($v2Lines[$request['item_index']]['commercial_mode'] ?? null) !== 'historical'
                || (int) ($v2Lines[$request['item_index']]['credit_line_id'] ?? 0) !== (int) $line['credit_line_id'])) {
                throw ValidationException::withMessages(['items' => 'La asociación histórica del plan fiscal v2 no coincide con la reserva.']);
            }

            $durableLines[] = [...$line, 'item_index' => $request['item_index']];
        }

        app(CreditReservationFiscalHoldService::class)->assertAvailable(
            (int) $sale->business_id,
            (int) $sale->branch_id,
            $durableLines,
        );

        $operationPayload['credit_reservation_invoice_plan'] = [
            'version' => $version,
            'lines' => $durableLines,
            'totals' => $plan['totals'],
        ];
        $operationPayload['credit_line_ids'] = collect($durableLines)
            ->pluck('credit_line_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return $operationPayload;
    }

    private function indexedReservationV2Lines(array $contract, int $count): array
    {
        if (! is_array($contract['lines'] ?? null) || count($contract['lines']) !== $count) {
            throw ValidationException::withMessages(['items' => 'El plan fiscal v2 contiene un conjunto incompleto de líneas.']);
        }
        $indexed = [];
        foreach ($contract['lines'] as $line) {
            $index = $line['item_index'] ?? null;
            if (! is_array($line) || ! is_int($index) || $index < 0 || isset($indexed[$index])) {
                throw ValidationException::withMessages(['items' => 'El orden de líneas del plan fiscal v2 no es válido.']);
            }
            $indexed[$index] = $line;
        }

        return $indexed;
    }

    private function assertReservationFiscalPayload(Sale $sale, $items, array $payload): void
    {
        $fiscalItems = $payload['Items'] ?? [];
        $grand = data_get($payload, 'Totals.GrandTotal.InvoiceTotal');
        $grandTax = data_get($payload, 'Totals.TotalTaxes.TotalTax.0.Amount');
        $sum = '0.00';
        $sumTax = '0.0000';
        foreach ($items->values() as $index => $item) {
            $fiscalItem = $fiscalItems[$index] ?? [];
            $taxable = data_get($fiscalItem, 'Taxes.Tax.0.TaxableAmount');
            $tax = data_get($fiscalItem, 'Taxes.Tax.0.Amount');
            $values = [
                [$fiscalItem['Qty'] ?? null, $item->quantity, ProductQuantityPolicy::SCALE],
                [$fiscalItem['Price'] ?? null, $item->unit_price, 2],
                [data_get($fiscalItem, 'Discounts.Discount.0.Amount'), $item->discount_amount, 2],
                [data_get($fiscalItem, 'Totals.TotalItem'), $item->total_after_discount, 2],
                [is_numeric($taxable) && is_numeric($tax) ? bcadd((string) $taxable, (string) $tax, 4) : null, $item->total_after_discount, 4],
            ];
            foreach ($values as [$actual, $expected, $scale]) {
                if (! is_numeric($actual) || ! is_numeric($expected) || bccomp((string) $actual, (string) $expected, $scale) !== 0) {
                    throw ValidationException::withMessages(['items' => 'Los importes definitivos no coinciden con el documento FEL.']);
                }
            }
            $sum = bcadd($sum, (string) $item->total_after_discount, 2);
            $sumTax = bcadd($sumTax, (string) $tax, 4);
        }
        if (count($fiscalItems) !== count($items) || ! is_numeric($grand)
            || ! is_numeric($grandTax) || bccomp((string) $grandTax, bcadd($sumTax, '0.005', 2), 2) !== 0
            || bccomp((string) $sale->total, $sum, 2) !== 0 || bccomp((string) $grand, $sum, 2) !== 0) {
            throw ValidationException::withMessages(['items' => 'El total del plan v2 no coincide con el documento FEL.']);
        }
    }

    /** @param array<string, mixed> $planLine */
    private function assertSnapshotPlanMatchesSaleItem(array $planLine, SaleItem $item): void
    {
        $amounts = [
            'gross' => $item->total_before_discount,
            'line_discount' => $item->line_discount_amount,
            'general_discount' => $item->general_discount_amount,
            'net' => $item->total_after_discount,
        ];
        foreach ($amounts as $key => $amount) {
            if (bccomp((string) ($amount ?? 0), (string) $planLine[$key], 2) !== 0) {
                throw ValidationException::withMessages([
                    'items' => 'Los importes comerciales de la reserva no coinciden con su snapshot.',
                ]);
            }
        }
    }

    private function operationFingerprint(array $snapshot): string
    {
        $payload = Arr::except($snapshot, ['cash_register_session_id', 'draft_id']);
        $payload['sale'] = Arr::except($payload['sale'] ?? [], ['branch_id', 'business_number']);

        return hash('sha256', json_encode($this->sortRecursively($payload), JSON_THROW_ON_ERROR));
    }

    private function sortRecursively(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->sortRecursively($item);
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function pendingDuplicate(int $businessId, ?int $userId, string $fingerprint): ?FiscalDocumentIntent
    {
        return FiscalDocumentIntent::query()
            ->where('business_id', $businessId)
            ->where('operation_type', 'sale')
            ->when($userId === null, fn ($query) => $query->whereNull('created_by'), fn ($query) => $query->where('created_by', $userId))
            ->where(fn ($query) => $query
                ->where('operation_fingerprint', $fingerprint)
                ->orWhereNull('operation_fingerprint'))
            ->whereIn('status', [FiscalDocumentIntent::PENDING, FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::CERTIFIED, FiscalDocumentIntent::RETRYABLE])
            // Checkout has already locked the products. Finalization locks the
            // intent before products. The active-fingerprint index protects insertion.
            ->get()
            ->first(function (FiscalDocumentIntent $intent) use ($fingerprint): bool {
                $existingFingerprint = $intent->operation_fingerprint;

                if (! $existingFingerprint && is_array($intent->operation_payload)) {
                    $existingFingerprint = $this->operationFingerprint($intent->operation_payload);
                }

                return is_string($existingFingerprint) && hash_equals($existingFingerprint, $fingerprint);
            });
    }

    private function throwPendingDuplicate(FiscalDocumentIntent $intent): never
    {
        throw ValidationException::withMessages([
            'document_type' => 'Ya existe una operación FEL igual en verificación. No se puede emitir otra factura hasta contar con evidencia fiscal de su resolución.',
            'fiscal_intent_id' => (string) $intent->id,
        ]);
    }

    private function reserveStock(FiscalDocumentIntent $intent): void
    {
        $items = $intent->operation_payload['items'] ?? [];
        $association = $intent->operation_payload['credit_line_associations'] ?? null;
        $reservationAssociations = is_array($association) && in_array(($association['version'] ?? null), [3, 4], true)
            ? ($association['by_item_index'] ?? null)
            : null;
        $decimalReservationAssociations = is_array($association) && ($association['version'] ?? null) === 4;

        foreach ($items as $index => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $quantity = ProductQuantityPolicy::canonical($item['quantity'] ?? 0);
            if (! $productId || bccomp($quantity, '0', ProductQuantityPolicy::SCALE) <= 0) {
                continue;
            }

            // Version 4 reservation associations retain their exact decimal
            // quantity. Direct FEL lines have no association.
            $alreadyReservedByCredit = '0';
            if (Credits::reserveStockOnCreditReservations($intent->business_id) && is_array($reservationAssociations)) {
                $entry = $reservationAssociations[$index] ?? null;
                if ($entry !== null) {
                    $creditQuantity = is_array($entry) && is_numeric($entry['quantity'] ?? null)
                        ? ProductQuantityPolicy::canonical($entry['quantity'])
                        : null;
                    $reservedCreditQuantity = is_array($entry) && is_numeric($entry['stock_reserved_quantity'] ?? null)
                        ? ProductQuantityPolicy::canonical($entry['stock_reserved_quantity'])
                        : null;

                    if (! is_array($entry)
                        || ! is_numeric($entry['credit_line_id'] ?? null)
                        || (int) $entry['credit_line_id'] <= 0
                        || ! is_numeric($entry['quantity'] ?? null)
                        || $creditQuantity === null
                        || bccomp($creditQuantity, '0', ProductQuantityPolicy::SCALE) < 0
                        || (! $decimalReservationAssociations && str_contains($creditQuantity, '.'))
                        || bccomp($creditQuantity, $quantity, ProductQuantityPolicy::SCALE) > 0
                        || ! is_numeric($entry['stock_reserved_quantity'] ?? null)
                        || $reservedCreditQuantity === null
                        || bccomp($reservedCreditQuantity, '0', ProductQuantityPolicy::SCALE) < 0
                        || (! $decimalReservationAssociations && str_contains($reservedCreditQuantity, '.'))
                        || bccomp($reservedCreditQuantity, $creditQuantity, ProductQuantityPolicy::SCALE) > 0) {
                        throw new \RuntimeException('La intención fiscal contiene una asociación de reserva inválida para apartar inventario.');
                    }

                    $alreadyReservedByCredit = $reservedCreditQuantity;
                }
            }

            $quantityToReserve = bcsub($quantity, $alreadyReservedByCredit, ProductQuantityPolicy::SCALE);
            if (bccomp($quantityToReserve, '0', ProductQuantityPolicy::SCALE) <= 0) {
                continue;
            }

            StockReservation::query()->create([
                'business_id' => $intent->business_id,
                'branch_id' => $intent->branch_id,
                'warehouse_id' => null,
                'product_id' => $productId,
                'source_type' => 'fiscal_document_intent',
                'source_id' => $intent->id,
                'source_item_id' => null,
                'quantity' => $quantityToReserve,
                'status' => 'active',
                'created_by' => $intent->created_by,
            ]);
        }
    }

    /** @return list<array{product_id: int, quantity: string, credit_line_id: ?int, credit_quantity: string}> */
    public function stockItemsWithCreditAssociations(FiscalDocumentIntent $intent): array
    {
        $payload = $intent->operation_payload;
        $items = collect($payload['items'] ?? [])->values()->map(fn (array $item) => new SaleItem([
            'product_id' => $item['product_id'] ?? null,
            'quantity' => $item['quantity'] ?? null,
        ]));
        $associations = $this->creditLineAssociationsForItems($payload, $items);

        return $items->map(fn (SaleItem $item, int $index): array => [
            'product_id' => (int) $item->product_id,
            'quantity' => ProductQuantityPolicy::canonical($item->quantity),
            'credit_line_id' => $associations[$index]['credit_line_id'],
            'credit_quantity' => ProductQuantityPolicy::canonical($associations[$index]['quantity']),
        ])->all();
    }

    /**
     * Resolves the reservation association format frozen with a fiscal intent.
     * Version 4 records decimal reservation quantities. Version 3 remains
     * strictly integer-only for historical fiscal intents.
     * Version 2 is positional and legacy payloads were keyed by product id.
     *
     * @return array<int, array{credit_line_id: ?int, quantity: int|string}>
     */
    private function creditLineAssociationsForItems(array $payload, $saleItems): array
    {
        $items = $saleItems->values();
        $association = $payload['credit_line_associations'] ?? null;

        if (is_array($association) && ($association['version'] ?? null) === 4) {
            $byItemIndex = $association['by_item_index'] ?? null;
            if (! is_array($byItemIndex) || count($byItemIndex) !== $items->count()) {
                throw new \RuntimeException('La intención fiscal no contiene asociaciones completas de reservas para finalizarla de forma segura.');
            }

            return $items->keys()->map(function (int $index) use ($byItemIndex, $items): array {
                $entry = $byItemIndex[$index] ?? null;
                if ($entry === null) {
                    return ['credit_line_id' => null, 'quantity' => '0'];
                }

                $quantity = is_array($entry) && is_numeric($entry['quantity'] ?? null)
                    ? ProductQuantityPolicy::canonical($entry['quantity'])
                    : null;
                if (! is_array($entry)
                    || ! is_numeric($entry['credit_line_id'] ?? null)
                    || (int) $entry['credit_line_id'] <= 0
                    || $quantity === null
                    || bccomp($quantity, '0', ProductQuantityPolicy::SCALE) < 0
                    || bccomp($quantity, ProductQuantityPolicy::canonical($items[$index]->quantity), ProductQuantityPolicy::SCALE) > 0) {
                    throw new \RuntimeException('La intención fiscal contiene una asociación de reserva inválida.');
                }

                return [
                    'credit_line_id' => (int) $entry['credit_line_id'],
                    'quantity' => $quantity,
                ];
            })->all();
        }

        if (is_array($association) && ($association['version'] ?? null) === 3) {
            $byItemIndex = $association['by_item_index'] ?? null;
            if (! is_array($byItemIndex) || count($byItemIndex) !== $items->count()) {
                throw new \RuntimeException('La intención fiscal no contiene asociaciones completas de reservas para finalizarla de forma segura.');
            }

            return $items->keys()->map(function (int $index) use ($byItemIndex, $items): array {
                $entry = $byItemIndex[$index] ?? null;
                if ($entry === null) {
                    return ['credit_line_id' => null, 'quantity' => 0];
                }

                if (! is_array($entry)
                    || ! is_numeric($entry['credit_line_id'] ?? null)
                    || (int) $entry['credit_line_id'] <= 0
                    || ! is_numeric($entry['quantity'] ?? null)
                    || (int) $entry['quantity'] < 0
                    || (int) $entry['quantity'] > (int) $items[$index]->quantity) {
                    throw new \RuntimeException('La intención fiscal contiene una asociación de reserva inválida.');
                }

                return [
                    'credit_line_id' => (int) $entry['credit_line_id'],
                    'quantity' => (int) $entry['quantity'],
                ];
            })->all();
        }

        if (is_array($association) && ($association['version'] ?? null) === 2) {
            $byItemIndex = $association['by_item_index'] ?? null;
            if (! is_array($byItemIndex) || count($byItemIndex) !== $items->count()) {
                throw new \RuntimeException('La intención fiscal no contiene asociaciones completas de reservas para finalizarla de forma segura.');
            }

            return $items->keys()->map(function (int $index) use ($byItemIndex, $items): array {
                if (! array_key_exists($index, $byItemIndex) || blank($byItemIndex[$index])) {
                    return ['credit_line_id' => null, 'quantity' => 0];
                }

                if (! is_numeric($byItemIndex[$index]) || (int) $byItemIndex[$index] <= 0) {
                    throw new \RuntimeException('La intención fiscal contiene una asociación de reserva inválida.');
                }

                return [
                    'credit_line_id' => (int) $byItemIndex[$index],
                    'quantity' => (int) $items[$index]->quantity,
                ];
            })->all();
        }

        $legacy = $payload['credit_line_ids'] ?? [];
        if (! is_array($legacy) || $legacy === []) {
            return array_fill(0, $items->count(), ['credit_line_id' => null, 'quantity' => 0]);
        }

        $itemCountsByProduct = $items->countBy(fn (SaleItem $item) => (int) $item->product_id);

        return $items->map(function (SaleItem $item) use ($legacy, $itemCountsByProduct): array {
            $productId = (int) $item->product_id;
            $legacyId = $legacy[$productId] ?? $legacy[(string) $productId] ?? null;

            if (blank($legacyId)) {
                return ['credit_line_id' => null, 'quantity' => 0];
            }

            if (($itemCountsByProduct[$productId] ?? 0) !== 1) {
                throw new \RuntimeException('La intención fiscal histórica tiene asociaciones de reserva ambiguas y requiere revisión antes de finalizar.');
            }

            if (! is_numeric($legacyId) || (int) $legacyId <= 0) {
                throw new \RuntimeException('La intención fiscal histórica contiene una asociación de reserva inválida.');
            }

            return ['credit_line_id' => (int) $legacyId, 'quantity' => (int) $item->quantity];
        })->values()->all();
    }

    private function creditLineInvoiceAmount(mixed $lineTotal, mixed $creditQuantity, mixed $saleQuantity): string
    {
        $saleQuantity = ProductQuantityPolicy::canonical($saleQuantity);
        if (bccomp($saleQuantity, '0', ProductQuantityPolicy::SCALE) <= 0) {
            throw new \LogicException('La línea de venta vinculada a una reserva no tiene una cantidad válida.');
        }

        $amount = bcdiv(
            bcmul((string) $lineTotal, ProductQuantityPolicy::canonical($creditQuantity), 8),
            $saleQuantity,
            8,
        );

        return bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }

    private function consumeStockReservations(FiscalDocumentIntent $intent): void
    {
        StockReservation::query()
            ->where('business_id', $intent->business_id)
            ->where('source_type', 'fiscal_document_intent')
            ->where('source_id', $intent->id)
            ->where('status', 'active')
            ->update(['status' => 'consumed', 'consumed_at' => now()]);
    }

    private function releaseStockReservations(FiscalDocumentIntent $intent): void
    {
        StockReservation::query()
            ->where('business_id', $intent->business_id)
            ->where('source_type', 'fiscal_document_intent')
            ->where('source_id', $intent->id)
            ->where('status', 'active')
            ->update(['status' => 'released', 'released_at' => now()]);
    }

    private function applyCommercialEffects(FiscalDocumentIntent $intent, Sale $sale, array $payload): void
    {
        $isCreditSale = (bool) ($payload['sale']['is_credit_sale'] ?? false);
        $payments = $payload['payments'] ?? [];
        $cashAmount = $isCreditSale ? 0.0 : CashRegister::cashAmountFromPayments($payments);
        $session = $cashAmount > 0 ? $intent->cashRegisterSession()->lockForUpdate()->first() : null;
        if ($cashAmount > 0 && (! $session || $session->status !== 'open')) {
            throw new \RuntimeException('La caja reservada ya no está disponible para finalizar la venta.');
        }
        $business = Business::query()->findOrFail($sale->business_id);
        $saleItems = $sale->items()->orderBy('id')->get()->values();
        $creditLineAssociations = $this->creditLineAssociationsForItems($payload, $saleItems);
        $creditReservationPlans = $this->creditReservationPlansForItems($payload, $saleItems, $creditLineAssociations);
        if (data_get($payload, 'credit_reservation_invoice_plan.version') === CreditReservationCommercialInvoice::VERSION) {
            $this->assertReservationFiscalPayload($sale, $saleItems, $intent->fiscal_payload);
        }
        $products = [];
        $creditLines = [];
        $requestedByProduct = [];
        $availableByProduct = [];
        $reservedCreditByProduct = [];
        $requestedByCreditLine = [];

        // Acquire every relevant lock and validate aggregate quantities before any
        // stock, reservation, payment or receipt mutation is written.
        foreach ($saleItems as $itemIndex => $saleItem) {
            $product = Product::query()->where('business_id', $sale->business_id)->whereKey($saleItem->product_id)->lockForUpdate()->firstOrFail();
            $products[$itemIndex] = $product;
            $productId = (int) $product->id;
            $saleQuantity = ProductQuantityPolicy::canonical($saleItem->quantity);
            $requestedByProduct[$productId] = bcadd(
                $requestedByProduct[$productId] ?? '0',
                $saleQuantity,
                ProductQuantityPolicy::SCALE,
            );
            $availableByProduct[$productId] ??= bcadd(
                StockAvailability::availableStockExact($product, null, $sale->branch_id),
                ProductQuantityPolicy::canonical((string) StockReservation::query()
                    ->where('business_id', $intent->business_id)
                    ->where('source_type', 'fiscal_document_intent')
                    ->where('source_id', $intent->id)
                    ->where('product_id', $productId)
                    ->where('status', 'active')
                    ->sum('quantity')),
                ProductQuantityPolicy::SCALE,
            );

            $creditAssociation = $creditLineAssociations[$itemIndex] ?? ['credit_line_id' => null, 'quantity' => 0];
            $creditLineId = $creditAssociation['credit_line_id'];
            $creditQuantity = ProductQuantityPolicy::canonical($creditAssociation['quantity']);
            if (! filled($creditLineId) || bccomp($creditQuantity, '0', ProductQuantityPolicy::SCALE) === 0) {
                continue;
            }

            $creditLine = CreditReceiptLine::query()
                ->with('receipt:id,customer_id,snapshot_version')
                ->where('business_id', $sale->business_id)
                ->where('branch_id', $sale->branch_id)
                ->where('product_id', $saleItem->product_id)
                ->whereIn('status', ['pending', 'partially_invoiced'])
                ->lockForUpdate()
                ->find($creditLineId);

            $requestedByCreditLine[$creditLineId] = bcadd(
                $requestedByCreditLine[$creditLineId] ?? '0',
                $creditQuantity,
                ProductQuantityPolicy::SCALE,
            );
            if (! $creditLine
                || (int) $creditLine->receipt?->customer_id !== (int) $sale->customer_id
                || bccomp($requestedByCreditLine[$creditLineId], (string) $creditLine->qty_pending, ProductQuantityPolicy::SCALE) > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'La cantidad acumulada de la reserva ya no está disponible para finalizar la venta.']);
            }
            if (data_get($payload, 'credit_reservation_invoice_plan.version') === CreditReservationCommercialInvoice::VERSION
                && ((int) $creditLine->receipt?->snapshot_version === 1) !== (($creditReservationPlans[$itemIndex]['commercial_mode'] ?? null) === 'snapshot')) {
                throw ValidationException::withMessages(['items' => 'El modo comercial del plan v2 no coincide con la reserva.']);
            }

            $creditLines[$itemIndex] = ['line' => $creditLine, 'quantity' => $creditQuantity];
            if (Credits::reserveStockOnCreditReservations($sale->business_id)
                && bccomp((string) $creditLine->qty_reserved, '0', ProductQuantityPolicy::SCALE) > 0) {
                $reservedCreditByProduct[$productId] = bcadd(
                    $reservedCreditByProduct[$productId] ?? '0',
                    ProductQuantityPolicy::minimum($creditQuantity, $creditLine->qty_reserved),
                    ProductQuantityPolicy::SCALE,
                );
            }
        }

        if (! StockPolicy::allowsNegativeStock($business)) {
            foreach ($requestedByProduct as $productId => $requestedQuantity) {
                $availableQuantity = bcadd(
                    $availableByProduct[$productId] ?? '0',
                    (string) ($reservedCreditByProduct[$productId] ?? 0),
                    ProductQuantityPolicy::SCALE,
                );

                if (bccomp($availableQuantity, $requestedQuantity, ProductQuantityPolicy::SCALE) < 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'No hay suficiente stock disponible para finalizar la venta.']);
                }
            }
        }

        foreach ($saleItems as $itemIndex => $saleItem) {
            $product = $products[$itemIndex];
            $creditAssociation = $creditLines[$itemIndex] ?? null;

            [$previousStock, $newStock] = BranchInventory::decrease($product, $sale->branch_id, $saleItem->quantity);
            \App\Models\StockMovement::query()->create([
                'business_id' => $sale->business_id,
                'branch_id' => $sale->branch_id,
                'product_id' => $product->id,
                'type' => 'sale',
                'quantity' => ProductQuantityPolicy::signed('-'.ProductQuantityPolicy::canonical($saleItem->quantity)),
                'previous_stock' => $previousStock,
                'new_stock' => $newStock,
                'note' => stockMovementNote('sale', $sale->business_number ?: $sale->id),
                'created_by' => $sale->created_by,
            ]);

            if ($creditAssociation) {
                /** @var CreditReceiptLine $creditLine */
                $creditLine = $creditAssociation['line'];
                $creditQuantity = ProductQuantityPolicy::canonical($creditAssociation['quantity']);
                $planLine = $creditReservationPlans[$itemIndex] ?? null;
                if (($planLine['commercial_mode'] ?? null) === 'snapshot') {
                    app(CreditReservationInvoiceAllocationService::class)->persist(
                        $sale,
                        $saleItem,
                        $creditLine,
                        $planLine,
                    );
                } else {
                    $creditLine->update([
                        'qty_invoiced' => bcadd((string) $creditLine->qty_invoiced, $creditQuantity, ProductQuantityPolicy::SCALE),
                    ]);
                    $creditLine = Credits::refreshLine($creditLine->refresh());
                    Credits::refreshReceipt($creditLine->receipt);
                    CreditReceiptLineInvoice::query()->create([
                        'business_id' => $sale->business_id,
                        'credit_receipt_line_id' => $creditLine->id,
                        'sale_id' => $sale->id,
                        'sale_line_id' => $saleItem->id,
                        'quantity' => $creditQuantity,
                        'amount' => $this->creditLineInvoiceAmount($saleItem->total, $creditQuantity, $saleItem->quantity),
                    ]);
                }
            }
        }

        foreach ($payments as $payment) {
            $sale->payments()->create([
                'business_id' => $sale->business_id,
                'method' => $payment['method'],
                'amount' => round((float) $payment['amount'], 2),
                'reference' => $payment['reference'] ?? null,
                'details' => $payment['details'] ?? null,
                'cash_register_session_id' => $intent->cash_register_session_id,
            ]);
        }

        if ($cashAmount > 0 && $session) {
            CashRegister::recordMovement($session, 'sale_cash', $cashAmount, 'sale', $sale->id, stockMovementNote('sale', $sale->business_number ?: $sale->id), $sale->created_by);
        }
        if ($isCreditSale) {
            $intent->update(['credit_hold_amount' => 0]);
            AccountsReceivable::createCharge($sale, $sale->created_by);
        }

        $sale->update([
            'status' => 'completed',
            'payment_status' => $isCreditSale ? 'unpaid' : 'paid',
            'amount_paid' => $isCreditSale ? 0 : $sale->total,
            'credit_balance' => $isCreditSale ? $sale->total : 0,
            'is_credit_sale' => $isCreditSale,
            'due_date' => $isCreditSale ? ($payload['sale']['due_date'] ?? null) : null,
        ]);

        $this->markQuotationConverted($sale);
        $this->consumeStockReservations($intent);
    }

    /**
     * @return array<int, array<string, mixed>> keyed by frozen sale item index
     */
    private function creditReservationPlansForItems(array $payload, $saleItems, array $associations): array
    {
        $contract = $payload['credit_reservation_invoice_plan'] ?? null;
        if (isset($payload['reservation_invoice_version'])
            && ($contract['version'] ?? null) !== $payload['reservation_invoice_version']) {
            throw new \LogicException('La intención fiscal no contiene el plan de reserva congelado para su versión.');
        }
        if ($contract === null) {
            return [];
        }
        if (! is_array($contract) || ! in_array($contract['version'] ?? null, [1, CreditReservationCommercialInvoice::VERSION], true) || ! is_array($contract['lines'] ?? null)) {
            throw new \LogicException('La intención fiscal contiene un plan comercial de reserva inválido.');
        }
        $v2 = $contract['version'] === CreditReservationCommercialInvoice::VERSION;
        if ($v2) {
            $count = count(array_filter($associations, fn ($association) => ! empty($association['credit_line_id'])));
            if ($count === 0) {
                throw new \LogicException('La intención fiscal v2 requiere una asociación de reserva.');
            }
            $this->indexedReservationV2Lines($contract, $count);
        }

        $plans = [];
        foreach ($contract['lines'] as $line) {
            $index = $line['item_index'] ?? null;
            if (! is_array($line) || ! is_int($index) || isset($plans[$index])) {
                throw new \LogicException('La intención fiscal contiene un plan comercial de reserva inconsistente.');
            }
            $plans[$index] = $line;
        }

        foreach ($associations as $index => $association) {
            $creditLineId = $association['credit_line_id'] ?? null;
            if (! filled($creditLineId)) {
                continue;
            }
            $plan = $plans[$index] ?? null;
            $item = $saleItems[$index] ?? null;
            if (! $plan || ! $item
                || (int) ($plan['credit_line_id'] ?? 0) !== (int) $creditLineId
                || ProductQuantityPolicy::compare($plan['quantity'] ?? null, $association['quantity'] ?? null) !== 0
                || (int) ($plan['product_id'] ?? 0) !== (int) $item->product_id) {
                throw new \LogicException('El plan comercial fiscal no coincide con las líneas de reserva.');
            }
            if (($plan['commercial_mode'] ?? null) === 'snapshot') {
                if ($v2) {
                    if (($plan['commercial_contract_version'] ?? null) !== CreditReservationCommercialInvoice::VERSION) {
                        throw new \LogicException('Falta la versión comercial en una línea de reserva fiscal.');
                    }
                    CreditReservationCommercialInvoice::assertMatchesSaleItem($plan, $item);
                } else {
                    if (isset($plan['commercial_contract_version']) && $plan['commercial_contract_version'] !== 1) {
                        throw new \LogicException('Un plan fiscal v1 no admite otra versión de línea.');
                    }
                    $this->assertSnapshotPlanMatchesSaleItem($plan, $item);
                }
            } elseif ($v2 && ($plan['commercial_mode'] ?? null) !== 'historical') {
                throw new \LogicException('El modo de una línea de reserva fiscal v2 no es válido.');
            }
        }

        return $plans;
    }

    private function createFinalSale(FiscalDocumentIntent $intent, array $payload, string $certificationStatus = 'certified'): Sale
    {
        $header = $payload['sale'] ?? [];
        if (! is_array($header) || $header === []) {
            throw new \LogicException('La intención fiscal no contiene una operación de venta finalizable.');
        }

        $sale = Sale::query()->create([
            ...$header,
            'business_id' => $intent->business_id,
            'branch_id' => $intent->branch_id,
            'business_number' => $header['business_number'] ?? BusinessCounter::next($intent->business_id, 'sales'),
            'status' => 'fiscal_pending',
            'payment_status' => 'pending',
            'amount_paid' => 0,
            'credit_balance' => 0,
            'fel_internal_reference' => $intent->internal_reference,
            'certification_status' => $certificationStatus,
            'fel_status' => strtoupper($certificationStatus),
        ]);

        foreach (($payload['items'] ?? []) as $item) {
            $sale->items()->create([
                ...$item,
                'business_id' => $intent->business_id,
            ]);
        }

        return $sale->refresh();
    }

    private function attachCertificationToSale(FiscalDocumentIntent $intent, Sale $sale): void
    {
        $ids = $this->invoiceService->extractCertificationIdentifiers($intent->certificationResponseForFinalization());
        $document = ElectronicDocument::query()
            ->where('business_id', $sale->business_id)
            ->where('sale_id', $sale->id)
            ->lockForUpdate()
            ->first() ?: new ElectronicDocument([
                'business_id' => $sale->business_id,
                'sale_id' => $sale->id,
                'provider' => $intent->provider,
                'environment' => $intent->environment,
                'document_type' => $intent->document_type,
                'created_by' => $intent->created_by,
            ]);

        $document->fill([
            'internal_reference' => $intent->internal_reference,
            'status' => 'certified',
            'uuid' => $ids['uuid'] ?? $document->uuid,
            'series' => $ids['series'] ?? $document->series,
            'number' => $ids['number'] ?? $document->number,
            'certification_date' => $ids['certification_date'] ?? $intent->certified_at,
            'issued_at' => $this->frozenIssuedAt($intent),
            'request_payload' => $document->request_payload ?? $intent->fiscal_payload,
            'fiscal_identity' => $document->fiscal_identity ?? FelPrintIdentity::forIntent($intent, $ids, $document),
            'xml_base64' => $intent->xmlForFinalization(
                $document->xml_base64,
                $intent->fiscal_identity_context['review_xml_base64'] ?? null,
            ),
            'response_payload' => $intent->provider_response,
            'error_message' => null,
        ])->save();

        $sale->update([
            'electronic_document_id' => $document->id,
            'certification_status' => 'certified',
            'fel_status' => 'CERTIFIED',
            'fel_internal_reference' => $intent->internal_reference,
            'fel_uuid' => $document->uuid,
            'fel_series' => $document->series,
            'fel_number' => $document->number,
            'fel_certified_at' => $document->certification_date,
            'fel_issued_at' => $document->issued_at,
            'fel_raw_response' => $intent->provider_response,
        ]);
    }

    private function markQuotationConverted(Sale $sale): void
    {
        if (! $sale->quotation_id) {
            return;
        }

        $quotation = Quotation::query()
            ->where('business_id', $sale->business_id)
            ->lockForUpdate()
            ->findOrFail($sale->quotation_id);

        if ($quotation->status === Quotation::CONVERTED) {
            if ($quotation->convertedSale()->whereKey($sale->id)->exists()) {
                return;
            }
            throw new \LogicException('La cotización ya fue utilizada por otra venta.');
        }
        if ($quotation->status !== Quotation::OPEN) {
            throw new \LogicException('La cotización ya no puede finalizarse como venta.');
        }

        $quotation->update(['status' => Quotation::CONVERTED, 'converted_at' => now()]);
    }

    private function withProviderLock(FiscalDocumentIntent $intent, callable $operation): FiscalDocumentIntent
    {
        $connection = DB::connection();
        // RefreshDatabase wraps fixtures in one transaction. Durability tests use committed fixtures instead.
        $fixtureTransaction = app()->runningUnitTests() && $connection->transactionLevel() === 1
            && app()->bound('db.transactions')
            && app('db.transactions') instanceof \Illuminate\Foundation\Testing\DatabaseTransactionsManager;
        if ($connection->getDriverName() !== 'pgsql' || ($connection->transactionLevel() !== 0 && ! $fixtureTransaction)) {
            throw new \LogicException('La comunicación FEL requiere PostgreSQL y una intención confirmada localmente.');
        }

        $pdo = $connection->getPdo();
        $key = 'fel-certification:'.$intent->id;
        $localKey = spl_object_id($pdo).':'.$key;
        $statement = $pdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))::int');
        if (isset(self::$activeDispatchLocks[$localKey]) || ! $statement->execute([$key]) || (int) $statement->fetchColumn() !== 1) {
            return $intent->refresh();
        }

        self::$activeDispatchLocks[$localKey] = true;
        try {
            return $operation();
        } finally {
            unset(self::$activeDispatchLocks[$localKey]);
            try {
                $pdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$key]);
            } catch (\PDOException) {
                // PostgreSQL releases session locks when the connection is lost.
            }
        }
    }

    private function claimForCertification(FiscalDocumentIntent $intent): ?FiscalDocumentIntent
    {
        return DB::transaction(function () use ($intent) {
            $locked = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if ($locked->status !== FiscalDocumentIntent::PENDING) {
                return null;
            }
            if (! $locked->certification_send_ready) {
                $this->markUnknown($locked, 'legacy_dispatch_unverified', 'No existe constancia del envío de esta intención histórica.');
                return null;
            }

            $reference = $this->providerInternalReference($locked);
            $date = data_get($locked->fiscal_payload, 'Header.IssuedDateTime');
            if (blank($reference) || ! is_string($date) || blank($date)) {
                $this->requireManualReview($locked, 'Falta la referencia o fecha de emisión. La certificación no se envió.');
                return null;
            }
            $locked->update([
                'status' => FiscalDocumentIntent::UNKNOWN,
                'certification_send_ready' => false,
                'certification_dispatched_at' => now(),
                'certification_dispatch' => [
                    'provider' => $locked->provider,
                    'environment' => $locked->environment,
                    'reference' => $reference,
                    'issued_date' => $date,
                    'issuer' => DigifactNit::clean(data_get($locked->fiscal_payload, 'Seller.TaxID')),
                    'payload_sha256' => hash('sha256', json_encode($locked->fiscal_payload, JSON_THROW_ON_ERROR)),
                ],
                'next_reconciliation_at' => now()->addMinutes(5),
                'last_reconciliation_result' => ['outcome' => 'dispatch_reserved'],
            ]);

            return $locked;
        });
    }

    private function assertProviderIdentity(FiscalDocumentIntent $intent): void
    {
        $settings = $intent->business?->tenantFelSetting;
        $issuer = $intent->certification_dispatch['issuer'] ?? DigifactNit::clean(data_get($intent->fiscal_payload, 'Seller.TaxID'));
        if ($intent->provider !== 'digifact' || ($settings && (
            $intent->provider !== $settings->provider || $intent->environment !== $settings->environment
            || ($issuer !== '' && DigifactNit::normalizeIssuerTaxId($issuer) !== DigifactNit::normalizeIssuerTaxId($settings->issuer_tax_id))
        ))) {
            throw new FelException('El emisor, proveedor o ambiente actual no coincide con la intención fiscal original.');
        }
    }

    public function hasVerifiedRecovery(FiscalDocumentIntent $intent): bool
    {
        if (data_get($intent->last_reconciliation_result, 'outcome') === 'manual_retry_certified') {
            $context = $intent->fiscal_identity_context ?? [];
            $xml = $context['certified_xml_base64'] ?? null;
            $document = $intent->finalizedSale?->electronicDocument;
            if (! is_string($xml) || $document?->xml_base64 !== $xml) {
                return false;
            }
            $identity = FelPrintIdentity::capture($intent->fiscal_payload ?? [], $context, (string) $document->uuid, $xml);

            return ($identity['xml_sha256'] ?? null) === data_get($context, 'snapshot.xml_sha256')
                && $this->verifiedRetryXml($identity, ['series' => $document->series, 'number' => $document->number]);
        }
        $evidence = data_get($intent->last_reconciliation_result, 'response');
        $reference = $intent->certification_dispatch['reference'] ?? $this->providerInternalReference($intent);

        return is_array($evidence) && DigifactReconciliationService::verifiesFrozenDocument(
            $evidence, $intent->fiscal_payload ?? [], $reference,
        );
    }

    private function providerInternalReference(FiscalDocumentIntent $intent): string
    {
        $reference = data_get($intent->fiscal_payload, 'AdditionalDocumentInfo.AdditionalInfo.0.Code');

        return is_string($reference) && $reference !== ''
            ? $reference
            : $intent->internal_reference;
    }

    private function frozenIssuedDate(FiscalDocumentIntent $intent): Carbon|string
    {
        $issuedDate = data_get($intent->fiscal_payload, 'Header.IssuedDateTime');

        return is_string($issuedDate) && $issuedDate !== ''
            ? $issuedDate
            : $intent->created_at;
    }

    private function frozenIssuedAt(FiscalDocumentIntent $intent): Carbon
    {
        $issuedDate = $this->frozenIssuedDate($intent);

        return ($issuedDate instanceof Carbon
            ? $issuedDate->copy()
            : Carbon::parse($issuedDate))
            ->utc();
    }

    private function recordCertificationFailure(FiscalDocumentIntent $intent, FelException $exception): FiscalDocumentIntent
    {
        // A provider business rejection includes a structured provider response. All
        // transport/protocol/auth ambiguity remains unknown and is reconciled first.
        if ($exception instanceof FelProviderRejectedException) {
            return DB::transaction(fn () => $this->recordRejection($intent, $exception));
        }

        return $this->markUnknown($intent, 'certification_ambiguous', $exception->getMessage(), $exception->responsePayload(), fromDispatch: true);
    }

    private function recordRejection(FiscalDocumentIntent $intent, FelProviderRejectedException $exception): FiscalDocumentIntent
    {
        $intent = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
        if ($intent->status !== FiscalDocumentIntent::UNKNOWN) {
            return $intent;
        }
        $intent->update([
            'status' => FiscalDocumentIntent::REJECTED,
            'provider_response' => $exception->responsePayload(),
            ...($intent->certification_dispatched_at ? ['certification_dispatch_response' => $exception->responsePayload()] : []),
            'last_reconciliation_error' => $exception->getMessage(),
        ]);
        $this->releaseStockReservations($intent);

        // A late rejection preserves a sale that has already been accepted with a provisional receipt.
        if ($intent->provisional_accepted_at && $intent->finalized_sale_id) {
            FelIncident::query()->firstOrCreate([
                'business_id' => $intent->business_id,
                'sale_id' => $intent->finalized_sale_id,
                'internal_reference' => $intent->internal_reference,
                'type' => 'provisional_certification_rejected',
            ], [
                'severity' => 'critical',
                'status' => 'open',
                'message' => 'Digifact rechazó una certificación después de aceptar una constancia provisional; requiere revisión fiscal.',
                'metadata' => ['intent_id' => $intent->id, 'reason_code' => 'provider_rejected_after_provisional'],
                'created_by' => $intent->provisional_accepted_by,
            ]);
        }
        $routePlan = RouteFelCorrectionPlan::query()->where('fiscal_document_intent_id', $intent->id)->first(['id']);
        if ($routePlan) {
            FelIncident::query()->firstOrCreate([
                'business_id' => $intent->business_id,
                'sale_id' => $intent->finalized_sale_id,
                'internal_reference' => $intent->internal_reference,
                'type' => 'route_fiscal_replacement_rejected',
            ], [
                'severity' => 'critical', 'status' => 'open', 'created_by' => $intent->created_by,
                'message' => 'El reemplazo de ruta fue rechazado. Requiere resolución fiscal sobre la misma venta e intención.',
                'metadata' => ['intent_id' => $intent->id, 'route_fel_correction_plan_id' => $routePlan->id],
            ]);
        }

        OperationsLog::event('fel.certification.rejected', $intent->business_id, [
            'branch_id' => $intent->branch_id,
            'intent_id' => $intent->id,
            'document_type' => $intent->document_type,
            'operation_type' => $intent->operation_type,
            'status' => FiscalDocumentIntent::REJECTED,
            'reason_code' => 'provider_rejected',
            'provider' => $intent->provider,
        ]);
        return $intent->refresh();
    }

    private function markUnknown(FiscalDocumentIntent $intent, string $reason, ?string $error, ?array $snapshot = null, bool $fromDispatch = false, array $details = []): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($intent, $reason, $error, $snapshot, $fromDispatch, $details) {
            $intent = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if (! in_array($intent->status, [FiscalDocumentIntent::PENDING, FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE], true)) {
                return $intent;
            }
            $previous = $intent->last_reconciliation_result ?? [];
            $technical = ! $fromDispatch && in_array($reason, ['unavailable', 'reconciliation_unavailable', 'daily_unavailable', 'ambiguous'], true);
            $failures = $technical ? min(6, (int) ($previous['consecutive_technical_failures'] ?? 0) + 1) : 0;
            $next = $this->nextReconciliationAt($intent, $intent->negative_reconciliation_count);
            if ($technical && $next !== null) {
                $next = $next->max(now()->addMinutes(min(120, 5 * (2 ** ($failures - 1)))));
            }
            $intent->update([
                'status' => FiscalDocumentIntent::UNKNOWN,
                'next_reconciliation_at' => $next,
                'last_reconciliation_error' => $error,
                'last_reconciliation_result' => [
                    ...$previous,
                    'outcome' => $reason, 'at' => now()->toIso8601String(),
                    'consecutive_technical_failures' => $failures,
                    ...($fromDispatch ? ['initial_dispatch_failure' => [
                        'reason' => $reason,
                        'transport' => $error && preg_match('/timed?\s*out|timeout|tiempo de espera/i', $error) ? 'timeout' : 'unconfirmed',
                        'at' => now()->toIso8601String(),
                    ]] : $details),
                ],
                ...($fromDispatch ? [] : ['last_reconciliation_at' => now()]),
                'provider_response' => $snapshot ?: $intent->provider_response,
                ...($fromDispatch && $snapshot && $intent->certification_dispatched_at ? ['certification_dispatch_response' => $snapshot] : []),
            ]);

            OperationsLog::event('fel.certification.unknown', $intent->business_id, [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'document_type' => $intent->document_type,
                'operation_type' => $intent->operation_type,
                'status' => FiscalDocumentIntent::UNKNOWN,
                'reason_code' => $reason,
                'provider' => $intent->provider,
            ]);

            return $intent->refresh();
        });
    }

    private function hasAuthorizationUuidDiscrepancy(FiscalDocumentIntent $intent, string $providerUuid): bool
    {
        if ($intent->operation_type !== 'certify_existing_sale') {
            return false;
        }

        $sale = $intent->finalizedSale()->with('electronicDocument')->first();
        $persistedUuid = trim((string) ($sale?->electronicDocument?->uuid ?: $sale?->fel_uuid));
        $providerUuid = trim($providerUuid);

        if ($persistedUuid === '' || $providerUuid === '') {
            return false;
        }

        return ! $this->authorizationUuidsMatch($persistedUuid, $providerUuid);
    }

    private function authorizationUuidsMatch(string $persistedUuid, string $providerUuid): bool
    {
        $uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

        return preg_match($uuidPattern, $persistedUuid) === 1
            && preg_match($uuidPattern, $providerUuid) === 1
            && hash_equals(strtoupper($persistedUuid), strtoupper($providerUuid));
    }

    private function recordValidNegative(FiscalDocumentIntent $intent, array $result): FiscalDocumentIntent
    {
        return DB::transaction(function () use ($intent, $result) {
            $intent = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if (! in_array($intent->status, [FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE], true)) {
                return $intent;
            }
            $previous = $intent->last_reconciliation_result ?? [];
            $lastNegative = isset($previous['last_valid_negative_at'])
                ? Carbon::parse($previous['last_valid_negative_at']) : null;
            $independent = ! $lastNegative || $lastNegative->lte(now()->subMinutes(5));
            $count = min(3, $intent->negative_reconciliation_count + (int) $independent);
            $next = $this->nextReconciliationAt($intent, $count);
            $intent->update([
                'status' => FiscalDocumentIntent::UNKNOWN,
                'negative_reconciliation_count' => $count,
                'last_reconciliation_at' => now(),
                'next_reconciliation_at' => $next,
                'last_reconciliation_result' => [
                    ...$previous,
                    'outcome' => $count >= 3 ? 'manual_review_required' : ($independent ? 'not_found' : 'negative_interval_not_met'),
                    'response' => $result,
                    'consecutive_technical_failures' => 0,
                    'last_valid_negative_at' => $independent ? now()->toIso8601String() : $previous['last_valid_negative_at'],
                ],
                'last_reconciliation_error' => $count >= 3 ? 'La ausencia por referencia no autoriza reenviar. Se requiere revisión fiscal.' : null,
            ]);

            OperationsLog::event('fel.reconciliation.not_found', $intent->business_id, [
                'branch_id' => $intent->branch_id,
                'intent_id' => $intent->id,
                'document_type' => $intent->document_type,
                'operation_type' => $intent->operation_type,
                'status' => FiscalDocumentIntent::UNKNOWN,
                'attempt' => $count,
                'reason_code' => 'provider_not_found',
            ]);

            return $intent->refresh();
        });
    }

    private function requireManualReview(FiscalDocumentIntent $intent, string $reason): FiscalDocumentIntent
    {
        $intent->update([
            'status' => FiscalDocumentIntent::UNKNOWN,
            'certification_send_ready' => false,
            'next_reconciliation_at' => null,
            'last_reconciliation_result' => [...($intent->last_reconciliation_result ?? []), 'outcome' => 'manual_review_required'],
            'last_reconciliation_error' => $reason,
        ]);

        return $intent->refresh();
    }

    private function nextReconciliationAt(FiscalDocumentIntent $intent, int $negativeCount): ?Carbon
    {
        $scheduled = match ($negativeCount) {
            0 => $intent->created_at->copy()->addMinutes(5),
            1 => $intent->created_at->copy()->addMinutes(30),
            2 => $intent->created_at->copy()->addHours(2),
            default => null,
        };

        if ($scheduled === null) {
            return null;
        }

        return $scheduled->isFuture() ? $scheduled : now()->addMinutes(5);
    }
}
