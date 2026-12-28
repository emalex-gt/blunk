<?php

namespace App\Services\Fiscal;

use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\CreditReceiptLineInvoice;
use App\Models\CustomerAccountMovement;
use App\Models\ElectronicDocument;
use App\Models\FelCertificationAttempt;
use App\Models\FelIncident;
use App\Models\FiscalDocumentIntent;
use App\Models\PreSale;
use App\Models\RouteDeliveryStop;
use App\Models\TenantFelSetting;
use App\Models\User;
use App\Services\Fel\FelException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNit;
use App\Services\ManualBillingControlService;
use App\Services\SaleStockCancellationService;
use App\Support\CashRegister;
use App\Support\CashRegisterClosingCorrections;
use App\Support\Credits;
use Illuminate\Support\Facades\DB;

final class ProvisionalCashSaleCancellation
{
    public function assertEligibleIntent(FiscalDocumentIntent $intent): void
    {
        $retry = last($intent->last_reconciliation_result['manual_retries'] ?? []);
        if ($intent->status !== FiscalDocumentIntent::UNKNOWN || $intent->country !== 'GT'
            || $intent->provider !== 'digifact' || $intent->document_type !== 'invoice' || $intent->operation_type !== 'sale'
            || ! $intent->provisional_accepted_at || ! $intent->provisional_accepted_by
            || data_get($intent->fiscal_payload, 'Header.DocType') !== 'FACT'
            || ! $intent->finalized_sale_id || ! $intent->branch_id || ! $intent->cash_register_session_id
            || $intent->certified_at || $intent->finalized_at
            || $this->hasAuthorization($intent->provider_response) || $this->hasAuthorization($intent->certification_dispatch_response)
            || $this->hasAuthorization(data_get($intent->last_reconciliation_result, 'response.raw'))
            || $this->hasAuthorization(data_get($intent->last_reconciliation_result, 'primary.raw'))
            || in_array($retry['status'] ?? null, ['dispatched', 'conflict', 'certified'], true)
            || filled($retry['xml_base64'] ?? null) || $this->hasAuthorization($retry['response'] ?? null)
            || filled(data_get($intent->last_reconciliation_result, 'identity_conflict.authNumber'))) {
            throw new FelException('La intención no es elegible para cierre comercial sin DTE.');
        }
    }

