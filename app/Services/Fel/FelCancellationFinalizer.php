<?php

namespace App\Services\Fel;

use App\Models\ElectronicDocument;
use App\Models\CashRegisterSession;
use App\Models\CustomerCreditAccount;
use App\Models\FelCancellationRequest;
use App\Models\RouteFelCorrectionPlan;
use App\Models\Sale;
use App\Models\TenantFelSetting;
use App\Models\User;
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Services\Fel\Providers\Digifact\DigifactCancellationResponse;
use App\Services\SaleStockCancellationService;
use App\Services\Routes\RouteCommercialCorrectionService;
use App\Support\AccountsReceivable;
use App\Support\CashRegister;
use App\Support\CashRegisterClosingCorrections;
use App\Support\Credits;
use App\Support\IdempotencyService;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Applies the commercial reversal and closes the fiscal component separately.
 * This service never contacts a provider.
 */
class FelCancellationFinalizer
{
    public function __construct(
        private readonly SaleStockCancellationService $stockCancellation,
        private readonly CreditReservationInvoiceAllocationService $creditAllocations,
        private readonly FelCancellationBranchResolver $branches,
        private readonly FelCancellationIncidents $incidents,
    ) {
    }

    public function finalize(FelCancellationRequest $request, User $actor, int $businessId, ?string $idempotencyKey = null): Sale
    {
        abort_unless($actor->is_super_admin || (int) $actor->business_id === $businessId, 403);

        return app(FelCancellationRequestService::class)->withDispatchLock($request,
            fn () => $this->finalizeWithLock($request, $actor, $businessId, $idempotencyKey));
    }

    private function finalizeWithLock(FelCancellationRequest $request, User $actor, int $businessId, ?string $idempotencyKey): Sale
    {
        try {
            return DB::transaction(function () use ($request, $actor, $businessId, $idempotencyKey) {
                $snapshot = FelCancellationRequest::query()->where('business_id', $businessId)
                    ->whereKey($request->id)->firstOrFail(['finalized_at', 'commercial_reversed_at', 'commercial_reversal_source']);
                $alreadyFinalized = $snapshot->finalized_at !== null;
                if (! $alreadyFinalized && ! $snapshot->hasContingencyReversal()) {
                    Credits::lockSaleInventoryConfiguration($businessId, (int) $request->sale_id);
                }

                $lockedRequest = FelCancellationRequest::query()
                    ->with('electronicDocument')
                    ->where('business_id', $businessId)
                    ->lockForUpdate()
                    ->findOrFail($request->id);

                if (! $lockedRequest->canFinalizeLocally()) {
                    throw new FelException('La anulación fiscal no está confirmada para finalizar localmente.');
                }

                $document = ElectronicDocument::query()
                    ->where('business_id', $businessId)
                    ->lockForUpdate()
                    ->findOrFail($lockedRequest->electronic_document_id);

                if ($lockedRequest->route_fel_correction_plan_id) {
                    $plan = RouteFelCorrectionPlan::query()->where('business_id', $businessId)->findOrFail($lockedRequest->route_fel_correction_plan_id);
                    $original = Sale::query()->where('business_id', $businessId)->where('branch_id', $plan->branch_id)
                        ->findOrFail($lockedRequest->sale_id);
                    $this->assertFiscalIdentity($lockedRequest, $document, $original);
                    $this->branches->authorize($actor, $original, $this->branches->resolve($original));
                    if ($lockedRequest->finalized_at && $plan->replacement_sale_id) {
                        return $original;
                    }
                    if ($lockedRequest->commercial_reversed_at || $plan->replacement_sale_id) {
                        throw new FelException('El plan de rutas tiene una finalización comercial incompatible.');
                    }
                    app(RouteCommercialCorrectionService::class)->applyFiscal($plan, $lockedRequest, $actor);
                    $this->complete($lockedRequest, $document, $original->refresh(), $actor);

                    return $original->refresh();
                }

                $saleQuery = Sale::query()->where('business_id', $businessId)->whereKey($lockedRequest->sale_id)
                    ->with(['business', 'items', 'payments', 'electronicDocument']);
                $hasReceivableAccount = false;
                if ($lockedRequest->finalized_at || $lockedRequest->hasContingencyReversal()) {
                    $sale = $saleQuery->lockForUpdate()->firstOrFail();
                } else {
                    [$sale, $hasReceivableAccount] = $this->lockCommercialSale($saleQuery);
                }

                $this->assertFiscalIdentity($lockedRequest, $document, $sale);

                // R1 finalized_at remains authoritative for historical completed cancellations.
                if ($lockedRequest->finalized_at) {
                    $this->branches->authorizeFiscalRepair($actor, $sale);
                    $this->synchronizeElectronicDocumentCancellation($document, $sale, $lockedRequest);

                    return $sale->refresh();
                }
                if ($alreadyFinalized) {
                    throw new FelException('La finalización registrada de la anulación cambió. Se requiere revisión.');
                }

                if ($lockedRequest->hasContingencyReversal()) {
                    $this->authorizeRecordedBranch($lockedRequest, $sale, $actor);
                    if ($sale->status !== 'cancelled') {
                        throw new FelException('La reversión comercial registrada no coincide con el estado de la venta.');
                    }
                    $this->complete($lockedRequest, $document, $sale, $actor);

                    return $sale->refresh();
                }

                $branch = $this->branches->resolve($sale);
                $this->branches->authorize($actor, $sale, $branch);
                $branchId = (int) $branch->id;
                $operation = function () use ($lockedRequest, $document, $sale, $actor, $businessId, $branchId, $hasReceivableAccount): array {
                    $this->reverseCommerce($lockedRequest, $sale, $actor, $businessId, $branchId, $lockedRequest->reason, 'normal', $hasReceivableAccount);
                    $this->complete($lockedRequest, $document, $sale, $actor);

                    return ['result_id' => $sale->id, 'response_payload' => ['sale_id' => $sale->id]];
                };

                if ($idempotencyKey === null) {
                    $operation();
                } else {
                    app(IdempotencyService::class)->run(
                        $businessId, $branchId, $actor->id, 'sale_cancel', $idempotencyKey,
                        [
                            'business_id' => $businessId,
                            'branch_id' => $branchId,
                            'user_id' => $actor->id,
                            'operation_type' => 'sale_cancel_finalization',
                            'sale_id' => $sale->id,
                            'fel_cancellation_request_id' => $lockedRequest->id,
                            'reason' => $lockedRequest->reason,
                        ],
                        $operation,
                        'sale',
                    );
                }

                return $sale->refresh();
            });
        } catch (\Throwable $exception) {
            // The commercial transaction and its idempotency claim have already rolled back.
            if (! $exception instanceof HttpExceptionInterface) {
                $this->recordFinalizationFailure($request, $businessId, $exception);
            }

            throw $exception;
        }
    }

