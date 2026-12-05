<?php

namespace App\Services\Fel;

use App\Models\FelCancellationRequest;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class FelCancellationIncidents
{
    public static function abandonedDispatch(CarbonInterface $cutoff): Builder
    {
        $attempt = DB::table('fel_cancellation_events as started')
            ->whereColumn('started.fel_cancellation_request_id', 'fel_cancellation_requests.id')
            ->where('started.kind', 'attempt_started')->latest('started.id')->limit(1)
            ->selectRaw('started.id::text');
        $activity = DB::table('fel_cancellation_events as activity')
            ->whereColumn('activity.fel_cancellation_request_id', 'fel_cancellation_requests.id')
            ->whereIn('activity.kind', ['attempt_dispatched', 'attempt_result', 'attempt_late_result', 'attempt_superseded'])
            ->where(DB::raw("activity.data->>'attempt_id'"), '=', $attempt)
            ->latest('activity.id')->limit(1)->select('activity.id');

        return DB::table('fel_cancellation_events as dispatch')->where('dispatch.id', '=', $activity)
            ->where('dispatch.kind', 'attempt_dispatched')->where('dispatch.created_at', '<=', $cutoff)->select('dispatch.id');
    }

    public function synchronizeAbandonedDispatch(FelCancellationRequest $request, CarbonInterface $cutoff): bool
    {
        $dispatchId = (int) $request->abandoned_dispatch_id;
        try {
            return app(FelCancellationRequestService::class)->withDispatchLock($request, function () use ($request, $cutoff, $dispatchId): bool {
                $verified = false;
                try {
                    return DB::transaction(function () use ($request, $cutoff, $dispatchId, &$verified): bool {
                        $current = FelCancellationRequest::query()->whereKey($request->id)
                            ->where('status', FelCancellationRequest::PENDING)->whereNull('confirmed_at')->whereNull('finalized_at')
                            ->whereExists(self::abandonedDispatch($cutoff)->where('dispatch.id', $dispatchId))
                            ->lockForUpdate()->first();
                        if (! $current) {
                            return false;
                        }

                        $verified = true;
                        $this->register($current, $current->requested_by, abandonedDispatchId: $dispatchId);

                        return true;
                    });
                } catch (Throwable $exception) {
                    $this->recordSynchronizationFailure($request->id, $exception);

                    return $verified;
                }
            });
        } catch (ValidationException) {
            // The dispatch or another fiscal recovery still owns the session lock.
            return false;
        }
    }

    public function synchronizePending(int $requestId, ?int $actorId = null): void
    {
        try {
            DB::transaction(function () use ($requestId, $actorId): void {
                $request = FelCancellationRequest::query()->lockForUpdate()->findOrFail($requestId);
                if ($request->finalized_at || ! ($request->hasContingencyReversal() || $request->confirmed_at
                    || in_array($request->status, [FelCancellationRequest::REJECTED, FelCancellationRequest::UNKNOWN], true))) {
                    return;
                }
                $this->register($request, $actorId ?? $request->requested_by);
            });
        } catch (Throwable $exception) {
            $this->recordSynchronizationFailure($requestId, $exception);
        }
    }

    private function recordSynchronizationFailure(int $requestId, Throwable $exception): void
    {
        $diagnostic = $exception instanceof QueryException
            ? 'Falló el registro de la incidencia FEL (SQLSTATE '.($exception->errorInfo[0] ?? $exception->getCode()).').'
            : (FelCancellationDiagnostics::sanitize($exception->getMessage()) ?: 'Falló el registro de la incidencia FEL.');
        Log::warning('FEL cancellation incident synchronization failed', [
            'request_id' => $requestId, 'exception' => $exception::class, 'diagnostic' => $diagnostic,
        ]);
        try {
            FelCancellationRequest::query()->whereKey($requestId)->whereNull('finalized_at')
                ->whereDoesntHave('incident')->update(['incident_sync_error' => $diagnostic]);
        } catch (QueryException $persistenceError) {
            Log::warning('FEL cancellation incident diagnostic was not saved', [
                'request_id' => $requestId, 'sqlstate' => $persistenceError->errorInfo[0] ?? $persistenceError->getCode(),
            ]);
        }
    }

    /** The caller holds the cancellation request lock. */
    public function register(FelCancellationRequest $request, ?int $actorId, ?int $abandonedDispatchId = null): void
    {
        $urgent = $request->hasContingencyReversal();
        $incident = $request->incident()->firstOrNew();
        $metadata = [...($incident->metadata ?? []), 'environment' => $request->environment];
        if ($abandonedDispatchId !== null) {
            $metadata['abandoned_dispatch_id'] = $abandonedDispatchId;
        }
        $incident->fill([
            'business_id' => $request->business_id,
            'sale_id' => $request->sale_id,
            'internal_reference' => 'FEL-CANCEL-'.$request->id,
            'type' => 'fel_cancellation',
            'severity' => $urgent ? 'P0' : 'warning',
            'status' => $incident->status === 'review' ? 'review' : 'open',
            'message' => $urgent
                ? 'Venta anulada internamente. La anulación fiscal requiere atención urgente.'
                : ($abandonedDispatchId !== null ? 'Envío fiscal sin resultado registrado. Requiere conciliación administrativa.' : 'Anulación fiscal pendiente de resolución.'),
            'metadata' => $metadata,
        ]);
        if (! $incident->exists) {
            $incident->created_by = $actorId;
        }
        $request->incident()->save($incident);
        if ($request->incident_sync_error !== null) {
            $request->update(['incident_sync_error' => null]);
        }
    }

    public function resolve(FelCancellationRequest $request, User $actor): void
    {
        $request->incident()->whereNull('resolved_at')->update([
            'status' => 'resolved',
            'resolved_at' => now(),
            'resolved_by' => $actor->id,
        ]);
    }
}
