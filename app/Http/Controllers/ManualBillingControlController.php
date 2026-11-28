<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\ManualBillingAdjustment;
use App\Models\ManualBillingControl;
use App\Models\Product;
use App\Models\TenantSetting;
use App\Services\ManualBillingControlService;
use App\Support\BranchInventory;
use App\Support\CsvSpreadsheet;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $branch = $this->branch();
        $status = $this->status($request);
        $controls = $this->controls($branch, $status)->with(['sale:id,business_number,customer_name,status', 'items'])
            ->latest()->latest('id')->paginate(25)->withQueryString();

        return Inertia::render('ManualBilling/Index', [
            'controls' => $controls, 'filters' => ['status' => $status], 'branch' => $branch->only(['id', 'name']),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $branch = $this->branch();
        $controls = $this->controls($branch, $this->status($request));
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
            $controls = $this->controls($branch, 'all')->whereKey($data['ids'])->orderBy('sale_id')->get();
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

    public function inventory(Request $request): Response
    {
        $branch = $this->branch();
        $search = $this->inventorySearch($request);

        return Inertia::render('ManualBilling/Inventory', [
            'rows' => $this->inventoryRows($branch, $search)->orderBy('products.name')->orderBy('products.id')->get()
                ->map(fn (Product $row) => [
                    'product' => $row->only(['id', 'name', 'code', 'barcode']),
                    ...$row->only(['physical_stock', 'pending', 'confirmed', 'not_invoiced', 'adjustments_net', 'stock_control']),
                ]),
            'adjustments' => ManualBillingAdjustment::query()->where('business_id', $branch->business_id)
                ->where('branch_id', $branch->id)->withExists('reversal')->latest()->latest('id')->limit(100)->get(),
            'branch' => $branch->only(['id', 'name']),
            'filters' => ['search' => $search],
            'canAdjust' => Permissions::userHas($request->user(), Permissions::MANUAL_BILLING_ADJUST),
        ]);
    }

    public function exportInventory(Request $request): StreamedResponse
    {
        $rows = $this->inventoryRows($this->branch(), $this->inventorySearch($request));
        $this->assertExportLimit($rows);

        return $this->download('inventario-control.csv',
            ['Producto', 'Físico', 'Pendiente', 'Ajustes', 'Virtual', 'Facturada', 'No factura'],
            $rows->lazyById(500, 'products.id', 'id')->take(self::EXPORT_LIMIT),
            fn (Product $row) => [CsvSpreadsheet::safeCell($row->name), $row->physical_stock, $row->pending, $row->adjustments_net,
                $row->stock_control, $row->confirmed, $row->not_invoiced]);
    }

    public function adjust(Request $request): RedirectResponse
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
        $product = Product::query()->where('business_id', $branch->business_id)->findOrFail($data['product_id']);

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

    private function inventoryRows(Branch $branch, string $search): Builder
    {
        $controls = DB::table('manual_billing_control_items as items')
            ->join('manual_billing_controls as controls', 'controls.id', '=', 'items.manual_billing_control_id')
            ->where('controls.business_id', $branch->business_id)->where('controls.branch_id', $branch->id)
            ->select('items.product_id')->selectRaw("
                SUM(items.quantity) FILTER (WHERE controls.status = 'pending') AS pending,
                SUM(items.quantity) FILTER (WHERE controls.status = 'confirmed') AS confirmed,
                SUM(items.quantity) FILTER (WHERE controls.status = 'not_invoiced') AS not_invoiced
            ")->groupBy('items.product_id');
        $adjustments = DB::table('manual_billing_adjustments')->where('business_id', $branch->business_id)
            ->where('branch_id', $branch->id)->select('product_id')->selectRaw('SUM(quantity) AS net')->groupBy('product_id');

        return Product::query()->where('products.business_id', $branch->business_id)
            ->leftJoinSub($controls, 'controls', 'controls.product_id', '=', 'products.id')
            ->leftJoinSub($adjustments, 'adjustments', 'adjustments.product_id', '=', 'products.id')
            ->leftJoin('product_branch_stocks as stock', function ($join) use ($branch) {
                $join->on('stock.product_id', '=', 'products.id')->on('stock.business_id', '=', 'products.business_id')
                    ->where('stock.branch_id', $branch->id);
            })
            ->where(fn ($query) => $query->whereNotNull('controls.product_id')->orWhereNotNull('adjustments.product_id'))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('products.name', 'ilike', "%{$search}%")->orWhere('products.code', 'ilike', "%{$search}%")
                ->orWhere('products.barcode', 'ilike', "%{$search}%")))
            ->select(['products.id', 'products.name', 'products.code', 'products.barcode'])
            ->selectRaw('
                ROUND(COALESCE(stock.stock, 0), 4) AS physical_stock,
                ROUND(COALESCE(controls.pending, 0), 4) AS pending,
                ROUND(COALESCE(controls.confirmed, 0), 4) AS confirmed,
                ROUND(COALESCE(controls.not_invoiced, 0), 4) AS not_invoiced,
                ROUND(COALESCE(adjustments.net, 0), 4) AS adjustments_net,
                ROUND(COALESCE(stock.stock, 0) + COALESCE(controls.pending, 0) + COALESCE(adjustments.net, 0), 4) AS stock_control
            ');
    }

    private function controls(Branch $branch, string $status): Builder
    {
        return ManualBillingControl::query()
            ->where('manual_billing_controls.business_id', $branch->business_id)
            ->where('manual_billing_controls.branch_id', $branch->id)
            ->when($status !== 'all', fn ($query) => $query->where('manual_billing_controls.status', $status));
    }

    private function branch(): Branch
    {
        $business = currentBusinessId();
        abort_unless(TenantSetting::query()->where('business_id', $business)->value('manual_billing_control_enabled'), 404);

        return BranchInventory::activeBranch($business);
    }

    private function assertInBranch(ManualBillingAdjustment|ManualBillingControl $record, Branch $branch): void
    {
        abort_unless((int) $record->business_id === (int) $branch->business_id && (int) $record->branch_id === (int) $branch->id, 403);
    }

    private function status(Request $request): string
    {
        return $request->validate(['status' => ['sometimes', Rule::in(['pending', 'confirmed', 'not_invoiced', 'cancelled', 'all'])]])['status'] ?? 'pending';
    }

    private function inventorySearch(Request $request): string
    {
        return trim($request->validate(['search' => ['nullable', 'string', 'max:200']])['search'] ?? '');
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