    public function offer(FelCancellationRequest $request, Sale $sale, User $actor): ?array
    {
        if (! in_array($request->status, [FelCancellationRequest::REJECTED, FelCancellationRequest::UNKNOWN], true)
            || $request->commercial_reversed_at || ! $this->canOperateContingency($actor, (int) $sale->business_id)) {
            return null;
        }

        try {
            return app(FelCancellationRequestService::class)->withDispatchLock($request, function () use ($request, $sale, $actor) {
                $current = $request->fresh();
                $sale = $sale->fresh(['business', 'payments']);
                if (! $current || ! $sale || ! $this->isEligible($current, $sale)
                    || ! TenantFelSetting::query()->where('business_id', $sale->business_id)->value('cancel_contingency_enabled')) {
                    return null;
                }
                $this->assertFiscalIdentity($current, $current->electronicDocument, $sale);
                $branch = $this->branches->resolve($sale);
                $this->branches->authorize($actor, $sale, $branch);
                $this->commercialCashSession($sale, (int) $branch->id, false);
                $last = $current->events()->whereIn('kind', ['attempt_result', 'attempt_late_result'])->latest('id')->value('data');
                $response = $last['response'] ?? $current->response_payload;

                return [
                    'request_id' => $current->id,
                    'status' => $current->status,
                    'code' => FelCancellationDiagnostics::sanitize(data_get($response, 'Codigo', data_get($response, 'codigo'))),
                    'message' => FelCancellationDiagnostics::sanitize($last['provider_message'] ?? $current->last_error),
                ];
            });
        } catch (FelException|ValidationException|HttpExceptionInterface) {
            return null;
        }
    }

