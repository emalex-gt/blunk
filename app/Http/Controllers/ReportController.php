<?php

namespace App\Http\Controllers;

use App\Exports\ArrayTableExport;
use App\Models\Business;
use App\Models\CashExpense;
use App\Models\CashExpenseCategory;
use App\Models\CashRegisterSession;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\PriceType;
use App\Models\PaymentConfirmation;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\RouteCommercialCorrection;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\CashRegister;
use App\Support\BranchInventory;
use App\Services\BranchAccessService;
use App\Services\PaymentConfirmationService;
use App\Support\Credits;
use App\Support\Inventory\DraftReservationLease;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\Exports\TableExporter;
use App\Support\Permissions;
use App\Support\PriceLists;
use App\Support\ProductPurchaseCostHistory;
use App\Support\Reports\BranchReportScope;
use App\Support\Reports\CommercialReportSales;
use App\Support\Reports\CustomerActivityReport;
use App\Support\Reports\ParetoReport;
use App\Support\Reports\ProductSalesAnalysis;
use App\Support\Reports\DailyActivityReport;
use App\Support\Reports\GlobalSalesReport;
use App\Support\Reports\SalesProfitReport;
use App\Support\Reports\ReportDateRange;
use App\Support\Reports\PaymentConfirmationReport;
use App\Support\CsvSpreadsheet;
use App\Support\StockAvailability;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\DashboardProfileResolver;
use App\Services\Dashboard\DashboardService;
use App\Services\Dashboard\Metrics\ExecutiveOverviewMetricQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Barryvdh\DomPDF\Facade\Pdf;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ReportController extends Controller
{
    private const EXPORT_LIMIT = 5000;

    private const INVENTORY_ADJUSTMENT_TYPES = ['entry', 'exit', 'add', 'remove', 'adjustment', 'manual', 'in', 'out'];

    private const REPORT_EXPORTS = [
        'sales' => ['method' => 'sales', 'permission' => Permissions::REPORTS_SALES_VIEW, 'title' => 'Ventas'],
        'inventory' => ['method' => 'inventory', 'permission' => Permissions::REPORTS_INVENTORY_VIEW, 'title' => 'Inventario'],
        'inventory-adjustments' => ['method' => 'inventoryAdjustments', 'permission' => Permissions::REPORTS_INVENTORY_ADJUSTMENTS_VIEW, 'title' => 'Ajustes de inventario'],
        'inventory-adjustments-detail' => ['method' => 'inventoryAdjustmentsDetail', 'permission' => Permissions::REPORTS_INVENTORY_ADJUSTMENTS_VIEW, 'title' => 'Detalle de ajustes de inventario'],
        'daily' => ['method' => 'daily', 'permission' => Permissions::REPORTS_DAILY_VIEW, 'title' => 'Diario'],
        'profit' => ['method' => 'profit', 'permission' => Permissions::REPORTS_PROFIT_VIEW, 'title' => 'Utilidades'],
        'expenses' => ['method' => 'expenses', 'permission' => Permissions::REPORTS_EXPENSES_VIEW, 'title' => 'Gastos'],
        'confirmations' => ['method' => 'confirmations', 'permission' => Permissions::REPORTS_CONFIRMATIONS_VIEW, 'title' => 'Confirmaciones'],
        'warehouse-money' => ['method' => 'warehouseMoney', 'permission' => Permissions::REPORTS_WAREHOUSE_MONEY_VIEW, 'title' => 'Dinero en bodega'],
        'sales-by-seller' => ['method' => 'salesBySeller', 'permission' => Permissions::REPORTS_SALES_BY_SELLER_VIEW, 'title' => 'Ventas por vendedor'],
        'sales-global' => ['method' => 'globalSales', 'permission' => Permissions::REPORTS_SALES_VIEW, 'title' => 'Análisis de ventas global'],
        'sales-by-date' => ['method' => 'salesByDate', 'permission' => Permissions::REPORTS_SALES_BY_DATE_VIEW, 'title' => 'Ventas por fecha'],
        'customers-new' => ['method' => 'newCustomers', 'permission' => Permissions::REPORTS_SALES_BY_CUSTOMER_VIEW, 'title' => 'Clientes nuevos'],
        'customers-departures' => ['method' => 'departedCustomers', 'permission' => Permissions::REPORTS_SALES_BY_CUSTOMER_VIEW, 'title' => 'Clientes salidas'],
        'customer-consistency' => ['method' => 'customerConsistency', 'permission' => Permissions::REPORTS_SALES_BY_CUSTOMER_VIEW, 'title' => 'Constancia'],
        'pareto' => ['method' => 'pareto', 'permission' => Permissions::REPORTS_SALES_BY_CUSTOMER_VIEW, 'title' => 'Pareto (80-20)'],
        'sales-by-customer' => ['method' => 'salesByCustomer', 'permission' => Permissions::REPORTS_SALES_BY_CUSTOMER_VIEW, 'title' => 'Ventas por cliente'],
        'sales-detailed' => ['method' => 'salesDetailed', 'permission' => Permissions::REPORTS_SALES_DETAILED_VIEW, 'title' => 'Ventas detalladas'],
        'products-sold-detailed' => ['method' => 'productsSoldDetailed', 'permission' => Permissions::REPORTS_PRODUCTS_SOLD_DETAILED_VIEW, 'title' => 'Productos vendidos detallado'],
        'products-sold-summary' => ['method' => 'productsSoldSummary', 'permission' => Permissions::REPORTS_PRODUCTS_SOLD_SUMMARY_VIEW, 'title' => 'Productos vendidos resumido'],
        'low-stock' => ['method' => 'lowStock', 'permission' => Permissions::REPORTS_LOW_STOCK_VIEW, 'title' => 'Stock bajo'],
        'products-without-sales' => ['method' => 'productsWithoutSales', 'permission' => Permissions::REPORTS_PRODUCTS_WITHOUT_SALES_VIEW, 'title' => 'Productos sin ventas'],
        'products-without-cost' => ['method' => 'productsWithoutCost', 'permission' => Permissions::REPORTS_PRODUCTS_WITHOUT_COST_VIEW, 'title' => 'Productos sin costo'],
        'anomalous-prices' => ['method' => 'anomalousPrices', 'permission' => Permissions::REPORTS_ANOMALOUS_PRICES_VIEW, 'title' => 'Productos con precios anómalos'],
        'top-products' => ['method' => 'topProducts', 'permission' => Permissions::REPORTS_TOP_PRODUCTS_VIEW, 'title' => 'Productos más vendidos'],
        'purchase-cost-history' => ['method' => 'purchaseCostHistory', 'permission' => Permissions::REPORTS_PURCHASE_COST_HISTORY_VIEW, 'title' => 'Historial de precios de compra'],
    ];

    public function dashboard(Request $request): Response|RedirectResponse
    {
        if ($request->user()->is_super_admin && ! currentBusinessId()) {
            return redirect()->route('super-admin.dashboard');
        }

        $businessId = currentBusinessId();
        $business = Business::query()->findOrFail($businessId);
        $context = DashboardContext::forUser($business, $request->user());

        $profile = app(DashboardProfileResolver::class)->resolve($context);
        $dashboard = app(DashboardService::class);
        if ($profile !== 'executive') {
            return Inertia::render('Dashboard', ['dashboard' => fn () => $dashboard->resolve($context, $profile)]);
        }

        $today = now($context->timezone)->startOfDay();
        $indicators = ReportDateRange::forReport($request, $business, $today->toDateString(), $today->toDateString(),
            fromField: 'indicator_from', toField: 'indicator_to');
        $trend = ReportDateRange::forReport($request, $business, $today->copy()->subDays(13)->toDateString(), $today->toDateString(),
            fromField: 'trend_from', toField: 'trend_to');
        $overview = app(ExecutiveOverviewMetricQuery::class);

        return Inertia::render('Dashboard', [
            'dashboard' => fn () => $dashboard->resolve($context, $profile, $indicators, $trend),
            'executiveIndicators' => Inertia::optional(fn () => $overview->indicators($context, $indicators)),
            'executiveTrend' => Inertia::optional(fn () => $overview->trend($context, $trend)),
        ]);
    }

    public function sales(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $today = now(tenantTimezone($business))->toDateString();
        $range = ReportDateRange::forReport($request, $business, $today, $today);
        $customerSearch = trim((string) $request->query('customer_search', ''));
        $sellerId = $request->integer('seller_id') ?: null;
        $paymentMethod = (string) $request->query('payment_method', 'all');
        $documentType = (string) $request->query('document_type', 'all');
        $status = (string) $request->query('status', 'completed');
        $saleNumber = trim((string) $request->query('sale_number', ''));
        $allowedPaymentMethods = ['all', 'cash', 'card', 'bank_transfer', 'transfer', 'deposit', 'check', 'credit', 'other'];
        $allowedDocumentTypes = ['all', 'receipt', 'invoice', 'credit'];
        $allowedStatuses = ['completed', 'cancelled', 'all'];
        $paymentMethod = in_array($paymentMethod, $allowedPaymentMethods, true) ? $paymentMethod : 'all';
        $documentType = in_array($documentType, $allowedDocumentTypes, true) ? $documentType : 'all';
        $status = in_array($status, $allowedStatuses, true) ? $status : 'completed';
        $salePaymentMethod = $paymentMethod === 'bank_transfer' ? 'transfer' : $paymentMethod;

        $query = Sale::query()
            ->where('sales.business_id', $businessId)
            ->where(fn ($query) => $query->where('sales.branch_id', $scope->branch->id)
                ->orWhere(fn ($historical) => $historical->whereNull('sales.branch_id')
                    ->whereHas('electronicDocument.cancellationRequest', fn ($cancellation) => $cancellation
                        ->where('business_id', $businessId)->where('commercial_branch_id', $scope->branch->id)
                        ->where('commercial_reversal_source', 'contingency')->whereNotNull('commercial_reversed_at'))))
            ->whereBetween('sales.created_at', [$range->start, $range->end])
            ->with([
                'createdBy:id,name',
                'payments:id,sale_id,method,amount',
                'electronicDocument:id',
                'electronicDocument.cancellationRequest:id,electronic_document_id,uuid,status,confirmed_at,finalized_at,commercial_reversed_at,commercial_reversal_source,recovery_confirmation,response_payload',
            ]);

        if ($status === 'completed') {
            $query->where(fn ($query) => $query->where('sales.status', 'completed')->orWhereNull('sales.status'));
        } elseif ($status === 'cancelled') {
            $query->where('sales.status', 'cancelled');
        }

        if ($customerSearch !== '') {
            $this->applyCustomerSearch($query, $customerSearch);
        }

        if ($sellerId) {
            $query->where('sales.created_by', $sellerId);
        }

        if ($paymentMethod !== 'all') {
            $query->whereHas('payments', fn ($query) => $query->where('method', $salePaymentMethod));
        }

        if ($documentType === 'credit') {
            $query->whereRaw('1 = 0');
        } elseif ($documentType !== 'all') {
            $query->where('sales.document_type', $documentType);
        }

        if ($saleNumber !== '') {
            $number = preg_replace('/\D+/', '', $saleNumber);
            $query->when($number !== '', fn ($query) => $query->where('sales.business_number', (int) $number));
        }

        $summary = [];
        if (Permissions::userHas($request->user(), Permissions::REPORTS_SALES_SUMMARY_VIEW)) {
            $summaryBase = clone $query;
            if ($status === 'all') {
                // The history keeps both receipts. Only the replacement contributes to combined totals.
                $summaryBase->whereNotExists(fn ($corrections) => $corrections->selectRaw('1')
                    ->from('route_commercial_corrections')
                    ->whereColumn('route_commercial_corrections.superseded_sale_id', 'sales.id'));
            }
            $totalSales = (int) (clone $summaryBase)->count();
            $totalSold = (float) (clone $summaryBase)->sum('sales.total');
            $invoiceCount = (int) (clone $summaryBase)->where('sales.document_type', 'invoice')->count();
            $receiptCount = (int) (clone $summaryBase)->where('sales.document_type', 'receipt')->count();
            $paymentTotals = DB::table('sale_payments')
                ->where('sale_payments.business_id', $businessId)
                ->where('sale_payments.status', 'captured')
                ->where(function ($payments) use ($summaryBase, $status) {
                    $saleIds = (clone $summaryBase)->select('sales.id');
                    $payments->whereIn('sale_payments.sale_id', $saleIds);
                    if ($status !== 'cancelled') {
                        $payments->orWhereIn('sale_payments.sale_id', RouteCommercialCorrection::historicalSaleIdsFor($saleIds));
                    }
                })
                ->when($paymentMethod !== 'all', fn ($query) => $query->where('sale_payments.method', $salePaymentMethod))
                ->groupBy('sale_payments.method')
                ->selectRaw('sale_payments.method, SUM(sale_payments.amount) as total')
                ->pluck('total', 'method');
            $refundedTotal = (float) DB::table('sale_refunds')
                ->where('sale_refunds.business_id', $businessId)
                ->where('sale_refunds.status', 'confirmed')
                ->where(function ($refunds) use ($summaryBase, $status) {
                    $saleIds = (clone $summaryBase)->select('sales.id');
                    $refunds->whereIn('sale_refunds.sale_id', $saleIds);
                    if ($status !== 'cancelled') {
                        $refunds->orWhereIn('sale_refunds.sale_id', RouteCommercialCorrection::historicalSaleIdsFor($saleIds));
                    }
                })
                ->sum('sale_refunds.amount');

            $summary = [
                ['label' => 'Total ventas', 'value' => $totalSales],
                ['label' => 'Total vendido', 'value' => $totalSold, 'money' => true],
                ['label' => 'Total efectivo', 'value' => (float) ($paymentTotals['cash'] ?? 0), 'money' => true],
                ['label' => 'Total tarjeta', 'value' => (float) ($paymentTotals['card'] ?? 0), 'money' => true],
                ['label' => 'Total transferencia', 'value' => (float) (($paymentTotals['transfer'] ?? 0) + ($paymentTotals['bank_transfer'] ?? 0)), 'money' => true],
                ['label' => 'Total depósito', 'value' => (float) ($paymentTotals['deposit'] ?? 0), 'money' => true],
                ['label' => 'Total otros', 'value' => (float) (($paymentTotals['check'] ?? 0) + ($paymentTotals['credit'] ?? 0) + ($paymentTotals['other'] ?? 0)), 'money' => true],
                ['label' => 'Total reembolsado', 'value' => $refundedTotal, 'money' => true],
                ['label' => 'Cantidad de facturas', 'value' => $invoiceCount],
                ['label' => 'Cantidad de comprobantes', 'value' => $receiptCount],
            ];
        }

        $paymentMethodLabels = [
            'cash' => 'Efectivo',
            'card' => 'Tarjeta',
            'transfer' => 'Transferencia',
            'bank_transfer' => 'Transferencia',
            'deposit' => 'Depósito',
            'check' => 'Cheque',
            'credit' => 'Crédito',
            'other' => 'Otro',
        ];

        $rows = $query
            ->latest('sales.created_at')
            ->paginate($this->reportPerPage($request))
            ->withQueryString()
            ->through(fn (Sale $sale) => [
                'created_at' => $sale->created_at?->timezone(tenantTimezone($business))->format('Y-m-d H:i'),
                'number' => format_sale_number($sale),
                'customer' => $sale->customer_name ?: 'Consumidor Final',
                'nit' => $sale->customer_doc_number ?: 'CF',
                'seller' => $sale->createdBy?->name ?: 'Sin vendedor',
                'document_type' => match ($sale->document_type) {
                    'invoice' => 'Factura',
                    'receipt' => 'Comprobante',
                    default => $sale->document_type ?: '-',
                },
                'payment_method' => $sale->payments->pluck('method')->unique()
                    ->map(fn ($method) => $paymentMethodLabels[$method] ?? $method)
                    ->unique()
                    ->join(', ') ?: ($paymentMethodLabels[$sale->payment_method] ?? ($sale->payment_method ?: '-')),
                'total' => (float) $sale->total,
                'status' => $sale->electronicDocument?->cancellationRequest?->commercialStatusLabel()
                    ?? ($sale->status === 'cancelled' ? 'Anulada' : 'Completada'),
                'detail_url' => route('sales.show', $sale),
            ]);

        return $this->report('Ventas', 'reports.sales', [
            ['key' => 'created_at', 'label' => 'Fecha / hora'],
            ['key' => 'number', 'label' => 'No. venta'],
            ['key' => 'customer', 'label' => 'Cliente'],
            ['key' => 'nit', 'label' => 'NIT'],
            ['key' => 'seller', 'label' => 'Vendedor'],
            ['key' => 'document_type', 'label' => 'Tipo documento'],
            ['key' => 'payment_method', 'label' => 'Forma de pago'],
            ['key' => 'total', 'label' => 'Total', 'type' => 'money'],
            ['key' => 'status', 'label' => 'Estado'],
            ['key' => 'detail_url', 'label' => 'Ver detalle', 'type' => 'link', 'link_label' => 'Ver'],
        ], $rows, [
            'filters' => [
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'customer_search' => $customerSearch,
                'seller_id' => $sellerId,
                'payment_method' => $paymentMethod,
                'document_type' => $documentType,
                'status' => $status,
                'sale_number' => $saleNumber,
            ],
            'summary' => $summary,
            'sellers' => User::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'branch' => $scope->payload(),
        ]);
    }

    public function purchaseCostHistory(Request $request): Response|RedirectResponse
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->findOrFail($businessId);
        $productId = $request->integer('product_id');

        if (! $productId) {
            return redirect()
                ->route('products.index')
                ->with('warning', 'Selecciona un producto para consultar su historial de precios de compra.');
        }

        $product = Product::query()
            ->where('business_id', $businessId)
            ->findOrFail($productId);
        $data = $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);
        $supplierId = $data['supplier_id'] ?? null;
        $dateFrom = $data['date_from'] ?? null;
        $dateTo = $data['date_to'] ?? null;
        $timezone = tenantTimezone($business);

        $costHistory = ProductPurchaseCostHistory::reportRows($businessId)
            ->where('cost_history.product_id', $product->id);

        $suppliers = (clone $costHistory)
            ->whereNotNull('suppliers.id')
            ->select('suppliers.id', 'suppliers.name')
            ->distinct()
            ->orderBy('suppliers.name')
            ->get();

        $rows = $costHistory
            ->when($supplierId, fn ($query) => $query->where('cost_history.supplier_id', $supplierId))
            ->when($dateFrom, fn ($query) => $query->where('cost_history.acquired_at', '>=', Carbon::parse($dateFrom, $timezone)->startOfDay()->utc()))
            ->when($dateTo, fn ($query) => $query->where('cost_history.acquired_at', '<=', Carbon::parse($dateTo, $timezone)->endOfDay()->utc()))
            ->orderByDesc('cost_history.acquired_at')
            ->orderByDesc('cost_history.source_priority')
            ->orderByDesc('cost_history.source_row_id')
            ->paginate($this->reportPerPage($request), [
                'cost_history.acquired_at',
                'cost_history.quantity',
                'cost_history.unit_cost',
                'cost_history.supplier_invoice_number',
                'cost_history.source_system',
                'products.name as product_name',
                'products.code as product_code',
                'suppliers.name as supplier_name',
                'branches.name as branch_name',
            ])
            ->withQueryString()
            ->through(fn ($row) => [
                'acquired_at' => Carbon::parse($row->acquired_at)->timezone($timezone)->format('Y-m-d H:i'),
                'product_name' => $row->product_name,
                'product_code' => $row->product_code,
                'supplier_name' => $row->supplier_name,
                'quantity' => $this->physicalQuantity($row->quantity),
                'unit_cost' => (float) $row->unit_cost,
                'supplier_invoice_number' => $row->supplier_invoice_number,
                'branch_name' => $row->branch_name,
                'source' => $this->purchaseCostSourceLabel((string) $row->source_system),
            ]);

        return $this->report('Historial de precios de compra', 'reports.purchase-cost-history', [
            ['key' => 'acquired_at', 'label' => 'Fecha'],
            ['key' => 'product_name', 'label' => 'Producto'],
            ['key' => 'product_code', 'label' => 'Código'],
            ['key' => 'supplier_name', 'label' => 'Proveedor'],
            ['key' => 'quantity', 'label' => 'Cantidad', 'type' => 'quantity'],
            ['key' => 'unit_cost', 'label' => 'Costo unitario', 'type' => 'money', 'decimals' => 5],
            ['key' => 'supplier_invoice_number', 'label' => 'Factura proveedor'],
            ['key' => 'branch_name', 'label' => 'Sucursal'],
            ['key' => 'source', 'label' => 'Origen'],
        ], $rows, [
            'filters' => [
                'supplier_id' => $supplierId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'fixedFilters' => ['product_id' => $product->id],
            'productContext' => ['id' => $product->id, 'name' => $product->name, 'code' => $product->code],
            'suppliers' => $suppliers,
            'maxRangeLabel' => 'Historial completo; rango de fechas opcional.',
            'exportBranchName' => 'Todas las sucursales',
        ]);
    }

    public function lowStock(Request $request): Response
    {
        $businessId = currentBusinessId();
        $scope = BranchReportScope::current($businessId);
        $categoryId = $request->integer('category_id') ?: null;
        $productSearch = trim((string) $request->query('product_search', ''));
        $legacyOnlyBelowMinimum = filter_var($request->query('only_below_minimum', true), FILTER_VALIDATE_BOOLEAN);
        $stockFilter = (string) $request->query('stock_filter', $legacyOnlyBelowMinimum ? 'below_minimum' : 'all');
        $stockFilter = in_array($stockFilter, ['below_minimum', 'all', 'out_of_stock'], true)
            ? $stockFilter
            : 'below_minimum';
        $reserveCreditStock = Credits::reserveStockOnCreditReservations($businessId);

        $preSaleReservedSubquery = DB::table('stock_reservations')
            ->join('pre_sales', function ($join) {
                $join->on('pre_sales.id', '=', 'stock_reservations.source_id')
                    ->whereColumn('pre_sales.business_id', 'stock_reservations.business_id')
                    ->whereColumn('pre_sales.branch_id', 'stock_reservations.branch_id')
                    ->where('stock_reservations.source_type', 'pre_sale');
            })
            ->join('pre_sale_items', function ($join) {
                $join->on('pre_sale_items.id', '=', 'stock_reservations.source_item_id')
                    ->whereColumn('pre_sale_items.pre_sale_id', 'pre_sales.id')
                    ->whereColumn('pre_sale_items.business_id', 'stock_reservations.business_id')
                    ->whereColumn('pre_sale_items.product_id', 'stock_reservations.product_id');
            })
            ->leftJoin('route_visits', function ($join) {
                $join->on('route_visits.id', '=', 'pre_sales.route_visit_id')
                    ->whereColumn('route_visits.business_id', 'pre_sales.business_id')
                    ->whereColumn('route_visits.branch_id', 'pre_sales.branch_id');
            })
            ->where('stock_reservations.business_id', $businessId)
            ->where('stock_reservations.branch_id', $scope->branch->id)
            ->where('stock_reservations.status', 'active')
            ->whereIn('pre_sales.status', ['draft', 'submitted'])
            ->where(fn ($query) => $query->whereNull('route_visits.id')->orWhere('route_visits.status', '!=', 'without_sale'))
            ->tap(fn ($query) => DraftReservationLease::applyEffectivePreSaleReservationLease($query))
            ->groupBy('stock_reservations.product_id')
            ->selectRaw('stock_reservations.product_id, SUM(stock_reservations.quantity) as reserved');

        $creditReservedSubquery = DB::table('credit_receipt_lines')
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->whereIn('status', ['pending', 'partially_invoiced'])
            ->when(! $reserveCreditStock, fn ($query) => $query->whereRaw('1 = 0'))
            ->where('qty_reserved', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(LEAST(qty_reserved, qty_pending)) as reserved');

        $otherReservedSubquery = DB::table('stock_reservations')
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->where('status', 'active')
            ->whereNotIn('source_type', ['pre_sale', 'credit_receipt'])
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as reserved');

        $lastInSubquery = DB::table('stock_movements')
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->where('quantity', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, MAX(created_at) as last_in_at');

        $products = Product::query()
            ->where('products.business_id', $businessId)
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->leftJoin('product_branch_stocks as pbs', function ($join) use ($businessId, $scope) {
                $join->on('pbs.product_id', '=', 'products.id')
                    ->where('pbs.business_id', '=', $businessId)
                    ->where('pbs.branch_id', '=', $scope->branch->id);
            })
            ->leftJoinSub($preSaleReservedSubquery, 'reserved_pre_sales', fn ($join) => $join->on('reserved_pre_sales.product_id', '=', 'products.id'))
            ->leftJoinSub($creditReservedSubquery, 'reserved_credit', fn ($join) => $join->on('reserved_credit.product_id', '=', 'products.id'))
            ->leftJoinSub($otherReservedSubquery, 'reserved_other', fn ($join) => $join->on('reserved_other.product_id', '=', 'products.id'))
            ->leftJoinSub($lastInSubquery, 'last_in', fn ($join) => $join->on('last_in.product_id', '=', 'products.id'))
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($productSearch !== '', function ($query) use ($productSearch) {
                $query->where(function ($query) use ($productSearch) {
                    $query->where('products.name', 'ilike', "%{$productSearch}%")
                        ->orWhere('products.code', 'ilike', "%{$productSearch}%")
                        ->orWhere('products.barcode', 'ilike', "%{$productSearch}%");
                });
            })
            ->when($stockFilter === 'below_minimum', fn ($query) => $query->whereRaw('(COALESCE(pbs.stock, 0) - COALESCE(reserved_pre_sales.reserved, 0) - COALESCE(reserved_credit.reserved, 0) - COALESCE(reserved_other.reserved, 0)) <= products.min_stock'))
            ->when($stockFilter === 'out_of_stock', fn ($query) => $query->whereRaw('COALESCE(pbs.stock, 0) <= 0'))
            ->orderByRaw('(COALESCE(pbs.stock, 0) - COALESCE(reserved_pre_sales.reserved, 0) - COALESCE(reserved_credit.reserved, 0) - COALESCE(reserved_other.reserved, 0)) ASC')
            ->orderBy('products.name')
            ->paginate($this->reportPerPage($request), [
                'products.id',
                'products.name as product',
                DB::raw('COALESCE(products.code, products.barcode) as code'),
                DB::raw("COALESCE(categories.name, '-') as category"),
                'products.min_stock as minimum',
                DB::raw('COALESCE(pbs.stock, 0) as stock'),
                DB::raw('COALESCE(reserved_pre_sales.reserved, 0) as reserved_pre_sales'),
                DB::raw('COALESCE(reserved_credit.reserved, 0) as reserved_credit_reservations'),
                DB::raw('COALESCE(reserved_other.reserved, 0) as reserved_other'),
                DB::raw('(COALESCE(reserved_pre_sales.reserved, 0) + COALESCE(reserved_credit.reserved, 0) + COALESCE(reserved_other.reserved, 0)) as reserved_total'),
                DB::raw('(COALESCE(pbs.stock, 0) - COALESCE(reserved_pre_sales.reserved, 0) - COALESCE(reserved_credit.reserved, 0) - COALESCE(reserved_other.reserved, 0)) as available'),
                DB::raw('GREATEST(products.min_stock - (COALESCE(pbs.stock, 0) - COALESCE(reserved_pre_sales.reserved, 0) - COALESCE(reserved_credit.reserved, 0) - COALESCE(reserved_other.reserved, 0)), 0) as suggested_missing'),
                'last_in.last_in_at',
            ])
            ->withQueryString()
            ->through(fn ($row) => [
                'product' => $row->product,
                'code' => $row->code,
                'category' => $row->category,
                'minimum' => $this->physicalQuantity($row->minimum),
                'physical_stock' => $this->physicalQuantity($row->stock),
                'stock' => $this->physicalQuantity($row->stock),
                'reserved_pre_sales' => $this->physicalQuantity($row->reserved_pre_sales),
                'reserved_credit_reservations' => $this->physicalQuantity($row->reserved_credit_reservations),
                'reserved_other' => $this->physicalQuantity($row->reserved_other),
                'reserved_total' => $this->physicalQuantity($row->reserved_total),
                'reserved' => $this->physicalQuantity($row->reserved_total),
                'available' => $this->physicalQuantity($row->available),
                'suggested_missing' => $this->physicalQuantity($row->suggested_missing),
                'last_in_at' => $row->last_in_at ? Carbon::parse($row->last_in_at)->timezone(tenantTimezone())->format('Y-m-d H:i') : '-',
                'cardex_url' => route('products.stock-history', $row->id),
                'reservations_url' => route('inventory.products.reservations', $row->id),
            ]);

        return $this->report('Stock bajo', 'reports.low-stock', [
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'code', 'label' => 'Código/SKU'],
            ['key' => 'category', 'label' => 'Categoría'],
            ['key' => 'minimum', 'label' => 'Mínimo', 'type' => 'quantity'],
            ['key' => 'physical_stock', 'label' => 'Stock físico', 'type' => 'quantity'],
            ['key' => 'reserved_pre_sales', 'label' => 'Reservado preventas', 'type' => 'quantity'],
            ['key' => 'reserved_credit_reservations', 'label' => 'Reservado crédito', 'type' => 'quantity'],
            ['key' => 'reserved_other', 'label' => 'Reservado otro', 'type' => 'quantity'],
            ['key' => 'reserved_total', 'label' => 'Reservado total', 'type' => 'reservations'],
            ['key' => 'available', 'label' => 'Disponible', 'type' => 'quantity'],
            ['key' => 'suggested_missing', 'label' => 'Faltante sugerido', 'type' => 'quantity'],
            ['key' => 'last_in_at', 'label' => 'Último ingreso'],
            ['key' => 'cardex_url', 'label' => 'Acción', 'type' => 'link', 'link_label' => 'Ver cardex'],
        ], $products, [
            'filters' => ['category_id' => $categoryId, 'product_search' => $productSearch, 'stock_filter' => $stockFilter],
            'categories' => Category::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'branch' => $scope->payload(),
        ]);
    }

    public function productsWithoutCost(Request $request): Response
    {
        $businessId = currentBusinessId();
        $scope = BranchReportScope::current($businessId);
        $categoryId = $request->integer('category_id') ?: null;
        $productSearch = trim((string) $request->query('product_search', ''));
        $stockState = (string) $request->query('stock_state', 'all');
        $stockState = in_array($stockState, ['all', 'with_stock', 'without_stock'], true) ? $stockState : 'all';
        $priceType = $this->reportPriceType($request, $businessId);

        $products = Product::query()
            ->where('products.business_id', $businessId)
            ->leftJoin('categories', function ($join) use ($businessId) {
                $join->on('categories.id', '=', 'products.category_id')->where('categories.business_id', '=', $businessId);
            })
            ->leftJoin('product_branch_stocks as pbs', function ($join) use ($businessId, $scope) {
                $join->on('pbs.product_id', '=', 'products.id')->where('pbs.business_id', '=', $businessId)->where('pbs.branch_id', '=', $scope->branch->id);
            })
            ->where(fn ($query) => $query->whereNull('products.cost_price')->orWhere('products.cost_price', '<=', 0));
        $priceExpression = $this->applyReportPriceJoins($products, $businessId, $scope->branch->id, $priceType->id);

        $rows = $products
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($productSearch !== '', fn ($query) => $query->where(fn ($query) => $query->where('products.name', 'ilike', "%{$productSearch}%")->orWhere('products.code', 'ilike', "%{$productSearch}%")->orWhere('products.barcode', 'ilike', "%{$productSearch}%")))
            ->when($stockState === 'with_stock', fn ($query) => $query->whereRaw('COALESCE(pbs.stock, 0) > 0'))
            ->when($stockState === 'without_stock', fn ($query) => $query->whereRaw('COALESCE(pbs.stock, 0) <= 0'))
            ->orderBy('products.name')
            ->paginate($this->reportPerPage($request), [
                'products.id', 'products.name as product', DB::raw('COALESCE(products.code, products.barcode) as code'),
                DB::raw("COALESCE(categories.name, '-') as category"), 'products.cost_price', DB::raw("{$priceExpression} as sale_price"),
                DB::raw('COALESCE(pbs.stock, 0) as physical_stock'),
            ])
            ->withQueryString()
            ->through(fn ($row) => [
                'code' => $row->code ?: '-', 'product' => $row->product, 'category' => $row->category,
                'cost_price' => $row->cost_price, 'sale_price' => $row->sale_price, 'physical_stock' => $this->physicalQuantity($row->physical_stock),
                'status' => $row->cost_price === null ? 'Sin costo' : ((string) $row->cost_price === '0.00000' ? 'Costo cero' : 'Costo negativo'),
            ]);

        return $this->report('Productos sin costo', 'reports.products-without-cost', [
            ['key' => 'code', 'label' => 'Código/SKU'], ['key' => 'product', 'label' => 'Producto'], ['key' => 'category', 'label' => 'Categoría'],
            ['key' => 'cost_price', 'label' => 'Costo actual', 'type' => 'money', 'decimals' => 5], ['key' => 'sale_price', 'label' => 'Precio de venta', 'type' => 'money'],
            ['key' => 'physical_stock', 'label' => 'Stock físico', 'type' => 'quantity'], ['key' => 'status', 'label' => 'Estado'],
        ], $rows, [
            'filters' => ['category_id' => $categoryId, 'product_search' => $productSearch, 'stock_state' => $stockState, 'price_type_id' => $priceType->id],
            'categories' => $this->reportCategories($businessId), 'priceTypes' => PriceLists::active($businessId), 'branch' => $scope->payload(),
        ]);
    }

    public function anomalousPrices(Request $request): Response
    {
        $businessId = currentBusinessId();
        $scope = BranchReportScope::current($businessId);
        $categoryId = $request->integer('category_id') ?: null;
        $productSearch = trim((string) $request->query('product_search', ''));
        $classification = (string) $request->query('classification', 'all');
        $allowed = ['all', 'sin_costo', 'sin_precio', 'precio_inferior_costo', 'diferencia_cero', 'diferencia_minima', 'diferencia_excesiva'];
        $classification = in_array($classification, $allowed, true) ? $classification : 'all';
        $priceType = $this->reportPriceType($request, $businessId);

        $products = Product::query()
            ->where('products.business_id', $businessId)
            ->leftJoin('categories', function ($join) use ($businessId) {
                $join->on('categories.id', '=', 'products.category_id')->where('categories.business_id', '=', $businessId);
            });
        $priceExpression = $this->applyReportPriceJoins($products, $businessId, $scope->branch->id, $priceType->id);
        $classificationExpression = "CASE WHEN products.cost_price IS NULL OR products.cost_price <= 0 THEN 'sin_costo' WHEN {$priceExpression} <= 0 THEN 'sin_precio' WHEN {$priceExpression} < products.cost_price THEN 'precio_inferior_costo' WHEN {$priceExpression} = products.cost_price THEN 'diferencia_cero' WHEN (({$priceExpression} - products.cost_price) / products.cost_price) * 100 <= 10 THEN 'diferencia_minima' WHEN (({$priceExpression} - products.cost_price) / products.cost_price) * 100 > 200 THEN 'diferencia_excesiva' ELSE 'normal' END";

        $rows = $products
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($productSearch !== '', fn ($query) => $query->where(fn ($query) => $query->where('products.name', 'ilike', "%{$productSearch}%")->orWhere('products.code', 'ilike', "%{$productSearch}%")->orWhere('products.barcode', 'ilike', "%{$productSearch}%")))
            ->when($classification !== 'all', fn ($query) => $query->whereRaw("{$classificationExpression} = ?", [$classification]))
            ->whereRaw("{$classificationExpression} <> 'normal'")
            ->orderByRaw("{$classificationExpression}")
            ->orderBy('products.name')
            ->paginate($this->reportPerPage($request), [
                'products.id', 'products.name as product', DB::raw('COALESCE(products.code, products.barcode) as code'), DB::raw("COALESCE(categories.name, '-') as category"),
                'products.cost_price', DB::raw("{$priceExpression} as sale_price"), DB::raw("({$priceExpression} - products.cost_price) as difference_amount"),
                DB::raw("CASE WHEN products.cost_price > 0 THEN (({$priceExpression} - products.cost_price) / products.cost_price) * 100 ELSE NULL END as markup_percent"),
                DB::raw("{$classificationExpression} as classification"),
            ])
            ->withQueryString()
            ->through(fn ($row) => [
                'code' => $row->code ?: '-', 'product' => $row->product, 'category' => $row->category, 'cost_price' => $row->cost_price,
                'sale_price' => $row->sale_price, 'difference_amount' => $row->difference_amount, 'markup_percent' => $row->markup_percent,
                'classification' => match ($row->classification) {
                    'sin_costo' => 'Sin costo', 'sin_precio' => 'Sin precio configurado', 'precio_inferior_costo' => 'Precio inferior al costo',
                    'diferencia_cero' => 'Diferencia cero', 'diferencia_minima' => 'Diferencia mínima', 'diferencia_excesiva' => 'Diferencia excesiva', default => $row->classification,
                },
                'price_list' => $priceType->name,
            ]);

        return $this->report('Productos con precios anómalos', 'reports.anomalous-prices', [
            ['key' => 'code', 'label' => 'Código/SKU'], ['key' => 'product', 'label' => 'Producto'], ['key' => 'category', 'label' => 'Categoría'],
            ['key' => 'cost_price', 'label' => 'Costo', 'type' => 'money', 'decimals' => 5], ['key' => 'sale_price', 'label' => 'Precio', 'type' => 'money'],
            ['key' => 'difference_amount', 'label' => 'Diferencia', 'type' => 'money', 'decimals' => 5], ['key' => 'markup_percent', 'label' => 'Recargo %', 'type' => 'number'],
            ['key' => 'classification', 'label' => 'Clasificación'], ['key' => 'price_list', 'label' => 'Lista de precios'],
        ], $rows, [
            'filters' => ['classification' => $classification, 'category_id' => $categoryId, 'product_search' => $productSearch, 'price_type_id' => $priceType->id],
            'categories' => $this->reportCategories($businessId), 'priceTypes' => PriceLists::active($businessId), 'branch' => $scope->payload(),
        ]);
    }

    public function topProducts(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = ReportDateRange::forReport($request, $business);
        $categoryId = $request->integer('category_id') ?: null;
        $productSearch = trim((string) $request->query('product_search', ''));
        $sellerId = $request->integer('seller_id') ?: null;
        $canViewProfit = $request->user()?->hasPermission(Permissions::REPORTS_PROFIT_VIEW) ?? false;
        $sortBy = (string) $request->query('sort_by', 'quantity');
        $allowedSorts = ['quantity', 'total'];

        if ($canViewProfit) {
            $allowedSorts[] = 'profit';
        }

        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'quantity';
        }

        $base = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('products', function ($join) use ($businessId) {
                $join->on('sale_items.product_id', '=', 'products.id')
                    ->where('products.business_id', '=', $businessId);
            })
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->where('sale_items.business_id', $businessId)
            ->where('sales.business_id', $businessId)
            ->where('sales.branch_id', $scope->branch->id)
            ->where(fn ($query) => $query->where('sales.status', 'completed')->orWhereNull('sales.status'))
            ->whereBetween('sales.created_at', [$range->start, $range->end])
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($sellerId, fn ($query) => $query->where('sales.created_by', $sellerId))
            ->when($productSearch !== '', function ($query) use ($productSearch) {
                $query->where(function ($query) use ($productSearch) {
                    $query->where('sale_items.product_name', 'ilike', "%{$productSearch}%")
                        ->orWhere('products.code', 'ilike', "%{$productSearch}%")
                        ->orWhere('products.barcode', 'ilike', "%{$productSearch}%");
                });
            });

        $unitsSold = $this->physicalQuantity((clone $base)->sum('sale_items.quantity'));
        $totalSold = (float) (clone $base)->sum('sale_items.total');
        $topProduct = (clone $base)
            ->groupBy('sale_items.product_id', 'sale_items.product_name')
            ->orderByDesc(DB::raw('SUM(sale_items.quantity)'))
            ->value('sale_items.product_name');

        $financialSummary = $canViewProfit
            ? (clone $base)->selectRaw('
                SUM(sale_items.total_cost) as total_cost,
                SUM(sale_items.profit_amount) as profit,
                SUM(CASE WHEN sale_items.total_cost IS NULL OR sale_items.profit_amount IS NULL THEN 1 ELSE 0 END) as incomplete_cost_lines
            ')->first()
            : null;
        $hasIncompleteCost = $canViewProfit && (int) ($financialSummary->incomplete_cost_lines ?? 0) > 0;
        $totalCost = $hasIncompleteCost ? null : (float) ($financialSummary->total_cost ?? 0);
        $totalProfit = $hasIncompleteCost ? null : (float) ($financialSummary->profit ?? 0);

        $columns = [
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'code', 'label' => 'Código/SKU'],
            ['key' => 'category', 'label' => 'Categoría'],
            ['key' => 'quantity', 'label' => 'Cantidad vendida', 'type' => 'quantity'],
            ['key' => 'total', 'label' => 'Total vendido', 'type' => 'money'],
        ];

        if ($canViewProfit) {
            $columns[] = ['key' => 'cost', 'label' => 'Costo histórico vendido', 'type' => 'money'];
            $columns[] = ['key' => 'profit', 'label' => 'Utilidad', 'type' => 'money'];
            $columns[] = ['key' => 'margin', 'label' => 'Margen %', 'type' => 'number'];
            $columns[] = ['key' => 'financial_status', 'label' => 'Información de costo'];
        }

        $productsQuery = $base
            ->select([
                'sale_items.product_name as product',
                DB::raw('COALESCE(products.code, products.barcode) as code'),
                DB::raw("COALESCE(categories.name, '-') as category"),
                DB::raw('SUM(sale_items.quantity) as quantity_sold'),
                DB::raw('SUM(sale_items.total) as total_sold'),
            ])
            ->groupBy('sale_items.product_id', 'sale_items.product_name', 'products.code', 'products.barcode', 'categories.name')
            ->when($canViewProfit, fn ($query) => $query->selectRaw('
                SUM(sale_items.total_cost) as total_cost,
                SUM(sale_items.profit_amount) as profit,
                SUM(CASE WHEN sale_items.total_cost IS NULL OR sale_items.profit_amount IS NULL THEN 1 ELSE 0 END) as incomplete_cost_lines
            '));

        $sortExpression = match ($sortBy) {
            'total' => 'SUM(sale_items.total)',
            'profit' => 'CASE WHEN SUM(CASE WHEN sale_items.total_cost IS NULL OR sale_items.profit_amount IS NULL THEN 1 ELSE 0 END) > 0 THEN NULL ELSE SUM(sale_items.profit_amount) END',
            default => 'SUM(sale_items.quantity)',
        };

        $products = $productsQuery
            ->orderByRaw("{$sortExpression} DESC NULLS LAST")
            ->orderBy('sale_items.product_name')
            ->paginate($this->reportPerPage($request))
            ->withQueryString()
            ->through(function ($row) use ($canViewProfit) {
                $costDataComplete = $canViewProfit && (int) $row->incomplete_cost_lines === 0;
                $total = (float) $row->total_sold;
                $profit = $costDataComplete ? (float) $row->profit : null;

                $data = [
                    'product' => $row->product,
                    'code' => $row->code,
                    'category' => $row->category,
                    'quantity' => $this->physicalQuantity($row->quantity_sold),
                    'total' => $total,
                ];

                if ($canViewProfit) {
                    $data += [
                        'cost' => $costDataComplete ? (float) $row->total_cost : null,
                        'profit' => $profit,
                        'margin' => $costDataComplete && $total > 0 ? round(($profit / $total) * 100, 2) : null,
                        'financial_status' => ! $costDataComplete ? 'Información de costo histórico incompleta' : null,
                    ];
                }

                return $data;
            });

        $summary = [
            ['label' => 'Total unidades vendidas', 'value' => $unitsSold, 'type' => 'quantity'],
            ['label' => 'Total monetario vendido', 'value' => $totalSold, 'money' => true],
        ];

        if ($canViewProfit) {
            $summary[] = ['label' => 'Costo histórico vendido', 'value' => $hasIncompleteCost ? 'Información de costo histórico incompleta' : $totalCost, 'money' => ! $hasIncompleteCost];
            $summary[] = ['label' => 'Utilidad total', 'value' => $hasIncompleteCost ? 'Información de costo histórico incompleta' : $totalProfit, 'money' => ! $hasIncompleteCost];
            $summary[] = ['label' => 'Margen %', 'value' => $hasIncompleteCost ? 'Información de costo histórico incompleta' : ($totalSold > 0 ? round(($totalProfit / $totalSold) * 100, 2) : 0)];

            if ($hasIncompleteCost) {
                $summary[] = ['label' => 'Líneas con costo histórico incompleto', 'value' => (int) $financialSummary->incomplete_cost_lines];
            }
        }

        $summary[] = ['label' => 'Producto más vendido', 'value' => $topProduct ?: '-'];

        return $this->report('Productos más vendidos', 'reports.top-products', $columns, $products, [
            'filters' => [
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'category_id' => $categoryId,
                'product_search' => $productSearch,
                'seller_id' => $sellerId,
                'sort_by' => $sortBy,
            ],
            'summary' => $summary,
            'categories' => Category::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'sellers' => User::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'sortOptions' => collect([
                ['value' => 'quantity', 'label' => 'Cantidad vendida'],
                ['value' => 'total', 'label' => 'Importe vendido'],
                $canViewProfit ? ['value' => 'profit', 'label' => 'Utilidad'] : null,
            ])->filter()->values(),
            'branch' => $scope->payload(),
        ]);
    }

    public function productsWithoutSales(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->findOrFail($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = ReportDateRange::forReport($request, $business);
        $categoryId = $request->integer('category_id') ?: null;
        $productSearch = trim((string) $request->query('product_search', ''));

        $firstEntryByProduct = DB::table('stock_movements')
            ->selectRaw('product_id, MIN(created_at) as first_entry_at')
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->where('quantity', '>', 0)
            ->groupBy('product_id');

        $products = Product::query()
            ->join('product_branch_stocks', function ($join) use ($businessId, $scope) {
                $join->on('product_branch_stocks.product_id', '=', 'products.id')
                    ->where('product_branch_stocks.business_id', '=', $businessId)
                    ->where('product_branch_stocks.branch_id', '=', $scope->branch->id);
            })
            ->leftJoinSub($firstEntryByProduct, 'first_entries', fn ($join) => $join->on('first_entries.product_id', '=', 'products.id'))
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('products.business_id', $businessId)
            ->where('product_branch_stocks.stock', '>', 0)
            ->whereNotExists(function ($query) use ($businessId, $scope, $range) {
                $query->selectRaw('1')
                    ->from('sale_items')
                    ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                    ->whereColumn('sale_items.product_id', 'products.id')
                    ->where('sale_items.business_id', $businessId)
                    ->where('sales.business_id', $businessId)
                    ->where('sales.branch_id', $scope->branch->id)
                    ->where(fn ($sales) => $sales->where('sales.status', 'completed')->orWhereNull('sales.status'))
                    ->whereBetween('sales.created_at', [$range->start, $range->end]);
            })
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($productSearch !== '', function ($query) use ($productSearch) {
                $query->where(function ($products) use ($productSearch) {
                    $products->where('products.name', 'ilike', "%{$productSearch}%")
                        ->orWhere('products.code', 'ilike', "%{$productSearch}%")
                        ->orWhere('products.barcode', 'ilike', "%{$productSearch}%");
                });
            })
            ->select([
                'products.id',
                'products.name',
                'products.code',
                'products.barcode',
                'categories.name as category_name',
                'product_branch_stocks.stock',
                'first_entries.first_entry_at',
            ])
            ->orderByRaw('first_entries.first_entry_at ASC NULLS LAST')
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->paginate($this->reportPerPage($request))
            ->withQueryString()
            ->through(function ($product) use ($business) {
                $firstEntry = $product->first_entry_at
                    ? Carbon::parse($product->first_entry_at)->timezone(tenantTimezone($business))
                    : null;

                return [
                    'code' => $product->code ?: $product->barcode ?: '-',
                    'product' => $product->name,
                    'category' => $product->category_name ?: '-',
                    'stock' => $this->physicalQuantity($product->stock),
                    'first_entry_at' => $firstEntry?->format('Y-m-d H:i') ?? 'Sin registro',
                    'days_since_first_entry' => $firstEntry?->startOfDay()->diffInDays(now(tenantTimezone($business))->startOfDay()) ?? 'Sin registro',
                ];
            });

        return $this->report('Productos sin ventas', 'reports.products-without-sales', [
            ['key' => 'code', 'label' => 'Código/SKU'],
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'category', 'label' => 'Categoría'],
            ['key' => 'stock', 'label' => 'Stock actual', 'type' => 'quantity'],
            ['key' => 'first_entry_at', 'label' => 'Primera entrada registrada'],
            ['key' => 'days_since_first_entry', 'label' => 'Días transcurridos', 'type' => 'number'],
        ], $products, [
            'filters' => [
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'category_id' => $categoryId,
                'product_search' => $productSearch,
            ],
            'categories' => Category::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'branch' => $scope->payload(),
            'notice' => 'Ordenado por la primera entrada de inventario registrada, de la más antigua a la más reciente. Esta fecha no representa necesariamente la antigüedad exacta de las existencias actuales.',
        ]);
    }

    public function inventoryAdjustments(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->findOrFail($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = $this->inventoryAdjustmentRange($request, $business);
        $validated = $request->validate([
            'product_search' => ['nullable', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'sort_by' => ['nullable', 'in:product,most_adjustments,most_added,most_removed'],
        ]);
        $search = trim($validated['product_search'] ?? '');
        $categoryId = isset($validated['category_id']) ? (int) $validated['category_id'] : null;
        $sort = $validated['sort_by'] ?? 'product';

        $matchingProducts = Product::query()
            ->where('products.business_id', $businessId)
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('products.name', 'ilike', "%{$search}%")
                        ->orWhere('products.code', 'ilike', "%{$search}%")
                        ->orWhere('products.barcode', 'ilike', "%{$search}%");
                });
            });

        $aggregates = $this->inventoryAdjustmentMovements($businessId, $scope, $range)
            ->selectRaw('product_id, COUNT(*) as adjustment_count, SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) as added, SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END) as removed')
            ->groupBy('product_id');

        // One row per adjusted product; an exact branch-scoped physical stock join.
        // Historical adjustment rows remain visible even if a product is now inactive.
        $query = (clone $matchingProducts)
            ->joinSub($aggregates, 'adjustments', fn ($join) => $join->on('adjustments.product_id', '=', 'products.id'))
            ->leftJoin('product_branch_stocks as pbs', function ($join) use ($businessId, $scope) {
                $join->on('pbs.product_id', '=', 'products.id')
                    ->where('pbs.business_id', '=', $businessId)
                    ->where('pbs.branch_id', '=', $scope->branch->id);
            })
            ->select('products.id', 'products.name', 'products.code', 'products.barcode', 'adjustments.adjustment_count', 'adjustments.added', 'adjustments.removed')
            ->selectRaw('COALESCE(pbs.stock, 0) as current_stock');

        if ($sort !== 'product') {
            $query->orderByDesc(match ($sort) {
                'most_adjustments' => 'adjustments.adjustment_count',
                'most_added' => 'adjustments.added',
                'most_removed' => 'adjustments.removed',
            });
        }

        $rows = $query->orderBy('products.name')->orderBy('products.id')
            ->paginate($this->reportPerPage($request))->withQueryString()
            ->through(function ($row) use ($range) {
                $stock = $this->physicalQuantity($row->current_stock);
                $added = $this->physicalQuantity($row->added);
                $removed = $this->physicalQuantity($row->removed);

                return [
                    'id' => $row->id,
                    'code' => $row->code ?: $row->barcode ?: '-',
                    'product' => $row->name,
                    'stock_without_adjustments' => ProductQuantityPolicy::add(ProductQuantityPolicy::subtract($stock, $added), $removed),
                    'added' => $added,
                    'removed' => $removed,
                    'current_stock' => $stock,
                    'adjustment_count' => (int) $row->adjustment_count,
                    'detail_url' => route('reports.inventory-adjustments-detail', [
                        'product_id' => $row->id,
                        'date_from' => $range->dateFrom,
                        'date_to' => $range->dateTo,
                    ]),
                ];
            });

        $emptyMessage = 'No se registraron ajustes de inventario en el período seleccionado.';
        if ($rows->total() === 0 && $search !== '') {
            BranchInventory::restrictProductsToBranch($matchingProducts, $businessId, $scope->branch->id);
            $emptyMessage = $matchingProducts->exists()
                ? 'Existen productos coincidentes con tu búsqueda, pero no tienen ajustes de inventario registrados en el período seleccionado.'
                : 'No se encontraron productos que coincidan con tu búsqueda y los filtros seleccionados.';
        }

        return $this->report('Ajustes de inventario', 'reports.inventory-adjustments', [
            ['key' => 'code', 'label' => 'Código/SKU'],
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'stock_without_adjustments', 'label' => 'Inventario sin ajustes', 'type' => 'quantity'],
            ['key' => 'added', 'label' => 'Suma', 'type' => 'quantity'],
            ['key' => 'removed', 'label' => 'Resta', 'type' => 'quantity'],
            ['key' => 'current_stock', 'label' => 'Inventario actual', 'type' => 'quantity'],
            ['key' => 'adjustment_count', 'label' => 'Ajustes', 'type' => 'number'],
            ['key' => 'detail_url', 'label' => 'Acción', 'type' => 'link', 'link_label' => 'Ver detalle'],
        ], $rows, [
            'filters' => [
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'product_search' => $search,
                'category_id' => $categoryId,
                'sort_by' => $sort,
            ],
            'categories' => $this->reportCategories($businessId),
            'sortOptions' => [
                ['value' => 'product', 'label' => 'Producto (A-Z)'],
                ['value' => 'most_adjustments', 'label' => 'Mayor número de ajustes'],
                ['value' => 'most_added', 'label' => 'Mayor cantidad sumada'],
                ['value' => 'most_removed', 'label' => 'Mayor cantidad restada'],
            ],
            'branch' => $scope->payload(),
            'notice' => 'Inventario sin ajustes = inventario físico actual - suma + resta del período. No representa el inventario histórico al inicio del período. Se excluyen ventas, compras, traslados y sus anulaciones.',
            'emptyMessage' => $emptyMessage,
        ]);
    }

    public function inventoryAdjustmentsDetail(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->findOrFail($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = $this->inventoryAdjustmentRange($request, $business);
        $validated = $request->validate(['product_id' => ['required', 'integer', 'min:1']]);
        $productId = (int) $validated['product_id'];

        // Do not expose another tenant or a product without a movement in this branch.
        $product = Product::query()
            ->where('business_id', $businessId)
            ->whereExists(function ($query) use ($businessId, $scope) {
                $query->selectRaw('1')->from('stock_movements')
                    ->whereColumn('stock_movements.product_id', 'products.id')
                    ->where('stock_movements.business_id', $businessId)
                    ->where('stock_movements.branch_id', $scope->branch->id)
                    ->whereIn('stock_movements.type', self::INVENTORY_ADJUSTMENT_TYPES)
                    ->where('stock_movements.quantity', '!=', 0);
            })
            ->findOrFail($productId);

        $movements = $this->inventoryAdjustmentMovements($businessId, $scope, $range)->where('product_id', $productId);
        $totals = (clone $movements)->selectRaw('COUNT(*) as adjustment_count, COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0) as added, COALESCE(SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END), 0) as removed')->first();
        $timezone = tenantTimezone($business);
        $rows = $movements->with(['createdBy:id,name', 'user:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($this->reportPerPage($request))->withQueryString()
            ->through(function (StockMovement $movement) use ($timezone) {
                $quantity = $this->physicalQuantity($movement->quantity);
                $positive = ProductQuantityPolicy::compare($quantity, '0') > 0;

                return [
                    'id' => $movement->id,
                    'date' => $movement->created_at?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
                    'type' => stockMovementNote($movement->type),
                    'added' => $positive ? $quantity : '0',
                    'removed' => $positive ? '0' : ltrim($quantity, '-'),
                    'previous_stock' => $movement->previous_stock === null ? null : $this->physicalQuantity($movement->previous_stock),
                    'new_stock' => $movement->new_stock === null ? null : $this->physicalQuantity($movement->new_stock),
                    'user' => $movement->createdBy?->name ?? $movement->user?->name ?? '-',
                    'note' => $movement->note ?: '-',
                ];
            });

        return $this->report('Detalle de ajustes de inventario', 'reports.inventory-adjustments-detail', [
            ['key' => 'date', 'label' => 'Fecha y hora'],
            ['key' => 'type', 'label' => 'Tipo'],
            ['key' => 'previous_stock', 'label' => 'Inventario anterior', 'type' => 'quantity'],
            ['key' => 'added', 'label' => 'Suma', 'type' => 'quantity'],
            ['key' => 'removed', 'label' => 'Resta', 'type' => 'quantity'],
            ['key' => 'new_stock', 'label' => 'Inventario posterior', 'type' => 'quantity'],
            ['key' => 'user', 'label' => 'Usuario'],
            ['key' => 'note', 'label' => 'Observación'],
        ], $rows, [
            'summary' => [
                ['label' => 'Suma', 'value' => $this->physicalQuantity($totals->added)],
                ['label' => 'Resta', 'value' => $this->physicalQuantity($totals->removed)],
                ['label' => 'Ajustes', 'value' => (int) $totals->adjustment_count],
            ],
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo],
            'fixedFilters' => ['product_id' => $productId],
            'productContext' => ['id' => $product->id, 'name' => $product->name, 'code' => $product->code ?: $product->barcode],
            'branch' => $scope->payload(),
            'backUrl' => route('reports.inventory-adjustments', ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo]),
            'emptyMessage' => 'Este producto no tiene ajustes de inventario registrados en el período seleccionado.',
        ]);
    }

    private function inventoryAdjustmentMovements(int $businessId, BranchReportScope $scope, ReportDateRange $range): \Illuminate\Database\Eloquent\Builder
    {
        return StockMovement::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->whereIn('type', self::INVENTORY_ADJUSTMENT_TYPES)
            ->where('quantity', '!=', 0)
            ->whereBetween('created_at', [$range->start, $range->end]);
    }

    private function inventoryAdjustmentRange(Request $request, Business $business): ReportDateRange
    {
        $today = now(tenantTimezone($business));
        $from = $today->copy()->subMonthNoOverflow()->toDateString();
        $to = $today->toDateString();

        return ReportDateRange::forReport($request, $business, $from, $to);
    }

    public function inventory(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $searchName = trim((string) $request->query('product_name', ''));
        $searchCode = trim((string) $request->query('product_code', ''));
        $categoryId = $request->integer('category_id') ?: null;

        $products = Product::query()
            ->where('business_id', $businessId)
            ->with('category:id,name')
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->when($searchName !== '', fn ($query) => $query->where('name', 'ilike', "%{$searchName}%"))
            ->when($searchCode !== '', function ($query) use ($searchCode) {
                $query->where(function ($query) use ($searchCode) {
                    $query->where('code', 'ilike', "%{$searchCode}%")
                        ->orWhere('barcode', 'ilike', "%{$searchCode}%");
                });
            })
            ->orderBy('name')
            ->paginate($this->reportPerPage($request))
            ->withQueryString();

        $productIds = $products->getCollection()->pluck('id')->all();
        $stockBreakdown = StockAvailability::getBreakdownForProducts($businessId, $scope->branch->id, $productIds);
        $lastInByProduct = DB::table('stock_movements')
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->whereIn('product_id', $productIds)
            ->where('quantity', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, MAX(created_at) as last_in_at')
            ->pluck('last_in_at', 'product_id');

        $products->getCollection()->transform(function (Product $product) use ($stockBreakdown, $lastInByProduct) {
            $breakdown = $stockBreakdown->get((int) $product->id, []);
            $lastIn = $lastInByProduct[$product->id] ?? null;

            return [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code ?: $product->barcode,
                'category' => $product->category?->name ?: '-',
                'physical_stock' => $this->physicalQuantity($breakdown['physical_stock'] ?? 0),
                'stock' => $this->physicalQuantity($breakdown['physical_stock'] ?? 0),
                'reserved_pre_sales' => $this->physicalQuantity($breakdown['reserved_pre_sales'] ?? 0),
                'reserved_credit_reservations' => $this->physicalQuantity($breakdown['reserved_credit_reservations'] ?? 0),
                'reserved_other' => $this->physicalQuantity($breakdown['reserved_other'] ?? 0),
                'reserved_total' => $this->physicalQuantity($breakdown['reserved_total'] ?? 0),
                'reserved' => $this->physicalQuantity($breakdown['reserved_total'] ?? 0),
                'available' => $this->physicalQuantity($breakdown['available_stock'] ?? 0),
                'last_in_at' => $lastIn ? Carbon::parse($lastIn)->timezone(tenantTimezone())->format('Y-m-d H:i') : '-',
                'cardex_url' => route('products.stock-history', $product->id),
                'reservations_url' => route('inventory.products.reservations', $product->id),
            ];
        });

        return $this->report('Inventario', 'reports.inventory', [
            ['key' => 'name', 'label' => 'Nombre del producto'],
            ['key' => 'code', 'label' => 'Código/SKU'],
            ['key' => 'category', 'label' => 'Categoría'],
            ['key' => 'physical_stock', 'label' => 'Stock físico', 'type' => 'quantity'],
            ['key' => 'reserved_pre_sales', 'label' => 'Reservado preventas', 'type' => 'quantity'],
            ['key' => 'reserved_credit_reservations', 'label' => 'Reservado crédito', 'type' => 'quantity'],
            ['key' => 'reserved_total', 'label' => 'Reservado total', 'type' => 'reservations'],
            ['key' => 'available', 'label' => 'Disponible', 'type' => 'quantity'],
            ['key' => 'last_in_at', 'label' => 'Fecha último ingreso'],
            ['key' => 'cardex_url', 'label' => 'Acción', 'type' => 'link', 'link_label' => 'Ver cardex'],
        ], $products, [
            'filters' => ['product_name' => $searchName, 'product_code' => $searchCode, 'category_id' => $categoryId],
            'categories' => Category::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'branch' => $scope->payload(),
        ]);
    }

    public function daily(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $zone = tenantTimezone($business);
        $today = now($zone)->toDateString();
        if ($request->has('date') && ! $request->hasAny(['date_from', 'date_to'])) {
            $today = ReportDateRange::daily($request, $business)->dateFrom;
        }
        $range = ReportDateRange::forReport($request, $business, $today, $today);
        $methods = collect(PaymentConfirmationService::methods($business->country, 'sale'))->pluck('label', 'id')
            ->merge(['cash' => 'Efectivo', 'card' => 'Tarjeta', 'transfer' => 'Transferencia',
                'deposit' => 'Depósito', 'check' => 'Cheque', 'credit' => 'Crédito', 'other' => 'Otro']);
        $paymentMethod = $request->validate(['payment_method' => ['nullable', 'string', 'max:32']]);
        $method = PaymentConfirmationService::canonicalMethod($paymentMethod['payment_method'] ?? 'all');
        if ($method !== 'all' && ! $methods->has($method)) {
            throw ValidationException::withMessages(['payment_method' => 'Selecciona un medio de pago válido.']);
        }

        $report = new DailyActivityReport($scope, $range);
        $facts = $report->rows($method);
        $groups = (clone $facts)->groupBy('kind')->selectRaw('kind, sum(amount) as net,
            sum(amount) filter (where amount > 0) as inflow, -sum(amount) filter (where amount < 0) as outflow,
            sum(amount) filter (where condition = ?) as credit_sales', ['Crédito'])
            ->get()->keyBy('kind');
        $cashVisible = in_array($method, ['all', 'cash'], true);
        [$initial, $final] = $cashVisible ? $report->cashBalances() : [null, null];
        $cash = $groups->get('cash');
        $labels = [
            'sale' => 'Venta vigente', 'cash' => 'Movimiento de caja', 'credit_payment' => 'Abono de cliente',
            'custody' => 'Custodia de reparto', 'route_collection' => 'Cobro de ruta',
            'refund' => 'Devolución registrada', 'historical' => 'Corrección de cierre histórica',
            'ledger_adjustment' => 'Ajuste de libro de caja',
        ];
        $rows = $facts->orderByDesc('happened_at')->orderBy('kind')->orderBy('origin')->orderByDesc('source_id')
            ->paginate($this->administrativeReportPerPage($request), page: $request->attributes->get('administrative_report_export') ? 1 : null)
            ->withQueryString()->through(fn ($row) => [
                'date' => \Illuminate\Support\Carbon::parse($row->happened_at, 'UTC')->timezone($zone)->format('Y-m-d H:i'),
                'kind' => $labels[$row->kind], 'origin' => $row->origin,
                'number' => $row->document, 'description' => $row->description,
                'payment_method' => $row->kind === 'sale'
                    ? (collect(json_decode($row->method ?? '{}', true))->map(
                        fn ($amount, $key) => $methods->get($key, $key).': '.$amount
                    )->implode(' · ') ?: 'Sin desglose registrado')
                    : ($row->method === null ? null : $methods->get($row->method, $row->method)),
                'condition' => $row->condition,
                'total' => $row->amount === null ? null : (float) $row->amount, 'currency' => $business->currency,
            ]);
        $currency = $business->currency;

        return $this->report('Diario', 'reports.daily', [
            ['key' => 'date', 'label' => 'Fecha local'], ['key' => 'kind', 'label' => 'Actividad'],
            ['key' => 'origin', 'label' => 'Origen'], ['key' => 'number', 'label' => 'Documento o referencia'],
            ['key' => 'description', 'label' => 'Detalle'], ['key' => 'condition', 'label' => 'Condición vigente'],
            ['key' => 'payment_method', 'label' => 'Método o desglose'],
            ['key' => 'total', 'label' => 'Importe', 'type' => 'number', 'decimals' => 2, 'missing' => 'No determinado'],
            ['key' => 'currency', 'label' => 'Moneda'],
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo,
                'branch_id' => $scope->branch->id, 'payment_method' => $method],
            'reportFields' => [
                'branch_id' => ['label' => 'Sucursal', 'options' => $branches],
                'payment_method' => ['label' => 'Forma de pago', 'options' => ['all' => 'Todas'] + $methods->all()],
            ],
            'summary' => [
                ['label' => "Ventas vigentes · $currency", 'value' => (float) ($groups->get('sale')->net ?? 0)],
                ['label' => "Ingresos efectivos de caja · $currency", 'value' => (float) ($cash->inflow ?? 0), 'hidden' => ! $cashVisible],
                ['label' => "Egresos efectivos de caja · $currency", 'value' => (float) ($cash->outflow ?? 0), 'hidden' => ! $cashVisible],
                ['label' => "Flujo neto de caja · $currency", 'value' => (float) ($cash->net ?? 0), 'hidden' => ! $cashVisible],
                ['label' => "Saldo inicial respaldado · $currency", 'value' => $initial, 'missing' => 'No determinado', 'hidden' => ! $cashVisible],
                ['label' => "Saldo final respaldado · $currency", 'value' => $final, 'missing' => 'No determinado', 'hidden' => ! $cashVisible],
                ['label' => "Ventas a crédito · $currency", 'value' => (float) ($groups->get('sale')->credit_sales ?? 0)],
                ...collect(['credit_payment', 'custody', 'route_collection', 'refund', 'historical', 'ledger_adjustment'])->filter(fn ($kind) => $groups->has($kind))
                    ->map(fn ($kind) => ['label' => $labels[$kind]." · $currency", 'value' => (float) $groups->get($kind)->net])->values(),
            ],
            'branch' => $scope->payload(),
            'notice' => 'Ventas, abonos y custodia describen actividades distintas. El flujo efectivo procede del libro de caja y excluye aperturas y ajustes de cierre. Los saldos son del libro cuando una sesión respalda el corte. Con un método seleccionado, el importe de venta corresponde a sus componentes registrados.',
        ]);
    }

    public function profit(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $range = ReportDateRange::forReport($request, $business);
        $filters = $request->validate([
            'group_by' => ['nullable', 'in:detail,day,month'],
            'coverage' => ['nullable', 'in:incomplete'],
        ]);
        $group = $filters['group_by'] ?? 'detail';
        $zone = tenantTimezone($business);
        $currency = $business->currency;
        $report = new SalesProfitReport($scope, $range, $currency);
        $facts = $report->facts();
        $overview = $report->overview($report->totals($facts), $report->expenses());
        $incompleteOnly = $group === 'detail' && ($filters['coverage'] ?? null) === 'incomplete';
        $overview['incompleteOnly'] = $incompleteOnly;
        $currency = $overview['currency'] ?? 'Monedas distintas';
        $percent = static fn ($value, $base) => $value !== null && (float) $base > 0 ? round((float) $value / (float) $base * 100, 2) : null;
        $page = $request->attributes->get('administrative_report_export') ? 1 : null;
        if ($group === 'detail') {
            if ($incompleteOnly) {
                $facts->where('verified', false);
            }
            $rows = $facts->orderByDesc('recognized_at')->orderByDesc('id')
                ->paginate($this->administrativeReportPerPage($request), page: $page)->withQueryString()
                ->through(fn ($row) => [
                    'number' => (string) ($row->business_number ?: $row->id),
                    'date' => \Illuminate\Support\Carbon::parse($row->recognized_at, 'UTC')->timezone($zone)->format('Y-m-d H:i'),
                    'customer' => $row->customer_name ?: 'Consumidor Final', 'total' => (float) $row->total,
                    'cost' => $row->verified ? (float) $row->historical_cost : null,
                    'profit' => $row->verified ? (float) bcsub($row->total, $row->historical_cost, 2) : null,
                    'margin' => $row->verified ? $percent(bcsub($row->total, $row->historical_cost, 2), $row->total) : null,
                    'basis' => $report->basis($row),
                    'currency' => $row->currency,
                ]);
            $columns = ['number' => 'No. venta', 'date' => 'Fecha local reconocida', 'customer' => 'Cliente',
                'total' => 'Venta', 'cost' => 'Costo histórico', 'profit' => 'Utilidad bruta',
                'margin' => 'Margen bruto %', 'basis' => 'Base comercial', 'currency' => 'Moneda fiscal o del negocio'];
        } else {
            $rows = $report->grouped($facts, $group, $zone)->paginate($this->administrativeReportPerPage($request), page: $page)
                ->withQueryString()->through(function ($row) use ($percent, $business) {
                    $comparable = (int) $row->currency_count === 1 && $row->currency === $business->currency;
                    $difference = ! $comparable || $row->supported_cost === null ? null : bcsub($row->supported_revenue, $row->supported_cost, 2);

                    return [
                        'date' => $row->period, 'total' => $comparable ? (float) $row->revenue : null, 'count' => (int) $row->sale_count,
                        'cost' => $difference === null ? null : (float) $row->supported_cost,
                        'profit' => $difference === null ? null : (float) $difference,
                        'margin' => $percent($difference, $row->supported_revenue), 'unsupported' => $comparable ? (float) $row->unsupported_revenue : null,
                        'currency' => (int) $row->currency_count === 1 ? $row->currency : 'Monedas distintas',
                    ];
                });
            $columns = ['date' => 'Inicio del período', 'count' => 'Ventas', 'total' => 'Ventas totales',
                'cost' => 'Costo histórico evaluable', 'profit' => 'Utilidad bruta calculada',
                'margin' => 'Margen bruto %', 'unsupported' => 'Ventas sin información suficiente', 'currency' => 'Moneda'];
        }

        return $this->report('Utilidades', 'reports.profit', collect($columns)->map(fn ($label, $key) =>
            ['key' => $key, 'label' => $label] + (in_array($key, ['total', 'cost', 'profit', 'margin', 'unsupported'], true)
                ? ['type' => 'number', 'decimals' => 2, 'missing' => 'No determinado'] : []))->values()->all(), $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo,
                'branch_id' => $scope->branch->id, 'group_by' => $group, ...($incompleteOnly ? ['coverage' => 'incomplete'] : [])],
            'profitOverview' => $overview,
            'reportFields' => [
                'branch_id' => ['label' => 'Sucursal', 'options' => $branches],
                'group_by' => ['label' => 'Agrupar por', 'options' => ['detail' => 'Venta', 'day' => 'Día', 'month' => 'Mes']],
            ],
            'summary' => [
                ['label' => "Ventas totales registradas · $currency", 'value' => $overview['revenue'], 'missing' => 'No determinado'],
                ['label' => "Costo de mercadería vendida (histórico evaluable) · $currency", 'value' => $overview['cost'], 'missing' => 'No determinado'],
                ['label' => "Utilidad bruta calculada sobre ventas evaluables · $currency", 'value' => $overview['profit'], 'missing' => 'No determinada'],
                ['label' => 'Margen bruto sobre ventas evaluables %', 'value' => $overview['margin'], 'missing' => 'No determinado'],
                ['label' => 'Ventas evaluables', 'value' => $overview['verified'].' / '.$overview['sales']],
                ['label' => 'Líneas con costo histórico', 'value' => $overview['costedLines'].' / '.$overview['lines']],
                ['label' => "Ventas sin información suficiente · $currency", 'value' => $overview['unsupported'], 'missing' => 'No determinado'],
                ['label' => "Devoluciones sin desglose comercial · $currency", 'value' => $overview['refunds'], 'missing' => 'No determinado'],
                ['label' => 'Gastos operativos registrados · '.$overview['expenseCurrency'], 'value' => $overview['expenses']],
                ['label' => "Resultado después de gastos · $currency", 'value' => $overview['result'] ?? 'No determinado'],
                ['label' => 'Utilidad bruta y margen sobre base fiscal neta', 'value' => 'No determinados'],
                ['label' => 'Cobertura por importe %', 'value' => $overview['amountCoverage'], 'missing' => 'No determinada'],
                ['label' => 'Cobertura por cantidad de ventas %', 'value' => $overview['salesCoverage'], 'missing' => 'No determinada'],
                ...($overview['partialResult'] !== null ? [['label' => "Resultado parcial después de gastos · $currency", 'value' => $overview['partialResult']]] : []),
                ...($incompleteOnly ? [['label' => 'Alcance', 'value' => 'Detalle de ventas sin información suficiente. Resumen de todo el período.']] : []),
                ['label' => 'Base comercial', 'value' => 'Ventas descontadas con costo histórico. Se restan los gastos activos del período. La base fiscal neta requiere conciliación.'],
                ...($overview['showCurrency'] ? [['label' => 'Moneda', 'value' => 'La moneda fiscal distinta de la del negocio no acredita la moneda de los importes comerciales. Se conserva el importe registrado sin conversión.']] : []),
            ],
            'branch' => $scope->payload(),
            'notice' => 'Se incluyen ventas vigentes después de descuentos, con la fecha original en sustituciones de ruta. Para calcular la utilidad, cada línea debe tener costo histórico positivo y el detalle debe conciliar con la venta. Las devoluciones sin desglose excluyen la venta del cálculo. Los gastos corresponden a egresos operativos activos del período.',
        ]);
    }

    public function expenses(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        $range = ReportDateRange::forReport($request, $business);
        $filters = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'session_id' => ['nullable', 'integer'],
            'operator_id' => ['nullable', 'integer'],
            'operator' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,cancelled'],
        ]);
        $activeScope = BranchReportScope::current($business->id);
        $branches = BranchInventory::branchesEnabled($business->id)
            ? app(BranchAccessService::class)->authorizedBranches($request->user(), $business->id)
            : collect([$activeScope->branch]);
        $branchId = (int) ($filters['branch_id'] ?? $activeScope->branch->id);
        $branch = $branches->firstWhere('id', $branchId);
        abort_unless($branch, 403);
        $scope = new BranchReportScope($business->id, $branch);
        $statuses = ['active' => 'Activo', 'cancelled' => 'Anulado'];
        $zone = tenantTimezone($business);
        $currency = $business->currency;
        $categories = CashExpenseCategory::query()->where('business_id', $business->id)->orderBy('name')->get(['id', 'name']);
        $expenses = CashExpense::query()->where('cash_expenses.business_id', $business->id)
            ->where('cash_expenses.created_at', '>=', $range->start)
            ->where('cash_expenses.created_at', '<', $range->end->copy()->addSecond()->startOfSecond())
            ->leftJoin('cash_expense_categories as category', fn ($join) => $join
                ->on('category.id', '=', 'cash_expenses.cash_expense_category_id')
                ->on('category.business_id', '=', 'cash_expenses.business_id'))
            ->leftJoin('users as operator', fn ($join) => $join
                ->on('operator.id', '=', 'cash_expenses.created_by')
                ->on('operator.business_id', '=', 'cash_expenses.business_id'));
        $scope->apply($expenses, 'cash_expenses.branch_id');
        foreach (['category_id' => 'cash_expense_category_id', 'session_id' => 'cash_register_session_id',
            'operator_id' => 'created_by', 'status' => 'status'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $expenses->where('cash_expenses.'.$column, $filters[$filter]);
            }
        }
        if (filled($filters['operator'] ?? null)) {
            $expenses->where('operator.name', 'ilike', '%'.$filters['operator'].'%');
        }

        $categoryLabel = "coalesce(nullif(cash_expenses.category, ''), category.name, 'Sin categoría')";
        $groups = (clone $expenses)->toBase()->groupByRaw($categoryLabel)->orderBy('label')
            ->selectRaw("$categoryLabel as label, coalesce(sum(cash_expenses.amount) filter (where cash_expenses.status = ?), 0) as active_amount,
                coalesce(sum(cash_expenses.amount) filter (where cash_expenses.status = ?), 0) as cancelled_amount",
                [CashExpense::STATUS_ACTIVE, CashExpense::STATUS_CANCELLED])->get();
        $activeTotal = $groups->reduce(fn (string $sum, $row) => bcadd($sum, $row->active_amount, 2), '0.00');
        $cancelledOnly = ($filters['status'] ?? null) === CashExpense::STATUS_CANCELLED;
        $groupAmount = $cancelledOnly ? 'cancelled_amount' : 'active_amount';
        $summary = [
            ['label' => 'Gastos activos · '.$currency, 'value' => $activeTotal.' '.$currency],
            ...$groups->map(fn ($row) => [
                'label' => $row->label.($cancelledOnly ? ' (anulados)' : '').' · '.$currency,
                'value' => bcadd($row->{$groupAmount}, '0', 2).' '.$currency,
            ]),
        ];
        if ($cancelledOnly) {
            $summary[] = ['label' => 'Gastos anulados · '.$currency, 'value' => $groups->reduce(
                fn (string $sum, $row) => bcadd($sum, $row->cancelled_amount, 2), '0.00'
            ).' '.$currency];
        }

        $rows = $expenses->select('cash_expenses.*', 'operator.name as operator_name')
            ->selectRaw("$categoryLabel as category_label")
            ->latest('cash_expenses.created_at')->orderByDesc('cash_expenses.id')
            ->paginate($this->administrativeReportPerPage($request), page: $request->attributes->get('administrative_report_export') ? 1 : null)->withQueryString()
            ->through(fn (CashExpense $expense) => [
                'date' => $expense->created_at->copy()->timezone($zone)->format('Y-m-d H:i'),
                'description' => $expense->description, 'category' => $expense->category_label,
                'amount' => $expense->amount, 'currency' => $currency,
                'operator' => $expense->operator_name, 'branch' => $branch->name,
                'session' => $expense->cash_register_session_id,
                'status' => $statuses[$expense->status] ?? $expense->status,
            ]);

        return $this->report('Gastos', 'reports.expenses', [
            ['key' => 'date', 'label' => 'Registro local'], ['key' => 'description', 'label' => 'Concepto'],
            ['key' => 'category', 'label' => 'Categoría'], ['key' => 'amount', 'label' => 'Importe', 'type' => 'number', 'decimals' => 2],
            ['key' => 'currency', 'label' => 'Moneda'], ['key' => 'operator', 'label' => 'Operador'],
            ['key' => 'branch', 'label' => 'Sucursal'], ['key' => 'session', 'label' => 'Sesión de caja'],
            ['key' => 'status', 'label' => 'Estado'],
        ], $rows, [
            'branch' => $scope->payload(),
            'filters' => array_replace(['category_id' => null, 'session_id' => null, 'operator' => null,
                'operator_id' => null, 'status' => null], $filters, [
                'branch_id' => $branchId, 'date_from' => $range->dateFrom, 'date_to' => $range->dateTo,
            ]),
            'reportFields' => [
                'branch_id' => ['label' => 'Sucursal', 'options' => $branches->pluck('name', 'id')],
                'category_id' => ['label' => 'Categoría', 'options' => $categories->pluck('name', 'id')],
                'session_id' => ['label' => 'Número de sesión', 'type' => 'number'],
                'operator' => ['label' => 'Operador'],
                'operator_id' => ['label' => 'Número de operador', 'type' => 'number'],
                'status' => ['label' => 'Estado', 'options' => $statuses],
            ],
            'summary' => $summary,
            'notice' => 'Importes de gastos registrados en la moneda de la empresa. Las salidas y compensaciones de caja se consultan en sus movimientos.',
        ]);
    }

    public function confirmations(Request $request): Response
    {
        $business = Business::query()->with('tenantSetting')->findOrFail(currentBusinessId());
        abort_unless(app(PaymentConfirmationService::class)->reportAvailable(
            $request->user(), $business->id, $business->country, $business->tenantSetting, enabled_modules($business->id),
        ), 403, 'Las confirmaciones administrativas no están habilitadas.');
        $range = ReportDateRange::forReport($request, $business);
        [$records, $filters, $branches, $summary] = app(PaymentConfirmationReport::class)->query($request, $range);
        $zone = tenantTimezone($business);
        $party = fn ($query) => $query->where('business_id', $business->id)->select('id', 'name');
        $methods = collect(PaymentConfirmationService::TYPES)->flatMap(
            fn ($type) => PaymentConfirmationService::methods($business->country, $type)
        )->pluck('label', 'id');
        $branchNames = $branches->pluck('name', 'id');
        $rows = $records->select('payment_confirmations.*', 'confirmation_events.latest_event_at', 'confirmation_events.latest_event_on')
            ->with(['customer' => $party, 'supplier' => $party, 'registrar' => $party, 'confirmer' => $party,
                'customerPayment' => fn ($query) => $query->where('business_id', $business->id)
                    ->where('deferred_application', true)->where('payment_method', 'check')
                    ->select('id', 'branch_id', 'payment_method', 'deferred_application', 'status', 'applied_at')])
            ->orderByRaw('coalesce(registered_at, registered_on::timestamp at time zone ?) desc nulls last', [$zone])
            ->orderByDesc('payment_confirmations.id')
            ->paginate($this->administrativeReportPerPage($request), page: $request->attributes->get('administrative_report_export') ? 1 : null)->withQueryString()
            ->through(function (PaymentConfirmation $record) use ($zone, $branchNames, $methods) {
                $payment = $record->operation_type === 'customer_payment' && $record->payment_method === 'check'
                    ? $record->customerPayment : null;
                $financial = $payment && (int) $payment->branch_id === (int) $record->branch_id
                    && $payment->payment_method === 'check' && $payment->deferred_application;
                $lastEvent = $record->latest_event_at
                    ? \Illuminate\Support\Carbon::parse($record->latest_event_at)->timezone($zone)->format('Y-m-d H:i') : null;

                return [
                    'type' => PaymentConfirmationReport::TYPES[$record->operation_type] ?? $record->operation_type,
                    'document' => $record->document_number, 'counterparty' => $record->customer?->name ?? $record->supplier?->name,
                    'reference' => $record->reference, 'amount' => $record->amount, 'currency' => $record->currency,
                    'method' => $methods->get($record->payment_method, $record->payment_method),
                    'branch' => $branchNames->get($record->branch_id),
                    'status' => PaymentConfirmationReport::STATUSES[$record->status] ?? $record->status,
                    'registered' => $record->registered_at?->timezone($zone)->format('Y-m-d H:i') ?? $record->registered_on,
                    'confirmed' => $record->confirmed_at?->timezone($zone)->format('Y-m-d H:i') ?? $record->confirmed_on,
                    'period_event' => max($lastEvent, $record->latest_event_on),
                    'registrar' => $record->registrar?->name, 'confirmer' => $record->confirmer?->name,
                    'financial_status' => $financial ? match ($payment->status) {
                        'pending_application' => 'Pendiente de aplicación',
                        'completed' => $payment->applied_at ? 'Aplicado' : null,
                        'cancelled' => 'Anulado',
                        default => null,
                    } : null,
                    'applied' => $financial ? $payment->applied_at?->timezone($zone)->format('Y-m-d H:i') : null,
                ];
            });
        $columns = [
            'type' => 'Tipo', 'document' => 'Documento', 'counterparty' => 'Contraparte', 'reference' => 'Referencia',
            'amount' => 'Importe', 'currency' => 'Moneda', 'method' => 'Método', 'branch' => 'Sucursal',
            'status' => 'Estado administrativo actual', 'registered' => 'Registro local', 'confirmed' => 'Confirmación registrada',
            'period_event' => 'Último evento en el período', 'registrar' => 'Registró', 'confirmer' => 'Confirmó',
            'financial_status' => 'Estado financiero actual', 'applied' => 'Aplicación local',
        ];
        $fields = [
            'date_basis' => ['label' => 'Filtrar fecha de', 'options' => ['registered' => 'Registro', 'confirmed' => 'Confirmación']],
            'branch_id' => ['label' => 'Sucursal', 'options' => $branchNames],
            'status' => ['label' => 'Estado actual', 'options' => PaymentConfirmationReport::STATUSES],
            'operation_type' => ['label' => 'Tipo', 'options' => PaymentConfirmationReport::TYPES],
            'payment_method' => ['label' => 'Método', 'options' => $methods],
            'document_number' => ['label' => 'Número de documento'], 'reference' => ['label' => 'Referencia'],
            'customer_name' => ['label' => 'Cliente'], 'supplier_name' => ['label' => 'Proveedor'],
            'registered_name' => ['label' => 'Registrado por'], 'confirmed_name' => ['label' => 'Confirmado por'],
            'customer_id' => ['label' => 'Número de cliente', 'type' => 'number'],
            'supplier_id' => ['label' => 'Número de proveedor', 'type' => 'number'],
            'registered_by' => ['label' => 'ID de quien registró', 'type' => 'number'],
            'confirmed_by' => ['label' => 'ID de quien confirmó', 'type' => 'number'],
        ];

        return $this->report('Confirmaciones', 'reports.confirmations', collect($columns)
            ->map(fn ($label, $key) => $key === 'amount'
                ? ['key' => $key, 'label' => $label, 'type' => 'number', 'decimals' => 5]
                : ['key' => $key, 'label' => $label])->values()->all(), $rows, [
            'filters' => array_replace(array_fill_keys(array_keys($fields), null), $filters, [
                'date_from' => $range->dateFrom, 'date_to' => $range->dateTo,
            ]),
            'reportFields' => $fields,
            'exportBranchName' => $branchNames->get($filters['branch_id'] ?? '', 'Sucursales autorizadas'),
            'summary' => $summary,
            'notice' => 'Los estados corresponden al momento de la consulta. Los importes resumen registros administrativos, incluidos cheques pendientes. Las reconfirmaciones solo incrementan el conteo de eventos.',
        ]);
    }

    public function warehouseMoney(Request $request): Response
    {
        $businessId = currentBusinessId();
        $scope = BranchReportScope::current($businessId);
        $search = trim((string) $request->query('search', ''));
        $categoryId = $request->integer('category_id') ?: null;

        $products = Product::query()
            ->where('business_id', $businessId)
            ->with('category:id,name')
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'ilike', "%{$search}%")->orWhere('code', 'ilike', "%{$search}%")->orWhere('barcode', 'ilike', "%{$search}%")))
            ->orderBy('name')
            ->paginate($this->reportPerPage($request))
            ->withQueryString();

        $defaultPriceType = PriceLists::getDefaultPriceType($businessId);
        $products->getCollection()->transform(function (Product $product) use ($scope, $businessId, $defaultPriceType) {
            $stock = $this->physicalQuantity(DB::table('product_branch_stocks')->where('business_id', $businessId)->where('branch_id', $scope->branch->id)->where('product_id', $product->id)->value('stock'));
            $reserved = $this->physicalQuantity(StockAvailability::reservedStock($product, null, $scope->branch->id));
            $salePrice = $defaultPriceType
                ? PriceLists::getProductPrice($product->id, $defaultPriceType->id, $businessId, $scope->branch->id)
                : null;
            $salePrice ??= (float) $product->sale_price;
            $cost = (float) $product->cost_price;

            return [
                'product' => $product->name,
                'stock' => $stock,
                'reserved' => $reserved,
                'available' => ProductQuantityPolicy::subtract($stock, $reserved),
                'cost_price' => $cost,
                'sale_price' => (float) $salePrice,
                'total_cost' => $this->moneyForQuantity($cost, $stock),
                'total_sale' => $this->moneyForQuantity($salePrice, $stock),
                'possible_profit' => round($this->moneyForQuantity($salePrice, $stock) - $this->moneyForQuantity($cost, $stock), 2),
            ];
        });

        $summaryQuery = Product::query()
            ->where('products.business_id', $businessId)
            ->when($categoryId, fn ($query) => $query->where('products.category_id', $categoryId))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('products.name', 'ilike', "%{$search}%")->orWhere('products.code', 'ilike', "%{$search}%")->orWhere('products.barcode', 'ilike', "%{$search}%")))
            ->leftJoin('product_branch_stocks as pbs', function ($join) use ($businessId, $scope) {
                $join->on('pbs.product_id', '=', 'products.id')
                    ->where('pbs.business_id', '=', $businessId)
                    ->where('pbs.branch_id', '=', $scope->branch->id);
            });

        if ($defaultPriceType) {
            $summaryQuery->leftJoin('product_prices as pp', function ($join) use ($businessId, $defaultPriceType) {
                $join->on('pp.product_id', '=', 'products.id')
                    ->where('pp.business_id', '=', $businessId)
                    ->where('pp.price_type_id', '=', $defaultPriceType->id)
                    ->where('pp.is_active', '=', true);
            });
        }

        $priceExpression = $defaultPriceType ? 'COALESCE(pp.price, products.sale_price)' : 'products.sale_price';

        if ($defaultPriceType && BranchInventory::pricingScope($businessId) === 'branch') {
            $summaryQuery->leftJoin('branch_product_prices as bpp', function ($join) use ($businessId, $defaultPriceType, $scope) {
                $join->on('bpp.product_id', '=', 'products.id')
                    ->where('bpp.business_id', '=', $businessId)
                    ->where('bpp.branch_id', '=', $scope->branch->id)
                    ->where('bpp.price_type_id', '=', $defaultPriceType->id)
                    ->where('bpp.is_active', '=', true);
            });
            $priceExpression = 'COALESCE(bpp.price, pp.price, products.sale_price)';
        }

        $totals = $summaryQuery
            ->selectRaw('COALESCE(SUM(COALESCE(pbs.stock, 0) * products.cost_price), 0) as total_cost')
            ->selectRaw("COALESCE(SUM(COALESCE(pbs.stock, 0) * {$priceExpression}), 0) as total_sale")
            ->first();
        $totalCost = (float) ($totals?->total_cost ?? 0);
        $totalSale = (float) ($totals?->total_sale ?? 0);

        return $this->report('Dinero en bodega', 'reports.warehouse-money', [
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'stock', 'label' => 'Existencia', 'type' => 'quantity'],
            ['key' => 'reserved', 'label' => 'Reservado', 'type' => 'quantity'],
            ['key' => 'available', 'label' => 'Disponible', 'type' => 'quantity'],
            ['key' => 'cost_price', 'label' => 'Precio costo', 'type' => 'money'],
            ['key' => 'sale_price', 'label' => 'Precio venta predeterminado', 'type' => 'money'],
            ['key' => 'total_cost', 'label' => 'Total costo', 'type' => 'money'],
            ['key' => 'total_sale', 'label' => 'Total venta', 'type' => 'money'],
            ['key' => 'possible_profit', 'label' => 'Beneficio posible', 'type' => 'money'],
        ], $products, [
            'filters' => ['search' => $search, 'category_id' => $categoryId],
            'summary' => [
                ['label' => 'Total costo', 'value' => $totalCost, 'money' => true],
                ['label' => 'Total venta', 'value' => $totalSale, 'money' => true],
                ['label' => 'Posible beneficio', 'value' => $totalSale - $totalCost, 'money' => true],
            ],
            'categories' => Category::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'branch' => $scope->payload(),
        ]);
    }

    public function salesBySeller(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = ReportDateRange::forReport($request, $business);
        $productSearch = trim((string) $request->query('product_search', ''));

        $query = DB::table('sales')
            ->leftJoin('users', 'sales.created_by', '=', 'users.id')
            ->where('sales.business_id', $businessId)
            ->where('sales.branch_id', $scope->branch->id)
            ->whereBetween('sales.created_at', [$range->start, $range->end])
            ->where(fn ($query) => $query->where('sales.status', 'completed')->orWhereNull('sales.status'));

        if ($productSearch !== '') {
            $query->join('sale_items', 'sales.id', '=', 'sale_items.sale_id')
                ->where(fn ($query) => $query->where('sale_items.product_name', 'ilike', "%{$productSearch}%"));
            $totalGenerated = (float) (clone $query)->sum('sale_items.total');
            $select = [
                DB::raw("COALESCE(users.name, 'Sin vendedor') as seller"),
                DB::raw('SUM(sale_items.quantity) as sales_count'),
                DB::raw('SUM(sale_items.total) as total'),
            ];
        } else {
            $totalGenerated = (float) (clone $query)->sum('sales.total');
            $select = [
                DB::raw("COALESCE(users.name, 'Sin vendedor') as seller"),
                DB::raw('COUNT(sales.id) as sales_count'),
                DB::raw('SUM(sales.total) as total'),
            ];
        }

        $rows = $query
            ->select($select)
            ->groupBy('users.id', 'users.name')
            ->orderByDesc(DB::raw('SUM(sales.total)'))
            ->paginate($this->reportPerPage($request))
            ->withQueryString();

        return $this->report('Ventas por vendedor', 'reports.sales-by-seller', [
            ['key' => 'seller', 'label' => 'Vendedor'],
            ['key' => 'sales_count', 'label' => $productSearch ? 'Cantidad vendida' : 'Cantidad de ventas', 'type' => 'number'],
            ['key' => 'total', 'label' => $productSearch ? 'Total monetario del producto' : 'Total monetario', 'type' => 'money'],
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo, 'product_search' => $productSearch],
            'summary' => [['label' => 'Total monetario generado', 'value' => $totalGenerated, 'money' => true]],
            'branch' => $scope->payload(),
        ]);
    }

    public function salesByDate(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = ReportDateRange::forReport($request, $business);
        $base = DB::table('sales')
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->whereBetween('created_at', [$range->start, $range->end])
            ->where(fn ($query) => $query->where('status', 'completed')->orWhereNull('status'));
        $salesCount = (int) (clone $base)->count();
        $soldTotal = (float) (clone $base)->sum('total');
        $rows = $base
            ->select([
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(*) as sales_count'),
                DB::raw('SUM(total) as total'),
            ])
            ->groupByRaw('DATE(created_at)')
            ->orderByRaw('DATE(created_at) DESC')
            ->paginate($this->reportPerPage($request))
            ->withQueryString();

        return $this->report('Ventas por fecha', 'reports.sales-by-date', [
            ['key' => 'date', 'label' => 'Fecha'],
            ['key' => 'sales_count', 'label' => 'Cantidad de ventas', 'type' => 'number'],
            ['key' => 'total', 'label' => 'Total vendido', 'type' => 'money'],
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo],
            'summary' => [
                ['label' => 'Total ventas', 'value' => $salesCount],
                ['label' => 'Total vendido', 'value' => $soldTotal, 'money' => true],
            ],
            'branch' => $scope->payload(),
        ]);
    }

    public function salesByCustomer(Request $request): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = ReportDateRange::forReport($request, $business);
        $customerId = $request->integer('customer_id') ?: null;
        $customerSearch = trim((string) $request->query('customer_search', ''));

        $base = Sale::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $scope->branch->id)
            ->whereBetween('created_at', [$range->start, $range->end])
            ->where(fn ($query) => $query->where('status', 'completed')->orWhereNull('status'));

        if ($customerId || $customerSearch !== '') {
            $filteredBase = (clone $base)
                ->when($customerId, fn ($query) => $query->where('customer_id', $customerId))
                ->when($customerSearch !== '', fn ($query) => $this->applyCustomerSearch($query, $customerSearch));

            $rows = (clone $filteredBase)
                ->latest()
                ->paginate($this->reportPerPage($request))
                ->withQueryString()
                ->through(fn (Sale $sale) => ['number' => format_sale_number($sale), 'date' => $sale->created_at?->format('Y-m-d'), 'customer' => $sale->customer_name, 'total' => (float) $sale->total]);
            $columns = [['key' => 'number', 'label' => 'No. venta'], ['key' => 'date', 'label' => 'Fecha'], ['key' => 'customer', 'label' => 'Cliente'], ['key' => 'total', 'label' => 'Total', 'type' => 'money']];
            $totalCustomers = (int) (clone $filteredBase)->distinct('customer_id')->count('customer_id');
            $totalSales = (int) (clone $filteredBase)->count();
            $totalSold = (float) (clone $filteredBase)->sum('total');
        } else {
            $rows = CommercialReportSales::customerTotals((clone $base)->toBase()
                ->select('customer_name as customer', 'customer_doc_number as nit'),
                ['customer_id', 'customer_name', 'customer_doc_number'])
                ->orderByDesc('total')
                ->paginate($this->reportPerPage($request))
                ->withQueryString();
            $columns = [['key' => 'customer', 'label' => 'Cliente'], ['key' => 'nit', 'label' => 'NIT'], ['key' => 'sales_count', 'label' => 'Cantidad de ventas', 'type' => 'number'], ['key' => 'total', 'label' => 'Total vendido', 'type' => 'money']];
            $totalCustomers = (int) (clone $base)->distinct('customer_id')->count('customer_id');
            $totalSales = (int) (clone $base)->count();
            $totalSold = (float) (clone $base)->sum('total');
        }

        return $this->report('Ventas por cliente', 'reports.sales-by-customer', $columns, $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo, 'customer_id' => $customerId, 'customer_search' => $customerSearch],
            'summary' => [
                ['label' => 'Total clientes', 'value' => $totalCustomers],
                ['label' => 'Total ventas', 'value' => $totalSales],
                ['label' => 'Total vendido', 'value' => $totalSold, 'money' => true],
            ],
            'customers' => Customer::query()->where('business_id', $businessId)->orderBy('name')->limit(100)->get(['id', 'name', 'doc_number']),
            'branch' => $scope->payload(),
        ]);
    }

    public function salesDetailed(Request $request): Response
    {
        return $this->saleLinesReport($request, 'Ventas detalladas', 'reports.sales-detailed', [
            ['key' => 'date', 'label' => 'Fecha venta'],
            ['key' => 'nit', 'label' => 'NIT'],
            ['key' => 'number', 'label' => 'No. recibo / No. venta'],
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'quantity', 'label' => 'Cantidad vendida', 'type' => 'quantity'],
            ['key' => 'total_cost', 'label' => 'Total costo', 'type' => 'money'],
            ['key' => 'total', 'label' => 'Total venta', 'type' => 'money'],
            ['key' => 'profit', 'label' => 'Utilidad', 'type' => 'money'],
        ], includeCost: true);
    }

    public function productsSoldDetailed(Request $request): Response
    {
        return $this->saleLinesReport($request, 'Productos vendidos detallado', 'reports.products-sold-detailed', [
            ['key' => 'date', 'label' => 'Fecha'],
            ['key' => 'seller', 'label' => 'Vendedor'],
            ['key' => 'customer', 'label' => 'Cliente'],
            ['key' => 'quantity', 'label' => 'Cantidad', 'type' => 'quantity'],
            ['key' => 'product', 'label' => 'Producto'],
            ['key' => 'unit_price', 'label' => 'Precio unitario', 'type' => 'money'],
            ['key' => 'total', 'label' => 'Total', 'type' => 'money'],
        ]);
    }

    public function pareto(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $range = ReportDateRange::forReport($request, $business);
        [$sales, $currency, $currencies] = $this->analysisSales($request, $business, $scope, $range);
        $report = new ParetoReport($sales, $business->id);
        $cohorts = $report->cohorts();
        $statistics = (clone $cohorts)->groupBy('cohort')->selectRaw('cohort, sum(total) as total, min(total) as minimum,
            count(distinct customer_id) as customers')->get()->keyBy('cohort');
        $identified = $statistics->get('identified');
        $count = (int) ($identified->customers ?? 0);
        $base = (string) ($identified->total ?? '0');
        $valid = bccomp($base, '0', 2) > 0 && bccomp((string) $identified->minimum, '0', 2) >= 0;
        $topSize = intdiv($count + 4, 5);
        $ranking = $report->ranking($cohorts);
        $metrics = (clone $ranking)->selectRaw('coalesce(sum(total) filter (where position <= ?), 0) as top_total,
            min(position) filter (where cumulative * 5 >= cast(? as numeric) * 4) as threshold', [$topSize, $base])->first();
        $canOpenCustomer = module_enabled('customers', $business->id)
            && Permissions::userHas($request->user(), Permissions::CUSTOMERS_VIEW);
        $export = $request->attributes->get('administrative_report_export');
        $rows = $ranking->orderBy('position')->paginate($this->administrativeReportPerPage($request), page: $export ? 1 : null)
            ->withQueryString()->through(fn ($row) => [
                'position' => (int) $row->position, 'customer' => $row->customer, 'count' => (int) $row->sales_count,
                'total' => (float) $row->total, 'share' => $valid ? ParetoReport::percentage($row->total, $base) : null,
                'accumulated' => $valid ? ParetoReport::percentage($row->cumulative, $base) : null,
                'customer_url' => $canOpenCustomer && ! $export ? route('customers.edit', (int) $row->customer_id) : null,
                'currency' => $currency,
            ]);
        $notice = 'Base: importes comerciales registrados con descuentos, en la moneda seleccionada. Una venta sin moneda fiscal registrada usa la moneda de la empresa.';
        if (! $valid) {
            $notice .= ' Los porcentajes requieren un total identificado positivo y ventas identificadas sin importes negativos.';
        }

        return $this->report('Pareto (80-20)', 'reports.pareto', [
            ['key' => 'position', 'label' => 'Posición', 'type' => 'number'], ['key' => 'customer', 'label' => 'Cliente'],
            ['key' => 'count', 'label' => 'Ventas', 'type' => 'number'],
            ['key' => 'total', 'label' => 'Importe', 'type' => 'number', 'decimals' => 2],
            ['key' => 'currency', 'label' => 'Moneda'],
            ['key' => 'share', 'label' => 'Participación %', 'type' => 'number', 'decimals' => 2, 'missing' => 'No determinada'],
            ['key' => 'accumulated', 'label' => 'Acumulado %', 'type' => 'number', 'decimals' => 2, 'missing' => 'No determinado'],
            ...($canOpenCustomer ? [['key' => 'customer_url', 'label' => 'Expediente', 'type' => 'link']] : []),
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo, 'branch_id' => $scope->branch->id, 'currency' => $currency],
            'reportFields' => [
                'branch_id' => ['label' => 'Sucursal', 'options' => $branches],
                'currency' => ['label' => 'Moneda', 'options' => $currencies],
            ],
            'summary' => [
                ['label' => 'Clientes identificados', 'value' => $count],
                ['label' => "Ventas identificadas · $currency", 'value' => (float) $base],
                ['label' => "Ventas de Consumidor Final · $currency", 'value' => (float) ($statistics->get('final')->total ?? 0)],
                ['label' => 'Clientes en el 20 % superior', 'value' => $topSize],
                ['label' => "Importe del 20 % superior · $currency", 'value' => (float) $metrics->top_total],
                ['label' => 'Participación del 20 % superior (%)', 'value' => $valid ? ParetoReport::percentage($metrics->top_total, $base) : null, 'missing' => 'No determinada'],
                ['label' => 'Clientes para alcanzar el 80 %', 'value' => $valid ? (int) $metrics->threshold : null, 'missing' => 'No determinado'],
                ['label' => "Ventas sin cliente identificable · $currency", 'value' => (float) ($statistics->get('unidentified')->total ?? 0)],
            ],
            'chart' => $valid && ! $export ? ['kind' => 'pareto', 'points' => $report->chart($ranking, $base)] : null,
            'branch' => $scope->payload(),
            'notice' => $notice,
        ]);
    }

    public function newCustomers(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $range = ReportDateRange::forReport($request, $business);
        [$sales, $currency, $currencies] = $this->analysisSales($request, $business, $scope, $range);
        $zone = tenantTimezone($business);
        [$cohort, $summary] = (new CustomerActivityReport($scope, $range, $zone))->newCustomers($sales);
        $rows = $this->customerAnalysisPage($request, $business, $cohort, fn ($row) => [
            'first_purchase' => Carbon::parse($row->first_at, 'UTC')->timezone($zone)->toDateString(),
            'first_sale_id' => (int) $row->first_sale_id, 'purchases' => (int) $row->sales_count,
            'total' => (float) $row->total, 'currency' => $currency,
            'coverage' => 'Primera compra registrada',
        ], (int) $summary->observed_new);

        return $this->customerAnalysisResponse($request, $business, $scope, $branches, 'Clientes nuevos', 'customers-new', [
            ['key' => 'first_purchase', 'label' => 'Primera compra registrada'],
            ['key' => 'purchases', 'label' => 'Compras del período', 'type' => 'number'],
            ['key' => 'total', 'label' => 'Importe del período', 'type' => 'number', 'decimals' => 2],
            ['key' => 'currency', 'label' => 'Moneda'], ['key' => 'coverage', 'label' => 'Clasificación'],
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo, 'currency' => $currency],
            'reportFields' => ['currency' => ['label' => 'Moneda del período', 'options' => $currencies]],
            'summary' => [
                ['label' => 'Clientes con primera compra registrada en el período', 'value' => (int) $summary->observed_new],
                ['label' => 'Clientes nuevos acreditados', 'value' => null, 'missing' => 'No determinado'],
                ['label' => 'Participación sobre compradores identificados (%)', 'value' => $summary->buyers
                    ? round((int) $summary->observed_new / (int) $summary->buyers * 100, 2) : null, 'missing' => 'No determinada'],
                ['label' => 'Participación en ventas identificadas (%)', 'value' => bccomp($summary->period_total, '0', 2) > 0
                    ? ParetoReport::percentage($summary->observed_total, $summary->period_total) : null, 'missing' => 'No determinada'],
                ['label' => 'Compradores identificados en el período', 'value' => (int) $summary->buyers],
                ['label' => "Importe de la cohorte · $currency", 'value' => (float) $summary->observed_total],
                ['label' => "Ventas identificadas del período · $currency", 'value' => (float) $summary->period_total],
            ],
            'notice' => 'La primera compra se busca en todo el historial disponible de la sucursal, en todas las monedas. Los importes, compras y porcentajes del período usan la moneda seleccionada. La cobertura histórica es desconocida, por lo que la primera compra registrada puede no ser la primera real.',
        ]);
    }

    public function departedCustomers(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $limits = $request->validate([
            'min_purchases' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'min_days' => ['nullable', 'integer', 'min:0', 'max:36500'],
        ]);
        $minPurchases = (int) ($limits['min_purchases'] ?? 5);
        $minDays = (int) ($limits['min_days'] ?? 60);
        $cutoff = ReportDateRange::daily($request, $business);
        $zone = tenantTimezone($business);
        $buyers = (new CustomerActivityReport($scope, $cutoff, $zone))
            ->departures(strtoupper($business->currency), $minPurchases, $minDays);
        $rows = $this->customerAnalysisPage($request, $business, $buyers, fn ($row) => [
            'last_purchase' => Carbon::parse($row->last_at, 'UTC')->timezone($zone)->toDateString(),
            'purchases' => (int) $row->purchases, 'days' => (int) $row->days,
            'total' => collect(json_decode($row->totals, true))->sortKeys()
                ->map(fn ($amount, $currency) => $amount.' '.$currency)->implode(' · '),
        ]);

        return $this->customerAnalysisResponse($request, $business, $scope, $branches, 'Clientes salidas', 'customers-departures', [
            ['key' => 'last_purchase', 'label' => 'Última compra registrada'],
            ['key' => 'purchases', 'label' => 'Compras históricas', 'type' => 'number'],
            ['key' => 'days', 'label' => 'Días de inactividad', 'type' => 'number'],
            ['key' => 'total', 'label' => 'Importes históricos por moneda'],
        ], $rows, [
            'filters' => ['date' => $cutoff->dateTo, 'min_purchases' => $minPurchases, 'min_days' => $minDays],
            'reportFields' => [
                'min_purchases' => ['label' => 'Más de estas compras', 'type' => 'number'],
                'min_days' => ['label' => 'Más de estos días de inactividad', 'type' => 'number'],
            ],
            'dateLabel' => 'Fecha de corte',
            'maxRangeLabel' => 'Historial disponible hasta el corte',
            'summary' => [['label' => 'Clientes sobre ambos umbrales', 'value' => $rows->total()]],
            'notice' => 'Se cuentan las compras registradas hasta el fin del día de corte local. La falta de históricos puede subestimar la población y afectar la última fecha observada.',
        ]);
    }

    public function customerConsistency(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $range = ReportDateRange::forReport($request, $business);
        [$sales, $currency, $currencies] = $this->analysisSales($request, $business, $scope, $range);
        $zone = tenantTimezone($business);
        $buyers = (new CustomerActivityReport($scope, $range, $zone))->consistency($sales);
        $summary = DB::query()->fromSub((clone $buyers)->reorder(), 'buyers')
            ->selectRaw('count(*) as customers, count(score) as indexed, coalesce(sum(total), 0) as total')->first();
        $rows = $this->customerAnalysisPage($request, $business, $buyers, fn ($row) => [
            'first_purchase' => Carbon::parse($row->period_first_at, 'UTC')->timezone($zone)->toDateString(),
            'last_purchase' => Carbon::parse($row->period_last_at, 'UTC')->timezone($zone)->toDateString(),
            'purchases' => (int) $row->sales_count, 'total' => (float) $row->total, 'average' => (float) $row->average,
            'days' => (int) $row->days, 'index' => $row->display_score, 'observed_age' => (int) $row->observed_age,
            'currency' => $currency,
        ], (int) $summary->customers);

        return $this->customerAnalysisResponse($request, $business, $scope, $branches, 'Constancia', 'customer-consistency', [
            ['key' => 'first_purchase', 'label' => 'Primera compra del período'], ['key' => 'last_purchase', 'label' => 'Última compra del período'],
            ['key' => 'purchases', 'label' => 'Compras', 'type' => 'number'],
            ['key' => 'total', 'label' => 'Importe', 'type' => 'number', 'decimals' => 2],
            ['key' => 'average', 'label' => 'Importe promedio', 'type' => 'number', 'decimals' => 2],
            ['key' => 'currency', 'label' => 'Moneda'],
            ['key' => 'days', 'label' => 'Días hasta la fecha final', 'type' => 'number'],
            ['key' => 'index', 'label' => 'Índice', 'type' => 'number', 'exact' => true, 'missing' => 'No determinado'],
            ['key' => 'observed_age', 'label' => 'Días de antigüedad observada', 'type' => 'number'],
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo, 'currency' => $currency],
            'reportFields' => ['currency' => ['label' => 'Moneda del período', 'options' => $currencies]],
            'summary' => [
                ['label' => 'Compradores identificados del período', 'value' => (int) $summary->customers],
                ['label' => 'Compradores con índice determinado', 'value' => (int) $summary->indexed],
                ['label' => "Ventas identificadas del período · $currency", 'value' => (float) $summary->total],
            ],
            'notice' => 'Intensidad comercial: importe × compras / días² en la moneda elegida. Los días se calculan entre la primera compra del período y la fecha final. La antigüedad observada usa el historial disponible de la sucursal. La antigüedad real y la fidelidad no están acreditadas.',
        ]);
    }

    private function customerAnalysisPage(Request $request, Business $business, $query, callable $row, ?int $total = null)
    {
        $export = $request->attributes->get('administrative_report_export');
        $canOpen = ! $export && $this->canOpenCustomerReportFiles($request, $business);

        return $query->paginate($this->administrativeReportPerPage($request), page: $export ? 1 : null, total: $total)
            ->withQueryString()->through(fn ($buyer) => $row($buyer) + [
                'customer' => $buyer->customer,
                'customer_url' => $canOpen ? route('customers.edit', (int) $buyer->customer_id) : null,
            ]);
    }

    private function customerAnalysisResponse(Request $request, Business $business, BranchReportScope $scope, $branches,
        string $title, string $report, array $columns, $rows, array $extra): Response
    {
        array_unshift($columns, ['key' => 'customer', 'label' => 'Cliente']);
        if ($this->canOpenCustomerReportFiles($request, $business)) {
            $columns[] = ['key' => 'customer_url', 'label' => 'Expediente', 'type' => 'link'];
        }
        $extra['filters']['branch_id'] = $scope->branch->id;
        $extra['reportFields'] = ['branch_id' => ['label' => 'Sucursal', 'options' => $branches]] + $extra['reportFields'];
        $extra['branch'] = $scope->payload();
        $extra['notice'] .= ' Alcance: sucursal seleccionada. Las ventas sin moneda fiscal registrada usan la moneda de la empresa.';

        return $this->report($title, 'reports.'.$report, $columns, $rows, $extra);
    }

    private function canOpenCustomerReportFiles(Request $request, Business $business): bool
    {
        return module_enabled('customers', $business->id) && Permissions::userHas($request->user(), Permissions::CUSTOMERS_VIEW);
    }

    public function productsSoldSummary(Request $request): Response
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $range = ReportDateRange::forReport($request, $business);
        [$sales, $currency, $currencies] = $this->analysisSales($request, $business, $scope, $range);
        $filters = $request->validate([
            'rank_by' => ['nullable', 'in:amount,quantity'],
            'measure' => ['nullable', 'regex:/^(unknown|QUINTAL|[A-Z0-9]{2,5})$/D'],
        ]);
        $rankBy = $filters['rank_by'] ?? 'amount';
        $measure = $filters['measure'] ?? null;
        if ($rankBy === 'quantity' && ($measure === null || $measure === ProductSalesAnalysis::UNKNOWN)) {
            throw ValidationException::withMessages(['measure' => 'Selecciona una medida histórica verificable para ordenar por cantidad.']);
        }

        $report = new ProductSalesAnalysis($sales, $scope, $range);
        $lines = $report->lines();
        $units = (clone $lines)->distinct()->orderBy('unit')->pluck('unit')
            ->mapWithKeys(fn ($unit) => [$unit => ProductSalesAnalysis::measureLabel($unit)]);
        if ($measure !== null) {
            $units->put($measure, ProductSalesAnalysis::measureLabel($measure));
            $lines->where('unit', $measure);
        }
        $measureLabel = $measure !== null && $measure !== ProductSalesAnalysis::UNKNOWN ? $units->get($measure) : null;
        $totalQuery = (clone $lines)->selectRaw('count(distinct product_id) as products, coalesce(sum(total), 0) as amount,
            count(*) filter (where unit = ?) as unknown_lines', [ProductSalesAnalysis::UNKNOWN]);
        if ($measureLabel !== null) {
            $totalQuery->selectRaw('coalesce(sum(quantity), 0) as quantity');
        }
        $total = $totalQuery->first();
        $refunds = $report->unallocatedRefunds($lines);
        $ranking = $report->ranked($lines, $rankBy);
        $export = $request->attributes->get('administrative_report_export');
        $rows = (clone $ranking)->paginate($this->administrativeReportPerPage($request), page: $export ? 1 : null)->withQueryString();
        $chart = null;
        if (! $export && $rows->total() > 0) {
            $points = $rows->currentPage() === 1 ? $rows->getCollection()->take(12) : $ranking->limit(12)->get();
            $chart = ['kind' => 'products', 'currency' => $currency,
                'unit' => $measure !== ProductSalesAnalysis::UNKNOWN ? $measure : null,
                'points' => $points->map(fn ($row) => [
                    'name' => $row->product, 'label' => $row->product.' · '.$units->get($row->unit, $row->unit).' #'.$row->product_id,
                    'amount' => (float) $row->total, 'quantity' => (float) $row->quantity,
                ])->all()];
        }
        $rows->through(fn ($row) => [
                'product' => $row->product, 'unit' => $units->get($row->unit, $row->unit),
                'quantity' => $this->physicalQuantity($row->quantity), 'total' => $row->total, 'currency' => $currency,
            ]);
        return $this->report('Análisis de ventas por producto', 'reports.products-sold-summary', [
            ['key' => 'product', 'label' => 'Producto (nombre registrado)'],
            ['key' => 'unit', 'label' => 'Medida histórica'],
            ['key' => 'quantity', 'label' => 'Cantidad registrada', 'type' => 'quantity'],
            ['key' => 'total', 'label' => 'Importe registrado', 'type' => 'number', 'decimals' => 2],
            ['key' => 'currency', 'label' => 'Moneda'],
        ], $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo, 'branch_id' => $scope->branch->id,
                'currency' => $currency, 'rank_by' => $rankBy, 'measure' => $measure],
            'reportFields' => [
                'branch_id' => ['label' => 'Sucursal', 'options' => $branches],
                'currency' => ['label' => 'Moneda', 'options' => $currencies],
                'rank_by' => ['label' => 'Ordenar por', 'options' => ['amount' => 'Importe', 'quantity' => 'Cantidad de la medida elegida']],
                'measure' => ['label' => 'Medida histórica', 'options' => $units],
            ],
            'summary' => [
                ['label' => 'Productos distintos', 'value' => (int) $total->products],
                ['label' => "Importe registrado con descuentos · $currency", 'value' => $total->amount],
                ['label' => 'Líneas sin medida verificable', 'value' => (int) $total->unknown_lines],
                ['label' => "Devoluciones de cobro sin desglose por línea · $currency", 'value' => $refunds],
                ...($measureLabel === null ? [] : [['label' => 'Cantidad registrada · '.$measureLabel,
                    'value' => $this->physicalQuantity($total->quantity), 'type' => 'quantity']]),
            ],
            'branch' => $scope->payload(), 'chart' => $chart,
            'notice' => 'Importes de ventas vigentes después de descuentos. Las devoluciones sin desglose se muestran aparte. Selecciona una medida verificable para comparar cantidades. La gráfica muestra hasta 12 resultados del conjunto filtrado. Las ventas sin moneda fiscal registrada usan la moneda de la empresa.',
        ]);
    }

    public function globalSales(Request $request): Response
    {
        abort_unless(Permissions::userHas($request->user(), Permissions::REPORTS_SALES_SUMMARY_VIEW), 403);
        $business = Business::query()->findOrFail(currentBusinessId());
        [$scope, $branches] = BranchReportScope::selected($request, $business->id);
        $params = $request->validate([
            'metric' => ['nullable', 'in:amount,count,quantity'],
            'measure' => ['nullable', 'regex:/^(QUINTAL|[A-Z0-9]{2,5})$/D', 'not_in:UNI'],
            'date_from' => ['prohibited'], 'date_to' => ['prohibited'],
        ]);
        $metric = $params['metric'] ?? 'amount';
        $measure = $metric === 'quantity' ? ($params['measure'] ?? null) : null;
        $range = ReportDateRange::threeCalendarYearsForMonthlyAggregation($business);
        [$sales, $currency, $currencies] = $this->analysisSales($request, $business, $scope, $range);
        $report = new GlobalSalesReport($scope, $range, tenantTimezone($business), $currency, strtoupper($business->currency), $metric, $measure);
        $data = $report->build($sales);
        $metricOptions = ['amount' => 'Importe de ventas', 'count' => 'Número de ventas', 'quantity' => 'Cantidad por medida'];
        $measureOptions = $data['measures'];
        $visibleChart = ! $request->attributes->get('administrative_report_export')
            && ($metric !== 'quantity' || $measureOptions->has($measure));
        if ($measure !== null) {
            $measureOptions->put($measure, ProductSalesAnalysis::measureLabel($measure));
        }
        $units = match ($metric) {
            'amount' => $currency,
            'count' => 'ventas',
            default => $measure === null ? 'Medida sin seleccionar' : ProductSalesAnalysis::measureLabel($measure),
        };
        $columns = [['key' => 'period', 'label' => 'Período']];
        foreach ($data['years'] as $key => $year) {
            $columns[] = ['key' => $key, 'label' => "$year · $units", 'type' => 'number', 'exact' => true];
            $columns[] = ['key' => $key.'_status', 'label' => "Cobertura observada $year"];
        }
        foreach (['current' => 'prior', 'prior' => 'older'] as $key => $previous) {
            $comparison = $data['years'][$key].' / '.$data['years'][$previous];
            $columns[] = ['key' => 'delta_'.$key, 'label' => "Variación $comparison", 'type' => 'number', 'exact' => true];
            $columns[] = ['key' => 'pct_'.$key, 'label' => "Variación $comparison (%)", 'type' => 'number', 'exact' => true];
        }
        $refunds = CommercialReportSales::unallocatedRefunds($scope, $range, (clone $sales)->select('commercial_sales.id'));

        return $this->report('Análisis de ventas global', 'reports.sales-global', $columns,
            new LengthAwarePaginator($data['rows'], count($data['rows']), count($data['rows']), 1, ['path' => $request->url()]), [
                'filters' => ['branch_id' => $scope->branch->id, 'metric' => $metric, 'measure' => $measure, 'currency' => $currency],
                'reportFields' => [
                    'branch_id' => ['label' => 'Sucursal', 'options' => $branches],
                    'currency' => ['label' => 'Moneda', 'options' => $currencies],
                    'metric' => ['label' => 'Indicador', 'options' => $metricOptions],
                    ...($metric === 'quantity' ? ['measure' => ['label' => 'Medida histórica', 'options' => $measureOptions]] : []),
                ],
                'summary' => [
                    ['label' => 'Meses con actividad registrada (toda moneda)', 'value' => $data['observed_months']],
                    ['label' => 'Líneas con medida desconocida excluidas', 'value' => $data['unknown_lines'], 'hidden' => $metric !== 'quantity'],
                    ['label' => 'Ventas sin detalle de cantidades', 'value' => $data['missing_detail'], 'hidden' => $metric !== 'quantity'],
                    ['label' => "Devoluciones sin desglose comercial · $currency", 'value' => $refunds],
                ],
                'chart' => $visibleChart ? ['kind' => 'global-sales', 'points' => $data['points'],
                    'years' => $data['years'], 'unit' => $units, 'indicator' => $metricOptions[$metric]] : null,
                'branch' => $scope->payload(),
                'maxRangeLabel' => "Agregados mensuales · {$range->dateFrom} a {$range->dateTo}",
                'notice' => 'Compara el mes en curso hasta el mismo día de cada año, o hasta el último día si es más corto. El acumulado aplica ese corte a los tres años. Los totales anuales muestran registros disponibles y el año vigente llega solo hasta hoy. Los meses con actividad no acreditan un historial completo. Un cero del filtro indica que se observó actividad en la sucursal, sin ventas registradas para la selección. Las ventas sin moneda fiscal registrada se atribuyen a la moneda de la empresa.',
            ]);
    }

    private function analysisSales(Request $request, Business $business, BranchReportScope $scope, ReportDateRange $range): array
    {
        $code = $request->validate(['currency' => ['nullable', 'regex:/^[A-Za-z]{3}$/D']])['currency'] ?? $business->currency;
        $currency = strtoupper($code);
        $businessCurrency = strtoupper($business->currency);
        $sales = CommercialReportSales::withDocument(CommercialReportSales::inPeriod($scope, $range), $business->id);
        $currencies = (clone $sales)->selectRaw("distinct upper(btrim(fiscal.request_payload#>>'{Header,Currency}')) as code")
            ->get()->pluck('code')->filter(fn ($value) => $value !== null && preg_match('/^[A-Z]{3}$/D', $value))
            ->push($businessCurrency)->push($currency)->unique()->sort()->mapWithKeys(fn ($value) => [$value => $value]);

        return [CommercialReportSales::filterCurrency($sales, $currency, $businessCurrency), $currency, $currencies];
    }

    private function saleLinesReport(Request $request, string $title, string $routeName, array $columns, bool $includeCost = false): Response
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->find($businessId);
        $scope = BranchReportScope::current($businessId);
        $range = ReportDateRange::forReport($request, $business);
        $rows = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('users', 'sales.created_by', '=', 'users.id')
            ->where('sale_items.business_id', $businessId)
            ->where('sales.business_id', $businessId)
            ->where('sales.branch_id', $scope->branch->id)
            ->whereBetween('sales.created_at', [$range->start, $range->end])
            ->where(fn ($query) => $query->where('sales.status', 'completed')->orWhereNull('sales.status'))
            ->orderByDesc('sales.created_at')
            ->paginate($this->reportPerPage($request), [
                DB::raw("to_char(sales.created_at, 'YYYY-MM-DD HH24:MI') as date"),
                'users.name as seller',
                'sales.customer_name as customer',
                'sales.customer_doc_number as nit',
                'sales.business_number as business_number',
                'sale_items.product_name as product',
                'sale_items.quantity',
                'sale_items.unit_price',
                'sale_items.total',
                'sale_items.total_cost',
                'sale_items.profit_amount as profit',
            ])
            ->withQueryString()
            ->through(fn ($row) => [
                'date' => $row->date,
                'seller' => $row->seller ?: 'Sin vendedor',
                'customer' => $row->customer ?: 'Consumidor Final',
                'nit' => $row->nit ?: 'CF',
                'number' => 'V-'.$row->business_number,
                'product' => $row->product,
                'quantity' => $this->physicalQuantity($row->quantity),
                'unit_price' => (float) $row->unit_price,
                'total' => (float) $row->total,
                'total_cost' => $includeCost ? (float) $row->total_cost : null,
                'profit' => $includeCost ? (float) $row->profit : null,
            ]);

        return $this->report($title, $routeName, $columns, $rows, [
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo],
            'branch' => $scope->payload(),
        ]);
    }

    private function applyCustomerSearch($query, string $customerSearch)
    {
        return $query->where(function ($query) use ($customerSearch) {
            $query->where('customer_name', 'ilike', "%{$customerSearch}%")
                ->orWhere('customer_doc_number', 'ilike', "%{$customerSearch}%")
                ->orWhereHas('customer', function ($query) use ($customerSearch) {
                    $query->where('name', 'ilike', "%{$customerSearch}%")
                        ->orWhere('doc_number', 'ilike', "%{$customerSearch}%");
                });
        });
    }

    private function report(string $title, string $routeName, array $columns, $rows, array $extra = []): Response
    {
        return Inertia::render('Reports/Generic', [
            ...($routeName === 'reports.profit' ? ['profitOverview' => $extra['profitOverview']] : []),
            'title' => $title,
            'routeName' => $routeName,
            'columns' => $columns,
            'rows' => $rows,
            'summary' => $extra['summary'] ?? [],
            'filters' => $extra['filters'] ?? [],
            'reportFields' => $extra['reportFields'] ?? null,
            'chart' => $extra['chart'] ?? null,
            'categories' => $extra['categories'] ?? [],
            'customers' => $extra['customers'] ?? [],
            'sellers' => $extra['sellers'] ?? [],
            'suppliers' => $extra['suppliers'] ?? [],
            'priceTypes' => $extra['priceTypes'] ?? [],
            'sortOptions' => $extra['sortOptions'] ?? [],
            'fixedFilters' => $extra['fixedFilters'] ?? [],
            'productContext' => $extra['productContext'] ?? null,
            'branch' => $extra['branch'] ?? null,
            'exportBranchName' => $extra['exportBranchName'] ?? null,
            'notice' => $extra['notice'] ?? null,
            'emptyMessage' => $extra['emptyMessage'] ?? 'No hay datos para los filtros seleccionados.',
            'backUrl' => $extra['backUrl'] ?? null,
            'dateLabel' => $extra['dateLabel'] ?? 'Fecha',
            'maxRangeLabel' => $extra['maxRangeLabel'] ?? 'Rango máximo: 3 meses',
            'limitDateRange' => $routeName !== 'reports.purchase-cost-history' && isset($extra['filters']['date_from'], $extra['filters']['date_to']),
        ]);
    }

    /** Physical product quantities cross the report boundary as exact strings. */
    private function physicalQuantity(mixed $quantity): string
    {
        return ProductQuantityPolicy::signed($quantity ?? 0);
    }

    private function moneyForQuantity(mixed $unitPrice, string $quantity): float
    {
        return round((float) bcmul(number_format((float) $unitPrice, 5, '.', ''), $quantity, 8), 2);
    }

    private function reportPriceType(Request $request, int $businessId): PriceType
    {
        $default = PriceLists::getDefaultPriceType($businessId);
        $requestedId = $request->integer('price_type_id');

        return $requestedId
            ? PriceType::query()
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->find($requestedId) ?? $default
            : $default;
    }

    private function applyReportPriceJoins($query, int $businessId, int $branchId, int $priceTypeId): string
    {
        $query->leftJoin('product_prices as report_prices', function ($join) use ($businessId, $priceTypeId) {
            $join->on('report_prices.product_id', '=', 'products.id')
                ->where('report_prices.business_id', '=', $businessId)
                ->where('report_prices.price_type_id', '=', $priceTypeId)
                ->where('report_prices.is_active', '=', true);
        });

        if (BranchInventory::pricingScope($businessId) === 'branch') {
            $query->leftJoin('branch_product_prices as report_branch_prices', function ($join) use ($businessId, $branchId, $priceTypeId) {
                $join->on('report_branch_prices.product_id', '=', 'products.id')
                    ->where('report_branch_prices.business_id', '=', $businessId)
                    ->where('report_branch_prices.branch_id', '=', $branchId)
                    ->where('report_branch_prices.price_type_id', '=', $priceTypeId)
                    ->where('report_branch_prices.is_active', '=', true);
            });

            return 'COALESCE(report_branch_prices.price, report_prices.price, products.sale_price)';
        }

        return 'COALESCE(report_prices.price, products.sale_price)';
    }

    private function reportCategories(int $businessId)
    {
        return Category::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']);
    }

    private function purchaseCostSourceLabel(string $source): string
    {
        return match ($source) {
            'blunk' => 'Blunk',
            'ferrymas' => 'Ferrymas',
            'myj' => 'MYJ',
            default => ucwords(str_replace(['-', '_'], ' ', $source)),
        };
    }

    private function branchFilter(Request $request, int $businessId): ?int
    {
        if (! BranchInventory::branchesEnabled($businessId)) {
            return null;
        }

        $branchId = $request->integer('branch_id');

        if (! $branchId) {
            return BranchInventory::activeBranch($businessId)->id;
        }

        return app(BranchAccessService::class)
            ->assertCanAccessBranch($request->user(), $branchId, $businessId)
            ->id;
    }

    public function export(Request $request, string $report, string $format): SymfonyResponse
    {
        abort_unless(isset(self::REPORT_EXPORTS[$report]), 404);
        $formats = $report === 'purchase-cost-history' ? ['excel', 'pdf'] : ['excel', 'csv', 'pdf'];
        abort_unless(in_array($format, $formats, true), 404);
        abort_unless(Permissions::userHas($request->user(), Permissions::REPORTS_EXPORT), 403);

        $config = self::REPORT_EXPORTS[$report];
        abort_unless(Permissions::userHas($request->user(), $config['permission']), 403);

        return $this->downloadTableExport(
            $this->reportExportPayload($request, $config['method']),
            $format,
            $report,
        );
    }

    public function salesExportExcel(Request $request): SymfonyResponse
    {
        return $this->export($request, 'sales', 'excel');
    }

    public function salesExportPdf(Request $request): SymfonyResponse
    {
        return $this->export($request, 'sales', 'pdf');
    }

    public function lowStockExportExcel(Request $request): SymfonyResponse
    {
        return $this->export($request, 'low-stock', 'excel');
    }

    public function lowStockExportPdf(Request $request): SymfonyResponse
    {
        return $this->export($request, 'low-stock', 'pdf');
    }

    public function topProductsExportExcel(Request $request): SymfonyResponse
    {
        return $this->export($request, 'top-products', 'excel');
    }

    public function topProductsExportPdf(Request $request): SymfonyResponse
    {
        return $this->export($request, 'top-products', 'pdf');
    }

    private function reportPerPage(Request $request): int
    {
        return $request->boolean('__export') ? self::EXPORT_LIMIT : 25;
    }

    private function administrativeReportPerPage(Request $request): int
    {
        return $request->attributes->get('administrative_report_export') ? self::EXPORT_LIMIT : 25;
    }

    private function reportExportPayload(Request $request, string $method): array
    {
        $exportRequest = clone $request;
        $exportRequest->query->set('__export', '1');
        if (in_array($method, ['expenses', 'confirmations', 'daily', 'profit', 'pareto', 'productsSoldSummary', 'newCustomers', 'departedCustomers', 'customerConsistency', 'globalSales'], true)) {
            $exportRequest->attributes->set('administrative_report_export', true);
        }
        $exportRequest->headers->set('X-Inertia', 'true');

        /** @var Response $inertiaResponse */
        $inertiaResponse = $this->{$method}($exportRequest);
        $jsonResponse = $inertiaResponse->toResponse($exportRequest);
        $page = json_decode($jsonResponse->getContent(), true);
        $props = $page['props'] ?? [];
        $rows = $props['rows'] ?? [];
        $totalRows = (int) ($rows['total'] ?? count($rows['data'] ?? []));

        if ($totalRows > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages([
                'export' => 'La exportación es demasiado grande. Reduce los filtros e inténtalo nuevamente.',
            ]);
        }

        return $this->normalizeTableExportPayload($props, $rows['data'] ?? []);
    }

    private function normalizeTableExportPayload(array $props, array $data): array
    {
        $literalStrings = in_array($props['routeName'] ?? null, ['reports.expenses', 'reports.confirmations', 'reports.daily', 'reports.profit', 'reports.pareto', 'reports.products-sold-summary', 'reports.customers-new', 'reports.customers-departures', 'reports.customer-consistency', 'reports.sales-global'], true);
        $columns = collect($props['columns'] ?? [])
            ->reject(fn (array $column) => ($column['type'] ?? null) === 'link')
            ->values();

        $rows = collect($data)
            ->map(fn (array $row) => $columns
                ->map(fn (array $column) => ($column['exact'] ?? false) || ($literalStrings && ! isset($column['type']))
                    ? (string) ($row[$column['key']] ?? $column['missing'] ?? '')
                    : TableExporter::value($row[$column['key']] ?? $column['missing'] ?? null, $column['type'] ?? null))
                ->all())
            ->all();

        $branchName = $props['exportBranchName']
            ?? $props['branch']['name']
            ?? BranchReportScope::current(currentBusinessId())->branch->name;

        return [
            'title' => $props['title'] ?? 'Reporte',
            'businessName' => Business::query()->whereKey(currentBusinessId())->value('name') ?? 'Empresa',
            'branchName' => $branchName,
            'generatedAt' => now(tenantTimezone())->format('Y-m-d H:i'),
            'filters' => TableExporter::filters($props['filters'] ?? []),
            'columns' => $columns->pluck('label')->all(),
            'literalStrings' => $literalStrings,
            'quantityColumnIndexes' => $columns->keys()
                ->filter(fn (int $index) => ($columns[$index]['type'] ?? null) === 'quantity')
                ->map(fn (int $index) => $index + 1)
                ->values()
                ->all(),
            'rows' => $rows,
            'summary' => collect($props['summary'] ?? [])
                ->reject(fn (array $item) => (bool) ($item['hidden'] ?? false))
                ->map(fn (array $item) => [
                    'label' => $item['label'] ?? '',
                    'value' => TableExporter::value($item['value'] ?? $item['missing'] ?? null, $item['type'] ?? null),
                ])
                ->values()
                ->all(),
        ];
    }

    private function downloadTableExport(array $payload, string $format, string $filename): SymfonyResponse
    {
        $filename = str($filename)->slug()->toString() ?: 'reporte';

        if (in_array($format, ['excel', 'csv'], true)) {
            $sheet = [
                [$payload['title']],
                ['Empresa', $payload['businessName']],
                ['Sucursal', $payload['branchName']],
                ['Generado', $payload['generatedAt']],
                ['Filtros', $payload['filters']],
                [],
                $payload['columns'],
                ...$payload['rows'],
            ];

            if (! empty($payload['summary'])) {
                $sheet[] = [];
                $sheet[] = ['Resumen'];
                foreach ($payload['summary'] as $item) {
                    $sheet[] = [$item['label'], $item['value']];
                }
            }

            if ($format === 'csv') {
                return response()->streamDownload(function () use ($sheet): void {
                    $output = fopen('php://output', 'w');
                    foreach ($sheet as $row) {
                        fputcsv($output, array_map(CsvSpreadsheet::safeCell(...), $row), escape: '');
                    }
                    fclose($output);
                }, "{$filename}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
            }

            return Excel::download(new ArrayTableExport(
                $sheet,
                $payload['title'],
                $payload['quantityColumnIndexes'] ?? [],
                literalStrings: $payload['literalStrings'] ?? false,
            ), "{$filename}.xlsx");
        }

        return Pdf::loadView('exports.table', $payload)
            ->setPaper('a4', 'landscape')
            ->download("{$filename}.pdf");
    }

    private function exportValue(mixed $value): string|int|float
    {
        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }

        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return is_numeric($value) ? (float) $value : (string) $value;
    }

    private function formatFilters(array $filters): string
    {
        return collect($filters)
            ->reject(fn ($value) => $value === null || $value === '' || $value === 'all')
            ->map(fn ($value, $key) => "{$key}: {$value}")
            ->implode(' | ');
    }

    private function dateRange(string $startDate, string $endDate, string $timezone): array
    {
        return [
            Carbon::parse($startDate, $timezone)->startOfDay()->utc(),
            Carbon::parse($endDate, $timezone)->endOfDay()->utc(),
        ];
    }

}
