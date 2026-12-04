<?php

namespace App\Http\Controllers;

use App\Exports\RouteSapExport;
use App\Models\Branch;
use App\Models\Business;
use App\Services\BranchAccessService;
use App\Services\Routes\RouteSapReport;
use App\Support\BranchInventory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class RouteSapReportController extends Controller
{
    private const EXPORT_LIMIT = 10000;

    public function index(Request $request, RouteSapReport $report): Response
    {
        [$business, $branches, $filters, $timezone, $query] = $this->report($request, $report);
        $suppliers = (clone $query)->whereNotNull('supplier_id')->select('supplier_id', 'supplier_name')
            ->distinct()->orderBy('supplier_name')->orderBy('supplier_id')->get();
        $rows = $report->ordered($this->supplierFilter($query, $filters['supplier']))->paginate(30)->withQueryString();
        $first = $rows->firstItem();
        $rows->setCollection($rows->getCollection()->values()->map(
            fn (object $row, int $index) => RouteSapReport::cells($row, $first + $index, $timezone),
        ));

        return Inertia::render('Routes/Reports/Sap', [
            'rows' => $rows,
            'headings' => RouteSapReport::headings($business->currency),
            'currency' => $business->currency,
            'country' => $business->country,
            'filters' => $filters,
            'branches' => $branches->map->only(['id', 'name'])->values(),
            'suppliers' => $suppliers,
            'exportLimit' => self::EXPORT_LIMIT,
        ]);
    }

    public function export(Request $request, RouteSapReport $report): BinaryFileResponse
    {
        [$business, , $filters, $timezone, $query] = $this->report($request, $report);
        $rows = $report->ordered($this->supplierFilter($query, $filters['supplier']))->limit(self::EXPORT_LIMIT + 1)->get();
        abort_if($rows->count() > self::EXPORT_LIMIT, 422, 'El reporte supera 10.000 líneas. Reduce el rango o filtra por proveedor.');

        return Excel::download(new RouteSapExport($rows, $timezone, $business->currency), 'reporte-sap.xlsx');
    }

    private function report(Request $request, RouteSapReport $report): array
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        $businessId = (int) $business->id;
        $branches = BranchInventory::branchesEnabled($businessId)
            ? app(BranchAccessService::class)->authorizedBranches($request->user(), $business)
            : Branch::query()->where('business_id', $businessId)->orderByRaw("CASE WHEN code = 'MAIN' THEN 0 ELSE 1 END")
                ->orderByDesc('is_active')->orderBy('id')->limit(1)->get();
        $branchIds = $branches->pluck('id')->all();

        $input = $request->validate([
            'supplier' => ['nullable', 'regex:/^(?:all|none|[1-9][0-9]{0,17})$/D'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $branchId = isset($input['branch_id']) ? (int) $input['branch_id'] : null;
        abort_if($branchId !== null && ! in_array($branchId, $branchIds, true), 403);

        $timezone = tenantTimezone($business);
        $today = CarbonImmutable::now($timezone);
        $filters = [
            'supplier' => (string) ($input['supplier'] ?? 'all'),
            'branch_id' => $branchId,
            'from' => $input['from'] ?? $today->startOfMonth()->toDateString(),
            'to' => $input['to'] ?? $today->toDateString(),
        ];
        if ($filters['to'] < $filters['from']) {
            throw ValidationException::withMessages(['to' => 'La fecha final debe ser igual o posterior a la inicial.']);
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], $timezone)->utc();
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], $timezone)->addDay()->utc();

        return [$business, $branches, $filters, $timezone, $report->rows($businessId, $branchIds, $branchId, $start, $end)];
    }

    private function supplierFilter(Builder $query, string $supplier): Builder
    {
        return match ($supplier) {
            'all' => $query,
            'none' => $query->whereNull('supplier_id'),
            default => $query->where('supplier_id', $supplier),
        };
    }
}
