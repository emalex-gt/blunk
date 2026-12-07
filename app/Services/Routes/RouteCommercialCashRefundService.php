<?php

namespace App\Services\Routes;

use App\Models\PreSale;
use App\Models\RouteCashSettlementItem;
use App\Models\RouteDeliveryBatch;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\RouteDeliveryCollection;
use App\Models\RoutePostConversionCollection;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleRefund;
use App\Models\User;
use App\Support\CashRegister;
use App\Support\IdempotencyResult;
use App\Support\IdempotencyService;
use App\Support\Permissions;
use Illuminate\Validation\ValidationException;

class RouteCommercialCashRefundService
{
    public function __construct(private readonly RouteCommercialCorrectionService $corrections) {}

    public function refund(RouteDeliveryBatchPreSale $entry, array $data, User $actor): IdempotencyResult
    {
        $batch = $entry->batch()->firstOrFail();
        $this->corrections->authorize($batch, $actor);
        abort_unless(Permissions::userHas($actor, Permissions::SALES_CANCEL), 403);
        if ($data['source'] === 'branch_cash') {
            abort_unless(Permissions::userHas($actor, Permissions::ROUTES_CASH_SETTLEMENTS_CONFIRM), 403);
        }
        $amount = bcadd($data['amount'], '0', 2);
        $payload = [
            'entry_id' => $entry->id, 'sale_id' => (int) $data['sale_id'], 'payment_id' => (int) $data['payment_id'],
            'amount' => $amount, 'source' => $data['source'], 'reason' => trim($data['reason']), 'evidence' => trim($data['evidence']),
        ];

        return app(IdempotencyService::class)->run(
            (int) $batch->business_id, (int) $batch->branch_id, $actor->id, 'route_commercial_cash_refund', $data['idempotency_key'],
            $payload, fn () => $this->refundLocked($batch, $entry, $payload, $actor, $data['idempotency_key']), 'sale_refund',
        );
    }

    private function refundLocked(RouteDeliveryBatch $batch, RouteDeliveryBatchPreSale $entry, array $data, User $actor, string $key): array
    {
        RouteDeliveryBatch::query()->lockForUpdate()->findOrFail($batch->id);
        $entry = RouteDeliveryBatchPreSale::query()->where('route_delivery_batch_id', $batch->id)->lockForUpdate()->findOrFail($entry->id);
        $preSale = PreSale::query()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->lockForUpdate()->findOrFail($entry->pre_sale_id);
        $sale = Sale::query()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->lockForUpdate()->findOrFail($entry->sale_id);
        $correction = $sale->commercialCorrection()->where('entry_id', $entry->id)->first();
        if (! $correction || $sale->is_credit_sale || $sale->id !== $data['sale_id']) {
            throw ValidationException::withMessages(['sale_id' => 'Consulta la venta vigente de ruta sin crédito antes de devolver efectivo.']);
        }
        $financial = $this->corrections->assertFinancialReviewable($entry, $preSale, $sale);
        $excess = bcsub($sale->amount_paid, $sale->total, 2);
        if (! in_array($data['payment_id'], $financial['payment_ids'] ?? [], true)
            || bccomp($data['amount'], $excess, 2) > 0) {
            throw ValidationException::withMessages(['amount' => 'La devolución debe corresponder a un pago vigente y no exceder la obligación pendiente.']);
        }

        $payment = SalePayment::query()->where('business_id', $batch->business_id)->lockForUpdate()->findOrFail($data['payment_id']);
        $origin = $payment->route_post_conversion_collection_id
            ? RoutePostConversionCollection::query()->lockForUpdate()->findOrFail($payment->route_post_conversion_collection_id)
            : RouteDeliveryCollection::query()->lockForUpdate()->findOrFail($payment->route_delivery_collection_id);
        $returned = SaleRefund::query()->where('sale_payment_id', $payment->id)->where('status', 'confirmed')->sum('amount');
        if ($payment->method !== 'cash' || bccomp($data['amount'], bcsub($payment->amount, (string) $returned, 2), 2) > 0) {
            throw ValidationException::withMessages(['amount' => 'El pago seleccionado no dispone de ese importe en efectivo.']);
        }

        $settlementKey = $origin instanceof RoutePostConversionCollection ? 'route_post_conversion_collection_id' : 'route_delivery_collection_id';
        $settlementItems = RouteCashSettlementItem::query()->where($settlementKey, $origin->id)->where('is_active', true);
        $session = null;
        if ($data['source'] === 'custody') {
            if ($origin->custody_status !== 'held_by_collector' || (clone $settlementItems)->exists()) {
                throw ValidationException::withMessages(['source' => 'El efectivo debe estar bajo custodia y libre de reservas de liquidación.']);
            }
        } else {
            $posted = $origin->custody_status === 'posted_to_branch_cash'
                && ($origin->cash_movement_id || $settlementItems->whereHas('settlement', fn ($query) => $query
                    ->where('status', 'confirmed')->whereNotNull('cash_movement_id')
                    ->whereColumn('received_amount', 'expected_amount'))->exists());
            if (! $posted) {
                throw ValidationException::withMessages(['source' => 'Se requiere evidencia del ingreso en caja. Si la liquidación tiene diferencias, concílialas antes de devolver efectivo.']);
            }
            $session = CashRegister::requireOpenSession((int) $batch->business_id, 'Abre caja para confirmar la devolución física.', true, (int) $batch->branch_id);
            if (bccomp($data['amount'], (string) CashRegister::expectedCash($session->id), 2) > 0) {
                throw ValidationException::withMessages(['amount' => 'La caja actual no dispone del efectivo para la devolución.']);
            }
        }

        $refund = SaleRefund::query()->create([
            'business_id' => $batch->business_id, 'branch_id' => $batch->branch_id,
            'route_commercial_correction_id' => $correction->id, 'sale_id' => $sale->id, 'sale_payment_id' => $payment->id,
            'amount' => $data['amount'], 'original_payment_method' => 'cash', 'refund_method' => 'cash', 'status' => 'confirmed',
            'refund_source' => $data['source'], 'reason' => $data['reason'], 'evidence' => $data['evidence'],
            'refunded_to' => $sale->customer_name, 'refunded_by' => $actor->id, 'refunded_at' => now(),
            'cash_register_session_id' => $session?->id, 'idempotency_key' => $key,
        ]);
        if ($session) {
            $movement = CashRegister::recordMovement($session, 'sale_refund_cash', -(float) $data['amount'],
                'sale_refund', $refund->id, 'Devolución parcial de ruta #'.$entry->id, $actor->id);
            $refund->update(['cash_movement_id' => $movement->id]);
        }
        $paid = bcsub($sale->amount_paid, $refund->amount, 2);
        $sale->update(['amount_paid' => $paid]);

        return ['result_id' => $refund->id, 'response_payload' => [
            'refund_id' => $refund->id, 'sale_id' => $sale->id, 'amount' => $refund->amount,
            'refund_due' => bcsub($paid, $sale->total, 2),
        ]];
    }
}
