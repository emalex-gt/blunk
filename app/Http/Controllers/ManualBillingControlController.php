<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\ManualBillingAdjustment;
use App\Models\ManualBillingControl;
use App\Models\Product;
use App\Models\TenantSetting;
use App\Services\ManualBillingControlService;
use App\Services\ManualBillingInventory;
use App\Services\ManualBillingOpeningService;
use App\Support\BranchInventory;
use App\Support\CsvSpreadsheet;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManualBillingControlController extends Controller
{
    private const EXPORT_LIMIT = 10000;

    public function index(Request $request): Response
    {
        $branch = $this->branch(allowHistory: true);
        $filters = $this->controlFilters($request);
        $enabled = $this->enabled($branch);
        $controls = $this->controls($branch, $filters)->with([
            'sale:id,business_number,customer_name,customer_doc_number,status,document_type,fel_number,fel_uuid',
            'resolver:id,name',
        ])
            ->latest()->latest('id')->paginate(25)->withQueryString();

        return Inertia::render('ManualBilling/Index', [
            'controls' => $controls,
            'filters' => $filters,
            'branch' => $branch->only(['id', 'name']),
            'enabled' => $enabled,
            'canConfirm' => $enabled && Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_CONFIRM),
            'canSkip' => $enabled && Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_SKIP),
            'canViewSale' => Permissions::userHas($request->user(), Permissions::SALES_VIEW),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $branch = $this->branch(allowHistory: true);
        $controls = $this->controls($branch, $this->controlFilters($request));
        $this->assertExportLimit($controls);
        $rows = $controls->join('sales as sale', function ($join) {
            $join->on('sale.id', '=', 'manual_billing_controls.sale_id')
                ->on('sale.business_id', '=', 'manual_billing_controls.business_id');
        })->select(['manual_billing_controls.id', 'manual_billing_controls.status', 'sale.business_number', 'sale.customer_name'])
            ->lazyByIdDesc(500, 'manual_billing_controls.id', 'id')->take(self::EXPORT_LIMIT);

        return $this->download('controles-facturacion.csv', ['Venta', 'Cliente', 'Estado'], $rows,
            fn ($row) => ['V-'.$row->business_number, CsvSpreadsheet::safeCell($row->customer_name), CsvSpreadsheet::safeCell($row->status)]);
    }

    public function resolve(Request $request, ManualBillingControl $control, ManualBillingControlService $service): RedirectResponse
    {
        $branch = $this->branch();
        $this->assertInBranch($control, $branch);
        $data = $request->validate($this->resolutionRules());
        $this->authorizeResolution($request, $data['status']);
        $service->resolve($control, $data['status'], $data['reason'] ?? null, $request->user()->id);

        return back()->with('success', 'Control actualizado.');
    }

    public function bulkResolve(Request $request, ManualBillingControlService $service): RedirectResponse
    {
        $branch = $this->branch();
        $data = $request->validate($this->resolutionRules() + [
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $this->authorizeResolution($request, $data['status']);

        [$updated, $conflicts] = DB::transaction(function () use ($service, $branch, $data, $request) {
            $updated = 0;
            $conflicts = 0;
            // Mantener el orden de bloqueos entre dos tandas superpuestas.
            $controls = $this->controls($branch, ['status' => 'all'])->whereKey($data['ids'])->orderBy('sale_id')->get();
            foreach ($controls as $control) {
                try {
                    $current = $service->resolve($control, $data['status'], $data['reason'] ?? null, $request->user()->id);
                    $updated += (int) $current->wasChanged('status');
                } catch (ValidationException $exception) {
                    if (! isset($exception->errors()['control'])) {
                        throw $exception;
                    }
                    $conflicts++;
                }
            }

            return [$updated, $conflicts];
        }, 3);

        $response = back()->with('success', "{$updated} controles actualizados.");

        return $conflicts > 0
            ? $response->with('warning', "{$conflicts} controles omitidos por tener otra resolución o una venta anulada.")
            : $response;
    }

    public function inventory(Request $request, ManualBillingInventory $inventory): Response
    {
        $branch = $this->branch(allowHistory: true, inventory: $inventory);
        $filters = $this->inventoryFilters($request);
        $enabled = $this->enabled($branch);
        $rows = $filters['tab'] === 'stock'
            ? $this->inventoryRows($inventory, $branch, $filters)->orderBy('products.name')->orderBy('products.id')->paginate(25)->withQueryString()
            : null;
        $history = $filters['tab'] === 'adjustments'
            ? $this->adjustments($branch, $filters['search'])->with(['product:id,name,code', 'creator:id,name'])->withExists('reversal')
                ->latest()->latest('id')->paginate(25)->withQueryString()
            : null;

        return Inertia::render('ManualBilling/Inventory', [
            'rows' => $rows?->getCollection()->map(fn (Product $row) => [
                'product' => $row->only(['id', 'name', 'code', 'barcode']),
                ...$row->only(['physical_stock', 'pending', 'confirmed', 'not_invoiced', 'confirmed_cancelled_sale',
                    'opening_quantity', 'opening_at', 'purchases_net', 'transfers_net', 'confirmed_out', 'adjustments_net', 'stock_control', 'eligible_for_opening']),
            ]) ?? [],
            'adjustments' => $history?->getCollection()->map(fn (ManualBillingAdjustment $row) => $row->only([
                'id', 'product_id', 'quantity', 'reason', 'created_at', 'reversal_of_id', 'reversal_exists', 'product', 'creator',
            ])) ?? [],
            'pagination' => $this->pagination($rows ?? $history),
            'branch' => $branch->only(['id', 'name']),
            'filters' => $filters,
            'enabled' => $enabled,
            'canAdjust' => $enabled && Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_ADJUST),
            'canOpen' => $enabled && Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_OPEN),
        ]);
    }

    public function inventoryProducts(Request $request, ManualBillingInventory $inventory): JsonResponse
    {
        $branch = $this->branch();
        $filters = $this->inventoryFilters($request);

        return response()->json($inventory->eligibleProducts($branch)
            ->whereIn('products.id', $inventory->openings($branch)->select('product_id'))
            ->tap(fn (Builder $query) => $this->filterProduct($query, $filters['search']))
            ->orderBy('name')->orderBy('id')->simplePaginate(15, ['id', 'name', 'code', 'is_active'])->withQueryString());
    }

    public function exportInventory(Request $request, ManualBillingInventory $inventory): StreamedResponse
    {
        $branch = $this->branch(allowHistory: true, inventory: $inventory);
        $filters = $this->inventoryFilters($request);
        if ($filters['tab'] === 'adjustments') {
            $history = $this->adjustments($branch, $filters['search']);
            $this->assertExportLimit($history);

            return $this->download('ajustes-inventario-control.csv', ['Fecha', 'Producto', 'Cantidad', 'Motivo', 'Usuario', 'Compensa'],
                $history->with(['product:id,name', 'creator:id,name'])->lazyByIdDesc(500)->take(self::EXPORT_LIMIT),
                fn (ManualBillingAdjustment $row) => [$row->created_at, CsvSpreadsheet::safeCell($row->product?->name), $row->quantity,
                    CsvSpreadsheet::safeCell($row->reason), CsvSpreadsheet::safeCell($row->creator?->name), $row->reversal_of_id]);
        }

        $rows = $this->inventoryRows($inventory, $branch, $filters);
        $this->assertExportLimit($rows);

        return $this->download('inventario-control.csv',
            ['Producto', 'Físico', 'Pendiente', 'Apertura', 'Corte UTC', 'Compras netas', 'Traslados netos',
                'Salidas confirmadas', 'Ajustes', 'Stock de control', 'Facturada histórica', 'No factura', 'Facturada con venta anulada'],
            $rows->lazyById(500, 'products.id', 'id')->take(self::EXPORT_LIMIT),
            fn (Product $row) => [CsvSpreadsheet::safeCell($row->name), $row->physical_stock, $row->pending, $row->opening_quantity,
                $row->opening_at, $row->purchases_net, $row->transfers_net, $row->confirmed_out, $row->adjustments_net, $row->stock_control,
                $row->confirmed, $row->not_invoiced, $row->confirmed_cancelled_sale]);
    }

    public function openInventory(Request $request, ManualBillingOpeningService $openings): RedirectResponse
    {
        $branch = $this->branch();
        $request->validate(['effective_at' => ['prohibited']]);
        $row = $openings->validatedRow($request->input('product_id'), $request->input('quantity'));
        $openings->register($branch, $request->user(), [$row], $request->input('reason'));

        return back()->with('success', 'Apertura de control registrada.');
    }

    public function adjust(Request $request, ManualBillingInventory $inventory): RedirectResponse
    {
        $branch = $this->branch();
        abort_unless(Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_ADJUST), 403);
        $data = $request->validate($this->adjustmentRules() + [
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'regex:/\A-?\d{1,14}(?:\.\d{1,4})?\z/'],
        ]);
        $quantity = bcadd((string) $data['quantity'], '0', 4);
        if (bccomp($quantity, '0', 4) === 0) {
            throw ValidationException::withMessages(['quantity' => 'La cantidad del ajuste debe ser distinta de cero.']);
        }
        $product = $inventory->eligibleProducts($branch)->findOrFail($data['product_id']);
        if (! $inventory->openings($branch)->where('product_id', $product->id)->exists()) {
            throw ValidationException::withMessages(['product_id' => 'Registra la apertura de control de este producto antes de crear un ajuste.']);
        }

        $this->saveAdjustment($branch, $product->id, $data['idempotency_key'], $quantity, $data['reason'], $request->user()->id);

        return back()->with('success', 'Ajuste de control registrado.');
    }

    public function reverseAdjustment(Request $request, ManualBillingAdjustment $adjustment): RedirectResponse
    {
        $branch = $this->branch();
        abort_unless(Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_ADJUST), 403);
        $this->assertInBranch($adjustment, $branch);
        $data = $request->validate($this->adjustmentRules());

        DB::transaction(function () use ($adjustment, $branch, $data, $request) {
            $original = ManualBillingAdjustment::query()->where('business_id', $branch->business_id)
                ->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($adjustment->id);
            if ($original->reversal_of_id !== null) {
                throw ValidationException::withMessages(['adjustment' => 'Una compensación no se puede revertir.']);
            }
            $existing = $original->reversal()->first();
            if ($existing && $existing->idempotency_key !== $data['idempotency_key']) {
                throw ValidationException::withMessages(['adjustment' => 'El ajuste ya fue revertido.']);
            }

            $this->saveAdjustment($branch, $original->product_id, $data['idempotency_key'],
                bcmul($original->quantity, '-1', 4), 'Reversión: '.$data['reason'], $request->user()->id, $original->id);
        }, 3);

        return back()->with('success', 'Ajuste revertido.');
    }

    private function saveAdjustment(Branch $branch, int $product, string $key, string $quantity, string $reason, int $actor, ?int $original = null): void
    {
        $adjustment = ManualBillingAdjustment::query()->firstOrCreate([
            'business_id' => $branch->business_id, 'idempotency_key' => $key,
        ], [
            'branch_id' => $branch->id, 'product_id' => $product, 'quantity' => $quantity, 'reason' => $reason,
            'reversal_of_id' => $original, 'created_by' => $actor,
        ]);

        if ((int) $adjustment->branch_id !== (int) $branch->id || (int) $adjustment->product_id !== $product
            || bccomp($adjustment->quantity, $quantity, 4) !== 0 || $adjustment->reason !== $reason
            || ($adjustment->reversal_of_id === null ? null : (int) $adjustment->reversal_of_id) !== $original
            || (int) $adjustment->created_by !== $actor) {
            throw ValidationException::withMessages(['idempotency_key' => 'La clave ya se utilizó con otros datos.']);
        }
    }

    private function inventoryRows(ManualBillingInventory $inventory, Branch $branch, array $filters): Builder
    {
        return $this->filterProduct($inventory->rows($branch), $filters['search'])
            ->when($filters['state'] === 'pending', fn ($query) => $query->where('controls.pending', '>', 0))
            ->when($filters['state'] === 'adjusted', fn ($query) => $query->whereNotNull('adjustments.product_id'));
    }

    private function adjustments(Branch $branch, string $search): Builder
    {
        return ManualBillingAdjustment::query()->where('business_id', $branch->business_id)->where('branch_id', $branch->id)
            ->when($search !== '', fn ($query) => $query->whereHas('product', fn (Builder $products) => $this->filterProduct($products, $search)));
    }

    private function filterProduct(Builder $query, string $search): Builder
    {
        return $query->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
            ->where('products.name', 'ilike', "%{$search}%")->orWhere('products.code', 'ilike', "%{$search}%")
            ->orWhere('products.barcode', 'ilike', "%{$search}%")));
    }

    private function controls(Branch $branch, array $filters): Builder
    {
        $timezone = filled($filters['from'] ?? null) || filled($filters['to'] ?? null)
            ? tenantTimezone($branch->business_id)
            : null;

        return ManualBillingControl::query()
            ->where('manual_billing_controls.business_id', $branch->business_id)
            ->where('manual_billing_controls.branch_id', $branch->id)
            ->whereHas('sale', fn (Builder $sales) => $sales->where('sales.business_id', $branch->business_id)->where('sales.branch_id', $branch->id))
            ->when($filters['status'] !== 'all', fn ($query) => $query->where('manual_billing_controls.status', $filters['status']))
            ->when($filters['from'] ?? '', fn ($query, $date) => $query
                ->where('manual_billing_controls.created_at', '>=', Carbon::parse($date, $timezone)->startOfDay()->utc()))
            ->when($filters['to'] ?? '', fn ($query, $date) => $query
                ->where('manual_billing_controls.created_at', '<', Carbon::parse($date, $timezone)->startOfDay()->addDay()->utc()))
            ->when($filters['customer'] ?? '', fn ($query, $customer) => $query->whereHas('sale', fn ($sales) => $sales->where(fn ($match) => $match
                ->where('customer_name', 'ilike', "%{$customer}%")->orWhere('customer_doc_number', 'ilike', "%{$customer}%"))))
            ->when($filters['document'] ?? '', fn ($query, $document) => $query->whereHas('sale', fn ($sales) => $sales->where(fn ($match) => $match
                ->whereRaw('CAST(business_number AS text) = ?', [preg_replace('/^V-?/i', '', $document)])
                ->orWhere('fel_number', 'ilike', "%{$document}%")->orWhere('fel_uuid', 'ilike', "%{$document}%"))))
            ->when($filters['product'] ?? '', fn ($query, $product) => $query->whereRaw("EXISTS (
                SELECT 1 FROM json_array_elements(CASE WHEN json_typeof(manual_billing_controls.snapshot->'items') = 'array'
                    THEN manual_billing_controls.snapshot->'items' ELSE '[]'::json END) AS item
                WHERE item->>'product_name' ILIKE ?
            )", ["%{$product}%"]));
    }

    private function branch(bool $allowHistory = false, ?ManualBillingInventory $inventory = null): Branch
    {
        $business = currentBusinessId();
        $branch = BranchInventory::activeBranch($business);
        if ($this->enabled($branch)) {
            return $branch;
        }

        abort_unless($allowHistory && ($this->controls($branch, ['status' => 'all'])->exists()
            || $this->adjustments($branch, '')->exists() || $inventory?->openings($branch)->exists()), 404);

        return $branch;
    }

    private function enabled(Branch $branch): bool
    {
        return (bool) TenantSetting::query()->where('business_id', $branch->business_id)->value('manual_billing_control_enabled');
    }

    private function assertInBranch(ManualBillingAdjustment|ManualBillingControl $record, Branch $branch): void
    {
        abort_unless((int) $record->business_id === (int) $branch->business_id && (int) $record->branch_id === (int) $branch->id, 403);
    }

    private function controlFilters(Request $request): array
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'confirmed', 'not_invoiced', 'cancelled', 'all'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'customer' => ['nullable', 'string', 'max:200'],
            'product' => ['nullable', 'string', 'max:200'],
            'document' => ['nullable', 'string', 'max:200'],
        ]);

        return [
            'status' => $filters['status'] ?? 'pending',
            'from' => $filters['from'] ?? '',
            'to' => $filters['to'] ?? '',
            'customer' => trim($filters['customer'] ?? ''),
            'product' => trim($filters['product'] ?? ''),
            'document' => trim($filters['document'] ?? ''),
        ];
    }

    private function inventoryFilters(Request $request): array
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'tab' => ['sometimes', Rule::in(['stock', 'adjustments'])],
            'state' => ['sometimes', Rule::in(['all', 'pending', 'adjusted'])],
        ]);

        return [
            'search' => trim($filters['search'] ?? ''),
            'tab' => $filters['tab'] ?? 'stock',
            'state' => $filters['state'] ?? 'all',
        ];
    }

    private function pagination(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'prev_page_url' => $page->previousPageUrl(),
            'next_page_url' => $page->nextPageUrl(),
            'total' => $page->total(),
        ];
    }

    private function adjustmentRules(): array
    {
        return ['reason' => ['required', 'string', 'min:3', 'max:2000'], 'idempotency_key' => ['required', 'string', 'min:8', 'max:120']];
    }

    private function resolutionRules(): array
    {
        return ['status' => ['required', 'in:confirmed,not_invoiced'], 'reason' => ['required_if:status,not_invoiced', 'nullable', 'string', 'max:2000']];
    }

    private function authorizeResolution(Request $request, string $status): void
    {
        $permission = $status === 'confirmed' ? Permissions::MANUAL_BILLING_CONFIRM : Permissions::MANUAL_BILLING_SKIP;
        abort_unless(Permissions::userHas($request->user(), $permission), 403);
    }

    private function assertExportLimit(Builder $query): void
    {
        if ((clone $query)->offset(self::EXPORT_LIMIT)->limit(1)->exists()) {
            throw ValidationException::withMessages(['export' => 'La exportación admite hasta 10.000 filas. Acota los filtros.']);
        }
    }

    private function download(string $name, array $headers, iterable $rows, callable $map): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows, $map) {
            $output = fopen('php://output', 'w');
            fputcsv($output, $headers, escape: '');
            foreach ($rows as $row) {
                fputcsv($output, $map($row), escape: '');
            }
            fclose($output);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
