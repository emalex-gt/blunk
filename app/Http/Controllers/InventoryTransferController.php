<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Business;
use App\Models\InventoryTransfer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\BranchAccessService;
use App\Support\BranchInventory;
use App\Support\Credits;
use App\Support\DocumentCompanyHeader;
use App\Support\Exports\TableExporter;
use App\Support\IdempotencyService;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\Inventory\StockPolicy;
use App\Support\OperationDrafts;
use App\Support\Permissions;
use App\Support\Reports\ReportDateRange;
use App\Support\StockAvailability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class InventoryTransferController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizePermission($request, Permissions::INVENTORY_TRANSFERS_VIEW);
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $range = ReportDateRange::monthToDate($request, $business);
        $branches = app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId);

        return Inertia::render('Inventory/Transfers/Index', [
            'transfers' => $this->transferListQuery($request, $range)
                ->with(['fromBranch:id,name', 'toBranch:id,name', 'createdBy:id,name'])
                ->withCount('lines')
                ->withSum('lines', 'quantity')
                ->latest()
                ->paginate(25)
                ->withQueryString(),
            'filters' => $this->transferFilters($request, $range),
            'branches' => $branches,
            'can_create' => BranchInventory::branchesEnabled($businessId)
                && $branches->isNotEmpty()
                && Permissions::userHas($request->user(), Permissions::INVENTORY_TRANSFERS_CREATE),
            'can_export' => Permissions::userHas($request->user(), Permissions::INVENTORY_TRANSFERS_EXPORT),
            'timezone' => tenantTimezone($business),
        ]);
    }

    public function export(Request $request, string $format): SymfonyResponse
    {
        $this->authorizePermission($request, Permissions::INVENTORY_TRANSFERS_EXPORT);
        abort_unless(in_array($format, ['excel', 'pdf'], true), 404);

        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'name', 'country')->find($businessId);
        $range = ReportDateRange::monthToDate($request, $business);
        $query = $this->transferListQuery($request, $range)
            ->with(['fromBranch:id,name', 'toBranch:id,name', 'createdBy:id,name', 'lines.product:id,name,code,barcode'])
            ->latest();
        $count = (clone $query)->count();

        if ($count > 5000) {
            throw ValidationException::withMessages([
                'export' => 'La exportación es demasiado grande. Reduce los filtros e inténtalo nuevamente.',
            ]);
        }

        $transfers = $query->limit(5000)->get();
        $rows = $transfers->flatMap(fn (InventoryTransfer $transfer) => $transfer->lines->map(fn ($line) => [
            $transfer->created_at?->timezone(tenantTimezone($business))->format('Y-m-d H:i'),
            (string) $transfer->id,
            $transfer->fromBranch?->name ?? '-',
            $transfer->toBranch?->name ?? '-',
            $transfer->status ?? 'completed',
            $line->product?->name ?? '-',
            $line->product?->code ?? $line->product?->barcode ?? '-',
            (string) $line->quantity,
            $transfer->createdBy?->name ?? '-',
        ]))->values()->all();

        return TableExporter::download([
            'title' => 'Reporte de traslados',
            'businessName' => $business?->name ?? 'Empresa',
            'branchName' => BranchInventory::activeBranch($businessId)->name,
            'generatedAt' => now(tenantTimezone($business))->format('Y-m-d H:i'),
            'filters' => TableExporter::filters($this->transferFilters($request, $range)),
            'columns' => ['Fecha', 'No. traslado', 'Sucursal origen', 'Sucursal destino', 'Estado', 'Producto', 'Código/SKU', 'Cantidad', 'Usuario'],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Total traslados', 'value' => $count],
                ['label' => 'Total unidades', 'value' => $transfers->flatMap->lines->reduce(
                    fn (string $total, $line) => ProductQuantityPolicy::add($total, $line->quantity),
                    '0',
                )],
            ],
        ], $format, 'traslados');
    }

    public function create(Request $request): Response
    {
        $businessId = $this->authorizeCreation($request);
        $activeBranch = BranchInventory::activeBranch($businessId);

        return Inertia::render('Inventory/Transfers/Create', [
            'branches' => app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId),
            'activeBranch' => $activeBranch,
            'products' => [],
            'allow_negative_stock' => StockPolicy::allowsNegativeStockForBusinessId($businessId),
        ]);
    }

    public function productSearch(Request $request): JsonResponse
    {
        $businessId = $this->authorizeCreation($request);
        $activeBranch = BranchInventory::activeBranch($businessId);
        $sourceBranchId = $request->integer('source_branch_id') ?: $activeBranch->id;
        $sourceBranch = $this->branchForBusiness($sourceBranchId, $businessId);

        app(BranchAccessService::class)->assertCanAccessBranch($request->user(), $sourceBranch, $businessId);

        $search = trim((string) $request->query('q', ''));
        $ids = $this->productIdsFromRequest($request);
        $limit = min(max($request->integer('limit', 20), 1), 30);

        if ($search === '' && $ids === []) {
            return response()->json(['products' => []]);
        }

        $products = $this->transferProductQuery($businessId, $sourceBranch->id, $search, $ids, $limit)
            ->get(['id', 'business_id', 'category_id', 'brand_id', 'name', 'code', 'barcode', 'stock', 'allow_decimal_quantity', 'location']);

        return response()->json([
            'products' => $this->transferProductPayload($products, $businessId, $sourceBranch->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $businessId = $this->authorizeCreation($request);

        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'from_branch_id' => ['required', 'integer', 'exists:branches,id'],
            'to_branch_id' => ['required', 'integer', 'exists:branches,id', 'different:from_branch_id'],
            'draft_id' => ['nullable', 'integer', 'exists:operation_drafts,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
        ]);

        $from = $this->branchForBusiness((int) $data['from_branch_id'], $businessId);
        $to = $this->branchForBusiness((int) $data['to_branch_id'], $businessId);
        app(BranchAccessService::class)->assertCanAccessBranch($request->user(), $from, $businessId);
        app(BranchAccessService::class)->assertCanAccessBranch($request->user(), $to, $businessId);

        $idempotencyResult = app(IdempotencyService::class)->run(
            $businessId,
            $from->id,
            $request->user()->id,
            'inventory_transfer_store',
            $data['idempotency_key'],
            $this->transferIdempotencyPayload($data, $businessId, $from->id, $to->id, $request->user()->id),
            function () use ($request, $data, $businessId, $from, $to) {
                $transfer = DB::transaction(function () use ($request, $data, $businessId, $from, $to) {
                    $activeBranch = BranchInventory::activeBranch($businessId);

            if ($from->id === $to->id) {
                throw ValidationException::withMessages([
                    'to_branch_id' => 'La sucursal destino debe ser diferente.',
                ]);
            }

            $transfer = InventoryTransfer::create([
                'business_id' => $businessId,
                'from_branch_id' => $from->id,
                'to_branch_id' => $to->id,
                'status' => 'completed',
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['items'] as $line) {
                $product = Product::query()
                    ->where('business_id', $businessId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->find((int) $line['product_id']);

                if (! $product) {
                    throw ValidationException::withMessages([
                        'items' => 'Uno o mas productos no pertenecen a esta empresa.',
                    ]);
                }

                $quantity = ProductQuantityPolicy::positive($product, $line['quantity']);
                StockPolicy::assertCanDecreaseStock($businessId, $from, $product, null, $quantity, 'transfer');

                [$previousFrom, $newFrom] = BranchInventory::decrease($product, $from->id, $quantity);
                [$previousTo, $newTo] = BranchInventory::increase($product, $to->id, $quantity);

                $transfer->lines()->create([
                    'business_id' => $businessId,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                ]);

                StockMovement::create([
                    'business_id' => $businessId,
                    'branch_id' => $from->id,
                    'product_id' => $product->id,
                    'type' => 'transfer_out',
                    'quantity' => '-'.$quantity,
                    'previous_stock' => $previousFrom,
                    'new_stock' => $newFrom,
                    'note' => "Traslado #{$transfer->id} hacia {$to->name}",
                    'created_by' => $request->user()->id,
                    'user_id' => $request->user()->id,
                ]);

                StockMovement::create([
                    'business_id' => $businessId,
                    'branch_id' => $to->id,
                    'product_id' => $product->id,
                    'type' => 'transfer_in',
                    'quantity' => $quantity,
                    'previous_stock' => $previousTo,
                    'new_stock' => $newTo,
                    'note' => "Traslado #{$transfer->id} desde {$from->name}",
                    'created_by' => $request->user()->id,
                    'user_id' => $request->user()->id,
                ]);
            }

            return $transfer;
                });

                return [
                    'result_id' => $transfer->id,
                    'response_payload' => ['transfer_id' => $transfer->id],
                ];
            },
            'inventory_transfer',
            beforeClaim: fn () => Credits::lockInventoryConfiguration($businessId),
        );

        if (! $idempotencyResult->replayed) {
            OperationDrafts::markConverted($data['draft_id'] ?? null, 'transfer', 'transfer', $idempotencyResult->resultId, $request);
        }

        return redirect()->route('inventory.transfers.show', $idempotencyResult->resultId)->with('success', 'Traslado registrado correctamente.');
    }

    public function show(Request $request, InventoryTransfer $transfer): Response
    {
        $this->authorizePermission($request, Permissions::INVENTORY_TRANSFERS_VIEW);
        abort_unless((int) $transfer->business_id === (int) currentBusinessId(), 403);
        $this->authorizeTransferBranches($request, $transfer);

        return Inertia::render('Inventory/Transfers/Show', [
            'transfer' => $transfer->load(['fromBranch:id,name', 'toBranch:id,name', 'createdBy:id,name', 'cancelledBy:id,name', 'lines.product:id,name,code,barcode']),
            'canCancel' => $transfer->status === 'completed'
                && Permissions::userHas($request->user(), Permissions::INVENTORY_TRANSFERS_CANCEL),
            'timezone' => tenantTimezone($transfer->business_id),
        ]);
    }

    public function cancel(Request $request, InventoryTransfer $transfer): RedirectResponse
    {
        $this->authorizePermission($request, Permissions::INVENTORY_TRANSFERS_CANCEL);
        abort_unless((int) $transfer->business_id === (int) currentBusinessId(), 403);
        $this->authorizeTransferBranches($request, $transfer);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']], ['reason.required' => 'Debes indicar el motivo de la anulación.']);

        DB::transaction(function () use ($transfer, $request, $data) {
            Credits::lockInventoryConfiguration((int) $transfer->business_id);

            $lockedTransfer = InventoryTransfer::query()
                ->where('business_id', currentBusinessId())
                ->with('lines')
                ->lockForUpdate()
                ->findOrFail($transfer->id);

            if ($lockedTransfer->status !== 'completed' || $lockedTransfer->cancelled_at !== null) {
                throw ValidationException::withMessages(['reason' => 'El traslado ya fue anulado o no puede anularse en su estado actual.']);
            }

            $productIds = $lockedTransfer->lines->pluck('product_id')->unique()->sort()->values();
            $products = Product::query()
                ->where('business_id', $lockedTransfer->business_id)
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($lockedTransfer->lines as $line) {
                $product = $products->get($line->product_id);
                if (! $product) {
                    throw ValidationException::withMessages(['reason' => 'No se puede anular: uno de los productos originales ya no existe.']);
                }

                $quantity = ProductQuantityPolicy::positive($product, $line->quantity);
                StockPolicy::assertCanDecreaseStock(
                    (int) $lockedTransfer->business_id,
                    (int) $lockedTransfer->to_branch_id,
                    $product,
                    null,
                    $quantity,
                    'transfer',
                );
            }

            foreach ($lockedTransfer->lines as $line) {
                $product = $products->get($line->product_id);
                $quantity = ProductQuantityPolicy::positive($product, $line->quantity);
                [$previousDestination, $newDestination] = BranchInventory::decrease($product, (int) $lockedTransfer->to_branch_id, $quantity);
                [$previousOrigin, $newOrigin] = BranchInventory::increase($product, (int) $lockedTransfer->from_branch_id, $quantity);

                StockMovement::query()->create([
                    'business_id' => $lockedTransfer->business_id, 'branch_id' => $lockedTransfer->to_branch_id, 'product_id' => $product->id,
                    'type' => 'transfer_cancellation_out', 'quantity' => ProductQuantityPolicy::signed('-'.$quantity),
                    'previous_stock' => $previousDestination, 'new_stock' => $newDestination,
                    'note' => "Anulación de traslado #{$lockedTransfer->id} hacia origen", 'created_by' => $request->user()->id, 'user_id' => $request->user()->id,
                ]);
                StockMovement::query()->create([
                    'business_id' => $lockedTransfer->business_id, 'branch_id' => $lockedTransfer->from_branch_id, 'product_id' => $product->id,
                    'type' => 'transfer_cancellation_in', 'quantity' => $quantity,
                    'previous_stock' => $previousOrigin, 'new_stock' => $newOrigin,
                    'note' => "Anulación de traslado #{$lockedTransfer->id} desde destino", 'created_by' => $request->user()->id, 'user_id' => $request->user()->id,
                ]);
            }

            $lockedTransfer->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $request->user()->id,
                'cancellation_reason' => trim($data['reason']),
            ]);
        });

        return back()->with('success', 'Traslado anulado e inventario revertido correctamente.');
    }

    public function print(Request $request, InventoryTransfer $transfer): View
    {
        $this->authorizePermission($request, Permissions::INVENTORY_TRANSFERS_VIEW);
        abort_unless((int) $transfer->business_id === (int) currentBusinessId(), 403);
        $this->authorizeTransferBranches($request, $transfer);

        $transfer->load([
            'business.tenantSetting',
            'fromBranch:id,business_id,name,address,municipality,department,phone,logo_url',
            'toBranch:id,business_id,name,address,phone,logo_url',
            'createdBy:id,name',
            'lines.product:id,name,code,barcode',
        ]);

        return view('inventory-transfers.print', [
            'transfer' => $transfer,
            'business' => $transfer->business,
            'tenantSetting' => $transfer->business?->tenantSetting,
            'company' => DocumentCompanyHeader::make($transfer->business, $transfer->fromBranch, $transfer->business?->tenantSetting),
            'timezone' => tenantTimezone($transfer->business),
        ]);
    }

    private function transferListQuery(Request $request, ReportDateRange $range)
    {
        $businessId = currentBusinessId();
        $authorizedBranchIds = app(BranchAccessService::class)
            ->authorizedBranches($request->user(), $businessId)
            ->pluck('id')
            ->all();
        $originBranchId = $request->integer('origin_branch_id') ?: null;
        $destinationBranchId = $request->integer('destination_branch_id') ?: null;
        $transferNumber = trim((string) $request->query('transfer_number', ''));
        $productSearch = trim((string) $request->query('product_search', ''));
        $status = (string) $request->query('status', 'all');

        return InventoryTransfer::query()
            ->where('business_id', $businessId)
            ->whereBetween('created_at', [$range->start, $range->end])
            ->whereIn('from_branch_id', $authorizedBranchIds)
            ->whereIn('to_branch_id', $authorizedBranchIds)
            ->when($originBranchId, fn ($query) => $query->where('from_branch_id', $originBranchId))
            ->when($destinationBranchId, fn ($query) => $query->where('to_branch_id', $destinationBranchId))
            ->when($transferNumber !== '', function ($query) use ($transferNumber) {
                $number = preg_replace('/\D+/', '', $transferNumber);
                $query->when($number !== '', fn ($query) => $query->where('id', (int) $number));
            })
            ->when(in_array($status, ['pending', 'completed', 'cancelled'], true), fn ($query) => $query->where('status', $status))
            ->when($productSearch !== '', function ($query) use ($productSearch) {
                $query->whereHas('lines.product', function ($query) use ($productSearch) {
                    $query->where('name', 'ilike', "%{$productSearch}%")
                        ->orWhere('code', 'ilike', "%{$productSearch}%")
                        ->orWhere('barcode', 'ilike', "%{$productSearch}%");
                });
            });
    }

    private function transferIdempotencyPayload(array $data, int $businessId, int $fromBranchId, int $toBranchId, int $userId): array
    {
        return [
            'business_id' => $businessId,
            'branch_id' => $fromBranchId,
            'user_id' => $userId,
            'operation_type' => 'inventory_transfer_store',
            'from_branch_id' => $fromBranchId,
            'to_branch_id' => $toBranchId,
            'notes' => $data['notes'] ?? null,
            'items' => collect($data['items'] ?? [])
                ->map(fn (array $item) => [
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'quantity' => ProductQuantityPolicy::canonicalForIdempotency($item['quantity'] ?? 0),
                ])
                ->sortBy(fn (array $item) => implode('|', [$item['product_id'], $item['quantity']]))
                ->values()
                ->all(),
        ];
    }

    private function transferFilters(Request $request, ReportDateRange $range): array
    {
        return [
            'date_from' => $range->dateFrom,
            'date_to' => $range->dateTo,
            'transfer_number' => trim((string) $request->query('transfer_number', '')),
            'origin_branch_id' => $request->query('origin_branch_id'),
            'destination_branch_id' => $request->query('destination_branch_id'),
            'product_search' => trim((string) $request->query('product_search', '')),
            'status' => (string) $request->query('status', 'all'),
        ];
    }

    private function productIdsFromRequest(Request $request): array
    {
        $ids = $request->input('product_ids', $request->query('ids', ''));

        if (is_array($ids)) {
            return collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()->take(50)->values()->all();
        }

        return collect(explode(',', (string) $ids))->map(fn (string $id) => (int) trim($id))->filter()->unique()->take(50)->values()->all();
    }

    private function transferProductQuery(int $businessId, int $branchId, string $search, array $ids, int $limit)
    {
        $query = Product::query()
            ->where('products.business_id', $businessId)
            ->where('products.is_active', true)
            ->with([
                'category:id,business_id,name',
                'brand:id,business_id,name',
            ]);

        BranchInventory::restrictProductsToBranch($query, $businessId, $branchId);

        if ($ids !== []) {
            return $query->whereIn('products.id', $ids)->orderBy('products.name');
        }

        $like = "%{$search}%";
        $normalized = $this->normalizeProductSearchTerm($search);

        return $query
            ->where(function ($query) use ($businessId, $like, $normalized) {
                $query->whereRaw($this->normalizedSql('products.code').' = ?', [$normalized])
                    ->orWhereRaw($this->normalizedSql('products.barcode').' = ?', [$normalized])
                    ->orWhere('products.code', 'ilike', $like)
                    ->orWhere('products.barcode', 'ilike', $like)
                    ->orWhere('products.name', 'ilike', $like)
                    ->orWhereHas('category', fn ($category) => $category->where('business_id', $businessId)->where('name', 'ilike', $like))
                    ->orWhereHas('brand', fn ($brand) => $brand->where('business_id', $businessId)->where('name', 'ilike', $like));
            })
            ->orderByRaw(
                'CASE WHEN '.$this->normalizedSql('products.code').' = ? OR '.$this->normalizedSql('products.barcode').' = ? THEN 0 ELSE 1 END',
                [$normalized, $normalized],
            )
            ->orderBy('products.name')
            ->limit($limit);
    }

    private function transferProductPayload($products, int $businessId, int $branchId): array
    {
        $productIds = $products->pluck('id')->all();
        $breakdown = StockAvailability::getBreakdownForProducts($businessId, $branchId, $productIds);

        return $products->map(function (Product $product) use ($breakdown) {
            $stock = $breakdown->get($product->id, [
                'physical_stock' => 0,
                'reserved_total' => 0,
                'available_stock' => 0,
            ]);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'barcode' => $product->barcode,
                'category_name' => $product->category?->name,
                'brand_name' => $product->brand?->name,
                'allow_decimal_quantity' => (bool) $product->allow_decimal_quantity,
                'stock' => $stock['physical_stock'],
                'reserved_stock' => $stock['reserved_total'],
                'available_stock' => $stock['available_stock'],
                'location' => $product->location,
            ];
        })->values()->all();
    }

    private function normalizeProductSearchTerm(string $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/', ' ', trim($value)) ?? '');
    }

    private function normalizedSql(string $column): string
    {
        return "UPPER(regexp_replace(TRIM(COALESCE({$column}, '')), '\\s+', ' ', 'g'))";
    }

    private function branchForBusiness(int $branchId, int $businessId): Branch
    {
        return Branch::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->findOrFail($branchId);
    }

    private function authorizeTransferBranches(Request $request, InventoryTransfer $transfer): void
    {
        $access = app(BranchAccessService::class);
        $businessId = currentBusinessId();

        $access->assertCanAccessBranch($request->user(), (int) $transfer->from_branch_id, $businessId);
        $access->assertCanAccessBranch($request->user(), (int) $transfer->to_branch_id, $businessId);
    }

    private function authorizeCreation(Request $request): int
    {
        $this->authorizePermission($request, Permissions::INVENTORY_TRANSFERS_CREATE);
        $businessId = currentBusinessId();
        abort_unless($businessId && BranchInventory::branchesEnabled($businessId), 403);

        return $businessId;
    }

    private function authorizePermission(Request $request, string $permission): void
    {
        abort_unless(Permissions::userHas($request->user(), $permission), 403);
    }
}
