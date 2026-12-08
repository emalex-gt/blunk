<?php

namespace App\Services\Fel;

use App\Models\ElectronicDocument;
use App\Models\FelCancellationEvent;
use App\Models\FelCancellationRequest;
use App\Models\RouteFelCorrectionPlan;
use App\Models\User;
use App\Services\Fel\Providers\Digifact\DigifactCancellationResponse;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNucJsonBuilder;
use App\Support\CashRegister;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDO;
use Throwable;

/**
 * Persists a cancellation lifecycle before the provider is contacted.
 *
 * The finalizer consumes fiscal confirmation in a separate transaction.
 */
class FelCancellationRequestService
{
    private static array $dispatchLocks = [];

    public function __construct(
        private readonly DigifactInvoiceService $invoiceService,
        private readonly FelCancellationBranchResolver $branches,
    ) {
    }

    public function request(ElectronicDocument $document, string $reason, ?int $requestedBy = null): FelCancellationRequest
    {
        return $this->requestWithPurpose($document, $reason, $requestedBy, null);
    }

    public function requestForRouteCorrection(RouteFelCorrectionPlan $plan, User $actor): FelCancellationRequest
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new \LogicException('Guarda el plan fiscal antes de iniciar la comunicación con Digifact.');
        }
        $document = ElectronicDocument::query()->where('business_id', $plan->business_id)->findOrFail($plan->electronic_document_id);

        return $this->requestWithPurpose($document, $plan->reason, $actor->id, $plan->id);
    }

    public function validateRouteCorrectionOrigin(ElectronicDocument $document, User $actor, string $reason): array
    {
        $this->assertCanSend($document, $actor, planningRouteCorrection: true);
        return FelCancellationDiagnostics::sanitize($this->invoiceService->buildCancellationPayload($document, $reason));
    }

    private function requestWithPurpose(ElectronicDocument $document, string $reason, ?int $requestedBy, ?int $planId): FelCancellationRequest
    {
        [$request, $attempt] = $this->createOrFind($document, $reason, $requestedBy, $planId);

        // Unknown outcomes are intentionally never retried automatically.
        // Replays of every other state are likewise reads of the same durable
        // operation, not another provider cancellation.
        if (! $attempt) {
            return $request;
        }

        $result = $this->withDispatchLock($request, fn (PDO $pdo) => $this->send($request, $attempt, $pdo));

        return $this->completeConfirmedContingency($result, $requestedBy);
    }

    public function markManualResolutionRequired(FelCancellationRequest $request, string $error): FelCancellationRequest
    {
        return DB::transaction(function () use ($request, $error) {
            $locked = FelCancellationRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($locked->status === FelCancellationRequest::CONFIRMED && ! $locked->finalized_at) {
                $locked->update([
                    'status' => FelCancellationRequest::MANUAL_RESOLUTION_REQUIRED,
                    'last_error' => $error,
                    'resolved_at' => now(),
                ]);
            }

            return $locked->refresh();
        });
    }

    /** @return array{FelCancellationRequest, ?FelCancellationEvent} */
    private function createOrFind(ElectronicDocument $document, string $reason, ?int $requestedBy, ?int $planId): array
    {
        try {
            return DB::transaction(function () use ($document, $reason, $requestedBy, $planId) {
                $lockedDocument = ElectronicDocument::query()
                    ->with(['business', 'sale'])
                    ->lockForUpdate()
                    ->findOrFail($document->id);

                $existing = FelCancellationRequest::query()
                    ->where('electronic_document_id', $lockedDocument->id)
                    ->first();

                if ($existing) {
                    if ($planId !== null && (int) $existing->route_fel_correction_plan_id !== $planId) {
                        throw new FelException('La anulación existente corresponde a otro propósito.');
                    }
                    return [$existing, null];
                }

                $plan = RouteFelCorrectionPlan::query()->where('electronic_document_id', $lockedDocument->id)->first();
                if ($plan?->id !== $planId || ($plan && ((int) $plan->sale_id !== (int) $lockedDocument->sale_id
                    || (int) $plan->business_id !== (int) $lockedDocument->business_id || $plan->reason !== $reason))) {
                    throw new FelException('La anulación debe continuar desde el plan de corrección de rutas.');
                }

                if (! $lockedDocument->sale_id || ! $lockedDocument->business_id || ! filled($lockedDocument->uuid)) {
                    throw new FelException('No existe evidencia fiscal suficiente para solicitar la anulación.');
                }

                $actor = User::query()->find($requestedBy);
                abort_unless($actor && Permissions::userHas($actor, Permissions::SALES_CANCEL), 403);
                $this->assertCanSend($lockedDocument, $actor, routePlan: $plan);
                $payload = $this->invoiceService->buildCancellationPayload($lockedDocument, $reason);
                if ($plan && $plan->commercial_snapshot['cancellation_payload'] != FelCancellationDiagnostics::sanitize($payload)) {
                    throw new FelException('La identidad fiscal original cambió desde que se guardó el plan.');
                }
                $request = FelCancellationRequest::query()->create([
                    'business_id' => $lockedDocument->business_id,
                    'sale_id' => $lockedDocument->sale_id,
                    'electronic_document_id' => $lockedDocument->id,
                    'requested_by' => $requestedBy,
                    'route_fel_correction_plan_id' => $planId,
                    'provider' => $lockedDocument->provider,
                    'environment' => $lockedDocument->environment,
                    'uuid' => $lockedDocument->uuid,
                    'reason' => $reason,
                    'status' => FelCancellationRequest::PENDING,
                    'request_payload' => FelCancellationDiagnostics::sanitize($payload),
                ]);

                return [$request, $this->event($request, 'attempt_started', $requestedBy, ['recovery' => false, 'tracks_dispatch' => true])];
            });
        } catch (QueryException $exception) {
            // The unique indexes are the final concurrency guard if a second
            // worker races before it can lock the document row.
            $existing = FelCancellationRequest::query()
                ->where('electronic_document_id', $document->id)
                ->first();

            if ($existing) {
                return [$existing, null];
            }

            throw $exception;
        }
    }

    public function recordEvidence(FelCancellationRequest $request, User $actor, array $evidence, UploadedFile $file): FelCancellationEvent
    {
        abort_unless($actor->is_super_admin, 403);

        $mime = $file->isValid() ? $file->getMimeType() : null;
        if (! in_array($mime, ['application/pdf', 'image/png', 'image/jpeg'], true)
            || $file->getSize() <= 0 || $file->getSize() > 2 * 1024 * 1024) {
            throw ValidationException::withMessages(['document' => 'Adjunta un PDF, PNG o JPEG de hasta 2 MiB.']);
        }
        $bytes = $file->get();
        $evidence['document_mime'] = $mime;
        $evidence['document_sha256'] = hash('sha256', $bytes);
        $evidence['document_size'] = strlen($bytes);

        $persist = fn () => DB::transaction(function () use ($request, $actor, $evidence, $bytes) {
            $locked = $this->lockRecoverable($request);
            $context = $this->attemptContext($locked);
            $this->assertEvidenceAllowsRecovery($locked, $evidence, $context);
            $observedAt = CarbonImmutable::parse($evidence['observed_at'], 'America/Guatemala')->utc();
            if ($observedAt->isFuture() || $observedAt->lt($context['since']->copy()->startOfSecond())) {
                throw ValidationException::withMessages(['evidence' => 'La consulta externa debe haberse realizado después de la última actividad fiscal de este intento.']);
            }
            $identity = $this->frozenIdentity($locked);
            $certifiedTotal = data_get($locked->electronicDocument->request_payload, 'Totals.GrandTotal.InvoiceTotal', $locked->sale->total);
            if (strtoupper($evidence['uuid']) !== strtoupper($locked->uuid)
                || $evidence['environment'] !== $locked->environment
                || $this->taxId($evidence['issuer']) !== $this->taxId($identity['Taxid'])
                || $this->taxId($evidence['receiver']) !== $this->taxId($identity['IdReceptor'])
                || ! is_numeric($certifiedTotal)
                || bccomp($evidence['total'], (string) $certifiedTotal, 2) !== 0
                || bccomp((string) $certifiedTotal, (string) $locked->sale->total, 2) !== 0) {
                throw ValidationException::withMessages(['evidence' => 'La evidencia fiscal no coincide con el DTE original.']);
            }

            if (($evidence['source'] === 'sat_verifier' && $locked->environment !== 'production')
                || ($evidence['outcome'] === 'active'
                    && ($evidence['source'] !== 'digifact_support' || ! ($evidence['prior_attempt_closed'] ?? false)))) {
                throw ValidationException::withMessages(['evidence' => 'Para autorizar otro envío se requiere confirmación de Digifact de que el DTE sigue vigente y el intento anterior terminó.']);
            }

            if ($evidence['outcome'] === 'active' && $locked->events()->where('kind', 'evidence_approved')
                ->where('data->document_sha256', $evidence['document_sha256'])->exists()) {
                throw ValidationException::withMessages(['evidence' => 'El documento ya respaldó una autorización anterior. Adjunta el resultado de una nueva verificación.']);
            }

            if ($evidence['outcome'] === 'cancelled') {
                $cancelledAt = CarbonImmutable::parse($evidence['cancelled_at'], 'America/Guatemala');
                $issuedAt = CarbonImmutable::parse($identity['FechaEmisionDocumentoAnular'], 'America/Guatemala');
                if ($cancelledAt->lt($issuedAt) || $cancelledAt->gt($observedAt)) {
                    throw ValidationException::withMessages(['evidence' => 'La fecha de anulación debe estar entre la emisión y la verificación externa.']);
                }
                $evidence['cancelled_at'] = $cancelledAt->utc()->toIso8601String();
            }

            $this->archiveHistoricalResult($locked);

            $evidence['observed_at'] = $observedAt->toIso8601String();
            $evidence['attempt_id'] = $context['id'];
            $evidence['attempt_phase'] = $context['phase'];
            $evidence['provider'] = $locked->provider;
            $evidence['issued_at'] = $identity['FechaEmisionDocumentoAnular'];

            return $this->event($locked, 'evidence_recorded', $actor->id, $evidence, base64_encode($bytes));
        });

        return $evidence['outcome'] === 'unresolvable' ? $this->withDispatchLock($request, $persist) : $persist();
    }

    public function approveEvidence(FelCancellationRequest $request, User $actor, int $evidenceId, string $reference, string $reviewNote): FelCancellationRequest
    {
        abort_unless($actor->is_super_admin, 403);

        $result = $this->withDispatchLock($request, fn (PDO $pdo) => $this->approveWithDispatchLock($request, $actor, $evidenceId, $reference, $reviewNote, $pdo));

        return $this->completeConfirmedContingency($result, $actor->id);
    }

    public function retryToken(FelCancellationRequest $request, array $context): ?string
    {
        if ($request->confirmed_at || $request->finalized_at || $context['technical_notice'] !== null
            || ! config('digifact.cancel_invoice_enabled')) {
            return null;
        }

        $rejected = $request->status === FelCancellationRequest::REJECTED
            && ! $context['reported_already_cancelled']
            && $context['result_kind'] === 'rejection'
            && DigifactCancellationResponse::isRejectionHttpStatus($context['http_status']);
        $undispatched = $request->status === FelCancellationRequest::PENDING
            && $context['phase'] === 'reserved' && $context['tracks_dispatch'] && ! $context['requires_external_proof'];
        if ((! $rejected && ! $undispatched) || $this->latestImpossibilityEvidence($request)) {
            return null;
        }
        $latestEvidence = $request->events()->where('kind', 'evidence_recorded')->latest('id')->first(['id', 'data']);
        if (data_get($latestEvidence?->data, 'outcome') === 'cancelled'
            && data_get($latestEvidence?->data, 'attempt_id') === $context['id']) {
            return null;
        }

        return hash('sha256', json_encode([$request->id, $request->status, $context['id'], $context['activity_id'], $latestEvidence?->id], JSON_THROW_ON_ERROR));
    }

    public function retry(FelCancellationRequest $request, User $actor, string $token, string $note): FelCancellationRequest
    {
        abort_unless($actor->is_super_admin, 403);

        $result = $this->withDispatchLock($request, function (PDO $pdo) use ($request, $actor, $token, $note) {
            [$locked, $attempt] = DB::transaction(function () use ($request, $actor, $token, $note) {
                $locked = $this->lockRecoverable($request);
                $context = $this->attemptContext($locked);
                $expected = $this->retryToken($locked, $context);
                if ($expected === null || ! hash_equals($expected, $token) || mb_strlen(trim($note)) < 15) {
                    throw ValidationException::withMessages(['retry' => 'El intento cambió o requiere conciliación. Actualiza la solicitud antes de continuar.']);
                }
                $document = $locked->electronicDocument->setRelation('sale', $locked->sale);
                $this->assertCanSend($document, $actor, retry: $locked);
                $this->buildPayload($locked, $document, recovery: true);
                $this->archiveHistoricalResult($locked);

                return [$locked, $this->reserveRetry($locked, $actor, $context, [
                    'retry_basis' => $context['phase'] === 'reserved' ? 'undispatched_attempt' : 'explicit_rejection',
                    'review_note' => $note,
                ])];
            });

            return $this->send($locked, $attempt, $pdo);
        });

        return $this->completeConfirmedContingency($result, $actor->id);
    }

    private function completeConfirmedContingency(FelCancellationRequest $request, ?int $actorId): FelCancellationRequest
    {
        if ($request->hasContingencyReversal() && $request->canFinalizeLocally() && ! $request->finalized_at) {
            // The provider confirmation was committed before this fiscal-only transaction.
            try {
                app(FelCancellationFinalizer::class)->finalize($request, User::query()->findOrFail($actorId), (int) $request->business_id);
            } catch (Throwable $exception) {
                $diagnostic = $exception instanceof QueryException
                    ? 'SQLSTATE '.($exception->errorInfo[0] ?? $exception->getCode())
                    : FelCancellationDiagnostics::sanitize($exception->getMessage());
                Log::warning('Confirmed FEL contingency requires local completion', [
                    'request_id' => $request->id, 'exception' => $exception::class, 'diagnostic' => $diagnostic,
                ]);
                try {
                    FelCancellationRequest::query()->whereKey($request->id)->whereNull('finalized_at')
                        ->whereNull('finalization_error')->update(['finalization_error' => $diagnostic]);
                } catch (QueryException $persistenceError) {
                    Log::warning('FEL local completion diagnostic was not saved', [
                        'request_id' => $request->id, 'sqlstate' => $persistenceError->errorInfo[0] ?? $persistenceError->getCode(),
                    ]);
                }
            }

            return $request->refresh();
        }

        return $request;
    }

    private function approveWithDispatchLock(FelCancellationRequest $request, User $actor, int $evidenceId, string $reference, string $reviewNote, PDO $pdo): FelCancellationRequest
    {
        [$locked, $attempt] = DB::transaction(function () use ($request, $actor, $evidenceId, $reference, $reviewNote) {
            $locked = $this->lockRecoverable($request);
            $evidence = $locked->events()->latest('id')->first();
            if (! $evidence || $evidence->id !== $evidenceId || $evidence->kind !== 'evidence_recorded'
                || (config('digifact.cancel_invoice_require_second_admin') && (int) $evidence->actor_id === (int) $actor->id)
                || ($evidence->data['reference'] ?? null) !== $reference || mb_strlen(trim($reviewNote)) < 15
                || ! in_array($evidence->data['outcome'], ['cancelled', 'active'], true)) {
                throw ValidationException::withMessages(['evidence' => 'La revisión requiere evidencia vigente y una confirmación documentada. Si la doble aprobación está activa debe intervenir otro Super Admin.']);
            }
            $this->evidenceDocument($locked, $evidence->id, $actor);
            $context = $this->attemptContext($locked);
            $this->assertEvidenceAllowsRecovery($locked, $evidence->data, $context);
            $observedAt = CarbonImmutable::parse($evidence->data['observed_at']);
            if ($evidence->data['attempt_id'] !== $context['id']
                || $evidence->data['attempt_phase'] !== $context['phase']
                || $observedAt->lt($context['since']->copy()->startOfSecond())
                || ($evidence->data['outcome'] === 'active' && $observedAt->lt(now()->subMinutes(15)))) {
                throw ValidationException::withMessages(['evidence' => 'La evidencia quedó obsoleta. Registra una nueva verificación del intento actual.']);
            }
            if ($evidence->data['outcome'] === 'active') {
                $this->assertCanSend($locked->electronicDocument->setRelation('sale', $locked->sale), $actor, retry: $locked);
            }

            $this->event($locked, 'evidence_approved', $actor->id, [
                'evidence_id' => $evidence->id, 'document_sha256' => $evidence->data['document_sha256'],
                'review_note' => $reviewNote, 'self_review' => (int) $evidence->actor_id === (int) $actor->id,
            ]);
            if ($evidence->data['outcome'] === 'cancelled') {
                $this->supersedeReservation($locked, $actor, $context);
                $locked->update([
                    'status' => FelCancellationRequest::CONFIRMED,
                    'confirmed_at' => CarbonImmutable::parse($evidence->data['cancelled_at'])->utc(),
                    'resolved_at' => now(),
                    'last_error' => null,
                    'recovery_confirmation' => ['evidence' => ['source' => $evidence->data['source'], 'evidence_event_id' => $evidence->id,
                        'reference' => $reference, 'uuid' => $locked->uuid, 'cancelled_at' => $evidence->data['cancelled_at']]],
                ]);

                return [$locked, null];
            }

            return [$locked, $this->reserveRetry($locked, $actor, $context, [
                'retry_basis' => 'verified_external_evidence', 'evidence_id' => $evidence->id,
            ])];
        });

        return $attempt ? $this->send($locked, $attempt, $pdo) : $locked;
    }

    public function latestImpossibilityEvidence(FelCancellationRequest $request): ?FelCancellationEvent
    {
        return $request->events()->where('kind', 'evidence_recorded')->where('data->outcome', 'unresolvable')
            ->latest('id')->first(['id', 'data', 'created_at']);
    }

    private function assertEvidenceAllowsRecovery(FelCancellationRequest $request, array $evidence, array $context): void
    {
        if ($evidence['outcome'] !== 'active') {
            return;
        }
        if ($context['technical_notice'] !== null) {
            throw ValidationException::withMessages([
                'evidence' => 'Digifact informó que el documento ya está anulado. Para resolver una evidencia de vigencia contradictoria se requiere una aclaración verificable de Digifact.',
            ]);
        }
        $impossibility = $this->latestImpossibilityEvidence($request);
        if ($impossibility && (
            $evidence['source'] !== 'digifact_support'
            || (int) ($evidence['clarifies_event_id'] ?? 0) !== $impossibility->id
            || $evidence['document_sha256'] === $impossibility->data['document_sha256']
            || CarbonImmutable::parse($evidence['observed_at'], 'America/Guatemala')->lte(
                CarbonImmutable::parse($impossibility->data['observed_at'])
            )
        )) {
            throw ValidationException::withMessages([
                'evidence' => 'Adjunta una aclaración posterior y verificable de Digifact vinculada a la evidencia de imposibilidad fiscal.',
            ]);
        }
    }

    private function archiveHistoricalResult(FelCancellationRequest $request): void
    {
        if (! $request->events()->exists()) {
            $this->event($request, 'historical_result', $request->requested_by, [
                'status' => $request->status, 'attempted_at' => $request->attempted_at?->toIso8601String(),
                'request' => $request->request_payload, 'response' => $request->response_payload, 'error' => $request->last_error,
            ]);
        }
    }

    private function supersedeReservation(FelCancellationRequest $request, User $actor, array $context): void
    {
        if ($context['phase'] === 'reserved') {
            $this->event($request, 'attempt_superseded', $actor->id, ['attempt_id' => $context['id']]);
        }
    }

    private function reserveRetry(FelCancellationRequest $request, User $actor, array $context, array $audit): FelCancellationEvent
    {
        $this->supersedeReservation($request, $actor, $context);
        $request->update(['status' => FelCancellationRequest::PENDING, 'resolved_at' => null]);

        return $this->event($request, 'attempt_started', $actor->id, $audit + [
            'recovery' => true, 'tracks_dispatch' => true, 'prior_attempt_id' => $context['id'],
            'prior_attempt_phase' => $context['phase'], 'prior_activity_id' => $context['activity_id'],
        ]);
    }

    private function lockRecoverable(FelCancellationRequest $request): FelCancellationRequest
    {
        $locked = FelCancellationRequest::query()->lockForUpdate()->findOrFail($request->id);
        $document = $locked->electronicDocument()->lockForUpdate()->first();
        $locked->setRelation('electronicDocument', $document);
        $locked->setRelation('sale', $locked->sale()->lockForUpdate()->first());
        $document?->load('business.tenantFelSetting');
        if (! in_array($locked->status, [FelCancellationRequest::REJECTED, FelCancellationRequest::UNKNOWN, FelCancellationRequest::PENDING], true)
            || $locked->confirmed_at || $locked->finalized_at
            || ! $document || ! $locked->sale || $document->status !== 'certified'
            || ! $this->hasRecoverableSaleStatus($locked->sale, $locked)
            || (int) $document->sale_id !== (int) $locked->sale_id
            || (int) $locked->sale->business_id !== (int) $locked->business_id
            || (int) $document->business_id !== (int) $locked->business_id
            || ($locked->sale->electronic_document_id && (int) $locked->sale->electronic_document_id !== (int) $document->id)
            || ($locked->sale->fel_uuid && strcasecmp($locked->sale->fel_uuid, (string) $document->uuid) !== 0)
            || $document->business?->country !== 'GT'
            || $locked->provider !== 'digifact' || $locked->provider !== $document->provider
            || ! in_array($locked->environment, ['test', 'production'], true) || $locked->environment !== $document->environment
            || ! $locked->uuid || strcasecmp($locked->uuid, (string) $document->uuid) !== 0) {
            throw ValidationException::withMessages(['evidence' => 'La solicitud no admite recuperación o la identidad fiscal no coincide.']);
        }

        return $locked;
    }

    private function frozenIdentity(FelCancellationRequest $request): array
    {
        $document = $request->electronicDocument;
        $nuc = $document?->request_payload;
        $identity = $request->request_payload ?: [
            'Taxid' => data_get($nuc, 'Seller.TaxID'),
            'Autorizacion' => $document?->uuid,
            'IdReceptor' => data_get($nuc, 'Buyer.TaxID'),
            'FechaEmisionDocumentoAnular' => data_get($nuc, 'Header.IssuedDateTime'),
        ];
        foreach (['Taxid', 'Autorizacion', 'IdReceptor', 'FechaEmisionDocumentoAnular'] as $field) {
            if (blank($identity[$field] ?? null)) {
                throw ValidationException::withMessages(['evidence' => 'Falta la evidencia de identidad del envío original. Conserva el caso en revisión.']);
            }
        }
        if (strcasecmp($identity['Autorizacion'], $request->uuid) !== 0) {
            throw ValidationException::withMessages(['evidence' => 'El UUID del envío original no coincide con la solicitud.']);
        }
        try {
            $identity['FechaEmisionDocumentoAnular'] = CarbonImmutable::parse($identity['FechaEmisionDocumentoAnular'], 'America/Guatemala')
                ->setTimezone('America/Guatemala')->format('Y-m-d\TH:i:s');
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages(['evidence' => 'La fecha de emisión original no es verificable. Conserva el caso en revisión.']);
        }

        return $identity;
    }

    private function taxId(string $value): string
    {
        return ltrim(strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $value)), '0');
    }

    public function attemptContext(FelCancellationRequest $request): array
    {
        $notice = $this->technicalCancellationNotice($request);
        $started = $request->events()->where('kind', 'attempt_started')->latest('id')->first();
        if (! $started) {
            $lastActivity = collect([$request->created_at, $request->attempted_at, $request->resolved_at, $request->updated_at, $notice['recorded_at'] ?? null])
                ->filter()->max();

            return ['id' => null, 'phase' => 'legacy_uncertain', 'since' => $lastActivity,
                'activity_id' => null, 'result_kind' => null, 'tracks_dispatch' => false, 'requires_external_proof' => true,
                'reported_already_cancelled' => false, 'http_status' => 0, 'technical_notice' => $notice];
        }

        $activity = $request->events()->whereIn('kind', ['attempt_dispatched', 'attempt_result', 'attempt_superseded'])
            ->where('data->attempt_id', (string) $started->id)->latest('id')->first();

        return [
            'id' => $started->id,
            'phase' => match ($activity?->kind) {
                'attempt_dispatched' => 'dispatched', 'attempt_result' => 'result', 'attempt_superseded' => 'superseded',
                default => 'reserved',
            },
            'since' => collect([$activity?->created_at ?? $started->created_at, $notice['recorded_at'] ?? null])->filter()->max(),
            'activity_id' => $activity?->id,
            'result_kind' => $activity?->data['kind'] ?? null,
            'tracks_dispatch' => ($started->data['tracks_dispatch'] ?? false) === true,
            'requires_external_proof' => isset($started->data['evidence_id']),
            'reported_already_cancelled' => DigifactCancellationResponse::hasAlreadyCancelledSignal($activity?->data['response'] ?? []),
            'http_status' => (int) ($activity?->data['http_status'] ?? 0),
            'technical_notice' => $notice,
        ];
    }

    private function technicalCancellationNotice(FelCancellationRequest $request): ?array
    {
        $events = $request->events()->whereIn('kind', ['attempt_result', 'attempt_late_result'])
            ->whereRaw("data->'response'->>'ResponseDATA1' ILIKE ?", ['%DocumentoYaCancelado%'])
            ->select(['data', 'created_at'])->latest('id')->cursor();
        foreach ($events as $event) {
            if (DigifactCancellationResponse::hasTechnicalCancellationSignal($event->data['response'])) {
                return DigifactCancellationResponse::alreadyCancelledReport($event->data['response']) + ['recorded_at' => $event->created_at];
            }
        }

        $original = $request->response_payload ?? [];

        return DigifactCancellationResponse::hasTechnicalCancellationSignal($original)
            ? DigifactCancellationResponse::alreadyCancelledReport($original) + ['recorded_at' => null]
            : null;
    }

    public function evidenceDocument(FelCancellationRequest $request, int $eventId, User $actor): array
    {
        abort_unless($actor->is_super_admin, 403);
        $event = $request->events()->where('kind', 'evidence_recorded')->findOrFail($eventId);
        $bytes = $event->document ? base64_decode($event->document, true) : false;
        if ($bytes === false || ! hash_equals($event->data['document_sha256'] ?? '', hash('sha256', $bytes))) {
            throw ValidationException::withMessages(['document' => 'La evidencia documental no está disponible o no supera la comprobación de integridad.']);
        }

        return [$bytes, $event->data['document_mime']];
    }

    public function withDispatchLock(FelCancellationRequest $request, callable $operation): mixed
    {
        // A session lock fences live workers across the HTTP call without an open transaction.
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            throw new FelException('La recuperación del envío requiere el bloqueo PostgreSQL.');
        }
        $key = 'fel-cancel:'.$request->id;
        $localKey = spl_object_id($connection).':'.$key;
        $pdo = $connection->getPdo();
        $lock = $pdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))::int');
        if (isset(self::$dispatchLocks[$localKey]) || ! $lock->execute([$key]) || (int) $lock->fetchColumn() !== 1) {
            throw ValidationException::withMessages(['evidence' => 'Hay un proceso de anulación activo. No se autorizó otro envío.']);
        }
        self::$dispatchLocks[$localKey] = true;
        try {
            return $operation($pdo);
        } finally {
            unset(self::$dispatchLocks[$localKey]);
            try {
                $pdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$key]);
            } catch (\PDOException) {
                // A disconnected PostgreSQL session has already released its advisory locks.
            }
        }
    }

    private function hasRecoverableSaleStatus(\App\Models\Sale $sale, ?FelCancellationRequest $retry): bool
    {
        return (($sale->status ?? ($retry ? null : 'completed')) === 'completed' && ! $retry?->commercial_reversed_at)
            || ($sale->status === 'cancelled' && $retry?->hasContingencyReversal());
    }

    private function assertCanSend(ElectronicDocument $document, User $actor, ?FelCancellationRequest $retry = null,
        ?RouteFelCorrectionPlan $routePlan = null, bool $planningRouteCorrection = false): void
    {
        $sale = $document->sale;
        if (! config('digifact.cancel_invoice_enabled')) {
            throw new FelException('El envío de anulaciones FEL está desactivado.');
        }
        abort_unless(Permissions::userHas($actor, Permissions::SALES_CANCEL), 403);
        if ($retry?->route_fel_correction_plan_id) {
            $routePlan = RouteFelCorrectionPlan::query()->findOrFail($retry->route_fel_correction_plan_id);
        }
        $preservesPayments = $planningRouteCorrection || ($routePlan
            && (int) $routePlan->electronic_document_id === (int) $document->id
            && (int) $routePlan->sale_id === (int) $document->sale_id
            && (int) $routePlan->business_id === (int) $document->business_id
            && isset($routePlan->commercial_snapshot['financial']));
        if (! $sale || ! $this->hasRecoverableSaleStatus($sale, $retry) || $document->status !== 'certified'
            || (int) $sale->business_id !== (int) $document->business_id
            || ($sale->electronic_document_id && (int) $sale->electronic_document_id !== (int) $document->id)
            || ($sale->fel_uuid && strcasecmp((string) $sale->fel_uuid, (string) $document->uuid) !== 0)
            || strtoupper((string) $document->business?->country) !== 'GT' || $document->provider !== 'digifact'
            || ! in_array($document->environment, ['test', 'production'], true)
            || ! $document->uuid || ! $preservesPayments && ! $retry?->hasContingencyReversal()
                && $sale->is_credit_sale && bccomp((string) $sale->amount_paid, '0', 2) > 0) {
            throw new FelException('El DTE o la venta no cumplen las condiciones para un envío de anulación.');
        }
        $settings = $document->business?->tenantFelSetting;
        if (! $settings?->enabled || $settings->provider !== $document->provider || $settings->environment !== $document->environment) {
            throw new FelException('La configuración fiscal no coincide con el proveedor y ambiente originales.');
        }
        $branch = $retry?->hasContingencyReversal()
            ? $retry->commercialBranch()->where('business_id', $sale->business_id)->first()
            : $this->branches->resolve($sale);
        if (! $branch) {
            throw new FelException('La sucursal de la reversión comercial requiere revisión.');
        }
        $this->branches->authorize($actor, $sale, $branch);
        if ($retry && ! $preservesPayments && ! $retry->hasContingencyReversal() && CashRegister::cashAmountFromPayments($sale->capturedPayments()->get()) > 0
            && ! CashRegister::currentOpenSession((int) $sale->business_id, false, (int) $branch->id)) {
            throw new FelException('Debes abrir caja en la sucursal de origen antes del envío fiscal.');
        }
    }

    private function buildPayload(FelCancellationRequest $request, ElectronicDocument $document, bool $recovery): array
    {
        if (! $request->request_payload && ! $recovery) {
            return $this->invoiceService->buildCancellationPayload($document, $request->reason);
        }

        $identity = $this->frozenIdentity($request);
        $evidence = FelPrintIdentity::forDocument($document, $request->uuid);
        if (! in_array($evidence['xml_status'] ?? null, ['unavailable', 'matched'], true)
            || ($evidence['issue_date_status'] ?? null) === 'invalid') {
            throw new FelException('La evidencia fiscal del DTE requiere reconciliación antes del envío.');
        }
        foreach (['Taxid' => 'nit', 'IdReceptor' => 'receiver'] as $field => $key) {
            if (filled($evidence[$key] ?? null) && $this->taxId((string) $evidence[$key]) !== $this->taxId($identity[$field])) {
                throw new FelException('La identidad del DTE cambió desde el intento original.');
            }
        }
        $issuanceEvidence = $evidence['issued_at'] ?? null;
        if (filled($issuanceEvidence)) {
            $issued = FelPrintIdentity::parseIssueDate($issuanceEvidence)?->setTimezone('America/Guatemala')->format('Y-m-d\TH:i:s');
            if ($issued !== $identity['FechaEmisionDocumentoAnular']) {
                throw new FelException('La fecha fiscal del DTE cambió desde el intento original.');
            }
        }
        $settings = $document->business?->tenantFelSetting;
        DigifactNucJsonBuilder::assertCancellationIssuer($identity['Taxid'], $settings?->issuer_tax_id);
        if (! filled($settings?->username)) {
            throw new FelException('Falta el usuario de autenticación fiscal.');
        }

        return [
            ...($request->request_payload ?? ($identity + ['MotivoAnulacion' => $request->reason])),
            'Username' => $settings->username,
        ];
    }

    private function send(FelCancellationRequest $request, FelCancellationEvent $attempt, PDO $pdo): FelCancellationRequest
    {
        $recovery = $attempt->data['recovery'];
        $payload = $response = $error = null;
        $diagnostics = [];
        $dispatched = false;

        try {
            $claim = DB::transaction(function () use ($request, $attempt, $recovery) {
                $locked = FelCancellationRequest::query()->lockForUpdate()->findOrFail($request->id);
                $context = $this->attemptContext($locked);
                if ($locked->status !== FelCancellationRequest::PENDING || $context['id'] !== $attempt->id || $context['phase'] !== 'reserved') {
                    return null;
                }
                $document = $locked->electronicDocument()->lockForUpdate()->firstOrFail();
                if ($context['technical_notice'] !== null) {
                    return null;
                }
                $document->setRelation('sale', $locked->sale()->lockForUpdate()->firstOrFail());
                $actor = User::query()->findOrFail($attempt->actor_id);
                $this->assertCanSend($document, $actor, retry: $recovery ? $locked : null,
                    routePlan: $locked->route_fel_correction_plan_id ? RouteFelCorrectionPlan::query()->findOrFail($locked->route_fel_correction_plan_id) : null);
                $payload = $this->buildPayload($locked->setRelation('electronicDocument', $document), $document, $recovery);
                $safePayload = FelCancellationDiagnostics::sanitize($payload);
                if (! $recovery && $locked->request_payload !== null && $locked->request_payload != $safePayload) {
                    throw new FelException('Los datos del envío original cambiaron después de su reserva.');
                }
                $this->event($locked, 'attempt_dispatched', $attempt->actor_id, ['attempt_id' => $attempt->id, 'request' => $safePayload]);
                if (! $recovery) {
                    $locked->update(['request_payload' => $locked->request_payload ?? $safePayload, 'attempted_at' => now(), 'last_error' => null]);
                }

                return [$document, $payload];
            });
            if ($claim === null) {
                return $request->refresh();
            }

            [$document, $payload] = $claim;
            if ($pdo !== DB::connection()->getPdo() || ! $pdo->query('SELECT 1')->fetchColumn()) {
                throw new FelException('Se perdió el bloqueo de la sesión de envío.');
            }
            $dispatched = true;
            $response = $this->invoiceService->sendCancellation($document, $payload, $diagnostics);
        } catch (Throwable $exception) {
            $error = $exception;
        }

        $result = FelCancellationDiagnostics::result($response, $error, $diagnostics ?? []);
        $status = match ($result['kind']) {
            'confirmed' => FelCancellationRequest::CONFIRMED,
            'rejection' => FelCancellationRequest::REJECTED,
            default => FelCancellationRequest::UNKNOWN,
        };
        if ($status === FelCancellationRequest::UNKNOWN) {
            Log::warning('Digifact cancellation request is uncertain', [
                'fel_cancellation_request_id' => $request->id, 'kind' => $result['kind'], 'http_status' => $result['http_status'],
            ]);
        }

        $persisted = DB::transaction(function () use ($request, $attempt, $payload, $result, $status, $recovery, $dispatched) {
            $locked = FelCancellationRequest::query()->lockForUpdate()->findOrFail($request->id);
            $previous = $locked->events()->whereIn('kind', ['attempt_result', 'attempt_late_result'])
                ->where('data->attempt_id', (string) $attempt->id)->latest('id')->first();
            $newNotice = $dispatched && DigifactCancellationResponse::hasTechnicalCancellationSignal($result['response'] ?? [])
                && ($previous?->data['response'] ?? null) != $result['response'];
            if ($previous && ! $newNotice && ($status !== FelCancellationRequest::CONFIRMED || ! $dispatched
                || $previous->data['status'] === FelCancellationRequest::CONFIRMED)) {
                return $locked;
            }
            $context = $this->attemptContext($locked);
            $current = ! $previous && $locked->status === FelCancellationRequest::PENDING && $context['id'] === $attempt->id;
            $this->event($locked, $previous ? 'attempt_late_result' : 'attempt_result', $attempt->actor_id, $result + [
                'attempt_id' => $attempt->id, 'status' => $status, 'dispatched' => $dispatched, 'late' => ! $current,
            ]);
            if (! $current && ($status !== FelCancellationRequest::CONFIRMED || ! $dispatched || $locked->confirmed_at)) {
                return $locked;
            }
            $fields = [
                'status' => $status,
                'last_error' => $result['exception_message'],
                'resolved_at' => $status === FelCancellationRequest::UNKNOWN ? null : now(),
            ];
            if (! $recovery && $current) {
                $fields['response_payload'] = $result['response'];
            }
            if ($status === FelCancellationRequest::CONFIRMED) {
                $fields['confirmed_at'] = now();
                if ($recovery || ! $current) {
                    $fields['recovery_confirmation'] = [
                        'request' => FelCancellationDiagnostics::sanitize($payload), 'response' => $result['response'],
                    ];
                }
            }
            $locked->update($fields);
            return $locked;
        });

        if (in_array($persisted->status, [FelCancellationRequest::REJECTED, FelCancellationRequest::UNKNOWN], true)) {
            app(FelCancellationIncidents::class)->synchronizePending($persisted->id, $attempt->actor_id);

            return $persisted->refresh();
        }

        return $persisted;
    }

    private function event(FelCancellationRequest $request, string $kind, ?int $actorId, array $data, ?string $document = null): FelCancellationEvent
    {
        return $request->events()->create([
            'kind' => $kind, 'actor_id' => $actorId, 'data' => FelCancellationDiagnostics::sanitize($data), 'document' => $document,
        ]);
    }
}
