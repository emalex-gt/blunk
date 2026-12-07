<?php

namespace App\Http\Controllers;

use App\Models\PreSale;
use App\Models\Business;
use App\Models\Product;
use App\Models\RouteCommercialCorrection;
use App\Models\RouteDeliveryBatch;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\RouteExternalDeliveryReconciliationItem;
use App\Models\RouteFelCorrectionPlan;
use App\Models\FiscalDocumentIntent;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleRefund;
use App\Services\Routes\RouteCommercialCorrectionService;
use App\Services\Routes\RouteCommercialCashRefundService;
use App\Services\Routes\RouteBranchCollectionSettingsService;
use App\Services\Routes\RouteDeliveryCollectionService;
use App\Services\Routes\RoutePostConversionCollectionService;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Support\BranchInventory;
use App\Support\IdempotencyService;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RouteCommercialCorrectionController extends Controller
{
    public function show(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): Response
    {
        [$batch, $preSale, $sale] = $this->context($request, $entry, $corrections);
        $blocked = null;
        $payment = [];
        $actor = $request->user();
        $plan = $this->fiscalPlan($entry, $batch);
        $fiscal = $sale?->document_type === 'invoice';
        try {
            if ($plan && $plan->intent?->status !== FiscalDocumentIntent::FINALIZED) {
                $blocked = 'Hay una corrección fiscal pendiente para esta entrega.';
            } elseif ($fiscal && ! Permissions::userHas($actor, Permissions::SALES_CANCEL)) {
                $blocked = 'La corrección fiscal requiere permiso de anulación de ventas.';
            } else {
                $payment = $fiscal ? $corrections->reviewFiscal($entry, $preSale, $sale, $actor) : $corrections->assertReviewable($entry, $preSale, $sale);
            }
        } catch (ValidationException $exception) {
            $blocked = $exception->getMessage();
        }
        $financialReviewable = ! $blocked;
        if ($blocked && $sale && ! $sale->is_credit_sale && $plan?->intent?->status === FiscalDocumentIntent::FINALIZED) {
            try {
                $payment = $corrections->assertFinancialReviewable($entry, $preSale, $sale);
                $financialReviewable = true;
            } catch (ValidationException) {
                // This operator can only see financial actions for an eligible replacement.
            }
        }
        $history = RouteCommercialCorrection::query()->where('entry_id', $entry->id)
            ->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->latest('id')->get()->keyBy('superseded_sale_id');
        $previous = Sale::query()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->whereIn('id', $history->keys()->push($preSale->converted_sale_id)->filter()->unique())
            ->with('items.product:id,code,allow_decimal_quantity')->get()->keyBy('id');
        $stopId = $request->query('from') === 'stop' ? $entry->deliveryStop()->value('id') : null;
        $backUrl = $stopId && Permissions::userHas($actor, Permissions::ROUTES_DELIVERY_RUNS_VIEW)
            ? route('routes.delivery-stops.show', $stopId)
            : route('routes.delivery-batches.show', $batch);
        if ($request->query('from') === 'global' && Permissions::userHas($actor, Permissions::ROUTES_PRE_SALES_ADMIN_VIEW)) {
            $backUrl = route('routes.global-operations.index');
        }
        $complement = $financialReviewable ? $sale?->routeComplementDue() : null;
        $allowedMethods = RouteBranchCollectionSettingsService::PAYMENT_METHODS;
        if ($complement !== null && $batch->collection_responsibility_snapshot === 'pre_seller') {
            $allowedMethods = app(\App\Services\Routes\RoutePostConversionCollectionReader::class)
                ->displayPolicy((int) $batch->business_id, (int) $batch->branch_id)['allowed_methods'];
        }
        $excess = $sale && ! $sale->is_credit_sale && $financialReviewable ? bcsub($sale->amount_paid ?? '0', $sale->total, 2) : '0.00';
        $canRefund = bccomp($excess, '0', 2) > 0 && Permissions::userHas($actor, Permissions::SALES_CANCEL);
        $cashier = Permissions::userHas($actor, Permissions::ROUTES_CASH_SETTLEMENTS_CONFIRM);
        $refundOptions = $canRefund ? SalePayment::query()->whereIn('id', $payment['payment_ids'] ?? [])->where('method', 'cash')
            ->with(['routePostConversionCollection', 'routeDeliveryCollection'])
            ->addSelect(['returned' => SaleRefund::query()->whereColumn('sale_payment_id', 'sale_payments.id')
                ->where('status', 'confirmed')->select(DB::raw('COALESCE(SUM(amount), 0)'))])->get()
            ->map(function (SalePayment $payment) use ($cashier) {
                $collection = $payment->routePostConversionCollection ?? $payment->routeDeliveryCollection;
                $source = match ($collection?->custody_status) {
                    'held_by_collector' => 'custody',
                    'posted_to_branch_cash' => $cashier ? 'branch_cash' : null,
                    default => null,
                };
                return ['id' => $payment->id, 'source' => $source, 'available' => bcsub($payment->amount, $payment->returned, 2)];
            })->filter(fn ($option) => $option['source'] && bccomp($option['available'], '0', 2) > 0)->values() : [];

        return Inertia::render('Routes/CommercialCorrection', ['editor' => [
            'entry_id' => $entry->id,
            'actor_id' => $actor->id,
            'country' => Business::query()->whereKey($batch->business_id)->value('country'),
            'customer' => $sale?->customer_name ?? $preSale->customer?->name,
            'sale' => $this->salePayload($sale),
            'original' => $this->salePayload($previous->get($preSale->converted_sale_id)),
            'history' => $history->map(fn (RouteCommercialCorrection $row) => [
                ...($this->salePayload($previous->get($row->superseded_sale_id)) ?? ['id' => $row->superseded_sale_id]),
                'reason' => $row->reason, 'date' => $row->created_at?->toIso8601String(),
            ])->values(),
            'block_reason' => $blocked,
            'fiscal' => $fiscal,
            'fiscal_plan' => $plan ? $this->fiscalPayload($plan) : null,
            'can_resume_fiscal' => Permissions::userHas($actor, Permissions::SALES_CANCEL),
            'finance' => [
                'complement' => $complement,
                'can_collect' => $complement !== null && $this->canCollectComplement($entry, $request, $batch->collection_responsibility_snapshot),
                'delivery_cash' => $batch->collection_responsibility_snapshot === 'delivery_agent',
                'payment_methods' => $allowedMethods,
                'refund_due' => bccomp($excess, '0', 2) > 0 ? $excess : '0.00',
                'refund_options' => $refundOptions,
            ],
            'back_url' => $backUrl,
            'statement_url' => $sale?->is_credit_sale && $sale->customer_id && module_enabled('credits', $batch->business_id)
                && Permissions::userHas($actor, Permissions::CREDITS_STATEMENT_VIEW)
                ? route('credits.accounts.statement', $sale->customer_id) : null,
            'can_view_sales' => module_enabled('pos', $batch->business_id) && Permissions::userHas($actor, Permissions::SALES_VIEW),
        ]]);
    }

    public function preview(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        [, $preSale, $sale] = $this->context($request, $entry, $corrections);
        return response()->json($corrections->preview($entry, $preSale, $sale, $this->validateCorrection($request, preview: true), $request->user()));
    }

    public function products(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        [$batch, $preSale, $sale] = $this->context($request, $entry, $corrections);
        if ($sale?->document_type === 'invoice') {
            $corrections->reviewFiscal($entry, $preSale, $sale, $request->user());
        } else {
            $corrections->assertReviewable($entry, $preSale, $sale);
        }
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:80']]);
        $search = trim($data['q']);
        $products = Product::query()->where('business_id', $batch->business_id)->where('is_active', true)
            ->when(! BranchInventory::productsShared((int) $batch->business_id), fn ($query) => $query
                ->whereExists(fn ($branchProducts) => $branchProducts->selectRaw('1')->from('product_branches')
                    ->whereColumn('product_branches.product_id', 'products.id')->where('branch_id', $batch->branch_id)
                    ->where('product_branches.is_active', true)))
            ->where(fn ($query) => $query->where('name', 'ilike', "%{$search}%")->orWhere('code', 'ilike', "%{$search}%"))
            ->orderBy('name')->limit(15)->get(['id', 'name', 'code', 'allow_decimal_quantity']);

        return response()->json($products);
    }

    public function store(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        $data = $this->validateCorrection($request);
        [$batch] = $this->context($request, $entry, $corrections);
        $original = Sale::query()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)->findOrFail($data['sale_id']);
        if ($original->document_type === 'invoice') {
            $plan = $corrections->prepareFiscal($entry, $data, $request->user());

            return response()->json($this->advanceFiscal($plan, $request));
        }

        return response()->json($corrections->correct($entry, $data, $request->user())->responsePayload);
    }

    public function resumeFiscal(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        [$batch] = $this->context($request, $entry, $corrections);
        abort_unless(Permissions::userHas($request->user(), Permissions::SALES_CANCEL), 403);
        $plan = $this->fiscalPlan($entry, $batch);
        abort_unless($plan, 404);

        return response()->json($this->advanceFiscal($plan, $request));
    }

    private function fiscalPlan(RouteDeliveryBatchPreSale $entry, \App\Models\RouteDeliveryBatch $batch): ?RouteFelCorrectionPlan
    {
        return RouteFelCorrectionPlan::query()->where('entry_id', $entry->id)->where('business_id', $batch->business_id)
            ->where('branch_id', $batch->branch_id)->with(['cancellation', 'intent'])->latest('id')->first();
    }

    private function fiscalPayload(RouteFelCorrectionPlan $plan): array
    {
        $cancellation = $plan->cancellation;
        $intent = $plan->intent;

        return [
            'plan_id' => $plan->id, 'sale_id' => $plan->replacement_sale_id ?? $plan->sale_id,
            'cancellation_id' => $cancellation?->id, 'cancellation_status' => $cancellation?->status,
            'commercial_applied' => $plan->replacement_sale_id !== null,
            'intent_id' => $intent?->id, 'certification_status' => $intent?->status,
            'complete' => $intent?->status === FiscalDocumentIntent::FINALIZED,
            'can_resume' => ! $cancellation || ($cancellation->canFinalizeLocally()
                && ! in_array($intent?->status, [FiscalDocumentIntent::FINALIZED, FiscalDocumentIntent::REJECTED], true)),
            'error' => $cancellation?->finalization_error ?? $cancellation?->last_error
                ?? $intent?->last_finalization_error ?? $intent?->last_reconciliation_error,
        ];
    }

    private function advanceFiscal(RouteFelCorrectionPlan $plan, Request $request): array
    {
        $actor = $request->user();
        try {
            $cancellation = $plan->cancellation ?? app(FelCancellationRequestService::class)->requestForRouteCorrection($plan, $actor);
            if ($cancellation->canFinalizeLocally() && ! $cancellation->finalized_at) {
                app(FelCancellationFinalizer::class)->finalize($cancellation, $actor, (int) $plan->business_id);
            }

            if ($intent = $plan->refresh()->intent) {
                $service = app(FiscalDocumentIntentService::class);
                match ($intent->status) {
                    FiscalDocumentIntent::PENDING => $service->certify($intent),
                    FiscalDocumentIntent::UNKNOWN, FiscalDocumentIntent::RETRYABLE => $service->reconcile($intent),
                    FiscalDocumentIntent::CERTIFIED => $service->retryFinalization($intent),
                    default => null,
                };
            }
        } catch (FelException|ValidationException $exception) {
            return [...$this->fiscalPayload($plan->refresh()), 'error' => $exception->getMessage()];
        }

        return $this->fiscalPayload($plan->refresh());
    }

    public function refund(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCashRefundService $refunds): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'sale_id' => ['required', 'integer', 'min:1'],
            'payment_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'source' => ['required', 'in:custody,branch_cash'],
            'reason' => ['required', 'string', 'max:1000'],
            'evidence' => ['required', 'string', 'max:2000'],
            'confirmed' => ['required', 'accepted'],
        ]);

        return response()->json($refunds->refund($entry, $data, $request->user())->responsePayload);
    }

    public function collectComplement(
        Request $request,
        RouteDeliveryBatchPreSale $entry,
        RouteCommercialCorrectionService $corrections,
        RoutePostConversionCollectionService $postCollections,
        RouteDeliveryCollectionService $deliveryCollections,
        IdempotencyService $idempotency,
    ): JsonResponse {
        [$batch] = $this->context($request, $entry, $corrections);
        $responsibility = $batch->collection_responsibility_snapshot;
        abort_unless($this->canCollectComplement($entry, $request, $responsibility), 403);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'expected_sale_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'payment_method' => ['required', 'in:'.implode(',', RouteBranchCollectionSettingsService::PAYMENT_METHODS)],
            'reference' => ['nullable', 'string', 'max:255'],
            'receive_cash_in_current_session' => ['sometimes', 'boolean'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $actor = $request->user();
        if ($responsibility === 'pre_seller') {
            return response()->json($postCollections->collect($entry, $data, $actor, $data['idempotency_key'])->responsePayload);
        }

        return response()->json($idempotency->run(
            (int) $batch->business_id, (int) $batch->branch_id, $actor->id, 'route_delivery_collection_complement',
            $data['idempotency_key'], [...$data, 'entry_id' => $entry->id],
            function () use ($batch, $entry, $data, $actor, $deliveryCollections): array {
                RouteDeliveryBatch::query()->lockForUpdate()->findOrFail($batch->id);
                $entry = RouteDeliveryBatchPreSale::query()->where('route_delivery_batch_id', $batch->id)->lockForUpdate()->findOrFail($entry->id);
                $source = $entry->deliveryStop()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)->first()
                    ?? RouteExternalDeliveryReconciliationItem::query()->where('route_delivery_batch_pre_sale_id', $entry->id)
                        ->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)->firstOrFail();
                $collection = $deliveryCollections->capturePostDeliveryFull($source, [...$data, 'collected_at' => now()], $actor);
                return ['result_id' => $collection->id, 'response_payload' => ['collection_id' => $collection->id, 'sale_id' => $collection->sale_id]];
            }, 'route_delivery_collection',
        )->responsePayload);
    }

    private function canCollectComplement(RouteDeliveryBatchPreSale $entry, Request $request, ?string $responsibility): bool
    {
        $actor = $request->user();
        return match ($responsibility) {
            'delivery_agent' => Permissions::userHas($actor, Permissions::ROUTES_PENDING_COLLECTIONS_COLLECT),
            'pre_seller' => Permissions::userHas($actor, Permissions::ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT)
                && (Permissions::userHas($actor, Permissions::ROUTES_PRE_SALES_ADMIN_VIEW)
                    || ((int) $entry->preSale?->seller_id === (int) $actor->id && (int) $entry->batch?->workDay?->seller_id === (int) $actor->id)),
            default => false,
        };
    }

    public function storeForPreSale(Request $request, PreSale $preSale, RouteCommercialCorrectionService $corrections): JsonResponse
    {
        return response()->json($corrections->correct($preSale, $this->validateCorrection($request), $request->user())->responsePayload);
    }

    private function validateCorrection(Request $request, bool $preview = false): array
    {
        return $request->validate([
            'sale_id' => ['required', 'integer', 'min:1'],
            ...($preview ? [] : [
                'reason' => ['required', 'string', 'max:2000'],
                'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
                'quote' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
                'confirm_financial' => ['sometimes', 'boolean'],
                'finance_difference' => ['sometimes', 'boolean'],
            ]),
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*' => ['required', 'array:product_id,quantity,returned_quantity,additional_origin'],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            'items.*.returned_quantity' => ['nullable', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.additional_origin' => ['nullable', 'in:branch_stock'],
        ]);
    }

    private function context(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): array
    {
        $batch = $entry->batch()->firstOrFail();
        $corrections->authorize($batch, $request->user());
        $preSale = $entry->preSale()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)->firstOrFail();
        $sale = $entry->sale()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->with('items.product:id,code,allow_decimal_quantity')->first();

        return [$batch, $preSale, $sale];
    }

    private function salePayload(?Sale $sale): ?array
    {
        if (! $sale) {
            return null;
        }

        return [
            'id' => $sale->id, 'number' => format_sale_number($sale), 'total' => $sale->total,
            'is_credit' => $sale->is_credit_sale, 'amount_paid' => $sale->amount_paid ?? '0.00',
            'items' => $sale->items->groupBy('product_id')->map(fn ($lines, $productId) => [
                'product_id' => (int) $productId, 'name' => $lines->first()->product_name,
                'code' => $lines->first()->product?->code,
                'decimal' => (bool) $lines->first()->product?->allow_decimal_quantity,
                'quantity' => $lines->reduce(fn ($sum, SaleItem $line) => bcadd($sum, $line->quantity, 4), '0'),
                'total' => $lines->reduce(fn ($sum, SaleItem $line) => bcadd($sum, $line->total, 2), '0'),
            ])->values(),
        ];
    }
}
