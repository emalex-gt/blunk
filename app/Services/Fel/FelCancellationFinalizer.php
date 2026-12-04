<?php

namespace App\Services\Fel;

use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\Sale;
use App\Models\User;
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Services\SaleStockCancellationService;
use App\Support\AccountsReceivable;
use App\Support\CashRegister;
use App\Support\CashRegisterClosingCorrections;
use App\Support\Credits;
use App\Support\IdempotencyService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Applies local effects only after a separately durable fiscal cancellation
 * has been confirmed. This service never contacts a provider.
 */
class FelCancellationFinalizer
{
    public function __construct(
        private readonly SaleStockCancellationService $stockCancellation,
        private readonly CreditReservationInvoiceAllocationService $creditAllocations,
        private readonly FelCancellationBranchResolver $branches,
    ) {
    }

    public function finalize(FelCancellationRequest $request, User $actor, int $businessId, ?string $idempotencyKey = null): Sale
    {
        abort_unless($actor->is_super_admin || (int) $actor->business_id === $businessId, 403);

        try {
            return DB::transaction(function () use ($request, $actor, $businessId, $idempotencyKey) {
                $alreadyFinalized = FelCancellationRequest::query()->where('business_id', $businessId)
                    ->whereKey($request->id)->whereNotNull('finalized_at')->exists();
                if (! $alreadyFinalized) {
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

                $sale = Sale::query()
                    ->where('business_id', $businessId)
                    ->lockForUpdate()
                    ->with(['business', 'items', 'payments', 'electronicDocument'])
                    ->findOrFail($lockedRequest->sale_id);

                $this->assertFiscalIdentity($lockedRequest, $document, $sale);

                // Only an explicit completion record permits the fiscal-only path.
                if ($lockedRequest->finalized_at) {
                    $this->branches->authorizeFiscalRepair($actor, $sale);
                    $this->synchronizeElectronicDocumentCancellation($document, $sale, $lockedRequest);

                    return $sale->refresh();
                }
                if ($alreadyFinalized) {
                    throw new FelException('La finalización registrada de la anulación cambió. Se requiere revisión.');
                }

                $branch = $this->branches->resolve($sale);
                $this->branches->authorize($actor, $sale, $branch);
                $branchId = (int) $branch->id;
                $operation = function () use ($lockedRequest, $document, $sale, $actor, $businessId, $branchId): array {
                    $this->finalizeLocally($lockedRequest, $document, $sale, $actor, $businessId, $branchId);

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

    private function finalizeLocally(FelCancellationRequest $lockedRequest, ElectronicDocument $document, Sale $sale, User $actor, int $businessId, int $branchId): void
    {
        if (($sale->status ?? 'completed') === 'cancelled') {
            throw new FelException('La venta ya fue anulada sin una finalización local registrada para esta solicitud fiscal.');
        }

        if ($sale->is_credit_sale && (float) $sale->amount_paid > 0) {
            throw new FelException('No se puede anular una venta al crédito con abonos registrados.');
        }

        $cashAmount = CashRegister::cashAmountFromPayments($sale->payments->where('status', 'captured'));
        $cashSession = $cashAmount > 0
            ? CashRegister::requireOpenSession(
                $businessId,
                'Debes abrir caja antes de finalizar una anulación de venta con pago en efectivo.',
                true,
                $branchId,
            ) : null;

        AccountsReceivable::cancelSaleCharge($sale, $actor, $branchId);
        $this->stockCancellation->restore($sale, $actor, branchId: $branchId);
        // The same snapshot-aware, idempotent reversal used by ordinary sales.
        // This runs only after CONFIRMED fiscal cancellation, atomically
        // with the other commercial cancellation effects.
        $this->creditAllocations->reverseSale($sale);

        if ($cashSession) {
            CashRegister::recordMovement(
                $cashSession,
                'sale_cash_cancel',
                -1 * $cashAmount,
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
            'cancellation_reason' => $lockedRequest->reason,
        ]);
        app(\App\Services\ManualBillingControlService::class)->cancel($sale);

        CashRegisterClosingCorrections::recordSaleCancellation(
            $sale,
            $cashSession ?: CashRegister::currentOpenSession($businessId, true, $branchId),
            $actor->id,
            $lockedRequest->reason,
            $branchId,
        );

        $lockedRequest->update([
            'finalized_at' => now(),
            'finalized_by' => $actor->id,
            'finalization_error' => null,
        ]);

        $this->synchronizeElectronicDocumentCancellation($document, $sale, $lockedRequest);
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
