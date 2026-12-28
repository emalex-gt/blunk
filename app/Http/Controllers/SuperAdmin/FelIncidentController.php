<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\FelIncident;
use App\Models\FelCancellationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\FelReconciliationRequest;
use App\Models\Business;
use App\Services\Fel\FelCancellationDiagnostics;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\Fel\FelCancellationIncidents;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Services\Fiscal\ProvisionalCashSaleCancellation;
use App\Services\Fiscal\ProvisionalCertificationRetry;
use App\Services\Fel\Providers\Digifact\DigifactReconciliationService;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Support\AccountsReceivable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FelIncidentController extends Controller
{
    public function index(Request $request, FelCancellationRequestService $service, ProvisionalCertificationRetry $retry): Response
    {
        $incidents = FelIncident::query()
            ->with(['business:id,name', 'sale:id,business_id'])
            ->latest()
            ->paginate(25)
            ->through(fn (FelIncident $incident) => [
                'id' => $incident->id,
                'business' => $incident->business ? [
                    'id' => $incident->business->id,
                    'name' => $incident->business->name,
                ] : null,
                'sale_id' => $incident->sale_id,
                'cancellation_request_id' => $incident->fel_cancellation_request_id,
                'internal_reference' => $incident->internal_reference,
                'type' => $incident->type,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'message' => $incident->message,
                'created_at' => $this->serializeTimestamp($incident->created_at),
            ]);

        $intents = FiscalDocumentIntent::query()
            ->with(['business:id,name,country,currency,is_active', 'business.tenantFelSetting', 'branch:id,business_id,name,is_active',
                'finalizedSale:id,business_id,branch_id,total,status,payment_method,is_credit_sale,document_type,certification_status,fel_uuid,electronic_document_id,customer_doc_number,fel_internal_reference,fel_certified_at,fel_series,fel_number,fel_raw_response,cancelled_at',
                'provisionalAcceptedBy:id,name'])
            ->whereIn('status', [
                FiscalDocumentIntent::PENDING,
                FiscalDocumentIntent::UNKNOWN,
                FiscalDocumentIntent::CERTIFIED,
                FiscalDocumentIntent::REJECTED,
                FiscalDocumentIntent::RETRYABLE,
                FiscalDocumentIntent::FINALIZED,
                FiscalDocumentIntent::CANCELLED_NO_DTE,
            ])
            ->latest()
            ->paginate(25, ['*'], 'intent_page')
            ->through(fn (FiscalDocumentIntent $intent) => [
                'id' => $intent->id,
                'business' => $intent->business ? ['id' => $intent->business->id, 'name' => $intent->business->name] : null,
                'sale_id' => $intent->finalized_sale_id,
                'recovered_invoice_url' => $intent->hasRecoveredProvisionalInvoice() && $intent->business?->is_active
                    && (int) $intent->branch?->business_id === (int) $intent->business_id
                    && module_enabled('fel_gt', (int) $intent->business_id)
                        ? route('super-admin.fel-incidents.intents.recovered-invoice', $intent) : null,
                'branch_id' => $intent->branch_id,
                'branch_name' => $intent->branch?->name,
                'sale_status' => $intent->finalizedSale?->status,
                'sale_total' => $intent->finalizedSale?->total,
                'currency' => $intent->business?->currency,
                'internal_reference' => $intent->internal_reference,
                'provider' => $intent->provider,
                'environment' => $intent->environment,
                'status' => $intent->status,
                'certification_dispatched_at' => $this->serializeTimestamp($intent->certification_dispatched_at),
                'can_reconcile' => in_array($intent->status, [FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE], true)
                    || ($intent->status === FiscalDocumentIntent::PENDING && ! $intent->certification_send_ready),
                'can_review_closed' => $intent->status === FiscalDocumentIntent::CANCELLED_NO_DTE,
                'certification_retry' => $retry->options($intent),
                'provisional_cash_total' => $intent->status === FiscalDocumentIntent::UNKNOWN
                    && $intent->operation_type === 'sale' && $intent->provisional_accepted_at
                    && $intent->finalizedSale?->status === 'completed' && $intent->finalizedSale->payment_method === 'cash'
                    && ! $intent->finalizedSale->is_credit_sale ? $intent->finalizedSale->total : null,
                'negative_reconciliation_count' => $intent->negative_reconciliation_count,
                'last_reconciliation_at' => $this->serializeTimestamp($intent->last_reconciliation_at),
                'next_reconciliation_at' => $this->serializeTimestamp($intent->next_reconciliation_at),
                'last_reconciliation_result' => [
                    'outcome' => data_get($intent->last_reconciliation_result, 'outcome'),
                    'initial_dispatch_failure' => data_get($intent->last_reconciliation_result, 'initial_dispatch_failure.reason'),
                    'last_valid_negative_at' => data_get($intent->last_reconciliation_result, 'last_valid_negative_at'),
                    'consecutive_technical_failures' => data_get($intent->last_reconciliation_result, 'consecutive_technical_failures'),
                    'daily_document_count' => data_get($intent->last_reconciliation_result, 'response.daily.document_count'),
                    'daily_reference_matches' => data_get($intent->last_reconciliation_result, 'response.daily.reference_matches'),
                    'closed_intent_match' => data_get($intent->last_reconciliation_result, 'closed_intent_review.matched'),
                ],
                'last_reconciliation_error' => $intent->last_reconciliation_error,
                'last_finalization_error' => $intent->last_finalization_error,
                'provisional_accepted_at' => $this->serializeTimestamp($intent->provisional_accepted_at),
                'provisional_accepted_by' => $intent->provisionalAcceptedBy?->name,
                'created_at' => $this->serializeTimestamp($intent->created_at),
            ]);

        $reconciliations = FelReconciliationRequest::query()
            ->with(['business:id,name', 'sale:id,business_id'])
            ->whereIn('status', ['pending', 'not_found', 'found', 'manual_resolution_required'])
            ->latest()
            ->paginate(25, ['*'], 'legacy_page')
            ->through(fn (FelReconciliationRequest $item) => [
                'id' => $item->id,
                'business' => $item->business ? ['id' => $item->business->id, 'name' => $item->business->name] : null,
                'sale_id' => $item->sale_id,
                'internal_reference' => $item->internal_reference,
                'status' => $item->status,
                'attempts' => $item->attempts,
                'last_error' => $item->last_error,
                'checked_at' => $this->serializeTimestamp($item->checked_at),
            ]);

        $cancellations = FelCancellationRequest::query()
            ->whereNull('finalized_at')->with('business:id,name')->latest('id')
            ->paginate(25, ['*'], 'cancellation_page')->withQueryString()
            ->through(fn (FelCancellationRequest $item) => [
                'id' => $item->id, 'business' => $item->business?->name, 'sale_id' => $item->sale_id,
                'uuid' => $item->uuid, 'environment' => $item->environment,
                'status' => $item->status,
                'commercial_reversed' => $item->hasContingencyReversal(),
                'error' => FelCancellationDiagnostics::sanitize($item->finalization_error ?? $item->last_error),
                'provider_code' => FelCancellationDiagnostics::sanitize(data_get($item->response_payload, 'Codigo', data_get($item->response_payload, 'codigo'))),
            ]);
        $cancellation = $request->filled('cancellation')
            ? FelCancellationRequest::query()->with(['business:id,name,currency', 'sale:id,total,branch_id,status',
                'commercialBranch:id,name', 'commercialOperator:id,name', 'incident:id,fel_cancellation_request_id'])->findOrFail($request->integer('cancellation'))
            : null;
        $eventColumns = ['id', 'actor_id', 'kind', 'data', 'created_at'];
        $events = $cancellation?->events()->latest('id')->paginate(20, $eventColumns, 'event_page')->withQueryString();
        $latest = $cancellation?->events()->latest('id')->first($eventColumns);
        $attempt = $cancellation ? $service->attemptContext($cancellation) : null;
        $notice = $attempt['technical_notice'] ?? null;
        $lastResult = $cancellation?->events()->whereIn('kind', ['attempt_result', 'attempt_late_result'])->latest('id')->value('data');
        $requireSecondAdmin = (bool) config('digifact.cancel_invoice_require_second_admin');

        return Inertia::render('SuperAdmin/FelIncidents/Index', [
            'incidents' => $incidents,
            'intents' => $intents,
            'reconciliations' => $reconciliations,
            'cancellations' => $cancellations,
            'cancellation' => $cancellation ? [
                'id' => $cancellation->id, 'business' => $cancellation->business?->name, 'sale_id' => $cancellation->sale_id,
                'uuid' => $cancellation->uuid, 'environment' => $cancellation->environment, 'provider' => $cancellation->provider,
                'status' => $cancellation->status, 'finalized' => $cancellation->finalized_at !== null,
                'commercial_reversed' => $cancellation->hasContingencyReversal(),
                'sale_status' => $cancellation->sale?->status,
                'commercial_reversed_at' => $this->serializeTimestamp($cancellation->commercial_reversed_at),
                'commercial_reason' => $cancellation->commercial_reversal_reason,
                'commercial_operator' => $cancellation->commercialOperator?->name
                    ?? ($cancellation->commercial_reversed_by ? '#'.$cancellation->commercial_reversed_by : null),
                'branch_name' => $cancellation->commercialBranch?->name,
                'currency' => $cancellation->business?->currency,
                'provider_code' => FelCancellationDiagnostics::sanitize($lastResult['provider_code'] ?? data_get($cancellation->response_payload, 'Codigo')),
                'provider_message' => FelCancellationDiagnostics::sanitize($lastResult['provider_message'] ?? data_get($cancellation->response_payload, 'Mensaje')),
                'can_finalize' => $cancellation->canFinalizeLocally(),
                'attempt_phase' => $attempt['phase'],
                'retry_token' => $service->retryToken($cancellation, $attempt),
                'impossibility_evidence_id' => $service->latestImpossibilityEvidence($cancellation)?->id,
                'incident_sync_error' => $cancellation->incident_sync_error,
                'incident_registration_pending' => ! $cancellation->finalized_at
                    && ($cancellation->hasContingencyReversal() || $cancellation->confirmed_at
                        || in_array($cancellation->status, [FelCancellationRequest::REJECTED, FelCancellationRequest::UNKNOWN], true))
                    && (! $cancellation->incident || $cancellation->incident_sync_error),
                'provider_cancellation_notice' => $notice ? [
                    'reported_cancelled_at' => $notice['reported_cancelled_at'],
                    'recorded_at' => $this->serializeTimestamp($notice['recorded_at']),
                ] : null,
                'require_second_admin' => $requireSecondAdmin,
                'error' => FelCancellationDiagnostics::sanitize($cancellation->finalization_error ?? $cancellation->last_error),
                'issuer' => data_get($cancellation->request_payload, 'Taxid'), 'receiver' => data_get($cancellation->request_payload, 'IdReceptor'),
                'total' => $cancellation->sale?->total, 'branch_id' => $cancellation->commercial_branch_id ?? $cancellation->sale?->branch_id,
                'original_response' => FelCancellationDiagnostics::sanitize($cancellation->response_payload),
                'events' => $events,
                'reviewable_evidence' => $latest?->kind === 'evidence_recorded' && filled(data_get($latest->data, 'document_sha256'))
                    && (! $requireSecondAdmin || (int) $latest->actor_id !== (int) $request->user()->id)
                    && ($notice === null || $latest->data['outcome'] !== 'active')
                    && in_array($latest->data['outcome'], ['active', 'cancelled'], true) ? $latest : null,
            ] : null,
        ]);
    }

    public function recordCancellationEvidence(Request $request, FelCancellationRequest $cancellation, FelCancellationRequestService $service): RedirectResponse
    {
        $data = $request->validate([
            'source' => ['required', 'in:sat_verifier,digifact_support'],
            'reference' => ['required', 'string', 'min:5', 'max:255'],
            'outcome' => ['required', 'in:active,cancelled,inconclusive,unresolvable'],
            'uuid' => ['required', 'uuid'],
            'issuer' => ['required', 'string', 'max:30'],
            'receiver' => ['required', 'string', 'max:30'],
            'environment' => ['required', 'in:test,production'],
            'total' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'cancelled_at' => ['exclude_unless:outcome,cancelled', 'required', 'date_format:Y-m-d\\TH:i'],
            'prior_attempt_closed' => ['sometimes', 'boolean'],
            'clarifies_event_id' => ['exclude_unless:outcome,active', 'sometimes', 'integer', 'min:1'],
            'notes' => ['required', 'string', 'min:15', 'max:4000'],
            'observed_at' => ['required', 'date_format:Y-m-d\\TH:i:s,Y-m-d\\TH:i'],
            'document' => ['required', 'file', 'mimetypes:application/pdf,image/png,image/jpeg', 'max:2048'],
        ]);
        $data['total'] = (string) $data['total'];
        unset($data['document']);
        try {
            $service->recordEvidence($cancellation, $request->user(), $data, $request->file('document'));
        } catch (FelException $exception) {
            return back()->withErrors(['evidence' => $exception->getMessage()]);
        }

        return back()->with('success', 'Evidencia registrada. Confirma la verificación documental antes de aplicar una decisión.');
    }

    public function downloadCancellationEvidence(Request $request, FelCancellationRequest $cancellation, int $event, FelCancellationRequestService $service): \Illuminate\Http\Response
    {
        [$bytes, $mime] = $service->evidenceDocument($cancellation, $event, $request->user());
        $extension = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'][$mime];

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => "attachment; filename=\"evidencia-fel-{$event}.{$extension}\"",
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function approveCancellationEvidence(Request $request, FelCancellationRequest $cancellation, FelCancellationRequestService $service): RedirectResponse
    {
        $data = $request->validate([
            'evidence_id' => ['required', 'integer'],
            'reference' => ['required', 'string', 'max:255'],
            'independently_verified' => ['accepted'],
            'review_note' => ['required', 'string', 'min:15', 'max:4000'],
        ]);
        try {
            $result = $service->approveEvidence($cancellation, $request->user(), (int) $data['evidence_id'], $data['reference'], $data['review_note']);
        } catch (FelException $exception) {
            return back()->withErrors(['evidence' => $exception->getMessage()]);
        }

        if ($result->hasContingencyReversal() && $result->canFinalizeLocally() && ! $result->finalized_at) {
            return back()->with('warning', FelCancellationRequest::CONTINGENCY_CLOSURE_PENDING);
        }

        return back()->with($result->status === FelCancellationRequest::CONFIRMED ? 'success' : 'warning',
            $result->status === FelCancellationRequest::CONFIRMED
                ? ($result->finalized_at ? 'Anulación fiscal confirmada e incidencia resuelta.' : 'Anulación fiscal confirmada. La finalización local está disponible.')
                : 'La anulación sigue en revisión. Revisa el historial de la solicitud.');
    }

    public function retryCancellation(Request $request, FelCancellationRequest $cancellation, FelCancellationRequestService $service): RedirectResponse
    {
        $data = $request->validate([
            'retry_token' => ['required', 'string', 'size:64'],
            'review_note' => ['required', 'string', 'min:15', 'max:4000'],
            'confirm_send' => ['accepted'],
        ]);
        try {
            $result = $service->retry($cancellation, $request->user(), $data['retry_token'], $data['review_note']);
        } catch (FelException $exception) {
            return back()->withErrors(['retry' => $exception->getMessage()]);
        }

        if ($result->hasContingencyReversal() && $result->canFinalizeLocally() && ! $result->finalized_at) {
            return back()->with('warning', FelCancellationRequest::CONTINGENCY_CLOSURE_PENDING);
        }

        return back()->with($result->status === FelCancellationRequest::CONFIRMED ? 'success' : 'warning',
            $result->status === FelCancellationRequest::CONFIRMED
                ? ($result->finalized_at ? 'Anulación fiscal confirmada e incidencia resuelta.' : 'Anulación fiscal confirmada. La finalización local está disponible.')
                : 'El envío no confirmó la anulación. Revisa el resultado en el historial.');
    }

    public function restoreCancellationIncident(Request $request, FelCancellationRequest $cancellation, FelCancellationIncidents $incidents): RedirectResponse
    {
        $incidents->synchronizePending($cancellation->id, $request->user()->id);
        $current = $cancellation->refresh();
        if ($current->finalized_at || $current->incident()->exists()) {
            return back()->with('success', $current->finalized_at ? 'La anulación ya está finalizada.' : 'Incidencia registrada.');
        }

        return back()->with('warning', 'El registro de la incidencia sigue pendiente.');
    }

    public function finalizeCancellation(Request $request, FelCancellationRequest $cancellation, FelCancellationFinalizer $finalizer): RedirectResponse
    {
        try {
            $finalizer->finalize($cancellation, $request->user(), (int) $cancellation->business_id);
        } catch (\Throwable $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $exception;
            }
            if ($cancellation->hasContingencyReversal() && $cancellation->canFinalizeLocally() && ! $cancellation->finalized_at) {
                return back()->with('warning', FelCancellationRequest::CONTINGENCY_CLOSURE_PENDING);
            }
            if ($exception instanceof FelException) {
                return back()->withErrors(['finalization' => $exception->getMessage()]);
            }
            if ($exception instanceof \Illuminate\Database\QueryException) {
                return back()->withErrors(['finalization' => 'La finalización local falló. Revisa el diagnóstico de la solicitud antes de reintentar.']);
            }
            throw $exception;
        }

        return back()->with('success', 'Anulación finalizada localmente.');
    }

    private function serializeTimestamp(?CarbonInterface $timestamp): ?string
    {
        return $timestamp?->copy()->utc()->toIso8601String();
    }

    public function review(Request $request, FelIncident $incident): RedirectResponse
    {
        if ($incident->fel_cancellation_request_id) {
            FelIncident::query()->whereKey($incident->id)->where('status', 'open')->whereNull('resolved_at')->update([
                'status' => 'review',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            return back()->with('success', 'Revisión registrada. La incidencia fiscal sigue abierta.');
        }

        $incident->update([
            'status' => 'reviewed',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return back()->with('success', 'Incidencia marcada como revisada.');
    }

    public function resolve(Request $request, FelIncident $incident): RedirectResponse
    {
        if ($incident->fel_cancellation_request_id) {
            return back()->withErrors(['incident' => 'La incidencia se cierra al completar la anulación comercial y fiscal.']);
        }

        $incident->update([
            'status' => 'resolved',
            'resolved_by' => $request->user()->id,
            'resolved_at' => now(),
        ]);

        return back()->with('success', 'Alerta administrativa cerrada. La conciliación fiscal mantiene su propio estado.');
    }

    public function reconcileIntent(Request $request, FiscalDocumentIntent $intent, FiscalDocumentIntentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'daily_fallback' => ['sometimes', 'boolean'],
            'uuid' => ['nullable', 'uuid'],
            'reason' => ['required_with:uuid', 'string', 'min:10', 'max:500'],
        ]);
        $review = $request->filled('uuid') ? [
            'uuid' => $validated['uuid'], 'reason' => $validated['reason'], 'actor_id' => $request->user()->id,
        ] : null;
        try {
            $intent = $service->reconcile($intent, $request->boolean('daily_fallback'), $review);
        } catch (\Throwable $exception) {
            return back()->withErrors(['reconciliation' => 'No se pudo conciliar la intención FEL. Revisa el estado antes de intentar nuevamente.']);
        }

        $outcome = (string) data_get($intent->last_reconciliation_result, 'outcome');

        if ($intent->status === FiscalDocumentIntent::CANCELLED_NO_DTE) {
            return back()->with('warning', data_get($intent->last_reconciliation_result, 'closed_intent_review.matched')
                ? 'Se verificó un DTE y se registró una incidencia fiscal. La operación continúa cerrada.'
                : 'La operación continúa cerrada. La revisión no acreditó un DTE coincidente.');
        }

        if ($intent->status === FiscalDocumentIntent::UNKNOWN) {
            $message = match ($outcome) {
                'not_found' => 'Digifact aún no devuelve un DTE para la referencia original. La intención sigue en verificación.',
                'manual_review_required' => 'Digifact aún no devuelve un DTE. La intención requiere revisión fiscal manual antes de autorizar cualquier nueva emisión.',
                'reconciliation_unavailable' => 'La consulta a Digifact no está disponible o no devolvió una respuesta inequívoca. La intención sigue en verificación y no se reemitió.',
                'daily_no_match' => 'El reporte diario no contiene la referencia. La ausencia solo se registró como evidencia para revisión.',
                'reconciliation_identity_mismatch', 'multiple_matches', 'invalid_document' => 'La evidencia fiscal es incompleta o contradictoria. La intención sigue en revisión.',
                default => 'La intención FEL sigue en verificación. No se reemitió ningún documento.',
            };

            return back()->with('warning', $message);
        }

        if ($intent->status === FiscalDocumentIntent::RETRYABLE) {
            return back()->with('warning', 'La intención histórica requiere conciliación con la referencia original.');
        }

        if ($intent->status === FiscalDocumentIntent::FINALIZED) {
            return back()->with('success', $intent->hasRecoveredProvisionalInvoice()
                ? 'DTE recuperado y vinculado a la venta provisional #'.$intent->finalized_sale_id.'.'
                : 'DTE encontrado y venta finalizada localmente una sola vez.');
        }

        if ($intent->status === FiscalDocumentIntent::CERTIFIED) {
            return back()->with('warning', 'DTE encontrado, pero la finalización local sigue pendiente. Usa “Reintentar finalización local”; no se reenviará a Digifact.');
        }

        return back()->withErrors(['reconciliation' => "La conciliación terminó en estado fiscal {$intent->status}."]);
    }

    public function cancelProvisionalCashSale(Request $request, FiscalDocumentIntent $intent, FiscalDocumentIntentService $service, ProvisionalCashSaleCancellation $cancellation): RedirectResponse
    {
        abort_unless($request->user()->is_super_admin, 403);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'portal_evidence' => ['required', 'string', 'min:10', 'max:500'],
            'portal_verified_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'portal_no_dte_confirmed' => ['accepted'],
            'cash_refund_confirmed' => ['accepted'],
            'physical_return_confirmed' => ['accepted'],
        ]);
        try {
            $intent = $service->cancelProvisionalCashSale(
                $intent, $request->user(), $validated['reason'], $validated['portal_evidence'],
                Carbon::parse($validated['portal_verified_at']), $cancellation,
            );
        } catch (FelException $exception) {
            return back()->withErrors(['reconciliation' => $exception->responsePayload() === null
                ? $exception->getMessage() : 'La evidencia fiscal no permite el cierre administrativo.']);
        } catch (\Throwable) {
            return back()->withErrors(['reconciliation' => 'No se pudo completar el cierre. Verifica el estado y la caja antes de reintentar.']);
        }

        return $intent->status === FiscalDocumentIntent::CANCELLED_NO_DTE
            ? back()->with('success', 'Se registró la anulación comercial. La revisión fiscal sigue abierta.')
            : back()->with('warning', 'La intención está siendo procesada. Consulta su estado antes de reintentar.');
    }

    public function retryProvisionalCertification(Request $request, FiscalDocumentIntent $intent, FiscalDocumentIntentService $service): RedirectResponse
    {
        abort_unless($request->user()->is_super_admin && $request->user()->is_active, 403);
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'confirm_send' => ['accepted'],
        ]);
        try {
            $intent = $service->retryProvisionalCertification($intent, $request->user(), $data['token'], $data['reason']);
        } catch (FelException $exception) {
            return back()->withErrors(['retry' => $exception->getMessage()]);
        }

        if ($intent->status === FiscalDocumentIntent::FINALIZED) {
            return back()->with('success', 'Factura certificada y vinculada a la venta #'.$intent->finalized_sale_id.'.');
        }
        if ($intent->status === FiscalDocumentIntent::CERTIFIED) {
            return back()->with('warning', 'DTE confirmado. Reintenta únicamente la finalización local.');
        }
        $message = match (data_get($intent->last_reconciliation_result, 'outcome')) {
            'manual_retry_rejected' => 'Digifact rechazó el envío. Revisa el motivo registrado.',
            'manual_retry_unknown', 'manual_retry_conflict' => 'El resultado requiere revisión. Consulta el DTE original.',
            'manual_retry_not_sent' => 'El envío se detuvo antes del POST. Revisa el motivo registrado.',
            default => 'Revisa el estado de la intención. La consulta no confirmó una factura recuperable o existe otro proceso en curso.',
        };

        return back()->with('warning', $message);
    }

    public function retryIntent(FiscalDocumentIntent $intent, FiscalDocumentIntentService $service): RedirectResponse
    {
        try {
            $intent = $service->retry($intent);
        } catch (\Throwable $exception) {
            return back()->withErrors(['reconciliation' => $exception->getMessage()]);
        }

        return back()->with('warning', "La conciliación de la referencia original terminó en estado {$intent->status}.");
    }

    public function finalizeIntent(FiscalDocumentIntent $intent, FiscalDocumentIntentService $service): RedirectResponse
    {
        if ($intent->status !== FiscalDocumentIntent::CERTIFIED) {
            return back()->withErrors(['finalization' => 'Sólo una intención certificada puede reintentar la finalización local.']);
        }

        $intent = $service->retryFinalization($intent);

        return back()->with($intent->status === FiscalDocumentIntent::FINALIZED ? 'success' : 'warning',
            $intent->status === FiscalDocumentIntent::FINALIZED
                ? 'Finalización local completada.'
                : 'La finalización local sigue pendiente: '.($intent->last_finalization_error ?: 'requiere revisión.'));
    }

    /** Legacy records remain immutable in shape, but reconciliation is Super Admin only. */
    public function reconcileLegacy(FelReconciliationRequest $reconciliation, DigifactReconciliationService $service, DigifactInvoiceService $invoiceService): RedirectResponse
    {
        $business = Business::query()->with('tenantFelSetting')->findOrFail($reconciliation->business_id);

        try {
            $result = $service->findByInternalReference($business, $reconciliation->internal_reference, $reconciliation->issued_date ?: $reconciliation->created_at);
        } catch (\Throwable $exception) {
            $reconciliation->update([
                'attempts' => $reconciliation->attempts + 1,
                'last_error' => $exception->getMessage() ?: 'No se pudo consultar Digifact.',
                'checked_at' => now(),
            ]);
            return back()->withErrors(['reconciliation' => 'No se pudo consultar Digifact.']);
        }

        if (! ($result['found'] ?? false)) {
            $confirmed = ($result['outcome'] ?? null) === DigifactReconciliationService::CONFIRMED_ABSENCE;
            $reconciliation->update([
                'status' => $confirmed ? 'not_found' : $reconciliation->status, 'attempts' => $reconciliation->attempts + 1,
                'last_error' => $confirmed ? null : 'La consulta por referencia no fue concluyente.',
                'response_snapshot' => $result, 'checked_at' => now(),
            ]);
            if (! $confirmed) {
                return back()->withErrors(['reconciliation' => 'Digifact no devolvió evidencia concluyente.']);
            }
            return back()->with('success', 'Digifact no reporta un DTE para la referencia consultada.');
        }

        if (! $reconciliation->sale) {
            $reconciliation->update([
                'status' => 'found', 'attempts' => $reconciliation->attempts + 1,
                'last_error' => 'DTE encontrado sin venta local legacy; requiere revisión manual.',
                'response_snapshot' => $result, 'checked_at' => now(),
            ]);
            return back()->withErrors(['reconciliation' => 'DTE encontrado sin venta local legacy.']);
        }

        if ($reconciliation->sale->status === 'cancelled') {
            $reconciliation->update([
                'status' => 'manual_resolution_required',
                'attempts' => $reconciliation->attempts + 1,
                'last_error' => 'Digifact reporta un DTE para una venta legacy anulada; requiere resolución manual sin restaurar efectos comerciales.',
                'response_snapshot' => $result,
                'checked_at' => now(),
            ]);

            return back()->withErrors(['reconciliation' => 'DTE encontrado para una venta anulada; requiere resolución manual.']);
        }

        $resolved = DB::transaction(function () use ($reconciliation, $invoiceService, $result) {
            $reconciliation = FelReconciliationRequest::query()->lockForUpdate()->findOrFail($reconciliation->id);
            if ($reconciliation->status === 'resolved') {
                return true;
            }
            $sale = $reconciliation->sale()->lockForUpdate()->firstOrFail();
            $document = $sale->electronicDocument;
            $knownUuid = $document?->uuid ?: $sale->fel_uuid;
            if ($sale->business_id !== $reconciliation->business_id || $sale->status !== 'completed'
                || ($knownUuid && strcasecmp((string) $knownUuid, (string) ($result['authNumber'] ?? '')) !== 0)
                || ! DigifactReconciliationService::verifiesFrozenDocument(
                    $result, $document?->request_payload ?? [], $reconciliation->internal_reference,
                )) {
                $reconciliation->update([
                    'status' => 'manual_resolution_required', 'attempts' => $reconciliation->attempts + 1,
                    'last_error' => 'No se pudo vincular el DTE a la evidencia fiscal congelada de esta venta.',
                    'response_snapshot' => $result, 'checked_at' => now(),
                ]);

                return false;
            }
            $document = $invoiceService->applyReconciledResponse($sale, $result['raw'], $reconciliation->issued_date);
            if ($sale->is_credit_sale) {
                AccountsReceivable::createCharge($sale->refresh(), $reconciliation->created_by);
            }
            $reconciliation->update([
                'status' => 'resolved', 'attempts' => $reconciliation->attempts + 1,
                'last_error' => null, 'response_snapshot' => $result, 'checked_at' => now(),
                'resolved_sale_id' => $sale->id, 'resolved_electronic_document_id' => $document->id,
                'resolved_at' => now(),
            ]);

            return true;
        });

        return $resolved ? back()->with('success', 'DTE legacy conciliado correctamente.')
            : back()->withErrors(['reconciliation' => 'El DTE legacy requiere revisión de la evidencia fiscal.']);
    }
}
