<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Branch;
use App\Models\CreditCustomerTransfer;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\Customer;
use App\Models\OperationIdempotencyKey;
use App\Models\Product;
use App\Models\Sale;
use App\Services\BranchAccessService;
use App\Support\BranchInventory;
use App\Support\BusinessCounter;
use App\Support\BusinessLogo;
use App\Support\Credits;
use App\Support\CustomerIdentity;
use App\Support\CustomerPrintLocation;
use App\Support\GuatemalaCustomerIdentityPolicy;
use App\Support\GuatemalaNitCustomerResolver;
use App\Support\IdempotencyService;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\Inventory\StockPolicy;
use App\Support\OperationDrafts;
use App\Support\Permissions;
use App\Support\PosReservationInvoiceContext;
use App\Support\StockAvailability;
use App\Services\Credits\CreditReservationAllocation;
use App\Services\Credits\CreditReservationFiscalHoldService;
use App\Services\Credits\CreditReservationInvoiceReadService;
use App\Services\Credits\CreditReservationPrintReadService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CreditReceiptController extends Controller
{
    private const OPEN_STATUSES = ['pending', 'partially_invoiced'];

    public function index(Request $request): Response
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_VIEW);
        $businessId = currentBusinessId();
        $search = trim((string) $request->query('search', ''));
        $status = $this->historyStatus($request);
        $statuses = $this->receiptStatuses($status);
        $matchingStatus = $statuses === [] ? '1 = 1' : 'credit_receipts.status IN ('.implode(', ', array_fill(0, count($statuses), '?')).')';

        $customers = $this->branchReceipts($businessId)
            ->join('customers', function ($join) {
                $join->on('customers.id', '=', 'credit_receipts.customer_id')
                    ->on('customers.business_id', '=', 'credit_receipts.business_id');
            })
            ->when($status === 'pending', fn ($query) => $query->whereIn('credit_receipts.status', self::OPEN_STATUSES))
            ->selectRaw('credit_receipts.customer_id, customers.name as customer_name, customers.doc_number as customer_doc_number')
            ->selectRaw('SUM(CASE WHEN credit_receipts.status IN (?, ?) THEN credit_receipts.pending_total ELSE 0 END) as pending_total', self::OPEN_STATUSES)
            ->selectRaw("SUM(CASE WHEN {$matchingStatus} THEN 1 ELSE 0 END) as receipts_count", $statuses)
            ->selectRaw("MAX(CASE WHEN {$matchingStatus} THEN credit_receipts.updated_at END) as last_movement_at", $statuses)
            ->groupBy('credit_receipts.customer_id', 'customers.name', 'customers.doc_number')
            ->when($statuses !== [], fn ($query) => $query->havingRaw("SUM(CASE WHEN {$matchingStatus} THEN 1 ELSE 0 END) > 0", $statuses))
            ->when($search !== '', fn ($query) => $query->havingRaw(
                'MAX(CASE WHEN customers.name LIKE ? OR customers.doc_number LIKE ? OR credit_receipts.customer_name LIKE ? OR credit_receipts.customer_doc_number LIKE ? THEN 1 ELSE 0 END) = 1',
                array_fill(0, 4, "%{$search}%"),
            ))
            ->orderByDesc('last_movement_at')
            ->orderBy('credit_receipts.customer_id')
            ->simplePaginate(25)
            ->appends(['search' => $search, 'status' => $status]);

        return Inertia::render('Credits/Index', [
            'customers' => $customers,
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function customer(Request $request, Customer $customer): Response
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_VIEW);
        abort_unless((int) $customer->business_id === (int) currentBusinessId(), 403);

        $businessId = currentBusinessId();
        $status = $this->historyStatus($request);
        $statuses = $this->receiptStatuses($status);
        $customerReceipts = $this->branchReceipts($businessId)->where('customer_id', $customer->id);
        $pendingReceipts = (clone $customerReceipts)->whereIn('status', self::OPEN_STATUSES);
        $receipts = (clone $customerReceipts)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->latest()
            ->orderByDesc('id')
            ->simplePaginate(25, ['id', 'receipt_number', 'created_at', 'total', 'pending_total', 'status'])
            ->appends(['status' => $status]);

        $pendingLines = CreditReceiptLine::query()
            ->where('business_id', $businessId)
            ->whereIn('credit_receipt_id', (clone $pendingReceipts)->select('id'))
            ->whereIn('status', self::OPEN_STATUSES)
            ->where('qty_pending', '>', 0)
            ->orderByDesc('credit_receipt_id')
            ->orderBy('id')
            ->get(['id', 'credit_receipt_id', 'product_name', 'qty_pending', 'unit_price', 'pending_total']);

        return Inertia::render('Credits/Customer', [
            'customer' => $customer,
            'receipts' => $receipts,
            'status' => $status,
            'pending_total' => round((float) $pendingReceipts->sum('pending_total'), 2),
            'pending_lines' => $pendingLines,
            'can_print' => Permissions::userHas($request->user(), Permissions::CREDITS_PRINT),
        ]);
    }

    public function show(Request $request, CreditReceipt $creditReceipt): Response
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_VIEW);
        $this->authorizeReceipt($creditReceipt);
        $businessId = currentBusinessId();
        $relatedSales = null;

        if (module_enabled('pos', $businessId) && Permissions::userHas($request->user(), Permissions::SALES_VIEW)) {
            $relatedSales = Sale::query()
                ->join('credit_receipt_line_invoice as allocation', 'allocation.sale_id', '=', 'sales.id')
                ->join('credit_receipt_lines as receipt_line', 'receipt_line.id', '=', 'allocation.credit_receipt_line_id')
                ->where('sales.business_id', $businessId)
                ->where('allocation.business_id', $businessId)
                ->where('receipt_line.business_id', $businessId)
                ->where('receipt_line.credit_receipt_id', $creditReceipt->id)
                ->when(BranchInventory::branchesEnabled($businessId), function ($query) use ($request, $businessId) {
                    $branchIds = app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId)->pluck('id');
                    $query->where(fn ($query) => $query->whereNull('sales.branch_id')->orWhereIn('sales.branch_id', $branchIds));
                })
                ->select('sales.id', 'sales.business_number', 'sales.document_type', 'sales.status')
                ->selectRaw('MIN(CASE WHEN allocation.reversed_at IS NULL THEN 0 ELSE 1 END) as reversed')
                ->groupBy('sales.id', 'sales.business_number', 'sales.document_type', 'sales.status')
                ->orderByDesc('sales.id')
                ->simplePaginate(20)
                ->through(fn (Sale $sale) => [
                    'id' => $sale->id,
                    'display_number' => format_sale_number($sale),
                    'document_type' => $sale->document_type,
                    'reversed' => (bool) $sale->reversed || $sale->status === 'cancelled',
                ]);
        }

        return Inertia::render('Credits/Show', [
            'receipt' => $creditReceipt->load('lines'),
            'related_sales' => $relatedSales,
            'can_print' => Permissions::userHas($request->user(), Permissions::CREDITS_PRINT),
        ]);
    }

    private function branchReceipts(int $businessId): Builder
    {
        return CreditReceipt::query()
            ->where('credit_receipts.business_id', $businessId)
            ->when(BranchInventory::branchesEnabled($businessId), fn ($query) => $query
                ->where('credit_receipts.branch_id', BranchInventory::activeBranch($businessId)->id));
    }

    private function historyStatus(Request $request): string
    {
        $status = $request->query('status', 'pending');

        return in_array($status, ['pending', 'invoiced', 'cancelled', 'all'], true) ? $status : 'pending';
    }

    private function receiptStatuses(string $status): array
    {
        return match ($status) {
            'pending' => self::OPEN_STATUSES,
            'all' => [],
            default => [$status],
        };
    }

    public function recoverCustomerIdentity(Request $request, GuatemalaCustomerIdentityPolicy $policy): JsonResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_CREATE);
        $business = Business::query()->findOrFail(currentBusinessId());
        abort_unless(strtoupper((string) $business->country) === 'GT', 403);

        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'min:1'],
            'doc_type' => ['required', 'in:NIT,CUI'],
            'doc_number' => ['required', 'string', 'max:64'],
        ]);
        $docType = $data['doc_type'];
        $docNumber = CustomerIdentity::normalizeDocument($docType, $data['doc_number']) ?? '';
        $customer = Customer::query()->where('business_id', $business->id)
            ->whereNull('merged_into_customer_id')->findOrFail($data['customer_id']);

        $verified = $docNumber !== '' && $docNumber !== CustomerIdentity::CF
            && ($docType === CustomerIdentity::CUI ? CustomerIdentity::isValidCui($docNumber) : preg_match('/^[A-Z0-9]+$/', $docNumber))
            && $policy->isExactVerifiedIdentity($business, $customer, $docType, $docNumber);

        return response()->json(['identity' => $verified ? [
            'customer_id' => $customer->id,
            'doc_type' => $docType,
            'doc_number' => $docNumber,
            'name' => $customer->name,
            'tax_lookup_verified_at' => $customer->tax_lookup_verified_at->toIso8601String(),
        ] : null])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $businessId = currentBusinessId();
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_CREATE);
        $activeBranch = BranchInventory::activeBranch($businessId);
        if (PosReservationInvoiceContext::current($request, $businessId, $activeBranch->id)) {
            throw ValidationException::withMessages([
                'reservation_invoice' => 'Sal de la facturación de la reserva antes de generar otra.',
            ]);
        }

        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'branch_id' => ['nullable', 'integer'],
            'draft_id' => ['nullable', 'integer', 'exists:operation_drafts,id'],
            'reservation_invoice_version' => ['prohibited'],
            'customer' => ['required', 'array'],
            'customer.id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer.name' => ['nullable', 'string', 'max:255'],
            'customer.doc_type' => ['required', 'string', 'max:50'],
            'customer.doc_number' => ['required', 'string', 'max:50'],
            'customer.address' => ['nullable', 'string', 'max:255'],
            'customer.address_reference' => ['nullable', 'string', 'max:2000'],
            'customer.municipality' => ['nullable', 'string', 'max:255'],
            'customer.department' => ['nullable', 'string', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.credit_line_id' => ['prohibited'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0'],
            'items.*.line_discount_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'items.*.line_discount_reason' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'array'],
            'discount.type' => ['required_with:discount', 'in:fixed,percent'],
            'discount.value' => ['required_with:discount', 'numeric', 'decimal:0,2', 'min:0'],
            'discount.reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $docType = CustomerIdentity::normalizeGuatemalaDocType($data['customer']['doc_type']) ?? '';
        $docNumber = CustomerIdentity::normalizeDocument($docType, $data['customer']['doc_number']) ?? '';

        if ($docType === CustomerIdentity::CF || $docNumber === CustomerIdentity::CF) {
            $docType = CustomerIdentity::CF;
            $docNumber = CustomerIdentity::CF;
        }

        if (isset($data['draft_id'])) {
            $draft = OperationDrafts::activeQueryFor($request, 'pos_sale', $activeBranch->id)->find($data['draft_id']);
            $draftItems = $draft?->payload['cart'] ?? $draft?->payload['items'] ?? [];
            if (collect($draftItems)->contains(fn ($item) => filled(data_get($item, 'credit_line_id')))) {
                throw ValidationException::withMessages([
                    'reservation_invoice' => 'Un borrador de facturación de reserva no puede generar otra reserva.',
                ]);
            }
        }

        if (filled($data['branch_id'] ?? null)) {
            $submittedBranchId = (int) $data['branch_id'];
            $branchBelongsToBusiness = Branch::query()
                ->where('business_id', $businessId)
                ->whereKey($submittedBranchId)
                ->exists();

            if (! $branchBelongsToBusiness || $submittedBranchId !== (int) $activeBranch->id) {
                throw ValidationException::withMessages([
                    'branch_id' => 'La sucursal de la venta no coincide con la sucursal activa.',
                ]);
            }
        }

        $idempotencyResult = app(IdempotencyService::class)->run(
            $businessId,
            $activeBranch->id,
            $request->user()->id,
            'credit_receipt_store',
            $data['idempotency_key'],
            $this->creditReceiptIdempotencyPayload($data, $businessId, $activeBranch->id, $request->user()->id),
            function () use ($request, $businessId, $data, $docType, $docNumber, $activeBranch) {
                $receipt = DB::transaction(function () use ($request, $businessId, $data, $docType, $docNumber, $activeBranch) {
            abort_unless(Credits::reservationsEnabled($businessId), 403, 'Las reservas de crédito no están habilitadas para este negocio.');

            $branch = $activeBranch;
            $customer = $this->resolveCustomer($data['customer']);
            $customerDetails = $this->effectiveCustomerDetails($data['customer'], $customer);
            $shouldReserveStock = Credits::reserveStockOnCreditReservations($businessId);
            $subtotal = '0';
            $preparedLines = [];
            $requestedByProduct = [];
            $availableByProduct = [];

            foreach ($data['items'] as $itemIndex => $item) {
                $product = Product::query()
                    ->where('business_id', $businessId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->find($item['product_id']);

                if (! $product) {
                    throw ValidationException::withMessages(['items' => 'Uno o más productos no están disponibles.']);
                }

                BranchInventory::ensureProductInBranch($product, $branch->id);
                try {
                    $quantity = ProductQuantityPolicy::positive($product, $item['quantity']);
                } catch (ValidationException $exception) {
                    $errors = $exception->errors();

                    if (! array_key_exists('quantity', $errors)) {
                        throw $exception;
                    }

                    throw ValidationException::withMessages([
                        "items.{$itemIndex}.quantity" => $errors['quantity'],
                    ]);
                }
                $productId = (int) $product->id;
                $requestedByProduct[$productId] = bcadd(
                    $requestedByProduct[$productId] ?? '0',
                    $quantity,
                    ProductQuantityPolicy::SCALE,
                );
                $availableByProduct[$productId] ??= StockAvailability::availableStockExact($product, null, $branch->id);

                $unitPrice = $this->roundMoney((string) ($item['unit_price'] ?? $product->sale_price));
                $lineTotal = $this->quantityLineAmount($unitPrice, $quantity);
                $lineDiscount = $this->roundMoney((string) ($item['line_discount_amount'] ?? 0));
                if (bccomp($lineDiscount, $lineTotal, 2) > 0) throw ValidationException::withMessages(["items.{$itemIndex}.line_discount_amount" => 'El descuento de línea excede el subtotal.']);
                $subtotal = bcadd($subtotal, $lineTotal, 2);
                $preparedLines[] = compact('product', 'quantity', 'unitPrice', 'lineTotal', 'lineDiscount', 'item');
            }

            $hasDiscounts = bccomp((string) ($data['discount']['value'] ?? 0), '0', 2) > 0 || collect($preparedLines)->contains(fn ($line) => bccomp($line['lineDiscount'], '0', 2) > 0);
            if ($hasDiscounts && (!module_enabled('discounts') || !Permissions::canApplyDiscounts($request->user()))) abort(403, 'No tienes permiso para aplicar descuentos.');
            $eligible = array_reduce($preparedLines, fn ($total, $line) => bcadd($total, bcsub($line['lineTotal'], $line['lineDiscount'], 2), 2), '0.00');
            $discountType = $data['discount']['type'] ?? null;
            $discountValue = $this->roundMoney((string) ($data['discount']['value'] ?? 0));
            $generalDiscount = $discountType === 'percent' ? $this->roundMoney(bcdiv(bcmul($eligible, $discountValue, 8), '100', 8)) : $discountValue;
            if (bccomp($generalDiscount, $eligible, 2) > 0) throw ValidationException::withMessages(['discount.value' => 'El descuento general excede el importe elegible.']);
            $snapshot = app(CreditReservationAllocation::class)->snapshot(array_map(fn ($line) => ['quantity'=>$line['quantity'], 'unit_price'=>$line['unitPrice'], 'line_discount_amount'=>$line['lineDiscount']], $preparedLines), $generalDiscount);

            if ($shouldReserveStock && ! StockPolicy::allowsNegativeStockForBusinessId($businessId)) {
                foreach ($requestedByProduct as $productId => $requestedQuantity) {
                    if (bccomp($availableByProduct[$productId] ?? '0', $requestedQuantity, ProductQuantityPolicy::SCALE) < 0) {
                        throw ValidationException::withMessages([
                            'items' => 'No hay suficiente stock disponible.',
                        ]);
                    }
                }
            }

            // The idempotency transaction already holds the tenant's reservation mutation lock.
            $previousBalance = (string) $this->branchReceipts($businessId)
                ->where('customer_id', $customer->id)->whereIn('status', self::OPEN_STATUSES)->sum('pending_total');

            $receipt = CreditReceipt::query()->create([
                'business_id' => $businessId,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'customer_doc_type' => $docType,
                'customer_doc_number' => $docNumber,
                'customer_address' => $customerDetails['address'],
                'customer_address_reference' => $customerDetails['address_reference'],
                'customer_municipality' => $customerDetails['municipality'],
                'customer_department' => $customerDetails['department'],
                'customer_phone' => $customerDetails['phone'],
                'issued_previous_balance' => $previousBalance,
                'issued_new_balance' => bcadd($previousBalance, $snapshot['total'], 2),
                'issued_identity' => [
                    'customer_id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => $docType,
                    'doc_number' => $docNumber,
                    'location' => $customerDetails,
                    'branch_id' => $branch->id,
                    'branch_name' => $branch->name,
                    'timezone' => tenantTimezone($branch->business),
                ],
                'receipt_number' => BusinessCounter::nextAtLeast(
                    $businessId,
                    'credit_receipts',
                    fn (): int => (int) CreditReceipt::query()
                        ->where('business_id', $businessId)
                        ->max('receipt_number'),
                ),
                'status' => 'pending',
                'subtotal' => $subtotal,
                'snapshot_version' => 1, 'discount_type' => $discountType, 'discount_value' => $discountValue, 'discount_amount' => $generalDiscount, 'discount_reason' => $data['discount']['reason'] ?? null,
                'total' => $snapshot['total'], 'pending_total' => $snapshot['total'],
                'notes' => $data['note'] ?? null,
                'created_by' => $request->user()?->id,
            ]);

            foreach ($preparedLines as $index => $line) {
                /** @var Product $product */
                $product = $line['product'];
                CreditReceiptLine::query()->create([
                    'business_id' => $businessId,
                    'branch_id' => $branch->id,
                    'credit_receipt_id' => $receipt->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->code,
                    'issued_barcode' => $product->barcode,
                    'quantity' => $line['quantity'],
                    'qty_reserved' => $shouldReserveStock ? $line['quantity'] : 0,
                    'qty_pending' => $line['quantity'],
                    'unit_price' => $line['unitPrice'],
                    'subtotal_before_discount' => $snapshot['lines'][$index]['subtotal'], 'line_discount_amount' => $snapshot['lines'][$index]['line_discount_amount'], 'general_discount_amount' => $snapshot['lines'][$index]['general_discount_amount'], 'total_after_discount' => $snapshot['lines'][$index]['net_amount'], 'line_discount_reason' => $line['item']['line_discount_reason'] ?? null,
                    'discount_amount' => bcadd($snapshot['lines'][$index]['line_discount_amount'], $snapshot['lines'][$index]['general_discount_amount'], 2), 'line_total' => $snapshot['lines'][$index]['net_amount'], 'pending_total' => $snapshot['lines'][$index]['net_amount'],
                    'status' => 'pending',
                ]);
            }

            return $receipt;
                });

                return [
                    'result_id' => $receipt->id,
                    'response_payload' => ['credit_receipt_id' => $receipt->id],
                ];
            },
            'credit_receipt',
            beforeClaim: fn () => Credits::lockInventoryConfiguration($businessId, creditMutation: true),
        );
        $receipt = CreditReceipt::query()->findOrFail($idempotencyResult->resultId);

        $redirect = redirect()->route('sales.create')
            ->with('success', 'Crédito registrado correctamente.')
            ->with('credit_receipt_id', $receipt->id);

        if (! $idempotencyResult->replayed) {
            OperationDrafts::markConverted($data['draft_id'] ?? null, 'pos_sale', 'credit_receipt', $receipt->id, $request);
        }

        if (Permissions::userHas($request->user(), Permissions::CREDITS_PRINT)) {
            $redirect->with('credit_print_url', URL::temporarySignedRoute('credits.receipts.print', now()->addMinutes(10), ['creditReceipt' => $receipt->id]));
        }

        return $redirect;
    }

    public function print(CreditReceipt $creditReceipt)
    {
        abort_unless(Credits::reservationsEnabled(), 403, 'Las reservas de crédito no están habilitadas para este negocio.');
        $this->authorizeReceipt($creditReceipt);
        abort_unless(Permissions::userHas(request()->user(), Permissions::CREDITS_PRINT) || request()->hasValidSignature(), 403);

        $creditReceipt->load([
            'business.tenantSetting', 'branch', 'createdBy:id,name',
            'customer' => fn ($query) => $query->where('business_id', $creditReceipt->business_id),
            'lines' => fn ($query) => $query->where('business_id', $creditReceipt->business_id)
                ->when(BranchInventory::branchesEnabled($creditReceipt->business_id), fn ($lines) => $lines
                    ->where('branch_id', $creditReceipt->branch_id))
                ->orderBy('id'),
            'lines.product' => fn ($query) => $query->where('business_id', $creditReceipt->business_id),
        ]);
        $format = $creditReceipt->business->tenantSetting?->receipt_format === 'document' ? 'document' : 'ticket';
        $printDetails = $this->creditReceiptPrintDetails($creditReceipt);

        return response()->view("credits.receipt-{$format}", [
            'receipt' => $creditReceipt,
            'logoUrl' => BusinessLogo::forPrint($creditReceipt->business, $creditReceipt->branch),
            'number' => Credits::formatNumber($creditReceipt),
            'previousPending' => $creditReceipt->issued_previous_balance,
            'newPending' => $creditReceipt->issued_new_balance,
            'issuedIdentity' => $creditReceipt->issued_identity,
            'customerLocation' => $printDetails['customer_location'],
            'delivery' => $printDetails['delivery'],
        ]);
    }

    public function printGeneral(Request $request, Customer $customer, CreditReservationPrintReadService $reader)
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_PRINT);
        $businessId = currentBusinessId();
        abort_unless((int) $customer->business_id === (int) $businessId, 403);

        $business = Business::query()->with('tenantSetting')->findOrFail($businessId);
        $scoped = BranchInventory::branchesEnabled($businessId);
        if ($scoped) {
            $branches = app(BranchAccessService::class)->authorizedBranches($request->user(), $business);
            $selectedId = (int) (session('active_branch_id') ?: $request->user()->current_branch_id);
            $branch = $branches->firstWhere('id', $selectedId) ?? $branches->first();
            abort_unless($branch, 403);
        } else {
            $branch = Branch::query()->where('business_id', $businessId)
                ->orderByRaw("CASE WHEN code = 'MAIN' THEN 0 ELSE 1 END")
                ->orderByDesc('is_active')->orderBy('id')->first();
        }

        $pending = $reader->pending($businessId, $customer->id, $scoped ? $branch->id : null);
        if ($pending['issues']) {
            return response()->view('credits.receipt-general-conflict', ['references' => $pending['issues']], 409)
                ->header('Cache-Control', 'private, no-store');
        }
        $document = $business->tenantSetting?->receipt_format === 'document';

        return response()->view('credits.receipt-general', [
            ...$pending,
            'business' => $business,
            'customer' => $customer,
            'branch' => $branch,
            'document' => $document,
            'logoUrl' => BusinessLogo::forPrint($business, $branch),
            'generatedAt' => now(tenantTimezone($business)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function cancelLine(Request $request, CreditReceiptLine $line): RedirectResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_CANCEL_LINES);
        abort_unless((int) $line->business_id === (int) currentBusinessId(), 403);
        $this->authorizeReceipt($line->receipt);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ]);

        app(IdempotencyService::class)->run(
            (int) $line->business_id,
            (int) $line->branch_id,
            $request->user()->id,
            'credit_receipt_line_cancel',
            $data['idempotency_key'],
            [
                'business_id' => (int) $line->business_id,
                'branch_id' => (int) $line->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'credit_receipt_line_cancel',
                'line_id' => $line->id,
                'reason' => $data['reason'],
            ],
            function () use ($line) {
                DB::transaction(function () use ($line) {
            $line = CreditReceiptLine::query()
                ->where('business_id', currentBusinessId())
                ->lockForUpdate()
                ->findOrFail($line->id);

            if (bccomp((string) $line->qty_pending, '0', ProductQuantityPolicy::SCALE) <= 0
                || ! in_array($line->status, self::OPEN_STATUSES, true)
                || ! in_array($line->receipt->status, self::OPEN_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'line' => 'Esta línea de crédito ya no está pendiente.',
                ]);
            }

            app(CreditReservationFiscalHoldService::class)->assertAvailable((int) $line->business_id, (int) $line->branch_id, [
                ['credit_line_id' => $line->id],
            ], errorKey: 'line');

            $line->update([
                'qty_cancelled' => bcadd((string) $line->qty_cancelled, (string) $line->qty_pending, ProductQuantityPolicy::SCALE),
            ]);

            $line = Credits::refreshLine($line);
            Credits::refreshReceipt($line->receipt);
                });

                return [
                    'result_id' => $line->id,
                    'response_payload' => ['line_id' => $line->id],
                ];
            },
            'credit_receipt_line',
            beforeClaim: fn () => Credits::lockInventoryConfiguration((int) $line->business_id, creditMutation: true),
        );

        return back()->with('success', 'Línea de crédito cancelada.');
    }

    public function invoiceSelection(Request $request): RedirectResponse|JsonResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_INVOICE);

        $data = $request->validate([
            'line_ids' => ['required', 'array', 'min:1'],
            'line_ids.*' => ['integer', 'exists:credit_receipt_lines,id'],
        ]);

        $businessId = currentBusinessId();
        $branchId = BranchInventory::activeBranch($businessId)->id;
        $count = CreditReceiptLine::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->whereIn('id', $data['line_ids'])
            ->where('qty_pending', '>', 0)
            ->whereIn('status', self::OPEN_STATUSES)
            ->whereHas('receipt', fn ($query) => $query
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->whereIn('status', self::OPEN_STATUSES))
            ->count();

        if ($count !== count(array_unique($data['line_ids']))) {
            throw ValidationException::withMessages(['line_ids' => 'Algunas líneas de crédito ya no están pendientes.']);
        }

        $lineIds = array_values(array_unique(array_map('intval', $data['line_ids'])));
        $context = PosReservationInvoiceContext::start($request, $businessId, $branchId, $lineIds);
        if ($request->expectsJson()) {
            return response()->json(['reservation_invoice_context' => $context]);
        }

        return redirect()->route('sales.create')
            ->with('success', 'Selección enviada al POS.')
            ->with('credit_invoice_line_ids', $lineIds);
    }

    public function cancelInvoiceSelection(Request $request): \Illuminate\Http\Response
    {
        $data = $request->validate(['context' => ['required', 'uuid']]);
        $businessId = currentBusinessId();
        PosReservationInvoiceContext::clear($request, $businessId, BranchInventory::activeBranch($businessId)->id, $data['context']);

        return response()->noContent();
    }

    public function invoiceLines(Request $request, CreditReservationInvoiceReadService $readService): JsonResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_INVOICE);
        $data = $request->validate([
            'line_ids' => ['required', 'array', 'min:1'],
            'line_ids.*' => ['integer', 'exists:credit_receipt_lines,id'],
        ]);
        $lineIds = array_values(array_unique($data['line_ids']));
        $lines = $readService->linesForInvoice(
            currentBusinessId(),
            (int) BranchInventory::activeBranch(currentBusinessId())->id,
            $lineIds,
        );

        if ($lines->count() !== count($lineIds)) {
            throw ValidationException::withMessages(['line_ids' => 'Algunas líneas de crédito ya no están pendientes en la sucursal activa.']);
        }

        $customerIds = $lines->pluck('receipt.customer_id')->filter()->unique();
        if ($customerIds->count() !== 1) {
            throw ValidationException::withMessages(['line_ids' => 'Las líneas seleccionadas deben pertenecer al mismo cliente.']);
        }

        return response()->json([
            'data' => [
                'customer_id' => (int) $customerIds->first(),
                'lines' => $lines->map(fn (CreditReceiptLine $line) => $readService->lineContract($line))->values(),
            ],
        ]);
    }

    public function invoicePreview(Request $request, CreditReservationInvoiceReadService $readService): JsonResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_INVOICE);
        if ($request->exists('reservation_invoice_version')) {
            return app(SaleController::class)->reservationCommercialPreview($request);
        }
        $data = $request->validate([
            'line_id' => ['required', 'integer', 'exists:credit_receipt_lines,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        $lines = $readService->linesForInvoice(
            currentBusinessId(),
            (int) BranchInventory::activeBranch(currentBusinessId())->id,
            [(int) $data['line_id']],
        );

        if ($lines->count() !== 1) {
            throw ValidationException::withMessages(['line_id' => 'La línea de crédito ya no está pendiente en la sucursal activa.']);
        }

        return response()->json(['data' => $readService->preview($lines->first(), $data['quantity'])]);
    }

    public function resolveNit(Request $request): JsonResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_TRANSFER_CUSTOMER);
        $business = Business::query()->findOrFail(currentBusinessId());

        try {
            $resolved = GuatemalaNitCustomerResolver::resolve($business, (string) $request->query('nit'), allowCache: false);
            /** @var Customer $customer */
            $customer = $resolved['customer'];

            return response()->json([
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'doc_type' => $customer->doc_type,
                    'doc_number' => $customer->doc_number,
                    'address' => $customer->address,
                    'tax_lookup_verified_at' => $customer->tax_lookup_verified_at?->toIso8601String(),
                ],
                'source' => $resolved['source'],
            ]);
        } catch (ValidationException $exception) {
            $message = $exception->errors()['to_customer_doc_number'][0]
                ?? $exception->errors()['nit'][0]
                ?? GuatemalaNitCustomerResolver::LOOKUP_ERROR_MESSAGE;

            return response()->json([
                'message' => $message,
                'errors' => ['nit' => [$message]],
            ], 422);
        }
    }

    public function transfer(Request $request, Customer $customer): RedirectResponse
    {
        $this->ensureCreditsAvailable($request, Permissions::CREDITS_TRANSFER_CUSTOMER);
        abort_unless((int) $customer->business_id === (int) currentBusinessId(), 403);

        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'to_customer_doc_number' => ['required', 'string', 'max:50'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $businessId = currentBusinessId();
        $branchId = BranchInventory::activeBranch($businessId)->id;
        $userId = $request->user()->id;
        $operationType = 'credit_customer_transfer';
        $idempotencyKey = $data['idempotency_key'];
        $idempotency = app(IdempotencyService::class);
        $payload = [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'operation_type' => $operationType,
            'from_customer_id' => $customer->id,
            'to_customer_doc_number' => GuatemalaNitCustomerResolver::normalize($data['to_customer_doc_number']),
            'reason' => $data['reason'],
        ];

        $hasPending = $this->branchReceipts($businessId)
            ->where('customer_id', $customer->id)
            ->whereIn('status', self::OPEN_STATUSES)
            ->whereHas('lines', fn ($query) => $query->where('business_id', $businessId)
                ->whereIn('status', self::OPEN_STATUSES)
                ->where('qty_pending', '>', 0))
            ->exists();

        if (! $hasPending) {
            $destinationId = OperationIdempotencyKey::query()
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('user_id', $userId)
                ->where('operation_type', $operationType)
                ->where('idempotency_key', $idempotencyKey)
                ->where('status', IdempotencyService::STATUS_COMPLETED)
                ->value('result_id');

            if ($destinationId !== null && $idempotency->replayCompleted(
                $businessId,
                $branchId,
                $userId,
                $operationType,
                $idempotencyKey,
                $payload + ['to_customer_id' => (int) $destinationId],
            )) {
                return redirect()->route('credits.customers.show', $destinationId)->with('success', 'Deuda transferida.');
            }

            throw ValidationException::withMessages([
                'customer' => 'No hay reservas pendientes para transferir.',
            ]);
        }

        $business = Business::query()->findOrFail($businessId);
        $resolved = GuatemalaNitCustomerResolver::resolve($business, $data['to_customer_doc_number'], allowCache: false);
        /** @var Customer $to */
        $to = $resolved['customer'];

        $idempotency->run(
            $businessId,
            $branchId,
            $userId,
            $operationType,
            $idempotencyKey,
            $payload + ['to_customer_id' => $to->id],
            function () use ($request, $customer, $to, $data, $resolved) {
                DB::transaction(function () use ($request, $customer, $to, $data, $resolved) {
            $receipts = $this->branchReceipts(currentBusinessId())
                ->where('customer_id', $customer->id)
                ->whereIn('status', self::OPEN_STATUSES)
                ->lockForUpdate()
                ->get();

            if ($receipts->isEmpty()) {
                throw ValidationException::withMessages([
                    'customer' => 'No hay reservas pendientes para transferir.',
                ]);
            }

            $pendingLines = CreditReceiptLine::query()
                ->where('business_id', currentBusinessId())
                ->whereIn('credit_receipt_id', $receipts->pluck('id'))
                ->whereIn('status', self::OPEN_STATUSES)
                ->where('qty_pending', '>', 0)
                ->lockForUpdate()
                ->get(['id', 'branch_id', 'credit_receipt_id']);

            if ($pendingLines->isEmpty()) {
                throw ValidationException::withMessages([
                    'customer' => 'No hay reservas pendientes para transferir.',
                ]);
            }

            foreach ($pendingLines->groupBy('branch_id') as $branchId => $lines) {
                app(CreditReservationFiscalHoldService::class)->assertAvailable(
                    currentBusinessId(),
                    (int) $branchId,
                    $lines->map(fn (CreditReceiptLine $line): array => ['credit_line_id' => $line->id])->all(),
                    errorKey: 'customer',
                );
            }

            $pendingReceiptIds = $pendingLines->pluck('credit_receipt_id')->unique();
            $receipts = $receipts->whereIn('id', $pendingReceiptIds)->values();
            CreditReceipt::query()
                ->whereKey($receipts->pluck('id'))
                ->update([
                    'customer_id' => $to->id,
                    'customer_name' => $to->name,
                    'customer_doc_type' => $to->doc_type,
                    'customer_doc_number' => $to->doc_number,
                    'customer_address' => $to->address,
                    'customer_address_reference' => $to->address_reference,
                    'customer_municipality' => $to->municipality,
                    'customer_department' => $to->department,
                    'customer_phone' => $to->phone,
                ]);

            CreditCustomerTransfer::query()->create([
                'business_id' => currentBusinessId(),
                'from_customer_id' => $customer->id,
                'to_customer_id' => $to->id,
                'transferred_by' => $request->user()?->id,
                'reason' => $data['reason'],
                'metadata' => [
                    'receipt_ids' => $receipts->pluck('id')->all(),
                    'pending_total' => round((float) $receipts->sum('pending_total'), 2),
                    'target_nit_entered' => GuatemalaNitCustomerResolver::normalize($data['to_customer_doc_number']),
                    'target_customer_source' => $resolved['source'],
                    'target_customer_name' => $to->name,
                    'resolved_at' => now()->toIso8601String(),
                ],
            ]);
                });

                return [
                    'result_id' => $to->id,
                    'response_payload' => ['customer_id' => $to->id],
                ];
            },
            'credit_customer_transfer',
            beforeClaim: fn () => Credits::lockInventoryConfiguration(currentBusinessId(), creditMutation: true),
        );

        return redirect()->route('credits.customers.show', $to)->with('success', 'Deuda transferida.');
    }

    private function ensureCreditsAvailable(Request $request, string $permission): void
    {
        if (! Credits::reservationsEnabled()) {
            throw ValidationException::withMessages([
                'document_type' => 'Las reservas de crédito no están habilitadas para este negocio.',
            ]);
        }

        abort_unless(Permissions::userHas($request->user(), $permission), 403);
    }

    private function authorizeReceipt(CreditReceipt $receipt): void
    {
        abort_unless((int) $receipt->business_id === (int) currentBusinessId(), 403);

        $businessId = currentBusinessId();
        if (BranchInventory::branchesEnabled($businessId)) {
            app(BranchAccessService::class)->assertCanAccessBranch(request()->user(), (int) $receipt->branch_id, $businessId);
        }
    }

    private function creditReceiptIdempotencyPayload(array $data, int $businessId, int $branchId, int $userId): array
    {
        return [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'operation_type' => 'credit_receipt_store',
            'customer' => $data['customer'] ?? null,
            'note' => $data['note'] ?? null,
            'items' => collect($data['items'] ?? [])
                ->map(fn (array $item) => [
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'quantity' => ProductQuantityPolicy::canonicalForIdempotency($item['quantity'] ?? 0),
                    'unit_price' => isset($item['unit_price']) ? round((float) $item['unit_price'], 4) : null,
                ])
                ->sortBy(fn (array $item) => implode('|', [$item['product_id'], $item['quantity'], $item['unit_price'] ?? '']))
                ->values()
                ->all(),
        ];
    }

    private function quantityLineAmount(string $unitPrice, string $quantity): string
    {
        return $this->roundMoney(bcmul($unitPrice, $quantity, 8));
    }

    private function roundMoney(string $amount): string
    {
        return bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }

    private function resolveCustomer(array $data): Customer
    {
        $businessId = currentBusinessId();
        $docType = CustomerIdentity::normalizeGuatemalaDocType($data['doc_type'] ?? null) ?? '';
        $docNumber = CustomerIdentity::normalizeDocument($docType, $data['doc_number'] ?? null);
        $name = trim((string) ($data['name'] ?? ''));
        $isFinalConsumer = $docNumber === 'CF' || $docType === 'CF';

        if ($isFinalConsumer) {
            $name = $name !== '' ? $name : 'Consumidor Final';

            if (CustomerIdentity::isCanonicalGenericFinalConsumer('CF', $name, true)) {
                throw ValidationException::withMessages([
                    'customer.name' => 'No puedes reservar crédito para Consumidor Final. Selecciona o registra un cliente identificable.',
                ]);
            }

            $customer = isset($data['id'])
                ? Customer::query()
                    ->where('business_id', $businessId)
                    ->whereNull('merged_into_customer_id')
                    ->find($data['id'])
                : null;

            if ($customer?->isGenericFinalConsumer()) {
                $customer = null;
            }

            $payload = [
                'business_id' => $businessId,
                'name' => $name,
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'country' => 'GT',
                'is_final_consumer' => true,
            ] + $this->effectiveCustomerDetails($data, $customer);

            if ($customer) {
                $customer->update($payload);

                $customer = $customer->refresh();
            } else {
                $customer = Customer::query()->create($payload);
            }

            if ($customer->isGenericFinalConsumer()) {
                throw ValidationException::withMessages([
                    'customer.name' => 'No puedes reservar crédito para Consumidor Final. Selecciona o registra un cliente identificable.',
                ]);
            }

            return $customer;
        }

        $existing = isset($data['id'])
            ? Customer::query()->where('business_id', $businessId)->whereNull('merged_into_customer_id')->find($data['id'])
            : null;

        try {
            $identity = app(GuatemalaCustomerIdentityPolicy::class)->resolve(
                Business::query()->findOrFail($businessId),
                $docType,
                $docNumber,
                $existing,
            );
        } catch (ValidationException $exception) {
            $message = $exception->errors()['doc_number'][0]
                ?? $exception->errors()['doc_type'][0]
                ?? 'No se pudo validar la identidad fiscal.';

            throw ValidationException::withMessages(['customer.doc_number' => $message]);
        }

        $docType = $identity['doc_type'];
        $docNumber = $identity['doc_number'];
        $name = trim((string) ($identity['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages([
                'customer.name' => 'La identidad fiscal debe incluir el nombre del cliente.',
            ]);
        }

        $payload = [
            'business_id' => $businessId,
            'name' => $name,
            'doc_type' => $docType,
            'doc_number' => $docNumber,
            'country' => 'GT',
            'is_final_consumer' => false,
            'name_locked' => true,
            'tax_lookup_verified_at' => $identity['tax_lookup_verified_at'],
            'tax_lookup_payload' => $identity['tax_lookup_payload'],
        ] + $this->effectiveCustomerDetails($data, null);

        $customer = Customer::findOrCreateByNormalizedTaxId($businessId, $payload);
        $customer->update($payload);

        return $customer->refresh();
    }

    /** @return array{address: ?string, address_reference: ?string, municipality: ?string, department: ?string, phone: ?string} */
    private function effectiveCustomerDetails(array $data, ?Customer $customer): array
    {
        $details = [];

        foreach (['address', 'address_reference', 'municipality', 'department', 'phone'] as $field) {
            $value = trim((string) ($data[$field] ?? ''));
            $details[$field] = $value !== '' ? $value : $customer?->{$field};
        }

        return $details;
    }

    /** @return array{customer_location: array{address: string, municipality: string, department: string, display: string}, delivery: array{address_reference: string, phone: string}} */
    private function creditReceiptPrintDetails(CreditReceipt $receipt): array
    {
        if ($receipt->issued_identity !== null) {
            $details = $receipt->issued_identity['location'];
            $details['display'] = CustomerPrintLocation::format($details);

            return ['customer_location' => $details, 'delivery' => $details];
        }

        $customerLocation = [
            'address' => trim((string) $receipt->customer_address) ?: trim((string) $receipt->customer?->address),
            'municipality' => trim((string) $receipt->customer_municipality) ?: trim((string) $receipt->customer?->municipality),
            'department' => trim((string) $receipt->customer_department) ?: trim((string) $receipt->customer?->department),
        ];
        $customerLocation['display'] = CustomerPrintLocation::format($customerLocation);

        return [
            'customer_location' => $customerLocation,
            'delivery' => [
                'address_reference' => trim((string) $receipt->customer_address_reference) ?: trim((string) $receipt->customer?->address_reference),
                'phone' => trim((string) $receipt->customer_phone) ?: trim((string) $receipt->customer?->phone),
            ],
        ];
    }
}