    public function cancelInternally(Sale $sale, FelCancellationRequest $request, User $actor, string $reason): Sale
    {
        $businessId = (int) $sale->business_id;
        abort_unless($this->canOperateContingency($actor, $businessId)
            && (int) $request->business_id === $businessId && (int) $request->sale_id === (int) $sale->id, 403);

        return app(FelCancellationRequestService::class)->withDispatchLock($request,
            fn () => DB::transaction(function () use ($sale, $request, $actor, $reason, $businessId) {
                Credits::lockSaleInventoryConfiguration($businessId, (int) $sale->id);
                $locked = FelCancellationRequest::query()->lockForUpdate()->findOrFail($request->id);
                if ($locked->route_fel_correction_plan_id) {
                    throw new FelException('La contingencia no está disponible para una corrección fiscal de rutas.');
                }
                $document = $locked->electronicDocument()->lockForUpdate()->firstOrFail();
                $saleQuery = Sale::query()->where('business_id', $businessId)->whereKey($sale->id)->with(['items', 'payments']);
                $hasReceivableAccount = false;
                if ($locked->hasContingencyReversal()) {
                    $current = $saleQuery->lockForUpdate()->firstOrFail();
                } else {
                    [$current, $hasReceivableAccount] = $this->lockCommercialSale($saleQuery);
                }
                $this->assertFiscalIdentity($locked, $document, $current);
                if ($locked->hasContingencyReversal()) {
                    $this->authorizeRecordedBranch($locked, $current, $actor);
                    if ($current->status !== 'cancelled' || $locked->commercial_reversal_reason !== $reason) {
                        throw new FelException('La reversión comercial ya fue registrada. Consulta el detalle de la venta.');
                    }

                    return $current;
                }
                $settings = TenantFelSetting::query()->where('business_id', $businessId)->sharedLock()->first();
                if (! $settings?->cancel_contingency_enabled || ! $this->isEligible($locked->setRelation('electronicDocument', $document), $current)) {
                    throw new FelException('La solicitud ya no admite anulación interna de contingencia.');
                }
                abort_unless($this->canOperateContingency($actor->refresh(), $businessId), 403);
                $branch = $this->branches->resolve($current);
                $this->branches->authorize($actor, $current, $branch);
                $this->reverseCommerce($locked, $current, $actor, $businessId, (int) $branch->id, $reason, 'contingency', $hasReceivableAccount);
                $this->incidents->register($locked, $actor->id);

                return $current->refresh();
            }));
    }

    private function canOperateContingency(User $actor, int $businessId): bool
    {
        return ($actor->is_super_admin || (int) $actor->business_id === $businessId)
            && Permissions::userHas($actor, Permissions::SALES_CANCEL)
            && Permissions::userHas($actor, Permissions::SALES_CANCEL_FEL_CONTINGENCY);
    }

    private function isEligible(FelCancellationRequest $request, Sale $sale): bool
    {
        return (int) $request->business_id === (int) $sale->business_id
            && ! $request->route_fel_correction_plan_id
            && (int) $request->sale_id === (int) $sale->id
            && $sale->status === 'completed'
            && $sale->business?->country === 'GT'
            && $request->provider === 'digifact'
            && in_array($request->environment, ['test', 'production'], true)
            && filled($request->uuid)
            && $request->electronicDocument?->status === 'certified'
            && ! $request->confirmed_at && ! $request->finalized_at && ! $request->commercial_reversed_at
            && ! DigifactCancellationResponse::confirms($request->recovery_confirmation['response'] ?? $request->response_payload ?? [], $request->uuid)
            && in_array($request->status, [FelCancellationRequest::REJECTED, FelCancellationRequest::UNKNOWN], true);
    }

    private function authorizeRecordedBranch(FelCancellationRequest $request, Sale $sale, User $actor): void
    {
        $branch = $request->commercialBranch()->where('business_id', $sale->business_id)->first();
        if (! $branch) {
            throw new FelException('La sucursal de la reversión comercial requiere revisión.');
        }
        $this->branches->authorize($actor, $sale, $branch);
    }

    private function commercialCashSession(Sale $sale, int $branchId, bool $lock): ?CashRegisterSession
    {
        if ($sale->is_credit_sale && (float) $sale->amount_paid > 0) {
            throw new FelException('No se puede anular una venta al crédito con abonos registrados.');
        }

        $cashAmount = CashRegister::cashAmountFromPayments($sale->payments->where('status', 'captured'));
        return $cashAmount > 0
            ? CashRegister::requireOpenSession(
                (int) $sale->business_id,
                'Debes abrir caja antes de finalizar una anulación de venta con pago en efectivo.',
                $lock,
                $branchId,
            ) : null;
    }

    private function lockCommercialSale(Builder $saleQuery): array
    {
        $identity = (clone $saleQuery)->withoutEagerLoads()->firstOrFail(['business_id', 'customer_id', 'is_credit_sale']);
        $account = CustomerCreditAccount::query()->where('business_id', $identity->business_id)->where('customer_id', $identity->customer_id);
        $hasReceivableAccount = $identity->is_credit_sale && $identity->customer_id
            && (clone $account)->lockForUpdate()->first(['id']) !== null;

        // FIFO locks the account before the sale. Read amounts only under the sale lock.
        $sale = $saleQuery->lockForUpdate()->firstOrFail();
        if ($sale->is_credit_sale !== $identity->is_credit_sale || $sale->customer_id !== $identity->customer_id
            || ($sale->is_credit_sale && $sale->customer_id && ! $hasReceivableAccount && $account->exists())) {
            throw new FelException('La cuenta de la venta cambió durante la anulación. Vuelve a intentarlo.');
        }

        return [$sale, $hasReceivableAccount];
    }

