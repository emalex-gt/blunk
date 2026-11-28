<?php

namespace App\Services\Fel;

use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\Sale;
use App\Models\User;
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Services\SaleStockCancellationService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\CashRegister;
use App\Support\CashRegisterClosingCorrections;
use App\Support\Credits;
use Illuminate\Support\Facades\DB;

/**
 * Applies local effects only after a separately durable fiscal cancellation
 * has been confirmed. This service never contacts a provider.
 */
class FelCancellationFinalizer
{
    public function __construct(
        private readonly SaleStockCancellationService $stockCancellation,
        private readonly CreditReservationInvoiceAllocationService $creditAllocations,
    ) {
    }

    public function finalize(FelCancellationRequest $request, User $actor, int $businessId): Sale
    {
        try {
            return DB::transaction(function () use ($request, $actor, $businessId) {
                Credits::lockSaleInventoryConfiguration($businessId, (int) $request->sale_id);

                $lockedRequest = FelCancellationRequest::query()
                    ->with('electronicDocument')
                    ->where('business_id', $businessId)
                    ->lockForUpdate()
                    ->findOrFail($request->id);

                if ($lockedRequest->status !== FelCancellationRequest::CONFIRMED) {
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

                if ($lockedRequest->finalized_at) {
                    $this->synchronizeElectronicDocumentCancellation($document, $sale, $lockedRequest);

                    return $sale;
                }

                if (($sale->status ?? 'completed') === 'cancelled') {
                    throw new FelException('La venta ya fue anulada sin una finalización local registrada para esta solicitud fiscal.');
                }

                if ($sale->is_credit_sale && (float) $sale->amount_paid > 0) {
                    throw new FelException('No se puede anular una venta al crédito con abonos registrados.');
                }

                $branchId = (int) ($sale->branch_id ?: BranchInventory::defaultBranch($businessId)->id);
                $cashAmount = CashRegister::cashAmountFromPayments($sale->payments);
                $cashSession = null;

                if ($cashAmount > 0) {
                    CashRegister::requireOpenSession(
                        $businessId,
                        'Debes abrir caja antes de finalizar una anulación de venta con pago en efectivo.',
                        true,
                        $branchId,
                    );
                }

                AccountsReceivable::cancelSaleCharge($sale, $actor);
                $this->stockCancellation->restore($sale, $actor);
                // The same snapshot-aware, idempotent reversal used by ordinary sales.
                // This runs only after CONFIRMED fiscal cancellation, atomically
                // with the other commercial cancellation effects.
                $this->creditAllocations->reverseSale($sale);

                if ($cashAmount > 0) {
                    $cashSession = CashRegister::requireOpenSession(
                        $businessId,
                        'Debes abrir caja antes de finalizar una anulación de venta con pago en efectivo.',
                        true,
                        $branchId,
                    );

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
                );

                $lockedRequest->update([
                    'finalized_at' => now(),
                    'finalized_by' => $actor->id,
                    'finalization_error' => null,
                ]);

                $this->synchronizeElectronicDocumentCancellation($document, $sale, $lockedRequest);

                return $sale->refresh();
            });
        } catch (\Throwable $exception) {
            $this->recordFinalizationFailure($request, $businessId, $exception);

            throw $exception;
        }
    }

    private function synchronizeElectronicDocumentCancellation(
        ElectronicDocument $document,
        Sale $sale,
        FelCancellationRequest $request,
    ): void {
        $document->update([
            'status' => 'cancelled',
            'cancelled_at' => $request->confirmed_at ?: now(),
            'cancellation_request_payload' => $request->request_payload,
            'cancellation_response_payload' => $request->response_payload,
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

            if ($locked && $locked->status === FelCancellationRequest::CONFIRMED && ! $locked->finalized_at) {
                $locked->update([
                    'finalization_error' => $exception->getMessage()
                        ?: 'No se pudo finalizar localmente la anulación fiscal.',
                ]);
            }
        });
    }
}
