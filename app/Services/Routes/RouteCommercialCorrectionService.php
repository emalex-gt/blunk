<?php

namespace App\Services\Routes;

use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditPaymentAllocation;
use App\Models\CreditReceiptLineInvoice;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\ManualBillingControl;
use App\Models\PreSale;
use App\Models\Product;
use App\Models\RouteCommercialCorrection;
use App\Models\RouteCashSettlementItem;
use App\Models\RouteDeliveryBatch;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\RouteDeliveryCollection;
use App\Models\RouteDeliveryStop;
use App\Models\RouteExternalDeliveryReconciliationItem;
use App\Models\RouteFelCorrectionPlan;
use App\Models\RoutePendingCollectionCase;
use App\Models\RoutePostConversionCollection;
use App\Models\RoutePreSaleCollection;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ManualBillingControlService;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNit;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\BusinessCounter;
use App\Support\Credits;
use App\Support\IdempotencyResult;
use App\Support\IdempotencyService;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\Inventory\StockReservationService;
use App\Support\Permissions;
use App\Support\PriceLists;
use App\Support\StockAvailability;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RouteCommercialCorrectionService
{
    private const FISCAL_FIELDS = [
        'electronic_document_id', 'certification_status', 'fel_status', 'fel_internal_reference', 'fel_uuid',
        'fel_series', 'fel_number', 'fel_certified_at', 'fel_issued_at', 'fel_raw_response',
        'fel_xml_path', 'fel_html_path', 'fel_pdf_url', 'fel_pdf_path',
    ];

    public function __construct(
        private readonly StockReservationService $reservations,
        private readonly ManualBillingControlService $manualBilling,
    ) {}

    public function correct(RouteDeliveryBatchPreSale|PreSale $operation, array $data, User $actor): IdempotencyResult
    {
        $entry = $operation instanceof RouteDeliveryBatchPreSale ? $operation : null;
        $batch = $entry?->batch()->firstOrFail();
        $businessId = (int) ($batch ?? $operation)->business_id;
        $branchId = (int) ($batch ?? $operation)->branch_id;
        $preSaleId = (int) ($entry ? $entry->pre_sale_id : $operation->id);
        $this->authorize($batch ?? $operation, $actor);

        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Indica el motivo de la corrección.']);
        }
        $items = collect($data['items'])->map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => ProductQuantityPolicy::canonical($item['quantity']),
            'returned_quantity' => ProductQuantityPolicy::canonical($item['returned_quantity'] ?? 0),
            'additional_origin' => $item['additional_origin'] ?? null,
        ])->sortBy('product_id')->values()->all();
        $quote = $data['quote'] ?? null;
        $financialConfirmed = (bool) ($data['confirm_financial'] ?? false);
        $financeDifference = (bool) ($data['finance_difference'] ?? false);

        return app(IdempotencyService::class)->run(
            $businessId, $branchId, $actor->id, 'route_commercial_correction', $data['idempotency_key'],
            ['pre_sale_id' => $preSaleId, 'entry_id' => $entry?->id, 'sale_id' => (int) $data['sale_id'], 'reason' => $reason, 'items' => $items,
                ...($quote === null ? [] : ['quote' => $quote]),
                ...($financialConfirmed ? ['confirm_financial' => true] : []),
                ...($financeDifference ? ['finance_difference' => true] : [])],
            fn () => $this->apply($entry, $batch, $preSaleId, (int) $data['sale_id'], collect($items)->keyBy('product_id'), $reason, $actor, $quote, $financialConfirmed, $financeDifference),
            'route_commercial_correction',
            beforeClaim: function () use ($businessId, $branchId): void {
                Credits::lockInventoryConfiguration($businessId);
                Branch::query()->where('business_id', $businessId)->where('is_active', true)
                    ->lock('for key share')->findOrFail($branchId, ['id']);
            },
        );
    }

    public function canAccess(RouteDeliveryBatch|PreSale $operation, User $actor): bool
    {
        $permissions = match ($operation instanceof RouteDeliveryBatch ? $operation->delivery_tracking_snapshot : null) {
            'external' => [Permissions::ROUTES_EXTERNAL_DELIVERY_RECONCILE_CORRECT],
            'in_app' => [Permissions::ROUTES_DELIVERY_RUNS_CORRECT],
            default => [Permissions::ROUTES_PRE_SALES_ADMIN_VIEW, Permissions::ROUTES_PRE_SALES_EDIT],
        };
        return $actor->is_active && (int) $actor->business_id === (int) $operation->business_id
            && (int) $actor->current_branch_id === (int) $operation->branch_id
            && collect($permissions)->every(fn ($permission) => Permissions::userHas($actor, $permission));
    }

    public function authorize(RouteDeliveryBatch|PreSale $operation, User $actor): void
    {
        abort_unless($this->canAccess($operation, $actor)
            && (int) BranchInventory::activeBranch((int) $operation->business_id)->id === (int) $operation->branch_id, 403);
    }

    public function prepareFiscal(RouteDeliveryBatchPreSale $entry, array $data, User $actor): RouteFelCorrectionPlan
    {
        $batch = $entry->batch()->firstOrFail();
        $this->authorize($batch, $actor);
        abort_unless(Permissions::userHas($actor, Permissions::SALES_CANCEL), 403);
        $saleId = (int) $data['sale_id'];
        $reason = trim($data['reason']);
        if ($reason === '' || ! isset($data['quote'])) {
            throw ValidationException::withMessages(['quote' => 'Calcula la corrección fiscal, verifica los importes e indica el motivo.']);
        }
        $items = collect($data['items'])->keyBy('product_id')->sortKeys();
        $financialConfirmed = (bool) ($data['confirm_financial'] ?? false);
        $financeDifference = (bool) ($data['finance_difference'] ?? false);
        $fingerprintData = ['items' => $items->all(), 'quote' => $data['quote'], 'reason' => $reason];
        $fingerprint = IdempotencyService::requestHash($fingerprintData
            + ($financialConfirmed ? ['confirm_financial' => true] : []) + ($financeDifference ? ['finance_difference' => true] : []));

        return DB::transaction(function () use ($batch, $entry, $actor, $saleId, $reason, $items, $fingerprint, $data, $financialConfirmed, $financeDifference) {
            Credits::lockInventoryConfiguration((int) $batch->business_id);
            $document = ElectronicDocument::query()->where('business_id', $batch->business_id)->where('sale_id', $saleId)
                ->lockForUpdate()->firstOrFail();
            $plan = RouteFelCorrectionPlan::query()->where('electronic_document_id', $document->id)->first();
            if ($plan) {
                if ((int) $plan->entry_id !== (int) $entry->id || $plan->fingerprint !== $fingerprint
                    || $plan->idempotency_key !== $data['idempotency_key']) {
                    throw ValidationException::withMessages(['sale_id' => 'La venta ya tiene una corrección fiscal registrada.']);
                }
                return $plan;
            }
            if (FelCancellationRequest::query()->where('electronic_document_id', $document->id)->exists()) {
                throw ValidationException::withMessages(['sale_id' => 'El DTE ya tiene una anulación con otro propósito.']);
            }

            return $this->apply($entry, $batch, (int) $entry->pre_sale_id, $saleId, $items, $reason,
                $actor, $data['quote'], $financialConfirmed, $financeDifference, planning: $document, planIdentity: [
                    'fingerprint' => $fingerprint, 'idempotency_key' => $data['idempotency_key'],
                ]);
        });
    }

    public function applyFiscal(RouteFelCorrectionPlan $plan, FelCancellationRequest $request, User $actor): void
    {
        if (! $request->canFinalizeLocally() || (int) $request->route_fel_correction_plan_id !== (int) $plan->id
            || (int) $request->sale_id !== (int) $plan->sale_id || (int) $request->electronic_document_id !== (int) $plan->electronic_document_id
            || (int) $request->business_id !== (int) $plan->business_id) {
            throw ValidationException::withMessages(['fel' => 'Falta una confirmación fiscal válida para este plan.']);
        }
        $entry = RouteDeliveryBatchPreSale::query()->findOrFail($plan->entry_id);
        $batch = $entry->batch()->where('business_id', $plan->business_id)->where('branch_id', $plan->branch_id)->firstOrFail();
        abort_unless($actor->is_super_admin || $this->canAccess($batch, $actor), 403);
        $this->apply($entry, $batch, (int) $entry->pre_sale_id, (int) $plan->sale_id, collect(), $plan->reason,
            $actor, null, isset($plan->commercial_snapshot['financial']),
            (bool) ($plan->commercial_snapshot['finance_difference'] ?? false), fiscalPlan: $plan);
    }

    public function assertReviewable(RouteDeliveryBatchPreSale $entry, PreSale $preSale, ?Sale $sale): array
    {
        if (! $sale || ! $entry->matchesCurrentSale($preSale)
            || (int) $preSale->customer_id !== (int) $sale->customer_id) {
            throw ValidationException::withMessages(['sale_id' => 'No hay una venta vigente consistente para esta operación.']);
        }
        $account = $sale->is_credit_sale ? CustomerCreditAccount::query()->where('business_id', $sale->business_id)
            ->where('customer_id', $sale->customer_id)->first() : null;
        return $this->assertEligible($preSale, $sale, $account);
    }

    public function preview(RouteDeliveryBatchPreSale $entry, PreSale $preSale, ?Sale $sale, array $data, User $actor): array
    {
        $payment = $sale?->document_type === 'invoice'
            ? $this->reviewFiscal($entry, $preSale, $sale, $actor)
            : $this->assertReviewable($entry, $preSale, $sale);
        if ($sale->id !== (int) $data['sale_id']) {
            throw ValidationException::withMessages(['sale_id' => 'La venta vigente cambió. Actualiza la página.']);
        }
        [$lines, $changes] = $this->replacementLines($sale, collect($data['items'])->keyBy('product_id'), preview: true);
        $total = $this->validatedTotal($lines, $changes);
        $financial = $this->financialResult($sale, $total, $payment, $actor);
        return [
            'quote' => $this->quote($sale, $lines),
            'total' => $total,
            'discount' => bcsub($this->sumMoney($lines, 'total_before_discount'), $total, 2),
            'difference' => bcsub($total, $sale->total, 2),
            'pending_before' => $financial['pending_before'],
            'pending_after' => $financial['pending_after'],
            'financial' => $financial,
            'changes' => $changes,
            'lines' => collect($lines)->groupBy('product_id')->map(fn ($productLines, $productId) => [
                'product_id' => (int) $productId, 'total' => $this->sumMoney($productLines->all(), 'total'),
            ])->values(),
        ];
    }

    private function apply(?RouteDeliveryBatchPreSale $entry, ?RouteDeliveryBatch $batch, int $preSaleId, int $expectedSaleId, Collection $requested, string $reason, User $actor, ?string $quote, bool $financialConfirmed, bool $financeDifference, ?ElectronicDocument $planning = null, ?RouteFelCorrectionPlan $fiscalPlan = null, array $planIdentity = []): array|RouteFelCorrectionPlan
    {
        $businessId = (int) ($fiscalPlan?->business_id ?? $actor->business_id);
        $branchId = (int) ($fiscalPlan?->branch_id ?? $actor->current_branch_id);
        $source = null;
        if ($entry) {
            RouteDeliveryBatch::query()->where('business_id', $businessId)->where('branch_id', $branchId)
                ->lockForUpdate()->findOrFail($batch->id);
            $entry = RouteDeliveryBatchPreSale::query()->where('route_delivery_batch_id', $batch->id)
                ->where('pre_sale_id', $preSaleId)->lockForUpdate()->findOrFail($entry->id);
            $source = $this->deliverySource($entry);
            if ((int) $entry->sale_id !== $expectedSaleId
                || ($source && ((int) $source->sale_id !== $expectedSaleId || (int) $source->pre_sale_id !== $preSaleId
                    || (int) $source->business_id !== $businessId || (int) $source->branch_id !== $branchId))) {
                throw ValidationException::withMessages(['sale_id' => 'La operación cambió. Consulta la venta vigente antes de corregir.']);
            }
        }

        $preSale = PreSale::query()->where('business_id', $businessId)->where('branch_id', $branchId)
            ->lockForUpdate()->findOrFail($preSaleId);
        if ($preSale->currentCommercialSaleId() !== $expectedSaleId
            || (! $entry && RouteDeliveryBatchPreSale::query()->where('pre_sale_id', $preSaleId)->exists())) {
            throw ValidationException::withMessages(['sale_id' => 'Consulta la venta vigente y corrige desde su operación de origen.']);
        }
        $saleQuery = Sale::query()->where('business_id', $businessId)->where('branch_id', $branchId)->whereKey($expectedSaleId);
        $identity = (clone $saleQuery)->firstOrFail(['id', 'customer_id', 'is_credit_sale']);
        // Cartera toma la cuenta antes de bloquear ventas para aplicar abonos.
        $account = $identity->is_credit_sale ? CustomerCreditAccount::query()->where('business_id', $businessId)
            ->where('customer_id', $identity->customer_id)->lockForUpdate()->first() : null;
        if ($financeDifference && ! $identity->is_credit_sale) {
            $customer = Customer::query()->where('business_id', $businessId)->find($identity->customer_id);
            if ($this->canAuthorizeCredit($businessId, $customer, $actor)) {
                $account = AccountsReceivable::accountFor($customer, $branchId, true);
            }
        }
        $sale = $saleQuery->lockForUpdate()->firstOrFail();
        if ((int) $sale->customer_id !== (int) $preSale->customer_id || $sale->is_credit_sale !== $identity->is_credit_sale) {
            throw ValidationException::withMessages(['sale_id' => 'La identidad comercial de la venta es inconsistente.']);
        }
        $fiscal = $planning || $fiscalPlan;
        $settlementEvidence = $fiscal ? $this->lockFiscalCollections($preSale) : [];
        $payment = $fiscal ? $this->assertFiscalEligible($preSale, $sale, $account) : $this->assertEligible($preSale, $sale, $account);

        if ($fiscalPlan) {
            $fiscalPlan = RouteFelCorrectionPlan::query()->lockForUpdate()->findOrFail($fiscalPlan->id);
            [$lines, $changes] = $this->consumeFiscalHold($fiscalPlan, $sale);
        } else {
            [$lines, $changes] = $this->replacementLines($sale, $requested);
        }
        $subtotal = $this->sumMoney($lines, 'total_before_discount');
        $total = $this->validatedTotal($lines, $changes);
        $financial = $this->financialResult($sale, $total, $payment, $actor, $financeDifference);
        $discount = bcsub($subtotal, $total, 2);
        if ($quote !== null && ! hash_equals($this->quote($sale, $lines), $quote)) {
            throw ValidationException::withMessages(['quote' => 'Los importes del cálculo cambiaron. Vuelve a calcular antes de confirmar.']);
        }
        if ($financial['blocked_reason']) {
            throw ValidationException::withMessages(['financial' => $financial['blocked_reason']]);
        }
        if ($financial['requires_confirmation'] && ! $financialConfirmed) {
            throw ValidationException::withMessages(['confirm_financial' => 'Confirma que los pagos se conservarán con el nuevo saldo indicado.']);
        }
        if ($fiscal) {
            $evidence = [
                'payment' => $payment, 'settlements' => $settlementEvidence, 'paid' => $financial['paid'],
                'due' => $financial['pending_after'], 'excess' => $financial['excess'], 'credit' => $financial['credit_difference'],
                'allocations' => CustomerCreditPaymentAllocation::query()->whereIn('id', $payment['allocation_ids'] ?? [])
                    ->orderBy('id')->get(['id', 'payment_id', 'sale_id', 'amount'])->toArray(),
                'payments' => SalePayment::query()->whereIn('id', $payment['payment_ids'] ?? array_filter([$payment['payment_id'] ?? null]))
                    ->orderBy('id')->get(['id', 'sale_id', 'status', 'method', 'amount', 'cash_register_session_id'])->toArray(),
            ];
            if ($planning) {
                return $this->storeFiscalPlan($entry, $sale, $planning, $actor, $reason, $planIdentity, $lines, $changes,
                    $total, $financial, $evidence, $financeDifference);
            }
            if (isset($fiscalPlan->commercial_snapshot['financial'])
                && IdempotencyService::requestHash($fiscalPlan->commercial_snapshot['financial']) !== IdempotencyService::requestHash($evidence)) {
                throw ValidationException::withMessages(['financial' => 'Los pagos o liquidaciones difieren del plan fiscal. Se requiere conciliación.']);
            }
        }

        AccountsReceivable::cancelSaleCharge($sale, $actor, $sale->branch_id);
        $isCreditSale = $sale->is_credit_sale || $financial['credit_difference'];
        if ($isCreditSale && bccomp($financial['pending_after'], '0', 2) > 0) {
            if (! $account) {
                throw ValidationException::withMessages(['financial' => 'No se pudo bloquear la cuenta de crédito. Vuelve a calcular.']);
            }
            $customer = Customer::query()->where('business_id', $businessId)->findOrFail($sale->customer_id);
            AccountsReceivable::assertCanCharge($customer, (float) $financial['pending_after'], $branchId);
        }
        $continueRouteCollection = ! $isCreditSale && ! $financial['requires_confirmation'] && $sale->routeComplementDue() !== null;
        $sale->update([
            'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id,
            'cancellation_reason' => $reason,
        ]);
        $this->manualBilling->cancel($sale);

        $replacement = $sale->replicate(['business_number', 'cancelled_at', 'cancelled_by', 'cancellation_reason',
            ...($fiscal ? self::FISCAL_FIELDS : [])]);
        $replacement->fill([
            'business_number' => BusinessCounter::next((int) $sale->business_id, 'sales'),
            'status' => 'completed',
            'subtotal_before_discount' => $subtotal, 'total' => $total,
            'discount_amount' => $discount, 'discount_value' => $discount,
            'discount_type' => bccomp($discount, '0', 2) > 0 ? 'fixed' : null,
            'payment_status' => match (true) {
                bccomp($financial['pending_after'], '0', 2) === 0 => 'paid',
                $financial['requires_confirmation'] => 'partial',
                default => 'unpaid',
            },
            'amount_paid' => $financial['paid'],
            'payment_method' => $isCreditSale ? 'credit' : $sale->payment_method,
            'is_credit_sale' => $isCreditSale,
            'credit_balance' => $isCreditSale ? $financial['pending_after'] : 0, 'fel_status' => null,
            ...($fiscal ? ['certification_status' => 'pending'] : []),
        ])->save();
        $replacement->items()->createMany($lines);
        AccountsReceivable::createCharge($replacement, $actor->id, outstandingOnly: true);
        $this->manualBilling->capture($replacement);

        foreach ($changes as &$change) {
            $change['stock_movement_id'] = $this->moveStock($change, $sale, $replacement, $actor);
        }
        unset($change);
        $financialSnapshot = $financial['requires_confirmation'] ? [...$financial, ...$payment] : null;
        if ($continueRouteCollection) {
            $financialSnapshot = ['route_collection_continuation' => true];
        }
        $correction = RouteCommercialCorrection::query()->create([
            'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id,
            'pre_sale_id' => $preSale->id, 'entry_id' => $entry?->id,
            'superseded_sale_id' => $sale->id, 'replacement_sale_id' => $replacement->id,
            'created_by' => $actor->id, 'reason' => $reason, 'stock_changes' => $changes,
            'financial_snapshot' => $financialSnapshot,
        ]);
        // These are operating references. The conversion and preparation remain historical.
        $entry?->update(['sale_id' => $replacement->id]);
        $source?->update(['sale_id' => $replacement->id]);
        if ($entry) {
            RoutePendingCollectionCase::query()->where('route_delivery_batch_pre_sale_id', $entry->id)
                ->where('sale_id', $sale->id)->whereIn('status', ['open', 'not_applicable'])->update(['sale_id' => $replacement->id]);
        }
        if ($fiscalPlan) {
            $intent = app(FiscalDocumentIntentService::class)->createForExistingSale($replacement, 'route-fel-correction-'.$fiscalPlan->id, $actor->id,
                routePlan: $fiscalPlan);
            $fiscalPlan->update(['replacement_sale_id' => $replacement->id, 'fiscal_document_intent_id' => $intent->id]);
        }

        return ['result_id' => $correction->id, 'response_payload' => [
            'correction_id' => $correction->id, 'superseded_sale_id' => $sale->id,
            'sale_id' => $replacement->id, 'previous_total' => $sale->total, 'total' => $replacement->total,
            'financial' => $financial,
        ]];
    }

    private function deliverySource(RouteDeliveryBatchPreSale $entry): RouteDeliveryStop|RouteExternalDeliveryReconciliationItem|null
    {
        $stop = $entry->deliveryStop()->lockForUpdate()->first();
        $external = $entry->externalDeliveryReconciliationItem()->lockForUpdate()->first();
        if ($stop && $external) {
            throw ValidationException::withMessages(['sale_id' => 'La operación tiene orígenes de entrega contradictorios.']);
        }

        return $stop ?? $external;
    }

    public function reviewFiscal(RouteDeliveryBatchPreSale $entry, PreSale $preSale, Sale $sale, User $actor): array
    {
        abort_unless(Permissions::userHas($actor, Permissions::SALES_CANCEL), 403);
        if (! $entry->matchesCurrentSale($preSale) || (int) $preSale->customer_id !== (int) $sale->customer_id
            || RouteFelCorrectionPlan::query()->where('sale_id', $sale->id)->exists()) {
            throw ValidationException::withMessages(['sale_id' => 'Consulta el estado de la corrección fiscal existente.']);
        }
        $account = $sale->is_credit_sale ? CustomerCreditAccount::query()->where('business_id', $sale->business_id)
            ->where('customer_id', $sale->customer_id)->first() : null;

        return $this->assertFiscalEligible($preSale, $sale, $account);
    }

    public function assertFinancialReviewable(RouteDeliveryBatchPreSale $entry, PreSale $preSale, Sale $sale): array
    {
        if ($sale->document_type !== 'invoice') {
            return $this->assertReviewable($entry, $preSale, $sale);
        }
        RouteFelCorrectionPlan::assertCanApplyPayment($sale);
        if (! $entry->matchesCurrentSale($preSale) || ! RouteFelCorrectionPlan::query()
            ->where('entry_id', $entry->id)->where('business_id', $sale->business_id)->where('replacement_sale_id', $sale->id)
            ->whereHas('intent', fn ($query) => $query->where('status', FiscalDocumentIntent::FINALIZED))->exists()) {
            throw ValidationException::withMessages(['sale_id' => 'La venta fiscal vigente no pertenece a una corrección finalizada.']);
        }

        return $this->assertEligible($preSale, $sale, null, fiscal: true);
    }

    private function assertFiscalEligible(PreSale $preSale, Sale $sale, ?CustomerCreditAccount $account): array
    {
        $document = $sale->electronicDocument;
        if ($sale->document_type !== 'invoice' || $sale->certification_status !== 'certified'
            || ! $document || $document->status !== 'certified' || $document->document_type !== 'invoice'
            || data_get($document->request_payload, 'Header.DocType') !== 'FACT'
            || (int) $document->business_id !== (int) $sale->business_id
            || CreditReceiptLineInvoice::query()->where('sale_id', $sale->id)->exists()
            || ManualBillingControl::query()->where('sale_id', $sale->id)->where('status', 'confirmed')->exists()
            || FiscalDocumentIntent::query()->where('finalized_sale_id', $sale->id)->where('status', '<>', FiscalDocumentIntent::FINALIZED)->exists()) {
            throw ValidationException::withMessages(['sale_id' => 'La corrección fiscal requiere una factura FACT certificada sin reservas de crédito aplicadas ni trámites pendientes.']);
        }
        return $this->assertEligible($preSale, $sale, $account, fiscal: true);
    }

    private function storeFiscalPlan(RouteDeliveryBatchPreSale $entry, Sale $sale, ElectronicDocument $document, User $actor,
        string $reason, array $identity, array $lines, array $changes, string $total, array $financial, array $evidence, bool $financeDifference): RouteFelCorrectionPlan
    {
        if ((int) $sale->electronicDocument?->id !== (int) $document->id) {
            throw ValidationException::withMessages(['sale_id' => 'El DTE certificado de la venta cambió.']);
        }
        $increase = bcsub($financial['pending_after'], $sale->credit_balance ?? '0', 2);
        if (($sale->is_credit_sale || $financial['credit_difference']) && bccomp($increase, '0', 2) > 0) {
            AccountsReceivable::assertCanCharge($sale->customer, (float) $increase, $sale->branch_id);
        }
        $candidate = $sale->replicate(self::FISCAL_FIELDS);
        $candidate->setRelation('items', collect($lines)->map(fn ($line) => new SaleItem($line)));
        $candidate->total = $total;
        if (! module_enabled('fel_gt', $sale->business_id)
            || ! TenantSetting::query()->where('business_id', $sale->business_id)->value('allow_invoices')
            || (strtoupper((string) $candidate->customer_doc_type) === 'CF' && bccomp($total, '2500.00', 2) >= 0)) {
            throw ValidationException::withMessages(['fel' => 'El reemplazo no cumple las condiciones FEL vigentes.']);
        }
        try {
            $cancellationPayload = app(FelCancellationRequestService::class)->validateRouteCorrectionOrigin(
                $document->setRelation('sale', $sale), $actor, $reason);
            foreach (['Taxid' => 'Seller.TaxID', 'IdReceptor' => 'Buyer.TaxID'] as $field => $path) {
                $originalId = data_get($document->request_payload, $path);
                if ($originalId && DigifactNit::normalizeIssuerTaxId((string) $originalId)
                    !== DigifactNit::normalizeIssuerTaxId($cancellationPayload[$field] ?? null)) {
                    throw new FelException('La identidad del emisor o receptor original requiere revisión.');
                }
            }
            app(DigifactInvoiceService::class)->buildIntentPayload($candidate, Str::uuid()->toString());
        } catch (FelException $exception) {
            throw ValidationException::withMessages(['fel' => $exception->getMessage()]);
        }

        $plan = RouteFelCorrectionPlan::query()->create([
            ...$identity, 'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id,
            'entry_id' => $entry->id, 'sale_id' => $sale->id, 'electronic_document_id' => $document->id,
            'created_by' => $actor->id, 'reason' => $reason,
            'commercial_snapshot' => ['lines' => $lines, 'changes' => $changes, 'cancellation_payload' => $cancellationPayload,
                'financial' => $evidence, 'finance_difference' => $financeDifference],
        ]);
        foreach ($changes as $change) {
            if (bccomp($change['added'], '0', 4) > 0) {
                StockReservation::query()->create([
                    'business_id' => $plan->business_id, 'branch_id' => $plan->branch_id,
                    'source_type' => RouteFelCorrectionPlan::STOCK_SOURCE, 'source_id' => $plan->id,
                    'product_id' => $change['product_id'], 'quantity' => $change['added'], 'status' => 'active', 'created_by' => $actor->id,
                ]);
            }
        }

        return $plan;
    }

    private function lockFiscalCollections(PreSale $preSale): array
    {
        $evidence = [];
        // Settlement commands take these same source locks before changing custody or active items.
        foreach ([
            'route_pre_sale_collection_id' => RoutePreSaleCollection::class,
            'route_delivery_collection_id' => RouteDeliveryCollection::class,
            'route_post_conversion_collection_id' => RoutePostConversionCollection::class,
        ] as $key => $model) {
            $collections = $model::query()->where('pre_sale_id', $preSale->id)
                ->where('business_id', $preSale->business_id)->where('branch_id', $preSale->branch_id)
                ->orderBy('id')->lockForUpdate()->get(['id', 'status', 'amount', 'custody_status']);
            $settlements = RouteCashSettlementItem::query()->whereIn($key, $collections->modelKeys())->where('is_active', true)
                ->with('settlement:id,status,cash_register_session_id')->orderBy('id')->get();
            if ($settlements->contains(fn ($item) => $item->settlement?->status === 'draft')) {
                throw ValidationException::withMessages(['financial' => 'Cierra o retira la liquidación en borrador antes de iniciar la corrección fiscal.']);
            }
            $evidence[$key] = [
                'collections' => $collections->toArray(),
                'settlements' => $settlements->map(fn ($item) => [
                    'item_id' => $item->id, 'amount' => $item->amount_snapshot, 'settlement' => $item->settlement?->getAttributes(),
                ])->all(),
            ];
        }

        return $evidence;
    }

    private function consumeFiscalHold(RouteFelCorrectionPlan $plan, Sale $sale): array
    {
        $snapshot = $plan->commercial_snapshot;
        $changes = collect($snapshot['changes'])->keyBy('product_id');
        $this->reservations->lockStockRowsForReservation($sale->business_id, $sale->branch_id, $changes->keys()->sort()->all());
        $holds = StockReservation::query()->where('business_id', $sale->business_id)->where('branch_id', $sale->branch_id)
            ->where('source_type', RouteFelCorrectionPlan::STOCK_SOURCE)->where('source_id', $plan->id)
            ->where('status', 'active')->lockForUpdate()->get()->keyBy('product_id');
        foreach ($changes as $id => $change) {
            if (bccomp($holds->get($id)?->quantity ?? '0', $change['added'], 4) !== 0) {
                throw ValidationException::withMessages(['items' => 'La reserva de stock del plan requiere revisión.']);
            }
        }
        StockReservation::query()->whereKey($holds->pluck('id'))->update(['status' => 'consumed', 'consumed_at' => now()]);

        return [$snapshot['lines'], $snapshot['changes']];
    }

    private function assertEligible(PreSale $preSale, Sale $sale, ?CustomerCreditAccount $account, bool $fiscal = false): array
    {
        if ($preSale->status !== PreSale::STATUS_CONVERTED || $sale->status !== 'completed') {
            throw ValidationException::withMessages(['sale_id' => 'La operación no tiene una venta de ruta vigente.']);
        }
        if (! $fiscal && ($sale->document_type !== 'receipt' || $sale->electronic_document_id || $sale->electronicDocument()->exists()
            || $sale->fel_uuid || $sale->fel_number || $sale->fel_series || $sale->fel_certified_at || $sale->fel_internal_reference
            // Legacy receipts can have the database default CERTIFIED in fel_status without a fiscal operation.
            || $sale->certification_status || ($sale->fel_status && $sale->fel_status !== 'CERTIFIED')
            || ManualBillingControl::query()->where('business_id', $sale->business_id)
                ->where('sale_id', $sale->id)->where('status', 'confirmed')->exists()
            || FiscalDocumentIntent::query()->where('business_id', $sale->business_id)
                ->where(fn ($query) => $query->where('finalized_sale_id', $sale->id)
                    ->orWhere('operation_payload->route_pre_sale->pre_sale_id', $preSale->id))->exists())) {
            throw ValidationException::withMessages(['sale_id' => 'La venta tiene documentación o trámite fiscal y no admite liquidación comercial.']);
        }
        $ancestors = RouteCommercialCorrection::query()->where('business_id', $sale->business_id)->where('branch_id', $sale->branch_id)
            ->where('pre_sale_id', $preSale->id)->pluck('superseded_sale_id')->push($sale->id);
        $payments = \App\Models\SalePayment::query()->where('business_id', $sale->business_id)->whereIn('sale_id', $ancestors)->orderBy('id')->get();
        $paid = $sale->amount_paid ?? '0.00';
        $due = bcsub($sale->total, $paid, 2);
        $validStatus = $sale->payment_status === match (true) {
            bccomp($due, '0', 2) <= 0 => 'paid',
            bccomp($paid, '0', 2) > 0 => 'partial',
            default => 'unpaid',
        };
        if (! $validStatus || bccomp($paid, '0', 2) < 0) {
            throw ValidationException::withMessages(['sale_id' => 'El importe cobrado no coincide con el estado de la venta.']);
        }
        $ledger = CustomerAccountMovement::query()->where('business_id', $sale->business_id)->where('sale_id', $sale->id)->get();
        $allocations = CustomerCreditPaymentAllocation::query()->where('business_id', $sale->business_id)->whereIn('sale_id', $ancestors)
            ->whereHas('payment', fn ($query) => $query->where('business_id', $sale->business_id)
                ->where('customer_id', $sale->customer_id)->where('status', 'completed'))->orderBy('id')->get();
        $hasPreCollection = RoutePreSaleCollection::query()->where('pre_sale_id', $preSale->id)->exists();
        $hasDirectCash = CashMovement::query()->where('business_id', $sale->business_id)->where('reference_type', 'sale')
            ->whereIn('reference_id', $ancestors)->exists();
        if (! $sale->is_credit_sale) {
            if ($allocations->isNotEmpty() || $ledger->isNotEmpty() || bccomp($sale->credit_balance ?? '0', '0', 2) !== 0) {
                throw ValidationException::withMessages(['sale_id' => 'El saldo de cartera de la venta requiere conciliación.']);
            }
            if ($hasPreCollection || $hasDirectCash || $payments->contains(fn (SalePayment $payment) => $payment->route_immediate_paid_entry_id !== null)) {
                return $this->verifiedHistoricalReceipt($sale, $preSale, $payments, $paid, $hasPreCollection, $hasDirectCash);
            }
            if ($payments->isEmpty() && bccomp($paid, '0', 2) === 0
                && ! RoutePostConversionCollection::query()->where('pre_sale_id', $preSale->id)->exists()
                && ! RouteDeliveryCollection::query()->whereIn('sale_id', $ancestors)->exists()) {
                return ['source' => 'none'];
            }
            return $this->verifiedRoutePayment($sale, $preSale, $payments, $paid);
        }
        if ($hasPreCollection || $hasDirectCash) {
            throw ValidationException::withMessages(['sale_id' => 'El cobro de preventa o de caja directa requiere conciliación de cartera.']);
        }

        $charge = $ledger->first();
        $priorFinancial = $sale->commercialCorrection()->first()?->financial_snapshot;
        $originalCharge = $priorFinancial['pending_after'] ?? $sale->total;
        $validCharge = bccomp($originalCharge, '0', 2) === 0
            ? $ledger->isEmpty()
            : $ledger->count() === 1 && $charge->type === 'charge' && $charge->direction === 'debit'
                && (int) $charge->customer_credit_account_id === (int) $account?->id
                && bccomp($charge->amount, $originalCharge, 2) === 0;
        $allocated = $allocations->reduce(fn ($sum, $allocation) => bcadd($sum, $allocation->amount, 2), '0');
        $routePayment = ($priorFinancial['credit_difference'] ?? false)
            ? $this->verifiedRoutePayment($sale, $preSale, $payments, bcsub($paid, $allocated, 2))
            : null;
        $paidMatches = $routePayment !== null || ($payments->isEmpty() && bccomp($allocated, $paid, 2) === 0);
        $validCredit = $account && $validCharge && $paidMatches
            && bccomp($sale->credit_balance ?? '0', $due, 2) === 0
            && bccomp($account->current_balance, $sale->credit_balance ?? '0', 2) >= 0;
        if (! $validCredit) {
            throw ValidationException::withMessages(['sale_id' => 'El saldo de cartera de la venta requiere conciliación.']);
        }
        return [...($routePayment ?? ['source' => 'credit']), 'allocation_ids' => $allocations->pluck('id')->all()];
    }

    private function verifiedHistoricalReceipt(Sale $sale, PreSale $preSale, Collection $payments, string $paid, bool $hasPreCollection, bool $hasDirectCash): array
    {
        $error = static fn () => ValidationException::withMessages(['sale_id' => 'El cobro de preventa o caja directa requiere un origen histórico inequívoco.']);
        $payment = $payments->count() === 1 ? $payments->first() : null;
        if (! $payment || $payment->status !== 'captured' || (int) $payment->sale_id !== (int) $preSale->converted_sale_id
            || bccomp($payment->amount, $paid, 2) !== 0 || bccomp($paid, $sale->total, 2) !== 0
            || $payment->route_delivery_collection_id || $payment->route_post_conversion_collection_id
            || \App\Models\SaleRefund::query()->where('sale_payment_id', $payment->id)->exists()) {
            throw $error();
        }

        if ($hasPreCollection && ! $hasDirectCash && ! $payment->route_immediate_paid_entry_id) {
            $collection = RoutePreSaleCollection::query()->where('pre_sale_id', $preSale->id)
                ->where('business_id', $sale->business_id)->where('branch_id', $sale->branch_id)->where('status', 'linked')
                ->whereKey($payment->route_pre_sale_collection_id)->first();
            if (! $collection || $collection->payment_method !== $payment->method || bccomp($collection->amount, $payment->amount, 2) !== 0) {
                throw $error();
            }
            return ['source' => 'pre_sale_collection', 'payment_id' => $payment->id, 'custody_status' => $collection->custody_status];
        }

        $entry = RouteDeliveryBatchPreSale::query()->where('pre_sale_id', $preSale->id)
            ->whereHas('batch', fn ($query) => $query->where('business_id', $sale->business_id)->where('branch_id', $sale->branch_id)
                ->where('collection_workflow_mode_snapshot', RouteBranchCollectionSettingsService::WORKFLOW_IMMEDIATE_PAID))
            ->whereKey($payment->route_immediate_paid_entry_id)->first();
        if (! $entry || $hasPreCollection || $payment->route_pre_sale_collection_id || $hasDirectCash !== ($payment->method === 'cash')) {
            throw $error();
        }
        if ($hasDirectCash) {
            $movements = CashMovement::query()->where('business_id', $sale->business_id)->where('reference_type', 'sale')
                ->where('reference_id', $payment->sale_id)->get();
            $movement = $movements->count() === 1 ? $movements->first() : null;
            if (! $movement || $movement->type !== 'sale_cash' || (int) $movement->branch_id !== (int) $sale->branch_id
                || ! $movement->cash_register_session_id || bccomp($movement->amount, $payment->amount, 2) !== 0) {
                throw $error();
            }
        }

        return ['source' => 'immediate_paid', 'payment_id' => $payment->id];
    }

    private function verifiedRoutePayment(Sale $sale, PreSale $preSale, Collection $payments, string $paid): array
    {
        $sources = $payments->map(function ($payment) use ($sale, $preSale): array {
            $deliveryId = $payment->route_delivery_collection_id;
            $postId = $payment->route_post_conversion_collection_id;
            $collection = match (true) {
                $deliveryId && ! $postId => RouteDeliveryCollection::query()->find($deliveryId),
                $postId && ! $deliveryId => RoutePostConversionCollection::query()->find($postId),
                default => null,
            };
            if (! $collection || $collection->status !== $payment->status
                || (int) $collection->business_id !== (int) $sale->business_id || (int) $collection->branch_id !== (int) $sale->branch_id
                || (int) $collection->pre_sale_id !== (int) $preSale->id || (int) $collection->sale_id !== (int) $payment->sale_id
                || $collection->payment_method !== $payment->method || bccomp($collection->amount, $payment->amount, 2) !== 0) {
                throw ValidationException::withMessages(['sale_id' => 'El historial de cobros de esta operación requiere conciliación.']);
            }
            return ['payment' => $payment, 'collection' => $collection,
                'source' => $deliveryId ? 'delivery_collection' : 'post_conversion_collection',
                'settlement_key' => $deliveryId ? 'route_delivery_collection_id' : 'route_post_conversion_collection_id'];
        })->filter(fn ($row) => $row['payment']->status === 'captured')->values();
        $paymentIds = $sources->pluck('payment.id');
        $returned = \App\Models\SaleRefund::query()->whereIn('sale_payment_id', $paymentIds)->where('status', 'confirmed')->sum('amount');
        $amount = bcsub($sources->reduce(fn ($sum, $row) => bcadd($sum, $row['payment']->amount, 2), '0'), (string) $returned, 2);
        if ($payments->isEmpty() || bccomp($amount, $paid, 2) !== 0) {
            throw ValidationException::withMessages(['sale_id' => 'El historial de cobros de esta operación requiere conciliación.']);
        }
        if ($sources->isEmpty()) {
            return ['source' => 'none'];
        }

        $first = $sources->first();
        return [
            'source' => $first['source'],
            'payment_id' => $first['payment']->id, 'collection_id' => $first['collection']->id,
            'payment_ids' => $paymentIds->all(),
            'custody_status' => $first['collection']->custody_status,
            'settled' => RouteCashSettlementItem::query()->where('is_active', true)
                ->where($first['settlement_key'], $first['collection']->id)
                ->whereHas('settlement', fn ($query) => $query->where('status', 'confirmed'))->exists(),
        ];
    }

    private function financialResult(Sale $sale, string $total, array $payment, User $actor, bool $financeDifference = false): array
    {
        $paid = $sale->amount_paid ?? '0.00';
        $due = bcsub($total, $paid, 2);
        $before = bcsub($sale->total, $paid, 2);
        $routePayment = in_array($payment['source'], ['delivery_collection', 'post_conversion_collection'], true);
        $needsComplement = $routePayment && ! $sale->is_credit_sale && bccomp($due, '0', 2) > 0;
        $creditAllowed = ($needsComplement || ($sale->is_credit_sale && bccomp($due, $before, 2) > 0))
            && $this->canAuthorizeCredit((int) $sale->business_id, $sale->customer, $actor);
        $canFinanceDifference = $needsComplement && $creditAllowed;
        $creditDifference = $routePayment && ($sale->is_credit_sale || ($canFinanceDifference && $financeDifference));
        $blocked = match (true) {
            in_array($payment['source'], ['pre_sale_collection', 'immediate_paid'], true) && bccomp($due, '0', 2) !== 0
                => 'El cobro original de caja o preventa sólo admite correcciones que conservan el importe. La diferencia requiere conciliación.',
            bccomp($due, '0', 2) < 0 && ($sale->is_credit_sale || ! $routePayment) => 'El excedente de esta venta requiere conciliación de cartera.',
            $financeDifference && ! $canFinanceDifference => 'La diferencia no está autorizada como crédito para este cliente, negocio u operador.',
            $sale->is_credit_sale && bccomp($due, $before, 2) > 0 && ! $creditAllowed => 'La política vigente no permite aumentar el saldo de crédito.',
            default => null,
        };

        return [
            'paid' => $paid, 'pending_before' => bccomp($before, '0', 2) < 0 ? '0.00' : $before,
            'pending_after' => bccomp($due, '0', 2) < 0 ? '0.00' : $due,
            'excess' => bccomp($due, '0', 2) < 0 ? bcsub('0', $due, 2) : '0.00',
            'blocked_reason' => $blocked, 'requires_confirmation' => bccomp($paid, '0', 2) > 0,
            'custody_status' => $payment['custody_status'] ?? null,
            'settled' => $payment['settled'] ?? false,
            'can_finance_difference' => $canFinanceDifference, 'credit_difference' => $creditDifference,
        ];
    }

    private function canAuthorizeCredit(int $businessId, ?Customer $customer, User $actor): bool
    {
        return (int) $customer?->business_id === $businessId
            && Credits::salesEnabled($businessId) && Permissions::userHas($actor, Permissions::CREDITS_SALES_CREATE)
            && Credits::isEligibleRouteSaleCustomer($customer);
    }

    private function replacementLines(Sale $sale, Collection $requested, bool $preview = false): array
    {
        $old = $sale->items()->orderBy('id')->when(! $preview, fn ($query) => $query->lockForUpdate())->get()->groupBy('product_id');
        $ids = $old->keys()->merge($requested->keys())->unique()->sort()->values();
        if (! $preview) {
            $this->reservations->lockStockRowsForReservation($sale->business_id, $sale->branch_id, $ids->all());
        }
        $products = Product::query()->where('business_id', $sale->business_id)->whereIn('id', $ids)->get()->keyBy('id');
        $lines = $changes = [];

        foreach ($ids as $id) {
            $product = $products->get($id);
            if (! $product) {
                throw ValidationException::withMessages(['items' => 'Un producto no pertenece a la empresa.']);
            }
            $original = $old->get($id, collect());
            $previous = $original->reduce(fn ($sum, SaleItem $line) => bcadd($sum, $line->quantity, 4), '0');
            $request = $requested->get($id, []);
            $quantity = ProductQuantityPolicy::absolute($product, $request['quantity'] ?? 0);
            $delta = bcsub($quantity, $previous, 4);
            $returned = bccomp($delta, '0', 4) < 0 ? bcsub('0', $delta, 4) : '0';
            $added = bccomp($delta, '0', 4) > 0 ? $delta : '0';
            if (! $preview && bccomp($returned, $request['returned_quantity'] ?? '0', 4) !== 0) {
                throw ValidationException::withMessages(['items' => 'Confirma la devolución física de todas las unidades retiradas por producto.']);
            }
            $remainder = $quantity;
            foreach ($original as $line) {
                if (bccomp($remainder, '0', 4) === 0) {
                    break;
                }
                $kept = bccomp($remainder, $line->quantity, 4) >= 0 ? $line->quantity : $remainder;
                $lines[] = $this->retainedLine($line, $kept);
                $remainder = bcsub($remainder, $kept, 4);
            }
            if (bccomp($added, '0', 4) > 0) {
                if (! $product->is_active || (! $preview && ($request['additional_origin'] ?? null) !== 'branch_stock')) {
                    throw ValidationException::withMessages(['items' => 'Confirma la procedencia de las unidades adicionales desde stock de la sucursal.']);
                }
                BranchInventory::ensureProductInBranch($product, $sale->branch_id);
                if (bccomp(StockAvailability::availableStockExact($product, null, $sale->branch_id), $added, 4) < 0) {
                    throw ValidationException::withMessages(['items' => 'Stock disponible insuficiente para las unidades adicionales.']);
                }
                $lines[] = $this->additionalLine($product, $added, $sale, $preview);
            }
            if (bccomp($delta, '0', 4) !== 0) {
                $changes[] = ['product_id' => $id, 'before' => $previous, 'after' => $quantity,
                    'returned' => $returned, 'added' => $added, 'additional_origin' => $request['additional_origin'] ?? null];
            }
        }

        return [$lines, $changes];
    }

    private function retainedLine(SaleItem $line, string $quantity): array
    {
        $rate = bcdiv($quantity, $line->quantity, 14);
        $originalSubtotal = $line->total_before_discount ?? bcadd($line->total, $line->discount_amount ?? '0', 2);
        $subtotal = $this->money(bcmul($originalSubtotal, $rate, 10));
        $total = $this->money(bcmul($line->total, $rate, 10));
        $cost = $this->money(bcmul($line->total_cost ?? bcmul($line->unit_cost ?? '0', $line->quantity, 8), $rate, 10));
        $discount = bcsub($subtotal, $total, 2);
        $general = $this->money(bcmul($line->general_discount_amount ?? '0', $rate, 10));
        $general = bccomp($general, $discount, 2) > 0 ? $discount : $general;

        return array_replace(Arr::only($line->getAttributes(), $line->getFillable()), [
            'quantity' => $quantity, 'total' => $total, 'total_cost' => $cost, 'profit_amount' => bcsub($total, $cost, 2),
            'total_before_discount' => $subtotal, 'total_after_discount' => $total, 'discount_amount' => $discount,
            'general_discount_amount' => $general, 'line_discount_amount' => bcsub($discount, $general, 2),
        ]);
    }

    private function additionalLine(Product $product, string $quantity, Sale $sale, bool $readOnly): array
    {
        $priceTypeId = TenantSetting::query()->where('business_id', $sale->business_id)->value('pre_sale_price_type_id');
        $price = PriceLists::priceForProduct($product, $priceTypeId ? (int) $priceTypeId : null, $sale->branch_id, readOnly: $readOnly);
        $unitPrice = $this->money((string) $price['price']);
        if (bccomp($unitPrice, '0', 2) <= 0) {
            throw ValidationException::withMessages(['items' => 'El producto adicional necesita un precio de venta válido.']);
        }
        $total = $this->money(bcmul($unitPrice, $quantity, 8));
        $unitCost = (string) ($product->cost_price ?? 0);
        $cost = $this->money(bcmul($unitCost, $quantity, 8));

        return [
            'business_id' => $sale->business_id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => $quantity, 'unit_price' => $unitPrice, 'original_price' => $unitPrice,
            'price_type_id' => $price['price_type_id'] ?? null,
            'price_source' => PriceLists::SOURCE_PRICE_LIST, 'manual_price' => false,
            'unit_cost' => $this->money($unitCost), 'total_cost' => $cost,
            'profit_amount' => bcsub($total, $cost, 2), 'total' => $total, 'discount_amount' => 0,
            'total_before_discount' => $total, 'total_after_discount' => $total,
        ];
    }

    private function moveStock(array $change, Sale $sale, Sale $replacement, User $actor): int
    {
        $product = Product::query()->where('business_id', $sale->business_id)->findOrFail($change['product_id']);
        $returning = bccomp($change['returned'], '0', 4) > 0;
        [$previous, $current] = $returning
            ? BranchInventory::increase($product, $sale->branch_id, $change['returned'])
            : BranchInventory::decrease($product, $sale->branch_id, $change['added']);

        return StockMovement::query()->create([
            'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'product_id' => $product->id,
            'type' => $returning ? 'sale_cancel' : 'sale',
            'quantity' => $returning ? $change['returned'] : '-'.$change['added'],
            'previous_stock' => $previous, 'new_stock' => $current,
            'note' => 'Corrección de ruta: '.format_sale_number($sale).' → '.format_sale_number($replacement),
            'created_by' => $actor->id,
        ])->id;
    }

    private function sumMoney(array $lines, string $key): string
    {
        return array_reduce($lines, fn ($sum, array $line) => bcadd($sum, $line[$key], 2), '0.00');
    }

    private function validatedTotal(array $lines, array $changes): string
    {
        $total = $this->sumMoney($lines, 'total');
        if ($changes === [] || bccomp($total, '0', 2) <= 0) {
            throw ValidationException::withMessages(['items' => 'Indica una entrega con cambios y un total mayor que cero.']);
        }
        return $total;
    }

    private function quote(Sale $sale, array $lines): string
    {
        $values = array_map(fn (array $line) => Arr::only($line, ['product_id', 'quantity', 'unit_price',
            'discount_amount', 'total', 'total_cost']), $lines);

        return hash('sha256', json_encode([$sale->id, $sale->amount_paid ?? '0.00', $values], JSON_THROW_ON_ERROR));
    }

    private function money(string $amount): string
    {
        return bcadd($amount, '0.005', 2);
    }
}