    private function reverseCommerce(FelCancellationRequest $lockedRequest, Sale $sale, User $actor, int $businessId, int $branchId, string $reason, string $source, bool $hasReceivableAccount): void
    {
        if (($sale->status ?? 'completed') !== 'completed' || $lockedRequest->commercial_reversed_at) {
            throw new FelException('La venta no admite otra reversión comercial.');
        }
        $cashSession = $this->commercialCashSession($sale, $branchId, true);

        if ($hasReceivableAccount) {
            AccountsReceivable::cancelSaleCharge($sale, $actor, $branchId);
        }
        $this->stockCancellation->restore($sale, $actor, branchId: $branchId);
        // The same snapshot-aware, idempotent reversal used by ordinary sales.
        $this->creditAllocations->reverseSale($sale);

        if ($cashSession) {
            CashRegister::recordMovement(
                $cashSession,
                'sale_cash_cancel',
                -1 * CashRegister::cashAmountFromPayments($sale->payments->where('status', 'captured')),
                'sale',
                $sale->id,
                stockMovementNote('sale_cancel', $sale->business_number ?: $sale->id),
                $actor->id,
            );
        }

        $sale->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $actor->id,
            'cancellation_reason' => $reason,
        ]);
        app(\App\Services\ManualBillingControlService::class)->cancel($sale);

        CashRegisterClosingCorrections::recordSaleCancellation(
            $sale,
            $cashSession ?: CashRegister::currentOpenSession($businessId, true, $branchId),
            $actor->id,
            $reason,
            $branchId,
        );

        $lockedRequest->update([
            'commercial_reversed_at' => now(),
            'commercial_reversed_by' => $actor->id,
            'commercial_branch_id' => $branchId,
            'commercial_reversal_reason' => $reason,
            'commercial_reversal_source' => $source,
        ]);
        if ($source === 'contingency') {
            $lockedRequest->events()->create([
                'kind' => 'commercial_reversed',
                'actor_id' => $actor->id,
                'data' => FelCancellationDiagnostics::sanitize(['branch_id' => $branchId, 'reason' => $reason, 'fiscal_status' => $lockedRequest->status]),
            ]);
        }
    }

    private function complete(FelCancellationRequest $lockedRequest, ElectronicDocument $document, Sale $sale, User $actor): void
    {
        $lockedRequest->update([
            'finalized_at' => now(),
            'finalized_by' => $actor->id,
            'finalization_error' => null,
        ]);

        $this->synchronizeElectronicDocumentCancellation($document, $sale, $lockedRequest);
        $this->incidents->resolve($lockedRequest, $actor);
    }

    private function synchronizeElectronicDocumentCancellation(
        ElectronicDocument $document,
        Sale $sale,
        FelCancellationRequest $request,
    ): void {
        $document->update([
            'status' => 'cancelled',
            'cancelled_at' => $request->confirmed_at ?: now(),
            'cancellation_request_payload' => $request->recovery_confirmation['request'] ?? $request->request_payload,
            'cancellation_response_payload' => isset($request->recovery_confirmation['evidence'])
                ? null : ($request->recovery_confirmation['response'] ?? $request->response_payload),
            'cancellation_reconciliation' => $request->recovery_confirmation['evidence'] ?? null,
        ]);

        $sale->update([
            'certification_status' => 'cancelled',
            'fel_status' => 'CANCELLED',
        ]);
    }

    private function assertFiscalIdentity(FelCancellationRequest $request, ElectronicDocument $document, Sale $sale): void
    {
        $matches = (int) $request->business_id === (int) $document->business_id
            && (int) $request->business_id === (int) $sale->business_id
            && (int) $request->sale_id === (int) $document->sale_id
            && (int) $request->electronic_document_id === (int) $document->id
            && (! $sale->electronic_document_id || (int) $sale->electronic_document_id === (int) $document->id)
            && (! $sale->fel_uuid || strcasecmp((string) $sale->fel_uuid, (string) $document->uuid) === 0)
            && hash_equals(strtoupper((string) $request->uuid), strtoupper((string) $document->uuid))
            && $request->provider === $document->provider
            && $request->environment === $document->environment;

        if (! $matches) {
            throw new FelException('La solicitud de anulación no coincide con la evidencia fiscal de la venta.');
        }
    }

    private function recordFinalizationFailure(FelCancellationRequest $request, int $businessId, \Throwable $exception): void
    {
        DB::transaction(function () use ($request, $businessId, $exception) {
            $locked = FelCancellationRequest::query()
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->find($request->id);

            if ($locked && $locked->canFinalizeLocally() && ! $locked->finalized_at) {
                $locked->update([
                    'finalization_error' => $exception instanceof QueryException
                        ? 'Falló la integridad de la finalización local (SQLSTATE '.($exception->errorInfo[0] ?? $exception->getCode()).').'
                        : (FelCancellationDiagnostics::sanitize($exception->getMessage()) ?: 'No se pudo finalizar localmente la anulación fiscal.'),
                ]);
            }
        });
    }
}