    /** The caller holds the session lock used to serialize certification and reconciliation. */
    public function apply(FiscalDocumentIntent $intent, User $actor, string $reason, array $evidence): FiscalDocumentIntent
    {
        abort_unless($actor->is_super_admin, 403);

        return DB::transaction(function () use ($intent, $actor, $reason, $evidence) {
            Credits::lockSaleInventoryConfiguration($intent->business_id, (int) $intent->finalized_sale_id);
            $current = FiscalDocumentIntent::query()->lockForUpdate()->findOrFail($intent->id);
            $this->assertEligibleIntent($current);
            $settings = TenantFelSetting::query()->where('business_id', $current->business_id)->sharedLock()->first();
            $issuer = $current->certification_dispatch['issuer'] ?? data_get($current->fiscal_payload, 'Seller.TaxID');
            if (! $settings || $settings->provider !== $current->provider || $settings->environment !== $current->environment
                || blank($issuer) || DigifactNit::normalizeIssuerTaxId($issuer) !== DigifactNit::normalizeIssuerTaxId($settings->issuer_tax_id)
                || \Illuminate\Support\Carbon::parse($evidence['checked_at'])->lt(now()->subMinutes(5))) {
                throw new FelException('La configuración fiscal cambió o la evidencia ya no es reciente. Repite la verificación.');
            }
            $sale = $current->finalizedSale()->lockForUpdate()->firstOrFail();
            if ((int) $sale->business_id !== (int) $current->business_id || (int) $sale->branch_id !== (int) $current->branch_id
                || $sale->status !== 'completed' || $sale->document_type !== 'invoice'
                || $sale->certification_status === 'certified' || filled($sale->fel_uuid) || $sale->fel_certified_at
                || $this->hasAuthorization($sale->fel_raw_response) || $sale->is_credit_sale || $sale->quotation_id
                || $sale->payment_method !== 'cash' || $sale->payment_status !== 'paid'
                || $sale->routeDeliveryCollections()->exists() || $sale->routePostConversionCollections()->exists()
                || $sale->commercialCorrection()->exists() || $sale->commercialSupersession()->exists()
                || $sale->routeOperationReturn()->exists() || $sale->refunds()->exists()
                || ! $sale->items()->exists()
                || $sale->creditPaymentAllocations()->exists()
                || PreSale::query()->where('converted_sale_id', $sale->id)->exists()
                || RouteDeliveryStop::query()->where('sale_id', $sale->id)->exists()
                || CreditReceiptLineInvoice::query()->where('sale_id', $sale->id)->exists()
                || CustomerAccountMovement::query()->where('sale_id', $sale->id)->exists()
                || FelCertificationAttempt::query()->where('sale_id', $sale->id)->exists()
                || ElectronicDocument::query()->where('sale_id', $sale->id)->exists()
                || $sale->electronic_document_id) {
                throw new FelException('Solo se admite una venta POS en efectivo sin vínculos fiscales, de crédito, rutas, devoluciones ni cotizaciones.');
            }

            $payments = $sale->payments()->lockForUpdate()->limit(2)->get();
            $payment = $payments->first();
            $session = CashRegisterSession::query()->where('business_id', $sale->business_id)
                ->where('branch_id', $sale->branch_id)->lockForUpdate()->find($current->cash_register_session_id);
            $movements = CashMovement::query()->where('business_id', $sale->business_id)
                ->where('reference_type', 'sale')->where('reference_id', $sale->id)
                ->whereIn('type', ['sale_cash', 'sale_cash_cancel'])->lockForUpdate()->limit(2)->get();
            $movement = $movements->first();
            if ($payments->count() !== 1 || $movements->count() !== 1 || ! $session || $session->status !== 'open'
                || (int) $payment->business_id !== (int) $sale->business_id || $payment->method !== 'cash' || $payment->status !== 'captured'
                || $payment->route_pre_sale_collection_id || $payment->route_delivery_collection_id
                || $payment->route_post_conversion_collection_id || $payment->route_immediate_paid_entry_id
                || (int) $movement->branch_id !== (int) $sale->branch_id || $movement->type !== 'sale_cash'
                || (int) $payment->cash_register_session_id !== (int) $session->id
                || (int) $movement->cash_register_session_id !== (int) $session->id
                || bccomp($sale->total, '0', 2) <= 0 || bccomp($payment->amount, $sale->total, 2) !== 0
                || bccomp($sale->amount_paid ?? '0', $sale->total, 2) !== 0
                || bccomp($movement->amount, $sale->total, 2) !== 0
                || bccomp((string) CashRegister::expectedCash($session->id), $movement->amount, 2) < 0) {
                throw new FelException('La venta requiere un único cobro y movimiento coincidentes, y efectivo disponible en la caja original abierta.');
            }

            app(SaleStockCancellationService::class)->restore($sale, $actor, requireCompleteReturn: true, branchId: $sale->branch_id);
            $refund = CashRegister::recordMovement(
                $session, 'sale_cash_cancel', -(float) $movement->amount, 'sale', $sale->id,
                stockMovementNote('sale_cancel', $sale->business_number ?: $sale->id), $actor->id,
            );
            $sale->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason, 'certification_status' => FiscalDocumentIntent::CANCELLED_NO_DTE,
            ]);
            app(ManualBillingControlService::class)->cancel($sale);
            CashRegisterClosingCorrections::recordSaleCancellation($sale, $session, $actor->id, $reason, $sale->branch_id);
            $current->update([
                'status' => FiscalDocumentIntent::CANCELLED_NO_DTE,
                'next_reconciliation_at' => null,
                'last_reconciliation_at' => $evidence['checked_at'],
                'last_reconciliation_result' => [
                    ...($current->last_reconciliation_result ?? []),
                    'outcome' => FiscalDocumentIntent::CANCELLED_NO_DTE,
                    'administrative_resolution' => $evidence + [
                        'actor_id' => $actor->id, 'reason' => $reason, 'resolved_at' => now()->toIso8601String(),
                        'cash_register_session_id' => $session->id, 'cash_original_movement_id' => $movement->id,
                        'cash_refund_movement_id' => $refund->id,
                    ],
                ],
            ]);
            FelIncident::query()->firstOrCreate([
                'business_id' => $sale->business_id, 'sale_id' => $sale->id,
                'internal_reference' => $current->internal_reference, 'type' => 'commercial_cancellation_without_dte',
            ], [
                'severity' => 'critical', 'status' => 'open', 'created_by' => $actor->id,
                'message' => 'Anulación comercial interna sin DTE. La situación fiscal sigue pendiente de revisión.',
                'metadata' => ['intent_id' => $current->id],
            ]);

            return $current;
        });
    }

    private function hasAuthorization(mixed $response): bool
    {
        if (! is_array($response) || $response === []) {
            return is_string($response) && trim($response) !== '';
        }

        $identifiers = app(DigifactInvoiceService::class)->extractCertificationIdentifiers($response);

        return filled($identifiers['uuid']) || filled($identifiers['xml_base64']);
    }
}
