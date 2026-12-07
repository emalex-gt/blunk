<?php

namespace App\Http\Controllers;

use App\Models\PreSale;
use App\Models\Business;
use App\Models\Product;
use App\Models\RouteCommercialCorrection;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Routes\RouteCommercialCorrectionService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RouteCommercialCorrectionController extends Controller
{
    public function show(Request $request, RouteDeliveryBatchPreSale $entry, RouteCommercialCorrectionService $corrections): Response
    {
        [$batch, $preSale, $sale] = $this->context($request, $entry, $corrections);
        $blocked = null;
        try {
            $corrections->assertReviewable($entry, $preSale, $sale);
        } catch (ValidationException $exception) {
            $blocked = $exception->getMessage();
        }
        $history = RouteCommercialCorrection::query()->where('entry_id', $entry->id)
            ->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->latest('id')->get()->keyBy('superseded_sale_id');
        $previous = Sale::query()->where('business_id', $batch->business_id)->where('branch_id', $batch->branch_id)
            ->whereIn('id', $history->keys()->push($preSale->converted_sale_id)->filter()->unique())
            ->with('items.product:id,code,allow_decimal_quantity')->get()->keyBy('id');
        $actor = $request->user();
        $stopId = $request->query('from') === 'stop' ? $entry->deliveryStop()->value('id') : null;
        $backUrl = $stopId && Permissions::userHas($actor, Permissions::ROUTES_DELIVERY_RUNS_VIEW)
            ? route('routes.delivery-stops.show', $stopId)
            : route('routes.delivery-batches.show', $batch);
        if ($request->query('from') === 'global' && Permissions::userHas($actor, Permissions::ROUTES_PRE_SALES_ADMIN_VIEW)) {
            $backUrl = route('routes.global-operations.index');
        }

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
        $corrections->assertReviewable($entry, $preSale, $sale);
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
        return response()->json($corrections->correct($entry, $this->validateCorrection($request), $request->user())->responsePayload);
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
