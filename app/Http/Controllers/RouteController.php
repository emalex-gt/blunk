<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\PreSale;
use App\Models\PreSaleItem;
use App\Models\Product;
use App\Models\RouteDeliveryBatchPreSale;
use App\Models\RoutePreSaleCollection;
use App\Models\RouteVisit;
use App\Models\RouteWorkDay;
use App\Models\RouteZone;
use App\Models\RouteZoneCustomer;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\TenantSetting;
use App\Models\TenantFelSetting;
use App\Models\User;
use App\Support\BranchInventory;
use App\Support\Credits;
use App\Support\CustomerIdentity;
use App\Support\GuatemalaCustomerIdentityPolicy;
use App\Support\GuatemalaNitCustomerResolver;
use App\Support\GuatemalaLocations;
use App\Support\IdempotencyService;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\Inventory\StockReservationService;
use App\Support\Inventory\DraftReservationLease;
use App\Support\ManualPricePolicy;
use App\Support\Permissions;
use App\Support\PriceLists;
use App\Support\RouteWorkDayCompletion;
use App\Support\StockAvailability;
use App\Services\Routes\RoutePreSalePreparationService;
use App\Services\Routes\RoutePreSaleFelEligibilityService;
use App\Services\Routes\RoutePreSaleFelAvailabilityService;
use App\Services\Routes\RoutePreSalePaymentMethodPolicy;
use App\Services\Routes\RouteWorkDayVisitClosureService;
use App\Services\Routes\RouteCashOperationGuard;
use App\Services\Routes\RoutePostConversionCollectionReader;
use App\Services\Routes\RouteBranchCollectionSettingsService;
use App\Services\Routes\RoutePreSaleCollectionService;
use App\Services\BranchAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RouteController extends Controller
{
    public function zones(Request $request): Response
    {
        $businessId = currentBusinessId();
        $authorizedBranchIds = $this->authorizedBranchIds($request, $businessId);

        $zones = RouteZone::query()
            ->where('business_id', $businessId)
            ->whereIn('branch_id', $authorizedBranchIds)
            ->with(['branch:id,name', 'assignedUser:id,name'])
            ->withCount(['zoneCustomers as active_customers_count' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('name')
            ->get();

        return Inertia::render('Routes/Zones/Index', [
            'zones' => $zones,
            'branches' => app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId),
            'sellers' => User::query()
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'current_branch_id']),
        ]);
    }

    public function storeZone(Request $request): RedirectResponse
    {
        $data = $this->validateZone($request);
        RouteZone::query()->create(['business_id' => currentBusinessId(), ...$data]);

        return back()->with('success', 'Zona creada.');
    }

    public function updateZone(Request $request, RouteZone $zone): RedirectResponse
    {
        $this->authorizeBusiness($zone);
        $zone->update($this->validateZone($request));

        return back()->with('success', 'Zona actualizada.');
    }

    public function zoneCustomers(Request $request, RouteZone $zone): Response
    {
        $this->authorizeBusiness($zone);
        $businessId = currentBusinessId();
        $search = $request->string('search')->toString();

        return Inertia::render('Routes/Zones/Customers', [
            'zone' => $zone->load(['branch:id,name,department,municipality', 'assignedUser:id,name']),
            'assignments' => RouteZoneCustomer::query()
                ->where('business_id', $businessId)
                ->where('route_zone_id', $zone->id)
                ->with('customer:id,name,commercial_name,contact_name,doc_type,doc_number,address,address_reference,department,municipality,phone,name_locked,tax_lookup_verified_at')
                ->orderByRaw('visit_order IS NULL, visit_order')
                ->orderBy('id')
                ->get(),
            'availableCustomers' => Customer::query()
                ->where('business_id', $businessId)
                ->when($search, function ($query) use ($search) {
                    $query->where(function ($query) use ($search) {
                        $query->where('name', 'ilike', "%{$search}%")
                            ->orWhere('commercial_name', 'ilike', "%{$search}%")
                            ->orWhere('doc_number', 'ilike', "%{$search}%")
                            ->orWhere('phone', 'ilike', "%{$search}%")
                            ->orWhere('address', 'ilike', "%{$search}%")
                            ->orWhere('department', 'ilike', "%{$search}%")
                            ->orWhere('municipality', 'ilike', "%{$search}%");
                    });
                })
                ->orderBy('name')
                ->limit(25)
                ->get(['id', 'name', 'commercial_name', 'doc_type', 'doc_number', 'address', 'address_reference', 'department', 'municipality', 'phone']),
            'filters' => ['search' => $search],
        ]);
    }

    public function storeZoneCustomer(Request $request, RouteZone $zone): RedirectResponse
    {
        $this->authorizeBusiness($zone);
        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'visit_order' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string'],
        ]);

        $customer = Customer::query()
            ->where('business_id', currentBusinessId())
            ->findOrFail($data['customer_id']);

        RouteZoneCustomer::query()->updateOrCreate(
            [
                'route_zone_id' => $zone->id,
                'customer_id' => $customer->id,
            ],
            [
                'business_id' => currentBusinessId(),
                'visit_order' => $data['visit_order'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_active' => true,
            ],
        );

        return back()->with('success', 'Cliente asignado a la zona.');
    }

    public function createZoneCustomer(Request $request, RouteZone $zone): RedirectResponse
    {
        $this->authorizeBusiness($zone);
        $zone->loadMissing('branch');

        $data = $this->validateRouteCustomer($request);
        $result = DB::transaction(function () use ($data, $zone) {
            $customerResult = $this->findOrCreateRouteCustomer($data, $zone->branch);
            /** @var Customer $customer */
            $customer = $customerResult['customer'];
            $assignment = $this->assignCustomerToZone($zone, $customer, $data['notes'] ?? null);

            $this->createMissingVisitsForOpenZoneWorkDays($zone, $customer, $assignment);

            return $customerResult;
        });

        $message = $result['created']
            ? 'Cliente creado y asignado a la zona.'
            : 'El cliente ya existía y fue asignado a la zona.';

        return back()->with('success', $message);
    }

    public function updateZoneCustomer(Request $request, RouteZone $zone, RouteZoneCustomer $assignment): RedirectResponse
    {
        $this->authorizeBusiness($zone);
        abort_unless((int) $assignment->route_zone_id === (int) $zone->id && (int) $assignment->business_id === currentBusinessId(), 403);

        $data = $request->validate([
            'visit_order' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ]);

        $assignment->update($data);

        return back()->with('success', 'Orden de visita actualizado.');
    }

    public function updateZoneCustomerDetails(Request $request, RouteZone $zone, RouteZoneCustomer $assignment): RedirectResponse
    {
        $this->authorizeBusiness($zone);
        abort_unless((int) $assignment->route_zone_id === (int) $zone->id && (int) $assignment->business_id === currentBusinessId(), 403);
        $assignment->loadMissing('customer');
        abort_unless((int) $assignment->customer->business_id === currentBusinessId(), 403);

        $data = $this->validateRouteCustomer($request, requireAnyName: true, existingCustomer: $assignment->customer);
        $this->updateCustomerFromRouteData($assignment->customer, $data, allowFiscalFields: true);

        if (array_key_exists('notes', $data)) {
            $assignment->update(['notes' => $data['notes'] !== '' ? $data['notes'] : null]);
        }

        return back()->with('success', 'Cliente actualizado correctamente.');
    }

    public function destroyZoneCustomer(RouteZone $zone, RouteZoneCustomer $assignment): RedirectResponse
    {
        $this->authorizeBusiness($zone);
        abort_unless((int) $assignment->route_zone_id === (int) $zone->id && (int) $assignment->business_id === currentBusinessId(), 403);
        $assignment->delete();

        return back()->with('success', 'Cliente removido de la zona.');
    }

    public function closedWorkDays(Request $request): Response
    {
        $businessId = currentBusinessId();
        $activeBranchId = (int) BranchInventory::activeBranch($businessId)->id;
        $dateFrom = $request->date('date_from')?->startOfDay();
        $dateTo = $request->date('date_to')?->endOfDay();
        $status = $request->string('status')->toString();
        $status = in_array($status, ['closed', 'completed'], true) ? $status : '';
        $search = trim((string) $request->query('search', ''));
        $branchId = $request->filled('branch_id')
            ? Branch::query()->where('business_id', $businessId)->whereKey($request->integer('branch_id'))->value('id')
            : null;
        $sellerId = $request->filled('seller_id')
            ? User::query()->where('business_id', $businessId)->whereKey($request->integer('seller_id'))->value('id')
            : null;
        $zoneId = $request->filled('zone_id')
            ? RouteZone::query()->where('business_id', $businessId)->whereKey($request->integer('zone_id'))->value('id')
            : null;

        $query = RouteWorkDay::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $activeBranchId)
            ->where('status', 'closed')
            ->with(['branch:id,name', 'zone:id,name', 'seller:id,name'])
            ->select('route_work_days.*')
            ->selectSub(function ($query) use ($businessId) {
                $query->from('pre_sales')
                    ->selectRaw('COALESCE(SUM(total), 0)')
                    ->whereColumn('pre_sales.route_work_day_id', 'route_work_days.id')
                    ->where('pre_sales.business_id', $businessId)
                    ->whereNotIn('pre_sales.status', [PreSale::STATUS_DRAFT, PreSale::STATUS_CANCELLED]);
            }, 'pre_sales_total')
            ->withCount([
                'visits as total_clients_count',
                'visits as visited_clients_count' => fn ($query) => $query->where('status', '!=', 'pending'),
                'visits as with_pre_sale_count' => fn ($query) => $query->where('status', 'with_pre_sale'),
                'visits as without_sale_count' => fn ($query) => $query->where('status', 'without_sale'),
                'visits as pending_clients_count' => fn ($query) => $query->where('status', 'pending'),
                'preSales as pre_sales_count' => fn ($query) => $query->where('status', '!=', PreSale::STATUS_DRAFT),
            ])
            ->latest('work_date')
            ->latest('closed_at')
            ->latest('id');

        $query->when($request->filled('branch_id') && $branchId !== $activeBranchId, fn ($query) => $query->whereRaw('1 = 0'));
        $query->when($request->filled('seller_id'), fn ($query) => $sellerId ? $query->where('seller_id', $sellerId) : $query->whereRaw('1 = 0'));
        $query->when($request->filled('zone_id'), fn ($query) => $zoneId ? $query->where('route_zone_id', $zoneId) : $query->whereRaw('1 = 0'));
        $query->when($dateFrom, fn ($query) => $query->where('work_date', '>=', $dateFrom->toDateString()));
        $query->when($dateTo, fn ($query) => $query->where('work_date', '<=', $dateTo->toDateString()));
        $query->when($status === 'completed', fn ($query) => $query->whereNotNull('completed_at'));
        $query->when($status === 'closed', fn ($query) => $query->whereNull('completed_at'));
        $query->when($search !== '', function ($query) use ($search) {
            $query->where(function ($query) use ($search) {
                $query->whereHas('seller', fn ($query) => $query->where('name', 'ilike', "%{$search}%"))
                    ->orWhereHas('zone', fn ($query) => $query->where('name', 'ilike', "%{$search}%"));
            });
        });

        $workDays = $query->paginate(25)
            ->withQueryString()
            ->through(fn (RouteWorkDay $workDay) => [
                'id' => $workDay->id,
                'work_date' => $workDay->work_date?->toDateString(),
                'status' => $workDay->status,
                'closed_at' => $workDay->closed_at?->toIso8601String(),
                'completed_at' => $workDay->completed_at?->toIso8601String(),
                'total_clients_count' => (int) $workDay->total_clients_count,
                'visited_clients_count' => (int) $workDay->visited_clients_count,
                'pre_sales_count' => (int) $workDay->pre_sales_count,
                'without_sale_count' => (int) $workDay->without_sale_count,
                'pre_sales_total' => (float) $workDay->pre_sales_total,
                'branch' => $workDay->branch,
                'zone' => $workDay->zone,
                'seller' => $workDay->seller,
            ]);

        return Inertia::render('Routes/WorkDays/ClosedIndex', [
            'workDays' => $workDays,
            'filters' => [
                'date_from' => $request->query('date_from', ''),
                'date_to' => $request->query('date_to', ''),
                'branch_id' => $request->query('branch_id', ''),
                'zone_id' => $request->query('zone_id', ''),
                'seller_id' => $request->query('seller_id', ''),
                'status' => $status,
                'search' => $search,
            ],
            'branches' => app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId)->map->only(['id', 'name'])->values(),
            'sellers' => User::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'zones' => RouteZone::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function showWorkDay(Request $request, RouteWorkDay $workDay): Response
    {
        abort_unless((int) $workDay->business_id === currentBusinessId(), 403);
        $this->authorizeBranch($request, (int) $workDay->branch_id);

        abort_unless((int) $workDay->branch_id === (int) BranchInventory::activeBranch(currentBusinessId())->id, 403);

        $businessId = currentBusinessId();
        $invoiceOptions = $this->routePreSaleInvoiceOptions($businessId, $request->user());
        $routeSettings = TenantSetting::query()->where('business_id', $businessId)->first();
        $activeBranchId = BranchInventory::activeBranch($businessId)->id;
        $preparableCount = PreSale::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $workDay->branch_id)
            ->where('route_work_day_id', $workDay->id)
            ->whereIn('status', [PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING])
            ->count();
        $deliverableCount = PreSale::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $workDay->branch_id)
            ->where('route_work_day_id', $workDay->id)
            ->where('status', PreSale::STATUS_PICKED)
            ->whereNull('converted_sale_id')
            ->count();
        $routeCash = app(RouteCashOperationGuard::class)->status($businessId, (int) $workDay->branch_id);
        $workDay->load(['branch:id,name', 'zone:id,name', 'seller:id,name', 'completedBy:id,name']);

        $summary = [
            'total_clients' => RouteVisit::query()->where('business_id', $businessId)->where('route_work_day_id', $workDay->id)->count(),
            'visited' => RouteVisit::query()->where('business_id', $businessId)->where('route_work_day_id', $workDay->id)->where('status', '!=', 'pending')->count(),
            'with_pre_sale' => RouteVisit::query()->where('business_id', $businessId)->where('route_work_day_id', $workDay->id)->where('status', 'with_pre_sale')->count(),
            'without_sale' => RouteVisit::query()->where('business_id', $businessId)->where('route_work_day_id', $workDay->id)->where('status', 'without_sale')->count(),
            'pending' => RouteVisit::query()->where('business_id', $businessId)->where('route_work_day_id', $workDay->id)->where('status', 'pending')->count(),
            'pre_sales_total' => (float) PreSale::query()
                ->where('business_id', $businessId)
                ->where('route_work_day_id', $workDay->id)
                ->whereNotIn('status', [PreSale::STATUS_DRAFT, PreSale::STATUS_CANCELLED])
                ->sum('total'),
            'prepared_total' => (float) PreSale::query()
                ->where('business_id', $businessId)
                ->where('route_work_day_id', $workDay->id)
                ->whereIn('status', [PreSale::STATUS_PICKED, PreSale::STATUS_CONVERTED])
                ->sum('total'),
            'converted_total' => (float) PreSale::query()
                ->where('business_id', $businessId)
                ->where('route_work_day_id', $workDay->id)
                ->where('status', PreSale::STATUS_CONVERTED)
                ->sum('total'),
        ];

        $preSales = PreSale::query()
            ->where('business_id', $businessId)
            ->where('route_work_day_id', $workDay->id)
            ->with(['customer:id,name,commercial_name,contact_name,doc_number', 'seller:id,name', 'zone:id,name', 'branch:id,name', 'workDay:id,work_date,status,completed_at'])
            ->select('pre_sales.*')
            ->selectSub(function ($query) use ($businessId) {
                $query->from('stock_reservations')
                    ->selectRaw('COALESCE(SUM(quantity), 0)')
                    ->whereColumn('stock_reservations.source_id', 'pre_sales.id')
                    ->where('stock_reservations.business_id', $businessId)
                    ->where('stock_reservations.source_type', 'pre_sale')
                    ->where('stock_reservations.status', 'active');
            }, 'reserved_quantity_total')
            ->selectSub(function ($query) {
                $query->from('pre_sale_items')
                    ->selectRaw('COALESCE(SUM(picked_quantity), 0)')
                    ->whereColumn('pre_sale_items.pre_sale_id', 'pre_sales.id');
            }, 'picked_quantity_total')
            ->withCount('items')
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $collectionResponsibility = $routeSettings?->route_collection_responsibility === 'delivery_agent' ? 'delivery_agent' : 'pre_seller';
        $deliverablePreSales = PreSale::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $workDay->branch_id)
            ->where('route_work_day_id', $workDay->id)
            ->where('status', PreSale::STATUS_PICKED)
            ->whereNull('converted_sale_id')
            ->with([
                'customer:id,name,commercial_name,contact_name,doc_type,doc_number,is_final_consumer,tax_lookup_verified_at,name_locked',
                'collections' => fn ($query) => $query->whereIn('status', ['captured', 'linked']),
            ])
            ->get();
        $eligibilityService = app(RoutePreSaleFelEligibilityService::class);
        $paymentMethods = [];
        $missingPaymentMethodIds = [];
        $missingCollectionIds = [];
        $notEligible = [];

        foreach ($deliverablePreSales as $deliverablePreSale) {
            $paymentMethod = $deliverablePreSale->agreed_payment_method;

            if (! $paymentMethod) {
                $missingPaymentMethodIds[] = $deliverablePreSale->id;
            } else {
                $paymentMethods[$paymentMethod] ??= ['count' => 0, 'total' => 0.0];
                $paymentMethods[$paymentMethod]['count']++;
                $paymentMethods[$paymentMethod]['total'] += (float) $deliverablePreSale->total;
            }
            if ($collectionResponsibility === 'pre_seller' && $deliverablePreSale->collections->isEmpty()) {
                $missingCollectionIds[] = $deliverablePreSale->id;
            }

            $eligibility = $eligibilityService->evaluate($deliverablePreSale);

            if (! $eligibility['eligible']) {
                $notEligible[] = [
                    'pre_sale_id' => $deliverablePreSale->id,
                    'reason_code' => $eligibility['reason_code'],
                    'reason' => $eligibility['reason'],
                ];
            }
        }

        $invoicingMode = in_array($routeSettings?->route_pre_sale_invoicing_mode, ['automatic', 'automatic_all'], true) ? 'automatic_all' : 'manual';
        $felAvailability = $invoicingMode === 'automatic_all'
            ? app(RoutePreSaleFelAvailabilityService::class)->evaluate(Business::query()->findOrFail($businessId), $workDay->branch)
            : null;
        $requiresFelEligibleCustomer = (bool) ($routeSettings?->route_pre_sale_require_fel_eligible_customer ?? false);
        $deliveryBlockingReason = ! $routeCash['is_open']
            ? RouteCashOperationGuard::MESSAGE
            : ($deliverablePreSales->isEmpty()
                ? 'No hay preventas preparadas para entregar.'
                : ($missingPaymentMethodIds !== []
                    ? 'Todas las preventas preparadas deben tener un método de pago acordado.'
                    : ($missingCollectionIds !== []
                        ? 'Debe registrar el cobro completo de cada preventa antes de entregar.'
                    : ($requiresFelEligibleCustomer && $notEligible !== []
                        ? 'Hay preventas sin cliente apto para FEL. Corrige los datos fiscales antes de generar comprobantes.'
                        : null))));
        $canDeliverAll = Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_PICK)
            && (int) $workDay->branch_id === (int) $activeBranchId
            && $deliveryBlockingReason === null;
        $deliveryPreview = [
            'count' => $deliverablePreSales->count(),
            'total' => round((float) $deliverablePreSales->sum('total'), 2),
            'payment_methods' => $paymentMethods,
            'missing_payment_method' => ['count' => count($missingPaymentMethodIds), 'pre_sale_ids' => $missingPaymentMethodIds],
            'missing_collection' => ['count' => count($missingCollectionIds), 'pre_sale_ids' => $missingCollectionIds],
            'collection_responsibility' => $collectionResponsibility,
            'fel' => [
                'not_eligible_count' => count($notEligible),
                'not_eligible' => $notEligible,
                'availability' => $felAvailability,
            ],
            'cash' => $routeCash,
            'blocking_reason' => $deliveryBlockingReason,
        ];
        return Inertia::render('Routes/WorkDays/Show', [
            'workDay' => [
                'id' => $workDay->id,
                'work_date' => $workDay->work_date?->toDateString(),
                'status' => $workDay->status,
                'started_at' => $workDay->started_at?->toIso8601String(),
                'closed_at' => $workDay->closed_at?->toIso8601String(),
                'completed_at' => $workDay->completed_at?->toIso8601String(),
                'completed_by' => $workDay->completedBy,
                'branch' => $workDay->branch,
                'zone' => $workDay->zone,
                'seller' => $workDay->seller,
                'summary' => $summary,
            ],
            'preSales' => $preSales,
            'canInvoice' => $routeCash['is_open'] && $this->canInvoiceRoutePreSales($request->user(), $invoiceOptions),
            'activeBranchId' => $activeBranchId,
            'routeCash' => $routeCash,
            'preparation' => [
                'can_prepare_all' => Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_PICK)
                    && (int) $workDay->branch_id === (int) $activeBranchId
                    && $routeCash['is_open']
                    && $preparableCount > 0,
                'preparable_count' => $preparableCount,
                'stock_deduction_timing' => $routeSettings?->route_pre_sale_stock_deduction_timing === 'picking' ? 'picking' : 'invoice',
                'invoicing_mode' => in_array($routeSettings?->route_pre_sale_invoicing_mode, ['automatic', 'automatic_all'], true) ? 'automatic_all' : 'manual',
            ],
            'delivery' => [
                'can_deliver_all' => $canDeliverAll,
                'deliverable_count' => $deliverableCount,
                'invoicing_mode' => $invoicingMode,
                'fel_automation_enabled' => (bool) config('fel.route_automation_enabled'),
                'collection_responsibility' => $collectionResponsibility,
                'preview' => $deliveryPreview,
            ],
        ]);
    }

    public function preSales(Request $request): Response
    {
        $businessId = currentBusinessId();
        $invoiceOptions = $this->routePreSaleInvoiceOptions($businessId, $request->user());
        $status = $request->string('status')->toString();
        $status = in_array($status, ['draft', 'submitted', 'processing', 'picked', 'converted', 'cancelled'], true) ? $status : null;
        $dateFrom = $request->date('date_from')?->startOfDay();
        $dateTo = $request->date('date_to')?->endOfDay();
        $branchId = $request->filled('branch_id')
            ? Branch::query()->where('business_id', $businessId)->whereKey($request->integer('branch_id'))->value('id')
            : null;
        $sellerId = $request->filled('seller_id')
            ? User::query()->where('business_id', $businessId)->whereKey($request->integer('seller_id'))->value('id')
            : null;
        $zoneId = $request->filled('zone_id')
            ? RouteZone::query()->where('business_id', $businessId)->whereKey($request->integer('zone_id'))->value('id')
            : null;
        $customerSearch = trim((string) $request->query('customer', ''));
        $productSearch = trim((string) $request->query('product_search', ''));
        $felStatus = $request->string('fel_status')->toString();
        $felStatus = in_array($felStatus, ['not_requested', 'pending', 'failed', 'unknown', 'certified'], true) ? $felStatus : null;
        $felEligibility = $request->string('fel_eligibility')->toString();
        $felEligibility = in_array($felEligibility, ['eligible', 'not_eligible'], true) ? $felEligibility : null;

        $activeBranchId = (int) BranchInventory::activeBranch($businessId)->id;
        $query = PreSale::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $activeBranchId)
            ->with([
                'customer:id,name,commercial_name,contact_name,doc_number',
                'seller:id,name',
                'zone:id,name',
                'branch:id,name',
                'workDay:id,work_date,status',
                'convertedSale:id,business_id,status,certification_status,electronic_document_id',
                'convertedSale.routeOperationReturn:id,sale_id,status,reason,completed_at',
                'convertedSale.electronicDocument:id,sale_id,status',
            ])
            ->select('pre_sales.*')
            ->selectSub(function ($query) use ($businessId) {
                $query->from('stock_reservations')
                    ->selectRaw('COALESCE(SUM(quantity), 0)')
                    ->whereColumn('stock_reservations.source_id', 'pre_sales.id')
                    ->where('stock_reservations.business_id', $businessId)
                    ->where('stock_reservations.source_type', 'pre_sale')
                    ->where('stock_reservations.status', 'active');
            }, 'reserved_quantity_total')
            ->selectSub(function ($query) {
                $query->from('pre_sale_items')
                    ->selectRaw('COALESCE(SUM(picked_quantity), 0)')
                    ->whereColumn('pre_sale_items.pre_sale_id', 'pre_sales.id');
            }, 'picked_quantity_total')
            ->withCount('items')
            ->latest('submitted_at')
            ->latest('id');

        $query->when($status, fn ($query) => $query->where('status', $status));
        $query->when(! $status, fn ($query) => $query->whereIn('status', ['submitted', 'processing', 'picked']));
        $query->when($request->filled('branch_id') && $branchId !== $activeBranchId, fn ($query) => $query->whereRaw('1 = 0'));
        $query->when($request->filled('seller_id'), fn ($query) => $sellerId ? $query->where('seller_id', $sellerId) : $query->whereRaw('1 = 0'));
        $query->when($request->filled('zone_id'), fn ($query) => $zoneId ? $query->where('route_zone_id', $zoneId) : $query->whereRaw('1 = 0'));
        $query->when($dateFrom, fn ($query) => $query->where('created_at', '>=', $dateFrom));
        $query->when($dateTo, fn ($query) => $query->where('created_at', '<=', $dateTo));
        $query->when($customerSearch !== '', function ($query) use ($businessId, $customerSearch) {
            $query->whereHas('customer', fn ($query) => $query
                ->where('business_id', $businessId)
                ->where(function ($query) use ($customerSearch) {
                    $query->where('name', 'ilike', "%{$customerSearch}%")
                        ->orWhere('commercial_name', 'ilike', "%{$customerSearch}%")
                        ->orWhere('contact_name', 'ilike', "%{$customerSearch}%")
                        ->orWhere('doc_number', 'ilike', "%{$customerSearch}%");
                }));
        });
        $query->when($productSearch !== '', function ($query) use ($businessId, $productSearch) {
            $query->whereHas('items.product', fn ($query) => $query
                ->where('business_id', $businessId)
                ->where(function ($query) use ($productSearch) {
                    $query->where('name', 'ilike', "%{$productSearch}%")
                        ->orWhere('code', 'ilike', "%{$productSearch}%")
                        ->orWhere('barcode', 'ilike', "%{$productSearch}%");
                }));
        });
        $query->when($felStatus === 'not_requested', fn ($query) => $query
            ->where('status', PreSale::STATUS_CONVERTED)
            ->whereDoesntHave('convertedSale.electronicDocument'));
        $query->when($felStatus && $felStatus !== 'not_requested', fn ($query) => $query
            ->whereHas('convertedSale.electronicDocument', fn ($document) => $document->where('status', $felStatus)));
        $query->when($felEligibility, fn ($query) => $query->where('fel_eligibility_status', $felEligibility));

        $preSales = $query->paginate(25)
            ->withQueryString()
            ->through(function (PreSale $preSale) {
                $payload = $preSale->toArray();
                $payload['fel_status'] = $this->routePreSaleFelState($preSale->convertedSale)['status'];
                $payload['operational_status'] = $preSale->convertedSale?->routeOperationReturn ? 'operation_returned' : ($preSale->convertedSale?->status === 'cancelled' ? 'operation_cancelled' : $preSale->status);
                $payload['fel_eligibility'] = app(RoutePreSaleFelEligibilityService::class)->evaluate($preSale);

                return $payload;
            });

        $routeCash = app(RouteCashOperationGuard::class)->status($businessId, (int) $activeBranchId);
        return Inertia::render('Routes/PreSales/Index', [
            'preSales' => $preSales,
            'filters' => [
                'status' => $status ?? '',
                'branch_id' => $request->query('branch_id', ''),
                'seller_id' => $request->query('seller_id', ''),
                'zone_id' => $request->query('zone_id', ''),
                'date_from' => $request->query('date_from', ''),
                'date_to' => $request->query('date_to', ''),
                'customer' => $customerSearch,
                'product_search' => $productSearch,
                'fel_status' => $felStatus ?? '',
                'fel_eligibility' => $felEligibility ?? '',
            ],
            'branches' => app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId)->map->only(['id', 'name'])->values(),
            'sellers' => User::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'zones' => RouteZone::query()->where('business_id', $businessId)->orderBy('name')->get(['id', 'name']),
            'canInvoice' => $routeCash['is_open'] && $this->canInvoiceRoutePreSales($request->user(), $invoiceOptions),
            'activeBranchId' => $activeBranchId,
            'routeCash' => $routeCash,
        ]);
    }

    public function showPreSale(PreSale $preSale): Response
    {
        abort_unless((int) $preSale->business_id === currentBusinessId(), 403);
        $this->authorizeBranch(request(), (int) $preSale->branch_id);
        abort_unless((int) $preSale->branch_id === (int) BranchInventory::activeBranch(currentBusinessId())->id, 403);
        abort_unless(Permissions::userHas(request()->user(), Permissions::ROUTES_PRE_SALES_ADMIN_VIEW), 403);

        $preSale->load([
            'branch:id,name',
            'zone:id,name',
            'seller:id,name',
            'processingUser:id,name',
            'pickedBy:id,name',
            'convertedBy:id,name',
            'convertedSale:id,business_id,business_number,document_type,total,status,payment_status,amount_paid,payment_method,certification_status,fel_uuid,electronic_document_id',
            'convertedSale.electronicDocument:id,sale_id,status,error_message,uuid,certification_date',
            'convertedSale.routeOperationReturn:id,sale_id,status,reason,goods_received_at,completed_at',
            'customer:id,name,commercial_name,contact_name,doc_number,address,address_reference,phone',
            'workDay:id,work_date,status,started_at,closed_at',
            'visit:id,status,visit_order,no_sale_reason,no_sale_note,started_at,finished_at',
            'items.product:id,business_id,name,code,barcode,image_url,allow_decimal_quantity',
            'collections' => fn ($query) => $query->whereIn('status', ['captured', 'linked'])->with(['collectedBy:id,name', 'recordedBy:id,name']),
        ]);

        $productIds = $preSale->items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $stockBreakdown = StockAvailability::getBreakdownForProducts((int) $preSale->business_id, (int) $preSale->branch_id, $productIds);
        $reservedByItem = DB::table('stock_reservations')
            ->where('business_id', $preSale->business_id)
            ->where('branch_id', $preSale->branch_id)
            ->where('source_type', 'pre_sale')
            ->where('source_id', $preSale->id)
            ->where('status', 'active')
            ->groupBy('source_item_id')
            ->selectRaw('source_item_id, COALESCE(SUM(quantity), 0) as quantity')
            ->pluck('quantity', 'source_item_id');
        $tenantSettings = TenantSetting::query()->where('business_id', $preSale->business_id)->first();
        $felSettings = TenantFelSetting::query()->where('business_id', $preSale->business_id)->first();
        $business = Business::query()->findOrFail($preSale->business_id);
        $invoiceOptions = $this->routePreSaleInvoiceOptions(
            (int) $preSale->business_id,
            request()->user(),
            $business,
            $tenantSettings,
            $felSettings,
        );
        $felEligibility = app(RoutePreSaleFelEligibilityService::class)->evaluate($preSale);
        $felAvailability = app(RoutePreSaleFelAvailabilityService::class)->evaluate($business, $preSale->branch);
        $routeCash = app(RouteCashOperationGuard::class)->status((int) $preSale->business_id, (int) $preSale->branch_id);
        $liveCollectionResponsibility = $tenantSettings?->route_collection_responsibility === 'delivery_agent' ? 'delivery_agent' : 'pre_seller';
        $historicalBatchEntry = $preSale->converted_sale_id
            ? RouteDeliveryBatchPreSale::query()
                ->where('pre_sale_id', $preSale->id)
                ->where('sale_id', $preSale->converted_sale_id)
                ->whereHas('batch', fn ($query) => $query
                    ->where('business_id', $preSale->business_id)
                    ->where('branch_id', $preSale->branch_id))
                ->with('batch:id,business_id,branch_id,collection_workflow_mode_snapshot,collection_responsibility_snapshot')
                ->first()
            : null;
        $historicalWorkflow = $historicalBatchEntry?->batch?->collection_workflow_mode_snapshot;
        $collectionResponsibility = $historicalBatchEntry?->batch?->collection_responsibility_snapshot ?? $liveCollectionResponsibility;
        $collectionMessage = match (true) {
            $historicalWorkflow === 'per_order_collection' && $collectionResponsibility === 'pre_seller' => 'Pendiente de cobro por el prevendedor.',
            $historicalWorkflow === 'per_order_collection' && $collectionResponsibility === 'delivery_agent' => 'El cobro se registrará durante la entrega.',
            $historicalWorkflow === 'immediate_paid' => null,
            $collectionResponsibility === 'delivery_agent' => 'El cobro se registrará durante la entrega.',
            default => null,
        };
        $activeCollection = $preSale->collections->first();
        if ($activeCollection || $preSale->convertedSale?->payment_status === 'paid' || $preSale->convertedSale?->routeOperationReturn) {
            $collectionMessage = null;
        }
        $actor = request()->user();
        $canOverrideCollection = Permissions::userHas($actor, Permissions::ROUTES_COLLECTIONS_OVERRIDE);
        $requiresCollectionOverride = (int) $preSale->seller_id !== (int) $actor->id;
        $canRegisterCollection = $collectionResponsibility === 'pre_seller'
            && $routeCash['is_open']
            && $activeCollection === null
            && (! $requiresCollectionOverride || $canOverrideCollection)
            && in_array($preSale->status, [PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING, PreSale::STATUS_PICKED], true);
        $collectionStatus = $activeCollection?->status ?? ($collectionResponsibility === 'delivery_agent' ? 'pending_delivery_collection' : 'pending_collection');
        $collectionPayload = $activeCollection ? [
            'amount' => (float) $activeCollection->amount, 'payment_method' => $activeCollection->payment_method,
            'reference' => $activeCollection->reference, 'collected_by' => $activeCollection->collectedBy,
            'recorded_by' => $activeCollection->recordedBy, 'collected_at' => $activeCollection->collected_at?->toIso8601String(),
            'custody_status' => $activeCollection->custody_status,
        ] : null;
        $convertedSalePayload = $preSale->convertedSale ? [
            'id' => $preSale->convertedSale->id,
            'business_number' => $preSale->convertedSale->business_number,
            'document_type' => $preSale->convertedSale->document_type,
            'total' => (float) $preSale->convertedSale->total,
            'payment_status' => $preSale->convertedSale->payment_status,
            'amount_paid' => (float) $preSale->convertedSale->amount_paid,
            'payment_method' => $preSale->convertedSale->payment_method,
            'status' => $preSale->convertedSale->status,
            'operation_return' => $preSale->convertedSale->routeOperationReturn ? [
                'status' => $preSale->convertedSale->routeOperationReturn->status,
                'reason' => $preSale->convertedSale->routeOperationReturn->reason,
                'goods_received_at' => $preSale->convertedSale->routeOperationReturn->goods_received_at?->toIso8601String(),
                'completed_at' => $preSale->convertedSale->routeOperationReturn->completed_at?->toIso8601String(),
            ] : null,
        ] : null;

        return Inertia::render('Routes/PreSales/Show', [
            'canEditClosedPreSale' => Permissions::userHas(request()->user(), Permissions::ROUTES_PRE_SALES_EDIT)
                && $preSale->canEditBeforePreparation($preSale->workDay?->status),
            'preSale' => [
                'id' => $preSale->id,
                'status' => $preSale->status,
                'operational_status' => $preSale->convertedSale?->routeOperationReturn ? 'operation_returned' : ($preSale->convertedSale?->status === 'cancelled' ? 'operation_cancelled' : $preSale->status),
                'created_at' => $preSale->created_at?->toIso8601String(),
                'submitted_at' => $preSale->submitted_at?->toIso8601String(),
                'processing_started_at' => $preSale->processing_started_at?->toIso8601String(),
                'processing_user' => $preSale->processingUser,
                'picked_at' => $preSale->picked_at?->toIso8601String(),
                'picked_by' => $preSale->pickedBy,
                'converted_at' => $preSale->converted_at?->toIso8601String(),
                'converted_by' => $preSale->convertedBy,
                'converted_sale' => $convertedSalePayload,
                'fel' => $this->routePreSaleFelState($preSale->convertedSale),
                'fel_eligibility' => $felEligibility,
                'fel_availability' => $felAvailability,
                'cancelled_at' => $preSale->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $preSale->cancellation_reason,
                'cancellation_note' => $preSale->cancellation_note,
                'notes' => $preSale->notes,
                'payment_method' => $preSale->payment_method,
                'agreed_payment_method' => $preSale->agreed_payment_method,
                'collection_responsibility' => $collectionResponsibility,
                'collection_message' => $collectionMessage,
                'collection_status' => $collectionStatus,
                'collection' => $collectionPayload,
                'subtotal' => (float) $preSale->subtotal,
                'discount_total' => (float) $preSale->discount_total,
                'total' => (float) $preSale->total,
                'prepared_total' => round((float) $preSale->items->sum(function ($item) {
                    $picked = ProductQuantityPolicy::canonical($item->picked_quantity ?? 0);
                    $quantity = ProductQuantityPolicy::canonical($item->quantity);
                    if (ProductQuantityPolicy::compare($quantity, '0') <= 0) {
                        return 0;
                    }

                    $subtotal = bcmul(number_format((float) $item->unit_price, 2, '.', ''), $picked, ProductQuantityPolicy::SCALE + 2);
                    $discount = bcmul(
                        bcdiv(number_format((float) $item->discount, 2, '.', ''), $quantity, ProductQuantityPolicy::SCALE + 2),
                        $picked,
                        ProductQuantityPolicy::SCALE + 2,
                    );

                    return max(0, round((float) bcsub($subtotal, $discount, ProductQuantityPolicy::SCALE + 2), 2));
                }), 2),
                'branch' => $preSale->branch,
                'zone' => $preSale->zone,
                'seller' => $preSale->seller,
                'customer' => $preSale->customer,
                'work_day' => $preSale->workDay,
                'visit' => $preSale->visit,
                'items' => $preSale->items->map(function ($item) use ($stockBreakdown, $reservedByItem) {
                    $breakdown = $stockBreakdown->get((int) $item->product_id, []);

                    return [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_code' => $item->product?->code ?: $item->product?->barcode,
                        'product_barcode' => $item->product?->barcode,
                        'product_name' => $item->product?->name,
                        'allow_decimal_quantity' => (bool) $item->product?->allow_decimal_quantity,
                        'quantity' => ProductQuantityPolicy::canonical($item->quantity),
                        'picked_quantity' => $item->picked_quantity !== null ? ProductQuantityPolicy::canonical($item->picked_quantity) : null,
                        'stock_deducted_quantity' => ProductQuantityPolicy::canonical($item->stock_deducted_quantity ?? 0),
                        'picking_note' => $item->picking_note,
                        'reserved_quantity' => ProductQuantityPolicy::canonical($reservedByItem[$item->id] ?? 0),
                        'unit_price' => (float) $item->unit_price,
                        'discount' => (float) $item->discount,
                        'total' => (float) $item->total,
                        'physical_stock' => ProductQuantityPolicy::canonical($breakdown['physical_stock'] ?? 0),
                        'reserved_total' => ProductQuantityPolicy::canonical($breakdown['reserved_total'] ?? 0),
                        'available_stock' => ProductQuantityPolicy::canonical($breakdown['available_stock'] ?? 0),
                    ];
                })->values(),
            ],
            'canInvoice' => $routeCash['is_open'] && $this->canInvoiceRoutePreSales(request()->user(), $invoiceOptions)
                && (int) BranchInventory::activeBranch((int) $preSale->business_id)->id === (int) $preSale->branch_id,
            'canCertifyFel' => $this->canCertifyRoutePreSaleFel($preSale, $invoiceOptions, $felEligibility),
            'canRegisterCollection' => $canRegisterCollection,
            'canOverrideCollection' => $canOverrideCollection,
            'requiresCollectionOverride' => $requiresCollectionOverride,
            'collectionResponsibility' => $collectionResponsibility,
            'collectionStatus' => $collectionStatus,
            'activeCollection' => $collectionPayload,
            'custodyStatus' => $collectionPayload['custody_status'] ?? null,
            'deliveryAgentCollectionMessage' => $collectionMessage,
            'collectionCollectors' => $canOverrideCollection
                ? User::query()->where('business_id', $preSale->business_id)->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'invoiceOptions' => $invoiceOptions,
            'stockDeductionTiming' => $tenantSettings?->route_pre_sale_stock_deduction_timing === 'picking' ? 'picking' : 'invoice',
            'routeCash' => $routeCash,
            'postConversionCollection' => ($postConversionCollection = app(RoutePostConversionCollectionReader::class)->contextForPreSale($preSale, $actor)) ? [
                ...$postConversionCollection,
                'can_collect' => Permissions::userHas($actor, Permissions::ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT),
                'can_override' => Permissions::userHas($actor, Permissions::ROUTES_COLLECTIONS_OVERRIDE),
                'can_reverse' => Permissions::userHas($actor, Permissions::ROUTES_POST_CONVERSION_COLLECTIONS_REVERSE),
                'collectors' => Permissions::userHas($actor, Permissions::ROUTES_COLLECTIONS_OVERRIDE)
                    ? User::query()->where('business_id', $preSale->business_id)->where('current_branch_id', $preSale->branch_id)->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                    : [],
            ] : null,
        ]);
    }

    public function pickPreSale(PreSale $preSale): Response
    {
        abort_unless((int) $preSale->business_id === currentBusinessId(), 403);
        abort_unless(Permissions::userHas(request()->user(), Permissions::ROUTES_PRE_SALES_PICK), 403);

        if (! in_array($preSale->status, [PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING], true)) {
            throw ValidationException::withMessages([
                'pre_sale' => 'La preventa cambió de estado. Actualiza la página e intenta de nuevo.',
            ]);
        }

        $preSale->load([
            'branch:id,name',
            'zone:id,name',
            'seller:id,name',
            'customer:id,name,commercial_name,contact_name,doc_number,address,address_reference,phone',
            'items.product:id,business_id,name,code,barcode,image_url,allow_decimal_quantity',
        ]);

        $productIds = $preSale->items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $stockBreakdown = StockAvailability::getBreakdownForProducts((int) $preSale->business_id, (int) $preSale->branch_id, $productIds);
        $reservedByItem = DB::table('stock_reservations')
            ->where('business_id', $preSale->business_id)
            ->where('branch_id', $preSale->branch_id)
            ->where('source_type', 'pre_sale')
            ->where('source_id', $preSale->id)
            ->where('status', 'active')
            ->groupBy('source_item_id')
            ->selectRaw('source_item_id, COALESCE(SUM(quantity), 0) as quantity')
            ->pluck('quantity', 'source_item_id');

        return Inertia::render('Routes/PreSales/Pick', [
            'preSale' => [
                'id' => $preSale->id,
                'status' => $preSale->status,
                'submitted_at' => $preSale->submitted_at?->toIso8601String(),
                'processing_started_at' => $preSale->processing_started_at?->toIso8601String(),
                'branch' => $preSale->branch,
                'zone' => $preSale->zone,
                'seller' => $preSale->seller,
                'customer' => $preSale->customer,
                'items' => $preSale->items->map(function ($item) use ($stockBreakdown, $reservedByItem) {
                    $breakdown = $stockBreakdown->get((int) $item->product_id, []);
                    $requestedQuantity = ProductQuantityPolicy::canonical($item->quantity);
                    $reservedQuantity = ProductQuantityPolicy::canonical($reservedByItem[$item->id] ?? 0);

                    return [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_code' => $item->product?->code ?: $item->product?->barcode,
                        'product_barcode' => $item->product?->barcode,
                        'product_name' => $item->product?->name,
                        'allow_decimal_quantity' => (bool) $item->product?->allow_decimal_quantity,
                        'quantity' => $requestedQuantity,
                        'reserved_quantity' => $reservedQuantity,
                        'picked_quantity' => $item->picked_quantity !== null
                            ? ProductQuantityPolicy::canonical($item->picked_quantity)
                            : ProductQuantityPolicy::minimum($requestedQuantity, $reservedQuantity),
                        'picking_note' => $item->picking_note,
                        'unit_price' => (float) $item->unit_price,
                        'physical_stock' => ProductQuantityPolicy::canonical($breakdown['physical_stock'] ?? 0),
                        'reserved_total' => ProductQuantityPolicy::canonical($breakdown['reserved_total'] ?? 0),
                        'available_stock' => ProductQuantityPolicy::canonical($breakdown['available_stock'] ?? 0),
                    ];
                })->values(),
            ],
        ]);
    }

    public function storePreSalePicking(Request $request, PreSale $preSale, RoutePreSalePreparationService $preparation): RedirectResponse
    {
        abort_unless((int) $preSale->business_id === currentBusinessId(), 403);
        abort_unless(Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_PICK), 403);
        app(RouteCashOperationGuard::class)->requireOpen((int) $preSale->business_id, (int) $preSale->branch_id);

        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.picked_quantity' => ['required', 'numeric', 'decimal:0,4', 'gte:0'],
            'items.*.picking_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'items.*.picked_quantity.decimal' => 'La cantidad preparada puede tener como máximo cuatro decimales.',
        ]);

        app(IdempotencyService::class)->run(
            (int) $preSale->business_id,
            (int) $preSale->branch_id,
            $request->user()->id,
            'pre_sale_pick',
            $data['idempotency_key'],
            [
                'business_id' => (int) $preSale->business_id,
                'branch_id' => (int) $preSale->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'pre_sale_pick',
                'pre_sale_id' => $preSale->id,
                'items' => collect($data['items'])->map(fn (array $item, int|string $index) => [
                    ...$item,
                    'picked_quantity' => $this->canonicalRouteItemQuantity($item['picked_quantity'], "items.{$index}.picked_quantity"),
                ])->all(),
            ],
            function () use ($request, $preSale, $data, $preparation) {
                DB::transaction(function () use ($request, $preSale, $data, $preparation) {
                    $timing = TenantSetting::query()
                        ->where('business_id', $preSale->business_id)
                        ->value('route_pre_sale_stock_deduction_timing');

                    $preparation->prepare(
                        $preSale,
                        $data['items'],
                        $request->user(),
                        $preparation->normalizeTiming($timing),
                    );
                });

                return [
                    'result_id' => $preSale->id,
                    'response_payload' => ['pre_sale_id' => $preSale->id],
                ];
            },
            'pre_sale',
            beforeClaim: fn () => Credits::lockInventoryConfiguration((int) $preSale->business_id),
        );

        return redirect()
            ->route('routes.pre-sales.show', $preSale)
            ->with('success', 'Preventa lista para facturar.');
    }

    public function mobileZones(Request $request): Response|RedirectResponse
    {
        $branch = $this->sellerBranch($request);

        if (! $branch) {
            return back()->withErrors(['branch_id' => 'Tu usuario no tiene una sucursal asignada.']);
        }

        return Inertia::render('Routes/Mobile/Zones', [
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'routeCash' => app(RouteCashOperationGuard::class)->status(currentBusinessId(), (int) $branch->id),
            'canPostConversionCollect' => Permissions::userHas($request->user(), Permissions::ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT),
            'zones' => RouteZone::query()
                ->where('business_id', currentBusinessId())
                ->where('branch_id', $branch->id)
                ->where('assigned_user_id', $request->user()->id)
                ->where('is_active', true)
                ->withCount(['zoneCustomers as active_customers_count' => fn ($query) => $query->where('is_active', true)])
                ->orderBy('name')
                ->get(['id', 'business_id', 'branch_id', 'assigned_user_id', 'name', 'description']),
        ]);
    }

    public function startWorkDay(Request $request, RouteZone $zone): RedirectResponse
    {
        $this->authorizeSellerZone($request, $zone);
        app(RouteCashOperationGuard::class)->requireOpen(currentBusinessId(), (int) $zone->branch_id);

        $today = now()->toDateString();
        $openWorkDay = RouteWorkDay::query()
            ->where('business_id', currentBusinessId())
            ->where('branch_id', $zone->branch_id)
            ->where('route_zone_id', $zone->id)
            ->where('seller_id', $request->user()->id)
            ->where('status', 'open')
            ->oldest('id')
            ->first();

        $workDay = DB::transaction(function () use ($request, $zone, $today, $openWorkDay) {
            if (! $openWorkDay) {
                app(RouteBranchCollectionSettingsService::class)->requireValidatedPolicyForNewOperations(
                    currentBusinessId(),
                    (int) $zone->branch_id,
                );
            }

            $workDay = $openWorkDay ?: RouteWorkDay::query()->create([
                'business_id' => currentBusinessId(),
                'branch_id' => $zone->branch_id,
                'route_zone_id' => $zone->id,
                'seller_id' => $request->user()->id,
                'work_date' => $today,
                'status' => 'open',
                'started_at' => now(),
            ]);

            $customers = RouteZoneCustomer::query()
                ->where('business_id', currentBusinessId())
                ->where('route_zone_id', $zone->id)
                ->where('is_active', true)
                ->orderByRaw('visit_order IS NULL, visit_order')
                ->orderBy('id')
                ->get();

            foreach ($customers as $zoneCustomer) {
                RouteVisit::query()->firstOrCreate(
                    [
                        'route_work_day_id' => $workDay->id,
                        'customer_id' => $zoneCustomer->customer_id,
                    ],
                    [
                        'business_id' => currentBusinessId(),
                        'branch_id' => $zone->branch_id,
                        'route_zone_id' => $zone->id,
                        'seller_id' => $request->user()->id,
                        'visit_order' => $zoneCustomer->visit_order,
                        'status' => 'pending',
                    ],
                );
            }

            return $workDay;
        });

        return redirect()
            ->route('routes.mobile.work-days.show', $workDay)
            ->setStatusCode(303)
            ->with('success', 'Jornada iniciada.');
    }

    public function workDay(Request $request, RouteWorkDay $workDay, RouteWorkDayVisitClosureService $visitClosure): Response
    {
        $this->authorizeSellerWorkDay($request, $workDay);
        app(RouteCashOperationGuard::class)->requireOpen((int) $workDay->business_id, (int) $workDay->branch_id);

        $drafts = $visitClosure->drafts($workDay);

        return Inertia::render('Routes/Mobile/WorkDay', [
            'workDay' => $workDay->load(['zone:id,name', 'branch:id,name,department,municipality']),
            'routeCash' => app(RouteCashOperationGuard::class)->status((int) $workDay->business_id, (int) $workDay->branch_id),
            'autoClosePendingVisitsCount' => $visitClosure->eligiblePendingVisitsCount($workDay),
            'draftCloseToken' => $drafts->isEmpty() ? null : $visitClosure->draftToken($workDay, $drafts),
            'closingDrafts' => $drafts->map(fn (PreSale $draft) => [
                'id' => $draft->id, 'visit_id' => $draft->route_visit_id, 'customer' => $draft->customer?->name,
                'commercial_name' => $draft->customer?->commercial_name, 'lines' => $draft->items->count(), 'total' => $draft->total,
            ]),
            'visits' => RouteVisit::query()
                ->where('route_work_day_id', $workDay->id)
                ->with([
                    'customer:id,name,commercial_name,contact_name,doc_number,address,address_reference,department,municipality,phone',
                    'preSale' => fn ($query) => $query
                        ->select('id', 'route_visit_id', 'status', 'total')
                        ->whereNotIn('status', ['draft', 'cancelled'])
                        ->withCount('items'),
                ])
                ->orderByRaw('visit_order IS NULL, visit_order')
                ->orderBy('id')
                ->get(),
            'canPostConversionCollect' => Permissions::userHas($request->user(), Permissions::ROUTES_POST_CONVERSION_COLLECTIONS_COLLECT),
        ]);
    }

    public function createMobileCustomer(Request $request, RouteWorkDay $workDay): RedirectResponse
    {
        $this->authorizeSellerWorkDay($request, $workDay);
        $workDay->loadMissing('zone', 'branch');

        if ($workDay->status !== 'open') {
            throw ValidationException::withMessages([
                'work_day' => 'La jornada ya fue cerrada. No puedes agregar clientes.',
            ]);
        }

        abort_unless((int) $workDay->zone?->assigned_user_id === (int) $request->user()->id, 403);

        $data = $this->validateRouteCustomer($request);

        $result = DB::transaction(function () use ($data, $workDay) {
            $customerResult = $this->findOrCreateRouteCustomer($data, $workDay->branch);
            /** @var Customer $customer */
            $customer = $customerResult['customer'];
            $assignment = $this->assignCustomerToZone($workDay->zone, $customer, $data['notes'] ?? null);
            $visit = $this->createVisitForWorkDay($workDay, $customer, $assignment);

            return ['customer_result' => $customerResult, 'visit' => $visit];
        });

        $message = $result['customer_result']['created']
            ? 'Cliente creado y asignado a la zona.'
            : 'El cliente ya existía y fue asignado a la zona.';

        return redirect()
            ->route('routes.mobile.visits.show', $result['visit'])
            ->with('success', $message);
    }

    public function visit(Request $request, RouteVisit $visit, RoutePreSalePaymentMethodPolicy $paymentMethodPolicy): Response
    {
        $this->authorizeSellerVisit($request, $visit);
        app(RouteCashOperationGuard::class)->requireOpen((int) $visit->business_id, (int) $visit->branch_id);

        if ($visit->status === 'pending') {
            $visit->update(['status' => 'in_progress', 'started_at' => now()]);
        }

        return $this->renderVisit($request, $visit, $paymentMethodPolicy);
    }

    private function renderVisit(Request $request, RouteVisit $visit, RoutePreSalePaymentMethodPolicy $paymentMethodPolicy, ?PreSale $closedPreSale = null): Response
    {
        $search = $request->string('search')->toString();
        $branchCollectionSetting = app(RouteBranchCollectionSettingsService::class)->forBranch((int) $visit->business_id, (int) $visit->branch_id);
        $canCollectNow = $branchCollectionSetting?->collection_workflow_mode === RouteBranchCollectionSettingsService::WORKFLOW_PER_ORDER_COLLECTION
            && TenantSetting::query()->where('business_id', $visit->business_id)->value('route_collection_responsibility') !== 'delivery_agent'
            && Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_VIEW);

        $preSale = $closedPreSale?->load('items.product:id,name,code,barcode,image_url,allow_decimal_quantity') ?? PreSale::query()
            ->where('business_id', currentBusinessId())
            ->where('route_visit_id', $visit->id)
            ->where('status', '!=', 'cancelled')
            ->with('items.product:id,name,code,barcode,image_url,allow_decimal_quantity')
            ->first();

        if ($preSale) {
            $productIds = $preSale->items->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $priceProducts = $this->preSaleManualPriceEnabled((int) $visit->business_id)
                ? Product::query()->where('business_id', $visit->business_id)->whereIn('id', $productIds)->get()->keyBy('id')
                : collect();
            $priceSettings = $priceProducts->isNotEmpty()
                ? TenantSetting::query()->where('business_id', $visit->business_id)->first()
                : null;
            $configuredPriceTypeId = $priceProducts->isNotEmpty()
                ? $this->preSalePriceTypeId((int) $visit->business_id)
                : null;
            $stockBreakdown = StockAvailability::getBreakdownForProducts((int) $visit->business_id, (int) $visit->branch_id, $productIds, (int) $visit->id);
            $preSale->items->each(function (PreSaleItem $item) use ($stockBreakdown, $priceProducts, $priceSettings, $configuredPriceTypeId, $visit) {
                $product = $priceProducts->get((int) $item->product_id);
                if ($product) {
                    $price = PriceLists::priceForProduct($product, $configuredPriceTypeId, (int) $visit->branch_id);
                    try {
                        $item->setAttribute('minimum_price', ManualPricePolicy::minimumAllowedPrice($priceSettings, $product, (float) $price['price']));
                    } catch (ValidationException $exception) {
                        // The server still rejects manual prices when required commercial data is missing.
                        $item->setAttribute('minimum_price', null);
                    }
                }
                $breakdown = $stockBreakdown->get((int) $item->product_id, []);
                $item->setAttribute('maximum_quantity', ProductQuantityPolicy::canonical($breakdown['available_stock'] ?? 0));
                $item->setAttribute('stock', ProductQuantityPolicy::signed($breakdown['physical_stock'] ?? 0));
                $item->setAttribute('reserved_stock', ProductQuantityPolicy::canonical($breakdown['reserved_total'] ?? 0));
                $item->setAttribute('available_stock', ProductQuantityPolicy::signed($breakdown['available_stock'] ?? 0));
            });
        }

        return Inertia::render('Routes/Mobile/Visit', [
            'visit' => $visit->load(['customer:id,name,commercial_name,contact_name,doc_number,address,address_reference,department,municipality,phone', 'workDay:id,status,work_date', 'zone:id,name']),
            'preSale' => $preSale,
            'products' => $search !== '' ? $this->preSaleProductResults($visit, $search) : collect(),
            'filters' => ['search' => $search],
            'allowNegativeStock' => \App\Support\Inventory\StockPolicy::allowsNegativeStockForBusinessId(currentBusinessId()),
            'allowManualPrice' => $this->preSaleManualPriceEnabled(currentBusinessId()),
            'routeCash' => app(RouteCashOperationGuard::class)->status((int) $visit->business_id, (int) $visit->branch_id),
            'payment_policy' => $paymentMethodPolicy->forBranch((int) $visit->business_id, (int) $visit->branch_id),
            'canCollectNow' => $closedPreSale === null && $canCollectNow,
            'closedEdit' => $closedPreSale !== null,
        ]);
    }

    public function editClosedPreSale(Request $request, PreSale $preSale, RoutePreSalePaymentMethodPolicy $paymentMethodPolicy): Response|JsonResponse
    {
        $this->authorizeClosedPreSaleEdit($request, $preSale);
        abort_unless($preSale->canEditBeforePreparation($preSale->workDay?->status), 409, 'La preventa ya no está disponible para editar.');
        $visit = $this->closedPreSaleVisit($preSale);

        if ($request->expectsJson()) {
            $search = $request->string('q')->trim()->toString();

            return response()->json(['products' => $search === '' ? [] : $this->preSaleProductResults($visit, $search)->values()]);
        }

        return $this->renderVisit($request, $visit, $paymentMethodPolicy, $preSale);
    }

    public function updateClosedPreSale(Request $request, PreSale $preSale, StockReservationService $reservations): RedirectResponse
    {
        $this->authorizeClosedPreSaleEdit($request, $preSale);
        $data = $this->validatePreSaleSave($request, closedEdit: true);
        $businessId = (int) $preSale->business_id;
        $branchId = (int) $preSale->branch_id;
        $items = array_map(fn (array $item) => [
            ...$item,
            'quantity' => ProductQuantityPolicy::canonicalForIdempotency($item['quantity']),
        ], $data['items']);

        app(IdempotencyService::class)->run(
            $businessId, $branchId, $request->user()->id, 'route_closed_pre_sale_edit', $data['idempotency_key'],
            ['pre_sale_id' => $preSale->id, 'items' => $items],
            function () use ($preSale, $businessId, $branchId, $items, $reservations) {
                $workDay = RouteWorkDay::query()->where('business_id', $businessId)->where('branch_id', $branchId)
                    ->lockForUpdate()->findOrFail($preSale->route_work_day_id);
                $locked = PreSale::query()->where('business_id', $businessId)->where('branch_id', $branchId)
                    ->where('route_work_day_id', $workDay->id)->lockForUpdate()->findOrFail($preSale->id);

                if (! $locked->canEditBeforePreparation($workDay->status)) {
                    throw ValidationException::withMessages(['pre_sale' => 'La preventa debe estar pendiente de preparación y sin cobros ni ventas vinculados.']);
                }

                $visit = $this->closedPreSaleVisit($locked);
                $products = $this->activePreSaleProducts($items);
                $resolved = $this->resolvePreSaleLines($visit, $items, $products);
                $this->syncPreSaleDraftItems($locked, $visit, $products, $resolved['lines'], $reservations);
                $previousTotal = $locked->total;
                $locked->update([
                    'subtotal' => $resolved['subtotal'],
                    'discount_total' => $resolved['discount_total'],
                    'total' => $resolved['total'],
                ]);

                return ['result_id' => $locked->id, 'response_payload' => [
                    'previous_total' => $previousTotal,
                    'total' => $locked->total,
                ]];
            },
            'pre_sale',
            beforeClaim: fn () => Credits::lockInventoryConfiguration($businessId),
        );

        return redirect()->route('routes.pre-sales.show', $preSale)->with('success', 'Preventa actualizada y stock reservado.');
    }

    private function authorizeClosedPreSaleEdit(Request $request, PreSale $preSale): void
    {
        abort_unless((int) $preSale->business_id === currentBusinessId(), 403);
        $this->authorizeBranch($request, (int) $preSale->branch_id);
        abort_unless((int) $preSale->branch_id === (int) BranchInventory::activeBranch(currentBusinessId())->id, 403);
    }

    private function closedPreSaleVisit(PreSale $preSale): RouteVisit
    {
        return RouteVisit::query()->where('business_id', $preSale->business_id)->where('branch_id', $preSale->branch_id)
            ->where('route_work_day_id', $preSale->route_work_day_id)
            ->where('customer_id', $preSale->customer_id)->findOrFail($preSale->route_visit_id);
    }

    public function visitProductSearch(Request $request, RouteVisit $visit): JsonResponse
    {
        $this->authorizeSellerVisit($request, $visit);

        $search = $request->string('q')->trim()->toString();

        if ($search === '') {
            return response()->json(['products' => []]);
        }

        return response()->json([
            'products' => $this->preSaleProductResults($visit, $search)->values(),
        ]);
    }

    public function resolveNit(Request $request): JsonResponse
    {
        $request->validate([
            'nit' => ['required', 'string', 'max:50'],
        ]);

        $business = Business::query()->findOrFail(currentBusinessId());

        try {
            $resolved = GuatemalaNitCustomerResolver::resolve($business, (string) $request->query('nit'), allowCache: true);
            /** @var Customer $customer */
            $customer = $resolved['customer'];

            return response()->json([
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'commercial_name' => $customer->commercial_name,
                    'contact_name' => $customer->contact_name,
                    'doc_number' => $customer->doc_number,
                    'phone' => $customer->phone,
                    'address' => $customer->address,
                    'address_reference' => $customer->address_reference,
                    'department' => $customer->department,
                    'municipality' => $customer->municipality,
                    'tax_lookup_verified_at' => $customer->tax_lookup_verified_at?->toIso8601String(),
                ],
                'source' => $resolved['source'],
            ]);
        } catch (ValidationException $exception) {
            $message = $exception->errors()['nit'][0]
                ?? $exception->errors()['to_customer_doc_number'][0]
                ?? 'No se pudo validar el NIT. Verifica el número e inténtalo nuevamente.';

            return response()->json([
                'message' => $message,
                'errors' => ['nit' => [$message]],
            ], 422);
        }
    }

    /**
     * Persist the seller's in-progress cart and its stock holds before the
     * pre-sale is submitted.  This intentionally has no visit-finalization or
     * collection side effects.
     */
    public function syncPreSaleDraft(Request $request, RouteVisit $visit, StockReservationService $reservations): JsonResponse
    {
        $this->authorizeSellerVisit($request, $visit);

        $data = $request->validate([
            'items' => ['present', 'array'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.price_type_id' => ['nullable', 'integer'],
            'items.*.unit_price' => ['nullable', 'numeric', 'gt:0'],
            'items.*.manual_price' => ['nullable', 'boolean'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ], [
            'items.*.quantity.decimal' => 'La cantidad puede tener como máximo cuatro decimales.',
            'items.*.quantity.gt' => 'La cantidad debe ser mayor que cero.',
        ]);

        $this->assertVisitEditable($visit);
        app(RouteCashOperationGuard::class)->requireOpen(currentBusinessId(), (int) $visit->branch_id);

        $draft = DB::transaction(function () use ($request, $visit, $data, $reservations) {
            Credits::lockInventoryConfiguration((int) $visit->business_id);

            $workDay = RouteWorkDay::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($visit->route_work_day_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($workDay->status !== 'open') {
                throw ValidationException::withMessages([
                    'pre_sale' => 'La jornada está cerrada. La preventa ya no se puede editar.',
                ]);
            }

            $lockedVisit = RouteVisit::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($visit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (PreSale::query()->where('business_id', currentBusinessId())
                ->where('route_visit_id', $lockedVisit->id)
                ->whereIn('status', [PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING, PreSale::STATUS_PICKED, PreSale::STATUS_CONVERTED])
                ->exists()) {
                throw ValidationException::withMessages(['pre_sale' => 'La preventa ya fue enviada y no se puede editar.']);
            }

            $preSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->where('route_visit_id', $lockedVisit->id)
                ->where('status', PreSale::STATUS_DRAFT)
                ->lockForUpdate()
                ->first();

            app(RouteBranchCollectionSettingsService::class)->requireValidatedPolicyForNewOperations(
                (int) currentBusinessId(),
                (int) $visit->branch_id,
            );

            if (! $preSale) {
                abort_unless(Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_CREATE), 403);
                $preSale = PreSale::query()->create([
                    'business_id' => currentBusinessId(),
                    'branch_id' => $lockedVisit->branch_id,
                    'route_work_day_id' => $lockedVisit->route_work_day_id,
                    'route_visit_id' => $lockedVisit->id,
                    'route_zone_id' => $lockedVisit->route_zone_id,
                    'customer_id' => $lockedVisit->customer_id,
                    'seller_id' => $request->user()->id,
                    'status' => PreSale::STATUS_DRAFT,
                ]);
            } else {
                abort_unless(
                    Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_EDIT)
                    || ((int) $preSale->seller_id === (int) $request->user()->id
                        && Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_CREATE)),
                    403,
                );
            }

            $products = $this->activePreSaleProducts($data['items']);
            $resolved = $this->resolvePreSaleLines($lockedVisit, $data['items'], $products);
            $affectedProductIds = $this->syncPreSaleDraftItems($preSale, $lockedVisit, $products, $resolved['lines'], $reservations);

            $preSale->update([
                'subtotal' => $resolved['subtotal'],
                'discount_total' => $resolved['discount_total'],
                'total' => $resolved['total'],
            ]);

            return [
                'pre_sale' => $preSale->fresh(['items.product:id,name,code,barcode,allow_decimal_quantity']),
                'affected_product_ids' => $affectedProductIds,
            ];
        });

        /** @var PreSale $preSale */
        $preSale = $draft['pre_sale'];
        $productIds = $draft['affected_product_ids'];
        $stockBreakdown = StockAvailability::getBreakdownForProducts((int) $visit->business_id, (int) $visit->branch_id, $productIds, (int) $visit->id);

        return response()->json([
            'pre_sale' => [
                'id' => $preSale->id,
                'status' => $preSale->status,
                'items' => $preSale->items->map(function (PreSaleItem $item) use ($stockBreakdown) {
                    $breakdown = $stockBreakdown->get((int) $item->product_id, []);

                    return [
                        'product_id' => $item->product_id,
                        'quantity' => ProductQuantityPolicy::canonical($item->quantity),
                        'maximum_quantity' => ProductQuantityPolicy::canonical($breakdown['available_stock'] ?? 0),
                    ];
                })->values(),
            ],
            'products' => collect($productIds)->map(function (int $productId) use ($stockBreakdown) {
                $breakdown = $stockBreakdown->get($productId, []);

                return [
                    'id' => $productId,
                    'stock' => ProductQuantityPolicy::signed($breakdown['physical_stock'] ?? 0),
                    'reserved_stock' => ProductQuantityPolicy::canonical($breakdown['reserved_total'] ?? 0),
                    'available_stock' => ProductQuantityPolicy::signed($breakdown['available_stock'] ?? 0),
                ];
            })->values(),
        ]);
    }

    private function validatePreSaleSave(Request $request, bool $closedEdit = false): array
    {
        return $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            ...($closedEdit ? [] : [
                'notes' => ['nullable', 'string'],
                'payment_method' => ['nullable', 'in:cash,card,transfer,check'],
                'collect_now' => ['sometimes', 'boolean'],
                'collection_payment_method' => ['nullable', 'in:cash,card,transfer,check'],
            ]),
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.price_type_id' => ['nullable', 'integer'],
            'items.*.unit_price' => ['nullable', 'numeric', 'gt:0'],
            'items.*.manual_price' => ['nullable', 'boolean'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ], [
            'items.*.quantity.decimal' => 'La cantidad puede tener como máximo cuatro decimales.',
            'items.*.quantity.gt' => 'La cantidad debe ser mayor que cero.',
        ]);
    }

    public function savePreSale(Request $request, RouteVisit $visit, StockReservationService $reservations, RoutePreSalePaymentMethodPolicy $paymentMethodPolicy): RedirectResponse
    {
        $this->authorizeSellerVisit($request, $visit);
        $data = $this->validatePreSaleSave($request);

        app(IdempotencyService::class)->run(
            currentBusinessId(),
            (int) $visit->branch_id,
            $request->user()->id,
            'route_pre_sale_save',
            $data['idempotency_key'],
            [
                'business_id' => currentBusinessId(),
                'branch_id' => (int) $visit->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'route_pre_sale_save',
                'visit_id' => $visit->id,
                'data' => [
                    ...$data,
                    'items' => collect($data['items'])->map(fn (array $item, int|string $index) => [
                        ...$item,
                        'quantity' => $this->canonicalRouteItemQuantity($item['quantity'], "items.{$index}.quantity"),
                    ])->all(),
                ],
            ],
            function () use ($request, $visit, $data, $reservations, $paymentMethodPolicy) {
                $this->assertVisitEditable($visit);
                app(RouteCashOperationGuard::class)->requireOpen(currentBusinessId(), (int) $visit->branch_id);
                $preSaleId = DB::transaction(function () use ($request, $visit, $data, $reservations, $paymentMethodPolicy) {
            $workDay = RouteWorkDay::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($visit->route_work_day_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($workDay->status !== 'open') {
                throw ValidationException::withMessages([
                    'pre_sale' => 'La jornada está cerrada. La preventa ya no se puede editar.',
                ]);
            }

            app(RouteBranchCollectionSettingsService::class)->requireValidatedPolicyForNewOperations(
                (int) currentBusinessId(),
                (int) $visit->branch_id,
            );

            if (PreSale::query()->where('business_id', currentBusinessId())
                ->where('route_visit_id', $visit->id)
                ->whereIn('status', [PreSale::STATUS_PROCESSING, PreSale::STATUS_PICKED, PreSale::STATUS_CONVERTED])
                ->exists()) {
                throw ValidationException::withMessages(['pre_sale' => 'La preventa ya fue enviada y no se puede editar.']);
            }

            $collectNow = (bool) ($data['collect_now'] ?? false);
            if ($collectNow) {
                abort_unless(Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_VIEW), 403);
                $policy = app(RouteBranchCollectionSettingsService::class)->lockValidatedPolicyForExecution((int) currentBusinessId(), (int) $visit->branch_id);
                $responsibility = TenantSetting::query()->where('business_id', currentBusinessId())->value('route_collection_responsibility');
                if ($policy === null || $policy['collection_workflow_mode'] !== RouteBranchCollectionSettingsService::WORKFLOW_PER_ORDER_COLLECTION || $responsibility === 'delivery_agent') {
                    throw ValidationException::withMessages(['collect_now' => 'No está permitido registrar el cobro ahora para esta preventa.']);
                }
                if (! in_array($data['collection_payment_method'] ?? null, $policy['allowed_payment_methods'], true)) {
                    throw ValidationException::withMessages(['collection_payment_method' => 'El método recibido no está permitido para esta sucursal.']);
                }
            }

            $visit = RouteVisit::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($visit->id)
                ->lockForUpdate()
                ->firstOrFail();

            $preSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->where('route_visit_id', $visit->id)
                ->whereIn('status', [PreSale::STATUS_DRAFT, PreSale::STATUS_SUBMITTED])
                ->lockForUpdate()
                ->first();

            $creating = ! $preSale;
            if ($creating) {
                abort_unless(Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_CREATE), 403);
                $preSale = PreSale::query()->create([
                    'business_id' => currentBusinessId(),
                    'branch_id' => $visit->branch_id,
                    'route_work_day_id' => $visit->route_work_day_id,
                    'route_visit_id' => $visit->id,
                    'route_zone_id' => $visit->route_zone_id,
                    'customer_id' => $visit->customer_id,
                    'seller_id' => $request->user()->id,
                    'status' => 'draft',
                ]);
            } else {
                abort_unless(
                    Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_EDIT)
                    || ((int) $preSale->seller_id === (int) $request->user()->id
                        && Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_CREATE)),
                    403,
                );

                if ($preSale->status === PreSale::STATUS_SUBMITTED
                    && RoutePreSaleCollection::query()
                        ->where('pre_sale_id', $preSale->id)
                        ->whereIn('status', ['captured', 'linked'])
                        ->lockForUpdate()
                        ->exists()) {
                    throw ValidationException::withMessages([
                        'pre_sale' => 'La preventa ya tiene un cobro vinculado y no se puede editar.',
                    ]);
                }
            }

            $products = $this->activePreSaleProducts($data['items']);
            $resolved = $this->resolvePreSaleLines($visit, $data['items'], $products);
            $this->syncPreSaleDraftItems($preSale, $visit, $products, $resolved['lines'], $reservations);

            $paymentMethod = $paymentMethodPolicy->resolveForSave(
                (int) currentBusinessId(),
                (int) $visit->branch_id,
                $data['payment_method'] ?? null,
                $request->exists('payment_method'),
                $preSale->payment_method,
                $creating,
            );

            $preSale->update([
                'notes' => $data['notes'] ?? null,
                'payment_method' => $paymentMethod,
                'agreed_payment_method' => $paymentMethod,
                'payment_method_set_at' => $paymentMethod ? now() : null,
                'payment_method_set_by' => $paymentMethod ? $request->user()->id : null,
                'subtotal' => $resolved['subtotal'],
                'discount_total' => $resolved['discount_total'],
                'total' => $resolved['total'],
                // The explicit save is the commercial confirmation. PATCH draft
                // synchronization remains the only path that leaves a draft.
                'status' => PreSale::STATUS_SUBMITTED,
                'submitted_at' => now(),
            ]);

            if ($collectNow) {
                app(RoutePreSaleCollectionService::class)->capture($preSale, [
                    'amount' => $preSale->total,
                    'payment_method' => $data['collection_payment_method'],
                    'idempotency_key' => 'route-pre-sale-collect-now-'.hash('sha256', (string) $data['idempotency_key']),
                ], $request->user());
            }

            $visit->update([
                'status' => 'with_pre_sale',
                'no_sale_reason' => null,
                'no_sale_note' => null,
                'finished_at' => now(),
            ]);

                    return $preSale->id;
                });

                return [
                    'result_id' => $preSaleId,
                    'response_payload' => ['pre_sale_id' => $preSaleId],
                ];
            },
            'pre_sale',
            beforeClaim: fn () => Credits::lockInventoryConfiguration((int) $visit->business_id),
        );

        return back()->with('success', ! empty($data['collect_now'])
            ? 'Preventa enviada y cobro registrado.'
            : 'Preventa guardada y stock reservado.');
    }

    public function updateVisitCustomer(Request $request, RouteVisit $visit): RedirectResponse
    {
        $this->authorizeSellerVisit($request, $visit);
        $visit->loadMissing('customer');

        $data = $this->validateRouteCustomer($request, requireAnyName: false, existingCustomer: $visit->customer);
        $this->updateCustomerFromRouteData($visit->customer, $data, allowFiscalFields: false);

        if (array_key_exists('notes', $data) && $data['notes'] !== '') {
            $visit->update(['notes' => $data['notes']]);
        }

        return back()->with('success', 'Cliente actualizado correctamente.');
    }

    public function cancelPreSale(Request $request, PreSale $preSale, StockReservationService $reservations): RedirectResponse
    {
        abort_unless((int) $preSale->business_id === currentBusinessId(), 403);
        abort_unless((int) $preSale->seller_id === (int) $request->user()->id || Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_ADMIN_VIEW), 403);
        $idempotency = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ]);

        if ($preSale->status === PreSale::STATUS_DRAFT) {
        app(IdempotencyService::class)->run(
            (int) $preSale->business_id,
            (int) $preSale->branch_id,
            $request->user()->id,
            'pre_sale_cancel',
            $idempotency['idempotency_key'],
            [
                'business_id' => (int) $preSale->business_id,
                'branch_id' => (int) $preSale->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'pre_sale_cancel',
                'pre_sale_id' => $preSale->id,
                'status' => PreSale::STATUS_DRAFT,
            ],
            function () use ($preSale, $reservations, $request) {
                DB::transaction(function () use ($preSale, $reservations, $request) {
            $workDay = RouteWorkDay::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($preSale->route_work_day_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($workDay->status !== 'open') {
                throw ValidationException::withMessages([
                    'pre_sale' => 'Solo se pueden cancelar preventas en borrador con jornada abierta.',
                ]);
            }

            $lockedPreSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($preSale->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPreSale->status !== PreSale::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'pre_sale' => 'Esta preventa ya no está disponible para cancelar.',
                ]);
            }

            if (RoutePreSaleCollection::query()->where('pre_sale_id', $lockedPreSale->id)->whereIn('status', ['captured', 'linked'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['pre_sale' => 'Esta preventa ya tiene un cobro registrado y no puede cancelarse.']);
            }

            $reservations->releasePreSaleReservations($lockedPreSale);
            $lockedPreSale->update([
                'status' => PreSale::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
            ]);

            app(RouteWorkDayCompletion::class)->refresh($workDay, $request->user());
                });

                return [
                    'result_id' => $preSale->id,
                    'response_payload' => ['pre_sale_id' => $preSale->id],
                ];
            },
            'pre_sale',
        );

            return back()->with('success', 'Preventa cancelada y reserva liberada.');
        }

        abort_unless(Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_ADMIN_VIEW), 403);

        if ($preSale->status === PreSale::STATUS_PICKED) {
            throw ValidationException::withMessages([
                'pre_sale' => 'Esta preventa ya está lista para facturar y no se puede cancelar desde esta fase.',
            ]);
        }

        if (! in_array($preSale->status, [PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING], true)) {
            throw ValidationException::withMessages([
                'pre_sale' => 'Solo se pueden cancelar preventas enviadas o en preparación.',
            ]);
        }

        $data = $request->validate([
            'cancellation_reason' => ['required', 'string', 'in:Cliente canceló,Producto no disponible,Duplicada,Error de captura,Otro'],
            'cancellation_note' => ['required', 'string', 'min:3', 'max:1000'],
        ], [
            'cancellation_reason.required' => 'Selecciona un motivo de cancelación.',
            'cancellation_reason.in' => 'Selecciona un motivo de cancelación válido.',
            'cancellation_note.required' => 'Ingresa una observación de cancelación.',
            'cancellation_note.min' => 'La observación debe tener al menos 3 caracteres.',
        ]);

        app(IdempotencyService::class)->run(
            (int) $preSale->business_id,
            (int) $preSale->branch_id,
            $request->user()->id,
            'pre_sale_cancel',
            $idempotency['idempotency_key'],
            [
                'business_id' => (int) $preSale->business_id,
                'branch_id' => (int) $preSale->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'pre_sale_cancel',
                'pre_sale_id' => $preSale->id,
                'cancellation_reason' => $data['cancellation_reason'],
                'cancellation_note' => $data['cancellation_note'],
            ],
            function () use ($preSale, $reservations, $request, $data) {
                DB::transaction(function () use ($preSale, $reservations, $request, $data) {
            $lockedPreSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($preSale->id)
                ->with('workDay')
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedPreSale->status, [PreSale::STATUS_SUBMITTED, PreSale::STATUS_PROCESSING], true)) {
                throw ValidationException::withMessages([
                    'pre_sale' => 'Solo se pueden cancelar preventas enviadas o en preparación.',
                ]);
            }

            if (RoutePreSaleCollection::query()->where('pre_sale_id', $lockedPreSale->id)->whereIn('status', ['captured', 'linked'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['pre_sale' => 'Esta preventa ya tiene un cobro registrado y no puede cancelarse.']);
            }

            $reservations->releasePreSaleReservations($lockedPreSale);
            $lockedPreSale->update([
                'status' => PreSale::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
                'cancellation_reason' => $data['cancellation_reason'],
                'cancellation_note' => $data['cancellation_note'],
            ]);

            if ($lockedPreSale->workDay) {
                app(RouteWorkDayCompletion::class)->refresh($lockedPreSale->workDay, $request->user());
            }
                });

                return [
                    'result_id' => $preSale->id,
                    'response_payload' => ['pre_sale_id' => $preSale->id],
                ];
            },
            'pre_sale',
        );

        return back()->with('success', 'Preventa cancelada y reserva liberada.');
    }

    public function markPreSaleProcessing(Request $request, PreSale $preSale): RedirectResponse
    {
        abort_unless((int) $preSale->business_id === currentBusinessId(), 403);
        abort_unless(Permissions::userHas($request->user(), Permissions::ROUTES_PRE_SALES_ADMIN_VIEW), 403);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ]);

        app(IdempotencyService::class)->run(
            (int) $preSale->business_id,
            (int) $preSale->branch_id,
            $request->user()->id,
            'pre_sale_processing',
            $data['idempotency_key'],
            [
                'business_id' => (int) $preSale->business_id,
                'branch_id' => (int) $preSale->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'pre_sale_processing',
                'pre_sale_id' => $preSale->id,
            ],
            function () use ($preSale, $request) {
                DB::transaction(function () use ($preSale, $request) {
            $lockedPreSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($preSale->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPreSale->status !== PreSale::STATUS_SUBMITTED) {
                throw ValidationException::withMessages([
                    'pre_sale' => 'Solo se pueden marcar en preparación las preventas enviadas.',
                ]);
            }

            $lockedPreSale->update([
                'status' => PreSale::STATUS_PROCESSING,
                'processing_started_at' => now(),
                'processing_user_id' => $request->user()->id,
            ]);
                });

                return [
                    'result_id' => $preSale->id,
                    'response_payload' => ['pre_sale_id' => $preSale->id],
                ];
            },
            'pre_sale',
        );

        return back()->with('success', 'Preventa marcada en preparación.');
    }

    public function withoutSale(Request $request, RouteVisit $visit, RouteWorkDayVisitClosureService $visitClosure): RedirectResponse
    {
        $this->authorizeSellerVisit($request, $visit);
        $visit->loadMissing('workDay');

        if ($visit->workDay->status !== 'open') {
            throw ValidationException::withMessages([
                'pre_sale' => 'La jornada está cerrada. La visita ya no se puede editar.',
            ]);
        }

        $data = $request->validate([
            'no_sale_reason' => ['required', 'string', 'in:Tienda cerrada,Cliente surtido,No quiso comprar,Sin presupuesto,Encargado ausente,Pedido para otro día,No encontrado,Otro'],
            'no_sale_note' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ], [
            'no_sale_reason.required' => 'Selecciona un motivo.',
            'no_sale_reason.in' => 'Selecciona un motivo válido.',
        ]);

        $submittedExists = PreSale::query()
            ->where('business_id', currentBusinessId())
            ->where('route_visit_id', $visit->id)
            ->where('status', '!=', 'draft')
            ->where('status', '!=', 'cancelled')
            ->exists();

        if ($submittedExists) {
            throw ValidationException::withMessages([
                'pre_sale' => 'La preventa ya fue enviada y no se puede cambiar a sin venta.',
            ]);
        }

        app(IdempotencyService::class)->run(
            currentBusinessId(),
            (int) $visit->branch_id,
            $request->user()->id,
            'route_visit_without_sale',
            $data['idempotency_key'],
            [
                'business_id' => currentBusinessId(),
                'branch_id' => (int) $visit->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'route_visit_without_sale',
                'visit_id' => $visit->id,
                'no_sale_reason' => $data['no_sale_reason'],
                'no_sale_note' => $data['no_sale_note'] ?? null,
            ],
            function () use ($visit, $data, $visitClosure) {
                DB::transaction(function () use ($visit, $data, $visitClosure) {
            $workDay = RouteWorkDay::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($visit->route_work_day_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($workDay->status !== 'open') {
                throw ValidationException::withMessages([
                    'pre_sale' => 'La jornada está cerrada. La visita ya no se puede editar.',
                ]);
            }

            $visit = RouteVisit::query()
                ->where('business_id', currentBusinessId())
                ->whereKey($visit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($visit->status === 'without_sale') {
                throw ValidationException::withMessages([
                    'pre_sale' => 'Esta visita ya fue marcada sin venta.',
                ]);
            }

            $submittedPreSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->where('route_visit_id', $visit->id)
                ->whereNotIn('status', [PreSale::STATUS_DRAFT, PreSale::STATUS_CANCELLED])
                ->lockForUpdate()
                ->first();

            if ($submittedPreSale) {
                throw ValidationException::withMessages([
                    'pre_sale' => 'La preventa ya fue enviada y no se puede cambiar a sin venta.',
                ]);
            }

            $preSale = PreSale::query()
                ->where('business_id', currentBusinessId())
                ->where('route_visit_id', $visit->id)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->first();

            $visitClosure->markWithoutSale($visit, $preSale, $data['no_sale_reason'], $data['no_sale_note'] ?? null);
                });

                return [
                    'result_id' => $visit->id,
                    'response_payload' => ['visit_id' => $visit->id],
                ];
            },
            'route_visit',
        );

        return back()->with('success', 'Visita marcada sin venta.');
    }

    public function closeWorkDay(Request $request, RouteWorkDay $workDay, RouteWorkDayVisitClosureService $visitClosure): RedirectResponse
    {
        $this->authorizeSellerWorkDay($request, $workDay);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'discard_drafts' => ['sometimes', 'boolean'],
            'draft_token' => ['required_if:discard_drafts,true', 'prohibited_unless:discard_drafts,true', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $draftToken = $request->boolean('discard_drafts') ? $data['draft_token'] : null;

        app(IdempotencyService::class)->run(
            (int) $workDay->business_id,
            (int) $workDay->branch_id,
            $request->user()->id,
            'route_work_day_close',
            $data['idempotency_key'],
            [
                'business_id' => (int) $workDay->business_id,
                'branch_id' => (int) $workDay->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'route_work_day_close',
                'work_day_id' => $workDay->id,
                ...($draftToken === null ? [] : ['discard_drafts' => true, 'draft_token' => $draftToken]),
            ],
            function () use ($request, $workDay, $visitClosure, $draftToken) {
                DB::transaction(function () use ($request, $workDay, $visitClosure, $draftToken) {
                    $lockedWorkDay = RouteWorkDay::query()
                        ->where('business_id', currentBusinessId())
                        ->where('branch_id', $workDay->branch_id)
                        ->where('seller_id', $request->user()->id)
                        ->whereKey($workDay->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedWorkDay->status !== 'open') {
                        throw ValidationException::withMessages(['work_day' => 'La jornada no está abierta.']);
                    }

                    if ($draftToken !== null) {
                        $drafts = $visitClosure->drafts($lockedWorkDay, lock: true);
                        if ($drafts->isEmpty() || ! hash_equals($visitClosure->draftToken($lockedWorkDay, $drafts), $draftToken)) {
                            throw ValidationException::withMessages(['work_day' => 'Los borradores cambiaron. Revisa la lista y confirma nuevamente.']);
                        }
                        $visits = $lockedWorkDay->visits()->whereIn('id', $drafts->pluck('route_visit_id'))
                            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                        foreach ($drafts as $draft) {
                            $visitClosure->markWithoutSale($visits->get($draft->route_visit_id), $draft,
                                RouteWorkDayVisitClosureService::DISCARDED_DRAFT_REASON, null, $request->user()->id);
                        }
                    }

                    // Before explicit confirmation was introduced, saving a
                    // visit marked it with_pre_sale while leaving its pre-sale
                    // in draft. That visit state is the durable evidence needed
                    // to promote only those legacy confirmed records.
                    PreSale::query()
                        ->where('business_id', currentBusinessId())
                        ->where('route_work_day_id', $lockedWorkDay->id)
                        ->where('status', 'draft')
                        ->whereHas('visit', fn ($query) => $query->where('status', 'with_pre_sale'))
                        ->update([
                            'status' => 'submitted',
                            'submitted_at' => now(),
                        ]);

                    RouteVisit::query()
                        ->where('business_id', currentBusinessId())
                        ->where('route_work_day_id', $lockedWorkDay->id)
                        ->whereHas('preSale', fn ($query) => $query->where('status', 'submitted'))
                        ->update(['status' => 'with_pre_sale', 'finished_at' => now()]);

                    $visitClosure->resolveEligiblePendingVisits($lockedWorkDay);

                    $hasDraftPreSales = PreSale::query()
                        ->where('business_id', currentBusinessId())
                        ->where('route_work_day_id', $lockedWorkDay->id)
                        ->where('status', PreSale::STATUS_DRAFT)
                        ->exists();

                    if ($hasDraftPreSales) {
                        throw ValidationException::withMessages([
                            'work_day' => 'Hay preventas en borrador pendientes. Guárdalas o resuélvelas explícitamente antes de cerrar la jornada.',
                        ]);
                    }

                    $hasUnresolvedVisits = RouteVisit::query()
                        ->where('business_id', currentBusinessId())
                        ->where('route_work_day_id', $lockedWorkDay->id)
                        ->whereNotIn('status', ['with_pre_sale', 'without_sale'])
                        ->exists();

                    if ($hasUnresolvedVisits) {
                        throw ValidationException::withMessages([
                            'work_day' => 'Debes registrar una preventa o marcar sin venta cada visita antes de cerrar la jornada.',
                        ]);
                    }

                    $lockedWorkDay->update([
                        'status' => 'closed',
                        'closed_at' => now(),
                    ]);

                    app(RouteWorkDayCompletion::class)->refresh($lockedWorkDay, $request->user());
                });

                return [
                    'result_id' => $workDay->id,
                    'response_payload' => ['work_day_id' => $workDay->id],
                ];
            },
            'route_work_day',
        );

        return redirect()->route('routes.mobile.zones')->with('success', 'Jornada cerrada. Las preventas quedaron congeladas.');
    }

    private function validateZone(Request $request): array
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'assigned_user_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ]);

        $branch = Branch::query()
            ->where('business_id', currentBusinessId())
            ->where('is_active', true)
            ->findOrFail($data['branch_id']);
        $this->authorizeBranch($request, (int) $branch->id);

        if (! empty($data['assigned_user_id'])) {
            User::query()
                ->where('business_id', currentBusinessId())
                ->findOrFail($data['assigned_user_id']);
        }

        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $data;
    }

    private function preSaleProductResults(RouteVisit $visit, string $search)
    {
        $businessId = currentBusinessId();
        $query = Product::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->when($search !== '', function ($query) use ($businessId, $search) {
                $query->where(function ($query) use ($businessId, $search) {
                    $query->where('name', 'ilike', "%{$search}%")
                        ->orWhere('code', 'ilike', "%{$search}%")
                        ->orWhere('barcode', 'ilike', "%{$search}%")
                        ->orWhereHas('category', fn ($category) => $category
                            ->where('business_id', $businessId)
                            ->where('name', 'ilike', "%{$search}%"))
                        ->orWhereHas('brand', fn ($brand) => $brand
                            ->where('business_id', $businessId)
                            ->where('name', 'ilike', "%{$search}%"));
                });
            })
            ->with([
                'category' => fn ($query) => $query
                    ->where('business_id', $businessId)
                    ->select('id', 'business_id', 'name'),
                'brand' => fn ($query) => $query
                    ->where('business_id', $businessId)
                    ->select('id', 'business_id', 'name'),
            ]);

        BranchInventory::restrictProductsToBranch($query, $businessId, $visit->branch_id);

        $products = $query
            ->orderBy('name')
            ->limit(30)
            ->get(['id', 'business_id', 'category_id', 'brand_id', 'name', 'code', 'barcode', 'sale_price', 'image_url', 'allow_decimal_quantity']);

        $priceTypeId = $this->preSalePriceTypeId($businessId);
        $manualPriceSettings = $this->preSaleManualPriceEnabled($businessId)
            ? TenantSetting::query()->where('business_id', $businessId)->first()
            : null;
        $stockBreakdown = StockAvailability::getBreakdownForProducts(
            $businessId,
            $visit->branch_id,
            $products->pluck('id')->all(),
            (int) $visit->id,
        );

        return $products->map(function (Product $product) use ($businessId, $visit, $priceTypeId, $stockBreakdown, $manualPriceSettings) {
            BranchInventory::ensureProductInBranch($product, $visit->branch_id);
            $breakdown = $stockBreakdown->get((int) $product->id, []);
            $stock = ProductQuantityPolicy::canonical($breakdown['physical_stock'] ?? 0);
            $reserved = ProductQuantityPolicy::canonical($breakdown['reserved_total'] ?? 0);
            $price = PriceLists::priceForProduct($product, $priceTypeId, $visit->branch_id);
            $minimumPrice = null;
            if ($manualPriceSettings !== null) {
                try {
                    $minimumPrice = ManualPricePolicy::minimumAllowedPrice($manualPriceSettings, $product, (float) $price['price']);
                } catch (ValidationException $exception) {
                    // Keep the existing server-side validation as the authority when price configuration is incomplete.
                }
            }

            return [
                'id' => $product->id,
                'business_id' => $businessId,
                'category_id' => $product->category_id,
                'brand_id' => $product->brand_id,
                'category_name' => $product->category?->name,
                'brand_name' => $product->brand?->name,
                'name' => $product->name,
                'code' => $product->code,
                'barcode' => $product->barcode,
                'sale_price' => $price['price'],
                'minimum_price' => $minimumPrice,
                'allow_decimal_quantity' => (bool) $product->allow_decimal_quantity,
                'price_type_id' => $price['price_type_id'],
                'image_url' => $product->image_url,
                'stock' => $stock,
                'reserved_stock' => $reserved,
                'reserved_total' => $reserved,
                'reserved_pre_sales' => ProductQuantityPolicy::canonical($breakdown['reserved_pre_sales'] ?? 0),
                'reserved_credit_reservations' => ProductQuantityPolicy::canonical($breakdown['reserved_credit_reservations'] ?? 0),
                'reserved_other' => ProductQuantityPolicy::canonical($breakdown['reserved_other'] ?? 0),
                'available_stock' => ProductQuantityPolicy::signed($breakdown['available_stock'] ?? ProductQuantityPolicy::subtract($stock, $reserved)),
            ];
        });
    }

    /** @return \Illuminate\Support\Collection<int, Product> */
    private function activePreSaleProducts(array $rows): \Illuminate\Support\Collection
    {
        $productIds = collect($rows)
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $products = Product::query()
            ->where('business_id', currentBusinessId())
            ->whereIn('id', $productIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        if ($products->count() !== $productIds->count()) {
            throw ValidationException::withMessages(['items' => 'Uno de los productos no existe o está inactivo.']);
        }

        return $products;
    }

    private function canonicalRouteItemQuantity(mixed $quantity, string $field): int|string
    {
        try {
            return ProductQuantityPolicy::canonicalForIdempotency($quantity);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([$field => $exception->errors()['quantity']]);
        }
    }

    /**
     * Resolve the commercial values server-side for both cart drafts and the
     * final save. The browser only proposes a cart; it is never authoritative
     * for availability or the configured price.
     *
     * @return array{lines: array<int, array<string, mixed>>, subtotal: float, discount_total: float, total: float}
     */
    private function resolvePreSaleLines(RouteVisit $visit, array $rows, \Illuminate\Support\Collection $products): array
    {
        $configuredPriceTypeId = $this->preSalePriceTypeId(currentBusinessId());
        $manualPriceEnabled = $this->preSaleManualPriceEnabled(currentBusinessId());
        $lines = [];
        $subtotal = 0.0;
        $discountTotal = 0.0;

        foreach ($rows as $index => $row) {
            $productId = (int) $row['product_id'];
            if (isset($lines[$productId])) {
                throw ValidationException::withMessages(['items' => 'Un producto solo puede aparecer una vez en la preventa.']);
            }

            /** @var Product $product */
            $product = $products->get($productId);
            $price = PriceLists::priceForProduct($product, $configuredPriceTypeId, (int) $visit->branch_id);
            try {
                $quantity = ProductQuantityPolicy::positive($product, $row['quantity']);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => $exception->errors()['quantity'][0] ?? 'La cantidad no es válida para este producto.',
                ]);
            }
            $discount = round((float) ($row['discount'] ?? 0), 2);
            $manualPrice = (bool) ($row['manual_price'] ?? false);
            $unitPrice = round((float) ($price['price'] ?? $product->sale_price), 2);

            if ($manualPrice) {
                if (! $manualPriceEnabled) {
                    throw ValidationException::withMessages([
                        'items' => 'El precio manual no está permitido para preventas.',
                    ]);
                }

                $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
                $this->validatePreSaleManualPrice($product, $unitPrice);
            }

            $lineSubtotal = round((float) bcmul($quantity, number_format($unitPrice, 2, '.', ''), ProductQuantityPolicy::SCALE + 2), 2);
            $lineTotal = max(0, round($lineSubtotal - $discount, 2));
            $lines[$productId] = [
                'product_id' => $productId,
                'price_type_id' => $price['price_type_id'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'original_price' => $price['price'],
                'manual_price' => $manualPrice,
                'discount' => $discount,
                'total' => $lineTotal,
                'notes' => $row['notes'] ?? null,
            ];
            $subtotal += $lineSubtotal;
            $discountTotal += $discount;
        }

        return [
            'lines' => array_values($lines),
            'subtotal' => round($subtotal, 2),
            'discount_total' => round($discountTotal, 2),
            'total' => round(max(0, $subtotal - $discountTotal), 2),
        ];
    }

    /**
     * Update draft lines in place while their current reservations are still
     * active. This makes an edit account for its own existing hold and avoids
     * the release/recreate window from the old final-save implementation.
     *
     * @param array<int, array<string, mixed>> $lines
     */
    private function syncPreSaleDraftItems(PreSale $preSale, RouteVisit $visit, \Illuminate\Support\Collection $products, array $lines, StockReservationService $reservations): array
    {
        $existingItems = PreSaleItem::query()
            ->where('business_id', currentBusinessId())
            ->where('pre_sale_id', $preSale->id)
            ->lockForUpdate()
            ->get();
        $existingByProduct = $existingItems->keyBy('product_id');
        $lineProductIds = collect($lines)->pluck('product_id')->map(fn ($id) => (int) $id)->all();
        $allProductIds = collect($existingItems->pluck('product_id'))
            ->merge($lineProductIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $reservations->lockStockRowsForReservation(
            currentBusinessId(),
            (int) $visit->branch_id,
            $allProductIds,
        );

        foreach ($lines as $line) {
            /** @var Product $product */
            $product = $products->get((int) $line['product_id']);
            $existing = $existingByProduct->get((int) $line['product_id']);
            BranchInventory::ensureProductInBranch($product, (int) $visit->branch_id);
            $reservations->assertAvailableForReservation(
                currentBusinessId(),
                (int) $visit->branch_id,
                $product,
                $line['quantity'],
                $existing?->id,
            );
        }

        $lineIds = collect($lineProductIds)->flip();
        foreach ($existingItems as $existing) {
            if (! $lineIds->has((int) $existing->product_id)) {
                $reservations->releasePreSaleItemReservations($existing);
                $existing->delete();
            }
        }

        foreach ($lines as $line) {
            $existing = $existingByProduct->get((int) $line['product_id']);
            $attributes = ['business_id' => currentBusinessId(), ...$line];

            if ($existing) {
                $existing->update($attributes);
            } else {
                $preSale->items()->create($attributes);
            }
        }

        $preSale->unsetRelation('items');
        $reservations->syncPreSaleReservations($preSale);

        return $allProductIds;
    }

    private function preSalePriceTypeId(int $businessId): ?int
    {
        $priceTypeId = TenantSetting::query()
            ->where('business_id', $businessId)
            ->value('pre_sale_price_type_id');

        if (! $priceTypeId) {
            return null;
        }

        return (int) $priceTypeId;
    }

    private function preSaleManualPriceEnabled(int $businessId): bool
    {
        $settings = TenantSetting::query()
            ->where('business_id', $businessId)
            ->first(['allow_manual_price', 'pre_sale_allow_manual_price']);

        return (bool) ($settings?->allow_manual_price) && (bool) ($settings?->pre_sale_allow_manual_price);
    }

    private function validatePreSaleManualPrice(Product $product, float $unitPrice): void
    {
        $settings = TenantSetting::query()
            ->where('business_id', $product->business_id)
            ->first();
        $mainPrice = PriceLists::priceForProduct($product, $this->preSalePriceTypeId((int) $product->business_id))['price'];

        ManualPricePolicy::validateUnitPrice($settings, $product, $unitPrice, (float) $mainPrice);

        return;

        $minMargin = (float) TenantSetting::query()
            ->where('business_id', $product->business_id)
            ->value('manual_price_min_margin_percent');
        $cost = (float) ($product->cost_price ?? 0);
        $minimum = $cost > 0 ? round($cost * (1 + ($minMargin / 100)), 2) : 0;

        if ($unitPrice <= 0 || ($minimum > 0 && $unitPrice < $minimum)) {
            throw ValidationException::withMessages([
                'items' => 'Este precio no está permitido.',
            ]);
        }
    }

    private function validateRouteCustomer(Request $request, bool $requireAnyName = true, ?Customer $existingCustomer = null): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'commercial_name' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'doc_type' => ['nullable', 'string', 'max:30'],
            'doc_number' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:255'],
            'address_reference' => ['nullable', 'string', 'max:1000'],
            'department' => ['nullable', 'string', 'max:100'],
            'municipality' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ], [
            'name.required' => 'El nombre del cliente es obligatorio.',
        ]);

        $submittedDocType = trim((string) ($data['doc_type'] ?? ''));
        $docType = CustomerIdentity::normalizeGuatemalaDocType($submittedDocType);

        if ($this->currentBusinessCountry() === 'GT') {
            if ($submittedDocType === '' && blank($data['doc_number'] ?? null) && $existingCustomer) {
                $submittedDocType = (string) $existingCustomer->doc_type;
                $data['doc_number'] = $existingCustomer->doc_number;
                $docType = CustomerIdentity::normalizeGuatemalaDocType($submittedDocType);
            }

            if ($submittedDocType !== '' && $docType === null) {
                throw ValidationException::withMessages([
                    'doc_type' => 'El tipo de documento debe ser NIT, CUI o CF.',
                ]);
            }

            $identity = app(GuatemalaCustomerIdentityPolicy::class)->resolve(
                Business::query()->findOrFail(currentBusinessId()),
                $submittedDocType,
                $data['doc_number'] ?? null,
                $existingCustomer,
            );
            $docType = $identity['doc_type'];
            $data['doc_number'] = $identity['doc_number'];

            if (in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)) {
                $data['name'] = $identity['name'];
                $data['tax_lookup_verified_at'] = $identity['tax_lookup_verified_at'];
                $data['tax_lookup_payload'] = $identity['tax_lookup_payload'];
            }
        } else {
            $docType = CustomerIdentity::normalizeTaxId($data['doc_number'] ?? null) === CustomerIdentity::CF
                ? CustomerIdentity::CF
                : CustomerIdentity::NIT;
            $data['doc_number'] = $this->normalizeRouteCustomerDocument($data['doc_number'] ?? null);
        }

        $data['doc_type'] = $docType;
        $data['name'] = trim((string) ($data['name'] ?? ''));
        $data['commercial_name'] = trim((string) ($data['commercial_name'] ?? ''));
        $data['contact_name'] = trim((string) ($data['contact_name'] ?? ''));
        if ($requireAnyName && $data['name'] === '' && $data['commercial_name'] === '') {
            throw ValidationException::withMessages([
                'name' => 'Debes ingresar nombre o nombre del negocio.',
            ]);
        }

        if ($data['name'] === '' && $data['commercial_name'] !== '') {
            $data['name'] = $data['commercial_name'];
        }

        $data['phone'] = trim((string) ($data['phone'] ?? ''));
        $data['address'] = trim((string) ($data['address'] ?? ''));
        $data['address_reference'] = trim((string) ($data['address_reference'] ?? ''));
        $data['department'] = trim((string) ($data['department'] ?? ''));
        $data['municipality'] = trim((string) ($data['municipality'] ?? ''));
        $data['notes'] = trim((string) ($data['notes'] ?? ''));
        $this->validateRouteCustomerLocation($data['department'], $data['municipality']);

        return $data;
    }

    private function routeCustomerBranchLocationDefaults(?Branch $branch): array
    {
        $department = trim((string) ($branch?->department ?? ''));
        $municipality = trim((string) ($branch?->municipality ?? ''));

        if (
            $this->currentBusinessCountry() === 'GT'
            && (
                ! GuatemalaLocations::isValidDepartment($department)
                || ! GuatemalaLocations::isValidMunicipality($department, $municipality)
            )
        ) {
            return ['department' => '', 'municipality' => ''];
        }

        return [
            'department' => $department,
            'municipality' => $municipality,
        ];
    }

    private function findOrCreateRouteCustomer(array $data, ?Branch $defaultBranch = null): array
    {
        $businessId = currentBusinessId();
        $docType = $data['doc_type'];
        $docNumber = $data['doc_number'];
        $isFinalConsumer = $docType === CustomerIdentity::CF;
        $branchDefaults = $this->routeCustomerBranchLocationDefaults($defaultBranch);

        foreach (['department', 'municipality'] as $field) {
            if ($data[$field] === '' && $branchDefaults[$field] !== '') {
                $data[$field] = $branchDefaults[$field];
            }
        }

        if ($isFinalConsumer && CustomerIdentity::isGenericFinalConsumer('CF', $data['name'], $data)) {
            return [
                'customer' => Customer::getOrCreateGenericFinalConsumer($businessId),
                'created' => false,
            ];
        }

        if (! $isFinalConsumer && $this->currentBusinessCountry() !== 'GT') {
            $existing = Customer::query()
                ->where('business_id', $businessId)
                ->whereNull('merged_into_customer_id')
                ->where('doc_number', $docNumber)
                ->first();

            if ($existing) {
                return [
                    'customer' => $existing,
                    'created' => false,
                ];
            }

            $customer = Customer::query()->create([
                'business_id' => $businessId,
                'name' => $data['name'],
                'commercial_name' => $data['commercial_name'] !== '' ? $data['commercial_name'] : null,
                'contact_name' => $data['contact_name'] !== '' ? $data['contact_name'] : null,
                'doc_type' => $docType,
                'doc_number' => $docNumber,
                'address' => $data['address'] !== '' ? $data['address'] : null,
                'address_reference' => $data['address_reference'] !== '' ? $data['address_reference'] : null,
                'department' => $data['department'] !== '' ? $data['department'] : null,
                'municipality' => $data['municipality'] !== '' ? $data['municipality'] : null,
                'phone' => $data['phone'] !== '' ? $data['phone'] : null,
                'country' => $this->currentBusinessCountry(),
                'is_final_consumer' => false,
                'name_locked' => false,
            ]);

            return [
                'customer' => $customer,
                'created' => true,
            ];
        }

        if (! $isFinalConsumer) {
            $existing = Customer::findOrCreateByNormalizedTaxId($businessId, [
                'name' => $data['name'],
                'commercial_name' => $data['commercial_name'] !== '' ? $data['commercial_name'] : null,
                'contact_name' => $data['contact_name'] !== '' ? $data['contact_name'] : null,
                'doc_type' => $docType,
                'doc_number' => $docNumber,
                'address' => $data['address'] !== '' ? $data['address'] : null,
                'address_reference' => $data['address_reference'] !== '' ? $data['address_reference'] : null,
                'department' => $data['department'] !== '' ? $data['department'] : null,
                'municipality' => $data['municipality'] !== '' ? $data['municipality'] : null,
                'phone' => $data['phone'] !== '' ? $data['phone'] : null,
                'country' => $this->currentBusinessCountry(),
                'is_final_consumer' => false,
                'name_locked' => in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true),
                'tax_lookup_verified_at' => $data['tax_lookup_verified_at'] ?? null,
                'tax_lookup_payload' => $data['tax_lookup_payload'] ?? null,
            ]);

            if (! $existing->wasRecentlyCreated) {
                $payload = [];

                if (blank($existing->name) && $data['name'] !== '') {
                    $payload['name'] = $data['name'];
                }

                if (blank($existing->commercial_name) && $data['commercial_name'] !== '') {
                    $payload['commercial_name'] = $data['commercial_name'];
                }

                if (blank($existing->contact_name) && $data['contact_name'] !== '') {
                    $payload['contact_name'] = $data['contact_name'];
                }

                if (in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)) {
                    $payload['name'] = $data['name'];
                    $payload['name_locked'] = true;
                    $payload['tax_lookup_verified_at'] = $data['tax_lookup_verified_at'];
                    $payload['tax_lookup_payload'] = $data['tax_lookup_payload'];
                }

                foreach (['address', 'address_reference', 'department', 'municipality', 'phone'] as $field) {
                    if (
                        in_array($field, ['department', 'municipality'], true)
                        && $data[$field] !== ''
                        && $data[$field] === $branchDefaults[$field]
                    ) {
                        continue;
                    }

                    if (blank($existing->{$field}) && $data[$field] !== '') {
                        $payload[$field] = $data[$field];
                    }
                }

                if ($payload !== []) {
                    $existing->forceFill($payload)->save();
                }

                return ['customer' => $existing, 'created' => false];
            }

            return ['customer' => $existing, 'created' => true];
        }

        $customer = Customer::query()->create([
            'business_id' => $businessId,
            'name' => $data['name'],
            'commercial_name' => $data['commercial_name'] !== '' ? $data['commercial_name'] : null,
            'contact_name' => $data['contact_name'] !== '' ? $data['contact_name'] : null,
            'doc_type' => $docType,
            'doc_number' => $isFinalConsumer ? 'CF' : $docNumber,
            'address' => $data['address'] !== '' ? $data['address'] : null,
            'address_reference' => $data['address_reference'] !== '' ? $data['address_reference'] : null,
            'department' => $data['department'] !== '' ? $data['department'] : null,
            'municipality' => $data['municipality'] !== '' ? $data['municipality'] : null,
            'phone' => $data['phone'] !== '' ? $data['phone'] : null,
            'country' => $this->currentBusinessCountry(),
            'is_final_consumer' => $isFinalConsumer,
            'name_locked' => in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true),
            'tax_lookup_verified_at' => $data['tax_lookup_verified_at'] ?? null,
            'tax_lookup_payload' => $data['tax_lookup_payload'] ?? null,
        ]);

        return ['customer' => $customer, 'created' => true];
    }

    private function updateCustomerFromRouteData(Customer $customer, array $data, bool $allowFiscalFields): void
    {
        $payload = [
            'commercial_name' => $data['commercial_name'] !== '' ? $data['commercial_name'] : null,
            'contact_name' => $data['contact_name'] !== '' ? $data['contact_name'] : null,
            'address' => $data['address'] !== '' ? $data['address'] : null,
            'address_reference' => $data['address_reference'] !== '' ? $data['address_reference'] : null,
            'department' => $data['department'] !== '' ? $data['department'] : null,
            'municipality' => $data['municipality'] !== '' ? $data['municipality'] : null,
            'phone' => $data['phone'] !== '' ? $data['phone'] : null,
        ];

        if ($allowFiscalFields) {
            $docType = $data['doc_type'];
            $docNumber = $data['doc_number'];
            if ($docType !== CustomerIdentity::CF) {
                $duplicate = Customer::query()
                    ->where('business_id', currentBusinessId())
                    ->whereKeyNot($customer->id)
                    ->where('normalized_tax_id', $docNumber)
                    ->where(function ($query) use ($docType): void {
                        $query->where('doc_type', $docType);

                        if ($docType === CustomerIdentity::NIT) {
                            $query->orWhereNull('doc_type');
                        }
                    })
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'doc_number' => "Ya existe un cliente con este {$docType}.",
                    ]);
                }
            }

            $payload['name'] = $data['name'] !== '' ? $data['name'] : ($data['commercial_name'] ?: $customer->name);
            $payload['doc_type'] = $docType;
            $payload['doc_number'] = $docNumber;
            $payload['is_final_consumer'] = $docType === CustomerIdentity::CF;

            if (in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)) {
                $payload['name'] = $data['name'];
                $payload['name_locked'] = true;
                $payload['tax_lookup_verified_at'] = $data['tax_lookup_verified_at'];
                $payload['tax_lookup_payload'] = $data['tax_lookup_payload'];
            }
        }

        $customer->update($payload);
    }

    private function validateRouteCustomerLocation(?string $department, ?string $municipality): void
    {
        if ($this->currentBusinessCountry() !== 'GT') {
            return;
        }

        if (! GuatemalaLocations::isValidDepartment($department)) {
            throw ValidationException::withMessages([
                'department' => 'Selecciona un departamento válido.',
            ]);
        }

        if (! GuatemalaLocations::isValidMunicipality($department, $municipality)) {
            throw ValidationException::withMessages([
                'municipality' => 'Selecciona un municipio válido para el departamento.',
            ]);
        }
    }

    private function currentBusinessCountry(): string
    {
        return Business::query()->whereKey(currentBusinessId())->value('country') ?: 'GT';
    }

    private function routePreSaleInvoiceOptions(
        int $businessId,
        User $user,
        ?Business $business = null,
        ?TenantSetting $settings = null,
        ?TenantFelSetting $felSettings = null,
    ): array {
        $business ??= Business::query()->findOrFail($businessId);
        $settings ??= TenantSetting::query()->where('business_id', $businessId)->first();
        $felSettings ??= TenantFelSetting::query()->where('business_id', $businessId)->first();

        $invoiceAvailable = $business->country === 'GT'
            && (bool) ($settings?->allow_invoices ?? false)
            && module_enabled('fel_gt', $businessId)
            && (bool) $felSettings?->enabled
            && (bool) $felSettings?->isConfigured();

        return [
            'mode' => in_array($settings?->route_pre_sale_invoicing_mode, ['automatic', 'automatic_all'], true) ? 'automatic_all' : 'manual',
            'fel_automation_enabled' => (bool) config('fel.route_automation_enabled'),
            // Route closures always create the internal receipt. FEL is a later, separate action.
            'document_types' => ['receipt'],
            'fel_available' => $invoiceAvailable,
            'credit_enabled' => (bool) ($settings?->enable_credit_sales ?? false)
                && module_enabled('credits', $businessId)
                && Permissions::userHas($user, Permissions::CREDITS_SALES_CREATE),
            'payment_methods' => ['cash', 'card', 'transfer', 'check'],
        ];
    }

    private function canInvoiceRoutePreSales(User $user, array $invoiceOptions): bool
    {
        return Permissions::userHas($user, Permissions::ROUTES_PRE_SALES_INVOICE)
            && $invoiceOptions['document_types'] !== [];
    }

    private function canCertifyRoutePreSaleFel(PreSale $preSale, array $invoiceOptions, ?array $eligibility = null): bool
    {
        $eligibility ??= app(RoutePreSaleFelEligibilityService::class)->evaluate($preSale);

        return $invoiceOptions['fel_available']
            && $eligibility['eligible']
            && Permissions::userHas(request()->user(), Permissions::ROUTES_PRE_SALES_ADMIN_VIEW)
            && Permissions::userHas(request()->user(), Permissions::FEL_CERTIFY)
            && (int) BranchInventory::activeBranch((int) $preSale->business_id)->id === (int) $preSale->branch_id;
    }

    private function routePreSaleFelState(?Sale $sale): array
    {
        $status = $sale?->electronicDocument?->status ?? $sale?->certification_status;
        $status = in_array($status, ['pending', 'failed', 'unknown', 'certified'], true) ? $status : 'not_requested';

        return [
            'status' => $status,
            'error_message' => $sale?->electronicDocument?->error_message,
            'uuid' => $sale?->electronicDocument?->uuid ?: $sale?->fel_uuid,
        ];
    }

    private function assignCustomerToZone(RouteZone $zone, Customer $customer, ?string $notes = null): RouteZoneCustomer
    {
        abort_unless((int) $customer->business_id === currentBusinessId(), 403);

        $assignment = RouteZoneCustomer::query()
            ->where('business_id', currentBusinessId())
            ->where('route_zone_id', $zone->id)
            ->where('customer_id', $customer->id)
            ->lockForUpdate()
            ->first();

        if ($assignment) {
            $payload = ['is_active' => true];

            if ($assignment->visit_order === null) {
                $payload['visit_order'] = $this->nextZoneVisitOrder($zone);
            }

            if (filled($notes)) {
                $payload['notes'] = $notes;
            }

            $assignment->update($payload);

            return $assignment->refresh();
        }

        return RouteZoneCustomer::query()->create([
            'business_id' => currentBusinessId(),
            'route_zone_id' => $zone->id,
            'customer_id' => $customer->id,
            'visit_order' => $this->nextZoneVisitOrder($zone),
            'notes' => filled($notes) ? $notes : null,
            'is_active' => true,
        ]);
    }

    private function createMissingVisitsForOpenZoneWorkDays(RouteZone $zone, Customer $customer, RouteZoneCustomer $assignment): void
    {
        RouteWorkDay::query()
            ->where('business_id', currentBusinessId())
            ->where('route_zone_id', $zone->id)
            ->where('status', 'open')
            ->get()
            ->each(fn (RouteWorkDay $workDay) => $this->createVisitForWorkDay($workDay, $customer, $assignment));
    }

    private function createVisitForWorkDay(RouteWorkDay $workDay, Customer $customer, RouteZoneCustomer $assignment): RouteVisit
    {
        return RouteVisit::query()->firstOrCreate(
            [
                'route_work_day_id' => $workDay->id,
                'customer_id' => $customer->id,
            ],
            [
                'business_id' => currentBusinessId(),
                'branch_id' => $workDay->branch_id,
                'route_zone_id' => $workDay->route_zone_id,
                'seller_id' => $workDay->seller_id,
                'visit_order' => $assignment->visit_order ?? $this->nextWorkDayVisitOrder($workDay),
                'status' => 'pending',
                'notes' => $assignment->notes,
            ],
        );
    }

    private function nextZoneVisitOrder(RouteZone $zone): int
    {
        return ((int) RouteZoneCustomer::query()
            ->where('business_id', currentBusinessId())
            ->where('route_zone_id', $zone->id)
            ->max('visit_order')) + 1;
    }

    private function nextWorkDayVisitOrder(RouteWorkDay $workDay): int
    {
        return ((int) RouteVisit::query()
            ->where('business_id', currentBusinessId())
            ->where('route_work_day_id', $workDay->id)
            ->max('visit_order')) + 1;
    }

    private function normalizeRouteCustomerDocument(?string $value): string
    {
        return CustomerIdentity::normalizeTaxId($value) ?? '';
    }

    private function authorizeBusiness(RouteZone $zone): void
    {
        abort_unless((int) $zone->business_id === currentBusinessId(), 403);
        $this->authorizeBranch(request(), (int) $zone->branch_id);
    }

    private function authorizeBranch(Request $request, int $branchId): void
    {
        $businessId = currentBusinessId();

        if (BranchInventory::branchesEnabled($businessId)) {
            app(BranchAccessService::class)->assertCanAccessBranch($request->user(), $branchId, $businessId);
        }
    }

    private function authorizedBranchIds(Request $request, int $businessId): array
    {
        if (! BranchInventory::branchesEnabled($businessId)) {
            return Branch::query()->where('business_id', $businessId)->where('is_active', true)->pluck('id')->all();
        }

        return app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId)->pluck('id')->all();
    }

    private function sellerBranch(Request $request): ?Branch
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }

        $businessId = currentBusinessId();
        $branch = $user->current_branch_id
            ? Branch::query()
            ->where('business_id', currentBusinessId())
            ->where('is_active', true)
            ->find($user->current_branch_id)
            : null;

        if (! BranchInventory::branchesEnabled($businessId)) {
            return $branch ?? BranchInventory::defaultBranch($businessId);
        }

        return $branch && app(BranchAccessService::class)->canAccessBranch($user, $branch, $businessId)
            ? $branch
            : null;
    }

    private function authorizeSellerZone(Request $request, RouteZone $zone): void
    {
        $this->authorizeBusiness($zone);
        $branch = $this->sellerBranch($request);

        if (! $branch) {
            throw ValidationException::withMessages(['branch_id' => 'Tu usuario no tiene una sucursal asignada.']);
        }

        abort_unless((int) $zone->assigned_user_id === (int) $request->user()->id, 403);

        if ((int) $zone->branch_id !== (int) $branch->id) {
            throw ValidationException::withMessages(['branch_id' => 'Esta zona no pertenece a tu sucursal.']);
        }
    }

    private function authorizeSellerWorkDay(Request $request, RouteWorkDay $workDay): void
    {
        abort_unless((int) $workDay->business_id === currentBusinessId(), 403);
        abort_unless((int) $workDay->seller_id === (int) $request->user()->id, 403);
        $branch = $this->sellerBranch($request);
        abort_unless($branch && (int) $workDay->branch_id === (int) $branch->id, 403);
    }

    private function authorizeSellerVisit(Request $request, RouteVisit $visit): void
    {
        abort_unless((int) $visit->business_id === currentBusinessId(), 403);
        abort_unless((int) $visit->seller_id === (int) $request->user()->id, 403);
        $branch = $this->sellerBranch($request);
        abort_unless($branch && (int) $visit->branch_id === (int) $branch->id, 403);
    }

    private function assertVisitEditable(RouteVisit $visit): void
    {
        $visit->loadMissing('workDay');

        if ($visit->workDay->status !== 'open') {
            throw ValidationException::withMessages([
                'pre_sale' => 'La jornada está cerrada. La preventa ya no se puede editar.',
            ]);
        }
    }
}
