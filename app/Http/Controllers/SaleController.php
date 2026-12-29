<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Quotation;
use App\Models\PriceType;
use App\Models\PreSale;
use App\Models\Sale;
use App\Models\Business;
use App\Models\Branch;
use App\Models\CashRegisterSession;
use App\Models\Category;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Customer;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\FelReconciliationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\StockMovement;
use App\Models\TenantSetting;
use App\Models\TenantFelSetting;
use App\Services\Fel\FelException;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\SaleStockCancellationService;
use App\Services\BranchAccessService;
use App\Services\Fel\Providers\Digifact\DigifactClient;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Services\Fel\Providers\Digifact\DigifactNit;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Services\Credits\CreditReservationFiscalHoldService;
use App\Services\Credits\CreditReservationInvoiceAllocationService;
use App\Services\Credits\CreditReservationCommercialInvoice;
use App\Services\Credits\CreditReservationInvoicePlanService;
use App\Support\CashRegister;
use App\Support\CashRegisterClosingCorrections;
use App\Support\CommercialMoney;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\BusinessCounter;
use App\Support\BusinessLogo;
use App\Support\FelVerificationQr;
use App\Support\Credits;
use App\Support\ContextReturn;
use App\Support\CustomerIdentity;
use App\Support\CustomerPrintLocation;
use App\Support\GuatemalaCustomerIdentityPolicy;
use App\Support\DocumentCompanyHeader;
use App\Support\DocumentCustomerDisplay;
use App\Services\Fel\FelPrintIdentity;
use App\Services\Fel\FelFiscalTotal;
use App\Support\Inventory\StockPolicy;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\ManualPricePolicy;
use App\Support\OperationDrafts;
use App\Support\OperationsLog;
use App\Support\PosFelTrace;
use App\Support\PosReservationInvoiceContext;
use App\Support\Permissions;
use App\Support\PriceLists;
use App\Support\CheckoutPaymentMethods;
use App\Support\StockAvailability;
use App\Support\GuatemalaLocations;
use App\Support\IdempotencyConflictException;
use App\Support\IdempotencyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SaleController extends Controller
{
    public function create(Request $request): Response
    {
        $posDestinationStarted = microtime(true);
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->findOrFail($businessId);
        $posTraceId = $request->session()->get('pos_trace_id');

        if (is_string($posTraceId) && OperationsLog::enabledForBusiness($businessId)) {
            app()->terminating(function () use ($businessId, $posTraceId, $posDestinationStarted): void {
                PosFelTrace::record($businessId, $posTraceId, 'destination_get_finished', [
                    'duration_ms' => round((microtime(true) - $posDestinationStarted) * 1000, 2),
                ]);
            });
        }
        $felSettings = $business->country === 'GT'
            ? TenantFelSetting::query()->where('business_id', $businessId)->first()
            : null;
        $felModuleEnabled = module_enabled('fel_gt', $businessId);
        $felEnabled = $business->country === 'GT' && (bool) ($felSettings?->enabled);
        $felConfigured = $business->country === 'GT' && (bool) ($felSettings?->isConfigured());
        $branchesEnabled = BranchInventory::branchesEnabled($businessId);
        $activeBranch = BranchInventory::activeBranch($businessId);
        $tenantSettings = TenantSetting::query()->where('business_id', $businessId)->first();
        $availableDocumentTypes = $this->availableDocumentTypes($business, $tenantSettings, $felSettings, $felModuleEnabled);
        $priceTypes = PriceLists::active($businessId);
        $defaultPriceType = $priceTypes->firstWhere('is_default', true) ?: $priceTypes->first();
        $creditInvoice = $this->creditInvoicePayload($request, $businessId);
        $reservationInvoiceContext = PosReservationInvoiceContext::current($request, $businessId, $activeBranch->id);
        $quotationEditSource = $this->quotationEditSource($request, $business, $activeBranch);
        $quotationSource = $quotationEditSource
            ? null
            : $this->quotationSource($request, $business, $activeBranch);

        return Inertia::render('Sales/POS', [
            'fel' => [
                'module_enabled' => $felModuleEnabled,
                'enabled' => $felEnabled,
                'configured' => $felConfigured,
                'available' => in_array('invoice', $availableDocumentTypes, true),
                'missing_fields' => $felSettings?->missingConfigurationFields() ?? [],
                'provider' => $felSettings?->provider ?? 'digifact',
                'environment' => $felSettings?->environment ?? 'test',
            ],
            'hasOpenCashRegister' => CashRegisterSession::query()
                ->where('business_id', $businessId)
                ->where('status', 'open')
                ->exists(),
            'branches_enabled' => $branchesEnabled,
            'active_branch' => $activeBranch ? [
                'id' => $activeBranch->id,
                'name' => $activeBranch->name,
                'code' => $activeBranch->code,
                'department' => $activeBranch->department,
                'municipality' => $activeBranch->municipality,
            ] : null,
            'price_types' => $priceTypes->map(fn (PriceType $priceType) => [
                'id' => $priceType->id,
                'name' => $priceType->name,
                'is_default' => $priceType->is_default,
            ])->values(),
            'default_price_type_id' => $defaultPriceType?->id,
            'price_settings' => [
                'allow_manual_price' => (bool) ($tenantSettings?->allow_manual_price ?? false),
                'manual_price_min_margin_percent' => (float) ($tenantSettings?->manual_price_min_margin_percent ?? 0),
                'manual_price_percentage_mode' => ManualPricePolicy::mode($tenantSettings),
                'manual_price_min_markup_percent' => ManualPricePolicy::minMarkupPercent($tenantSettings),
                'manual_price_max_discount_percent' => ManualPricePolicy::maxDiscountPercent($tenantSettings),
                'manual_price_percentage_steps' => ManualPricePolicy::percentageSteps($tenantSettings),
                'can_use_manual_price' => Permissions::canUseManualPrice(request()->user()),
                'remember_last_customer_product_price' => (bool) ($tenantSettings?->remember_last_customer_product_price ?? false),
            ],
            'available_document_types' => $availableDocumentTypes,
            'credit_available' => ! $reservationInvoiceContext && ! $creditInvoice
                && Credits::reservationsEnabled($businessId) && Permissions::userHas($request->user(), Permissions::CREDITS_CREATE),
            'credit_sales_available' => Credits::salesEnabled($businessId) && Permissions::userHas($request->user(), Permissions::CREDITS_SALES_CREATE),
            'allow_negative_stock' => (bool) ($tenantSettings?->allow_negative_stock ?? false),
            'show_other_branches_stock_in_pos' => (bool) ($tenantSettings?->show_other_branches_stock_in_pos ?? false),
            'credit_invoice' => $creditInvoice,
            'reservation_invoice_context' => $reservationInvoiceContext['id'] ?? null,
            'reservation_commercial_v2' => CreditReservationCommercialInvoice::enabled()
                && Credits::reservationsEnabled($businessId)
                && Permissions::userHas($request->user(), Permissions::CREDITS_INVOICE)
                && Permissions::userHas($request->user(), Permissions::POS_SELL),
            'quotation_source' => $quotationSource,
            'quotation_edit_source' => $quotationEditSource,
            'diagnostics' => [
                'pos_trace_enabled' => OperationsLog::enabledForBusiness($businessId),
                'pos_trace_id' => is_string($posTraceId) ? $posTraceId : null,
            ],
            'json_checkout' => (bool) config('pos.json_checkout'),
            'products' => [],
            'categories' => fn () => Category::query()
                ->where('business_id', $businessId)
                ->orderBy('name')
                ->get(['id', 'name']),
            'customers' => fn () => Customer::query()
                ->where('business_id', $businessId)
                ->with('creditAccount:id,customer_id,credit_limit,current_balance,is_blocked')
                ->latest()
                ->limit(50)
                ->get(['id', 'name', 'commercial_name', 'doc_type', 'doc_number', 'tax_condition', 'address', 'address_reference', 'department', 'municipality', 'phone', 'country', 'is_final_consumer', 'name_locked', 'tax_lookup_verified_at'])
                ->map(function (Customer $customer): array {
                    $payload = $customer->toArray();
                    $payload['tax_lookup_verified_doc_number'] = $this->customerHasCurrentVerifiedFiscalIdentity($customer)
                        ? $this->normalizeDocument($customer->doc_number)
                        : null;

                    return $payload;
                })
                ->values(),
        ]);
    }

    public function productSearch(Request $request): JsonResponse
    {
        abort_unless(module_enabled('pos'), 403, 'Este módulo no está habilitado para esta empresa.');

        $businessId = currentBusinessId();
        $activeBranch = BranchInventory::activeBranch($businessId);
        $canViewCosts = Permissions::userHas($request->user(), Permissions::PRODUCTS_CREATE)
            || Permissions::userHas($request->user(), Permissions::PRODUCTS_UPDATE)
            || Permissions::userHas($request->user(), Permissions::REPORTS_PROFIT_VIEW);
        $tenantSettings = TenantSetting::query()->where('business_id', $businessId)->first();
        $showOtherBranchesStock = (bool) ($tenantSettings?->show_other_branches_stock_in_pos ?? false);
        $search = trim((string) $request->query('q', ''));
        $categoryId = $request->integer('category_id') ?: null;
        $ids = collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn (string $id) => (int) trim($id))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->take(50)
            ->values()
            ->all();
        $limit = min(max($request->integer('limit', 30), 1), 30);

        if ($search === '' && ! $categoryId && $ids === []) {
            return response()->json(['products' => []]);
        }

        if ($categoryId && ! Category::query()
            ->where('business_id', $businessId)
            ->whereKey($categoryId)
            ->exists()) {
            return response()->json([
                'products' => [],
                'exact_barcode_matches' => [],
                'exact_code_matches' => [],
            ]);
        }

        $baseQuery = Product::query()
            ->where('products.business_id', $businessId)
            ->where('products.is_active', true)
            ->with([
                'category' => fn ($category) => $category
                    ->where('business_id', $businessId)
                    ->select('id', 'business_id', 'name'),
                'brand' => fn ($brand) => $brand
                    ->where('business_id', $businessId)
                    ->select('id', 'business_id', 'name'),
            ]);

        BranchInventory::restrictProductsToBranch($baseQuery, $businessId, $activeBranch->id);

        if ($ids !== []) {
            $query = clone $baseQuery;
            $query->whereIn('products.id', $ids)
                ->orderBy('products.name');
            $exactBarcodeMatches = collect();
            $exactCodeMatches = collect();
        } else {
            $normalized = $this->normalizeProductSearchTerm($search);
            $exactBarcodeMatches = collect();
            $exactCodeMatches = collect();

            $baseQuery->when($categoryId, fn ($builder) => $builder->where('products.category_id', $categoryId));

            if ($search !== '') {
                $exactBarcodeMatches = (clone $baseQuery)
                    ->whereRaw($this->normalizedSql('products.barcode').' = ?', [$normalized])
                    ->orderBy('products.name')
                    ->limit(20)
                    ->get([
                        'id',
                        'business_id',
                        'category_id',
                        'brand_id',
                        'name',
                        'code',
                        'barcode',
                        'cost_price',
                        'sale_price',
                        'allow_decimal_quantity',
                        'stock',
                        'min_stock',
                        'location',
                        'image_url',
                    ]);
                $exactCodeMatches = (clone $baseQuery)
                    ->whereRaw($this->normalizedSql('products.code').' = ?', [$normalized])
                    ->orderBy('products.name')
                    ->limit(20)
                    ->get([
                        'id',
                        'business_id',
                        'category_id',
                        'brand_id',
                        'name',
                        'code',
                        'barcode',
                        'cost_price',
                        'sale_price',
                        'allow_decimal_quantity',
                        'stock',
                        'min_stock',
                        'location',
                        'image_url',
                    ]);
                $like = "%{$search}%";
                $query = clone $baseQuery;
                $query->where(function ($builder) use ($businessId, $like, $normalized) {
                    $builder
                        ->whereRaw($this->normalizedSql('products.code').' = ?', [$normalized])
                        ->orWhereRaw($this->normalizedSql('products.barcode').' = ?', [$normalized])
                        ->orWhere('products.code', 'ilike', $like)
                        ->orWhere('products.barcode', 'ilike', $like)
                        ->orWhere('products.name', 'ilike', $like)
                        ->orWhereHas('category', fn ($category) => $category
                            ->where('business_id', $businessId)
                            ->where('name', 'ilike', $like))
                        ->orWhereHas('brand', fn ($brand) => $brand
                            ->where('business_id', $businessId)
                            ->where('name', 'ilike', $like));
                });

                $query->orderByRaw(
                    'CASE WHEN '.$this->normalizedSql('products.code').' = ? OR '.$this->normalizedSql('products.barcode').' = ? THEN 0 ELSE 1 END',
                    [$normalized, $normalized],
                );
            } else {
                $query = clone $baseQuery;
            }

            $query->orderBy('products.name')->limit($limit);
        }

        $products = $query->get([
            'id',
            'business_id',
            'category_id',
            'brand_id',
            'name',
            'code',
            'barcode',
            'cost_price',
            'sale_price',
            'allow_decimal_quantity',
            'stock',
            'min_stock',
            'location',
            'image_url',
        ])->where('business_id', $businessId)->values();

        $exactBarcodeMatches = $exactBarcodeMatches->where('business_id', $businessId)->values();
        $exactCodeMatches = $exactCodeMatches->where('business_id', $businessId)->values();

        return response()->json([
            'products' => $this->posProductPayload($products, $businessId, $activeBranch->id, $showOtherBranchesStock, $canViewCosts),
            'exact_barcode_matches' => $this->posProductPayload($exactBarcodeMatches, $businessId, $activeBranch->id, $showOtherBranchesStock, $canViewCosts),
            'exact_code_matches' => $this->posProductPayload($exactCodeMatches, $businessId, $activeBranch->id, $showOtherBranchesStock, $canViewCosts),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $enabled = config('pos.json_checkout');
        $wantsJson = $request->header('X-POS-Checkout') === '1'
            && $request->expectsJson() && ! $request->header('X-Inertia');
        $key = $request->input('idempotency_key');
        if (! is_string($key) || mb_strlen($key) < 8 || mb_strlen($key) > 120) {
            return $this->respondToPosCheckout($request, $enabled && $wantsJson);
        }

        $businessId = (int) currentBusinessId();
        $userId = (int) $request->user()->id;
        // Share the lock with conventional checkout, including changes of active branch.
        // This is a session lock. Fiscal network calls remain outside DB transactions.
        return app(IdempotencyService::class)->withPosCheckoutLock($businessId, $userId, $key, function () use ($request, $key, $businessId, $userId, $enabled, $wantsJson) {
            $keyHash = hash('sha256', $key);
            $prepared = DB::table('pos_checkout_submissions')->where('key_hash', $keyHash)->first();
            if ($prepared) {
                if (! $wantsJson) {
                    throw new IdempotencyConflictException(IdempotencyConflictException::PROCESSING, 'Recupera el envío original en el POS.');
                }
                $branchId = (int) BranchInventory::activeBranch($businessId)->id;
                $this->assertPreparedPosCheckout($prepared, $request, $businessId, $userId, $branchId);
                if ($prepared->result_recorded_at && ! DB::table('operation_idempotency_keys')
                    ->where(['business_id' => $businessId, 'user_id' => $userId, 'branch_id' => $branchId,
                        'operation_type' => 'pos_sale', 'idempotency_key' => $key, 'status' => IdempotencyService::STATUS_COMPLETED])
                    ->whereNotNull('result_id')->exists()) {
                    return response()->json(['status' => 'verification_required'], 202);
                }
                $request->attributes->set('pos.sealed_key', $keyHash);

                return $this->respondToPosCheckout($request, true, $key);
            }
            if ($request->hasHeader('X-POS-Checkout-Sealed')) {
                throw new IdempotencyConflictException(IdempotencyConflictException::PROCESSING, 'Falta preparar el envío original.');
            }

            return $this->respondToPosCheckout($request, $enabled && $wantsJson, $key);
        });
    }

    public function preparePosCheckout(Request $request): JsonResponse
    {
        abort_unless($request->isJson() && $request->expectsJson() && ! $request->header('X-Inertia'), 406);
        abort_if(strlen($request->getContent()) > 262144, 413);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'branch_id' => ['required', 'integer'],
            'checkout_context' => ['required', 'array:business_id,user_id', 'required_array_keys:business_id,user_id'],
            'checkout_context.business_id' => ['required', 'integer'],
            'checkout_context.user_id' => ['required', 'integer'],
            'checkout_expected_total' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
        ]);
        $businessId = (int) currentBusinessId();
        $userId = (int) $request->user()->id;
        $branchId = (int) BranchInventory::activeBranch($businessId)->id;
        abort_unless((int) $data['checkout_context']['business_id'] === $businessId
            && (int) $data['checkout_context']['user_id'] === $userId && (int) $data['branch_id'] === $branchId, 403);

        return app(IdempotencyService::class)->withPosCheckoutLock($businessId, $userId, $data['idempotency_key'],
            function () use ($request, $data, $businessId, $userId, $branchId) {
                $keyHash = hash('sha256', $data['idempotency_key']);
                $query = DB::table('pos_checkout_submissions')->where('key_hash', $keyHash);
                if (! $query->exists()) {
                    abort_unless(config('pos.json_checkout'), 403);
                    if (DB::table('operation_idempotency_keys')->where(['business_id' => $businessId, 'user_id' => $userId,
                        'operation_type' => 'pos_sale', 'idempotency_key' => $data['idempotency_key']])->exists()) {
                        throw new IdempotencyConflictException(IdempotencyConflictException::PROCESSING, 'La clave ya tiene una operación. Consulta su estado.');
                    }
                    DB::table('pos_checkout_submissions')->insertOrIgnore([
                        'key_hash' => $keyHash, 'business_id' => $businessId, 'user_id' => $userId, 'branch_id' => $branchId,
                        'body_hash' => hash('sha256', $request->getContent()), 'created_at' => now(),
                    ]);
                }
                $prepared = $query->first();
                abort_unless($prepared, 409);
                $this->assertPreparedPosCheckout($prepared, $request, $businessId, $userId, $branchId);

                return response()->json(null, 204);
            });
    }

    private function assertPreparedPosCheckout(object $prepared, Request $request, int $businessId, int $userId, int $branchId): void
    {
        abort_unless((int) $prepared->business_id === $businessId && (int) $prepared->user_id === $userId
            && (int) $prepared->branch_id === $branchId, 403);
        if (! hash_equals($prepared->body_hash, hash('sha256', $request->getContent()))) {
            throw new IdempotencyConflictException(IdempotencyConflictException::PAYLOAD_MISMATCH, 'El envío no coincide con la operación original.');
        }
    }

    private function respondToPosCheckout(Request $request, bool $jsonCheckout, ?string $key = null): RedirectResponse|JsonResponse
    {
        $existing = null;
        if ($jsonCheckout && $key !== null) {
            $businessId = (int) currentBusinessId();
            $userId = (int) $request->user()->id;
            $records = \App\Models\OperationIdempotencyKey::query()->where('business_id', $businessId)
                ->where('user_id', $userId)->where('operation_type', 'pos_sale')->where('idempotency_key', $key);
            $existing = $records->get();
            if ($existing->isNotEmpty()) {
                $activeBranchId = BranchInventory::activeBranch($businessId)->id;
                if ($existing->contains(fn ($record) => (int) $record->branch_id !== (int) $activeBranchId)) {
                    return response()->json(['status' => 'verification_required'], 202);
                }
            }
            if (! $existing->contains(fn ($record) => $record->result_type === 'fiscal_document_intent')
                && FiscalDocumentIntent::query()->where('business_id', $businessId)
                    ->where('idempotency_key', $key)->exists()) {
                return response()->json(['status' => 'verification_required'], 202);
            }
        }

        try {
            return $this->storePosSale($request, $jsonCheckout);
        } catch (ValidationException $exception) {
            if (! $jsonCheckout) {
                throw $exception;
            }

            if ($request->attributes->get('pos.verify_outcome') || $existing?->contains(
                fn ($record) => ! IdempotencyService::isSafelyRecoverableFailure($record),
            ) || ($key !== null && FiscalDocumentIntent::query()->where('business_id', $businessId)
                ->where('idempotency_key', $key)->exists())) {
                return response()->json(['status' => 'verification_required', 'errors' => $exception->errors()], 202);
            }

            return response()->json(['status' => 'validation_failed', 'safe_to_edit' => true, 'errors' => $exception->errors()], 422);
        }
    }

    private function storePosSale(Request $request, bool $jsonCheckout): RedirectResponse|JsonResponse
    {
        $saleRequestStarted = microtime(true);
        $posDeadlineNs = $jsonCheckout ? null : hrtime(true) + (int) config('digifact.pos_certification_budget_ms', 7000) * 1_000_000;
        abort_unless(module_enabled('pos'), 403, 'Este módulo no está habilitado para esta empresa.');

        $business = Business::query()->findOrFail(currentBusinessId());
        $tenantSettings = TenantSetting::query()->where('business_id', $business->id)->first();
        $country = $business->country ?: 'GT';
        $felSettings = $country === 'GT'
            ? TenantFelSetting::query()->where('business_id', $business->id)->first()
            : null;
        $felModuleEnabled = $country === 'GT' && module_enabled('fel_gt', $business->id);
        $paymentMethods = CheckoutPaymentMethods::codesForCountry($country);

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'trace_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'integer'],
            'draft_id' => ['nullable', 'integer', 'exists:operation_drafts,id'],
            'quotation_id' => ['nullable', 'integer'],
            'quotation_expired_confirmed' => ['nullable', 'boolean'],
            'document_type' => ['nullable', 'in:invoice,receipt'],
            'payment_condition' => ['nullable', 'in:paid,credit'],
            'due_date' => ['nullable', 'date'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required', 'in:'.implode(',', $paymentMethods)],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'payments.*.details' => ['nullable', 'array'],
            'payments.*.details.authorization' => ['nullable', 'string', 'max:100'],
            'payments.*.details.bank' => ['nullable', 'string', 'max:100'],
            'payments.*.details.transfer_reference' => ['nullable', 'string', 'max:100'],
            'payments.*.details.check_number' => ['nullable', 'string', 'max:100'],
            'payments.*.details.mercadopago_reference' => ['nullable', 'string', 'max:100'],
            'customer' => ['nullable', 'array'],
            'customer.id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer.name' => ['nullable', 'string', 'max:255'],
            'customer.commercial_name' => ['nullable', 'string', 'max:255'],
            'customer.doc_type' => ['nullable', 'string', 'max:50'],
            'customer.doc_number' => ['nullable', 'string', 'max:50'],
            'customer.tax_condition' => ['nullable', 'string', 'max:100'],
            'customer.address' => ['nullable', 'string', 'max:255'],
            'customer.address_reference' => ['nullable', 'string', 'max:1000'],
            'customer.department' => ['nullable', 'string', 'max:100'],
            'customer.municipality' => ['nullable', 'string', 'max:100'],
            'customer.phone' => ['nullable', 'string', 'max:50'],
            'customer.country' => ['nullable', 'in:GT,AR'],
            'customer.consumidor_final' => ['nullable', 'boolean'],
            'customer.name_locked' => ['nullable', 'boolean'],
            'customer.tax_lookup_verified_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.price_type_id' => ['nullable', 'integer', 'exists:price_types,id'],
            'items.*.unit_price' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0'],
            // credit_reservation is a server-verified historical price, never a client supplied manual price.
            'items.*.price_source' => ['nullable', 'in:price_list,last_customer_price,manual,credit_reservation'],
            'items.*.manual_price' => ['nullable', 'boolean'],
            'items.*.quotation_item_id' => ['nullable', 'integer'],
            'items.*.credit_line_id' => ['nullable', 'integer', 'exists:credit_receipt_lines,id'],
            'items.*.line_discount_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'items.*.line_discount_reason' => ['nullable', 'string', 'max:1000'],
            // Validate every product before optional overrides so Laravel preserves cart order.
            ...$this->reservationCommercialRules(),
            'discount' => ['nullable', $request->integer('reservation_invoice_version') === 2 ? 'array:type,value,reason' : 'array'],
            'discount.type' => ['required_with:discount', 'in:fixed,percent'],
            'discount.value' => ['required_with:discount', 'numeric', 'decimal:0,2', $request->integer('reservation_invoice_version') === 2 ? 'min:0' : 'gt:0'],
            'discount.reason' => ['required_with:discount', 'string', 'max:1000'],
        ], [
            'items.*.quantity.required' => 'La cantidad es obligatoria.',
            'items.*.quantity.numeric' => 'La cantidad debe ser un número válido.',
            'items.*.quantity.decimal' => 'La cantidad debe tener como máximo cuatro decimales.',
            'items.*.quantity.gt' => 'La cantidad debe ser mayor que cero.',
            'discount.type.required_with' => 'Selecciona el tipo de descuento.',
            'discount.type.in' => 'Selecciona un tipo de descuento válido.',
            'discount.value.required_with' => 'Ingresa el valor del descuento.',
            'discount.value.numeric' => 'Ingresa un valor de descuento válido.',
            'discount.value.gt' => 'Ingresa un valor de descuento válido.',
            'discount.reason.required_with' => 'El motivo del descuento es obligatorio.',
        ]);

        $posTraceId = $data['trace_id'] ?? null;
        if ($posTraceId && OperationsLog::enabledForBusiness($business->id)) {
            if ($jsonCheckout) {
                PosFelTrace::record($business->id, $posTraceId, 'json_checkout_started', [
                    'duration_ms' => round((microtime(true) - $saleRequestStarted) * 1000, 2),
                ]);
            }
            PosFelTrace::record($business->id, $posTraceId, 'post_started', [
                'branch_id' => $data['branch_id'] ?? null,
                'user_id' => $request->user()?->id,
                'document_type' => $data['document_type'] ?? 'receipt',
            ]);

            $traceBusinessId = $business->id;
            app()->terminating(function () use ($traceBusinessId, $posTraceId, $saleRequestStarted): void {
                PosFelTrace::record($traceBusinessId, $posTraceId, 'post_finished', [
                    'duration_ms' => round((microtime(true) - $saleRequestStarted) * 1000, 2),
                ]);
            });
        }

        $availableDocumentTypes = $this->availableDocumentTypes($business, $tenantSettings, $felSettings, $felModuleEnabled);
        $activeBranch = BranchInventory::activeBranch($business->id);
        $isCreditSale = ($data['payment_condition'] ?? 'paid') === 'credit';

        OperationsLog::event('pos.sale.received', $business->id, [
            'branch_id' => $activeBranch->id,
            'user_id' => $request->user()?->id,
            'document_type' => $data['document_type'] ?? 'receipt',
            'operation_type' => $isCreditSale ? 'credit_sale' : 'paid_sale',
            'has_draft' => filled($data['draft_id'] ?? null),
            'quotation_id' => $data['quotation_id'] ?? null,
        ]);

        if (filled($data['quotation_id'] ?? null)) {
            $this->assertQuotationCanBeUsed($request, $business, $activeBranch, (int) $data['quotation_id'], (bool) ($data['quotation_expired_confirmed'] ?? false));
        }

        $creditCustomerId = 0;

        if ($isCreditSale) {
            if (! Credits::salesEnabled($business->id)) {
                throw ValidationException::withMessages([
                    'payment_condition' => 'Las ventas al crédito no están habilitadas para este negocio.',
                ]);
            }
            abort_unless(Permissions::userHas($request->user(), Permissions::CREDITS_SALES_CREATE), 403);

            $creditCustomerId = (int) ($data['customer']['id'] ?? 0);
            if ($creditCustomerId > 0 && ! Customer::query()
                ->where('business_id', $business->id)
                ->whereKey($creditCustomerId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'customer.id' => 'El cliente seleccionado no pertenece a este negocio.',
                ]);
            }
        } elseif (empty($data['payments'])) {
            throw ValidationException::withMessages([
                'payments' => 'Debes registrar al menos una forma de pago.',
            ]);
        }

        if (filled($data['branch_id'] ?? null)) {
            $submittedBranchId = (int) $data['branch_id'];
            $branchBelongsToBusiness = Branch::query()
                ->where('business_id', $business->id)
                ->whereKey($submittedBranchId)
                ->exists();

            if (! $branchBelongsToBusiness || $submittedBranchId !== (int) $activeBranch->id) {
                throw ValidationException::withMessages([
                    'branch_id' => 'La sucursal de la venta no coincide con la sucursal activa.',
                ]);
            }
        }

        if ($availableDocumentTypes === []) {
            throw ValidationException::withMessages([
                'document_type' => 'No hay ningún tipo de documento habilitado para esta empresa.',
            ]);
        }

        if (! filled($data['document_type'] ?? null)) {
            if (count($availableDocumentTypes) === 1) {
                $data['document_type'] = $availableDocumentTypes[0];
            } else {
                throw ValidationException::withMessages([
                    'document_type' => 'Selecciona un tipo de documento.',
                ]);
            }
        }

        if (! in_array($data['document_type'], $availableDocumentTypes, true)) {
            if ($data['document_type'] === 'invoice' && (bool) ($tenantSettings?->allow_invoices ?? false)) {
                $this->validateInvoiceConfiguration($business, $data['customer'] ?? null, $felSettings, $felModuleEnabled);
            }

            throw ValidationException::withMessages([
                'document_type' => 'El tipo de documento seleccionado no está habilitado.',
            ]);
        }

        $hasCreditReservationLine = collect($data['items'])
            ->contains(fn (array $item): bool => filled($item['credit_line_id'] ?? null));
        $invoiceContext = $hasCreditReservationLine
            ? PosReservationInvoiceContext::current($request, $business->id, $activeBranch->id) : null;
        $completedInvoiceContext = $invoiceContext && array_intersect($invoiceContext['line_ids'], array_column($data['items'], 'credit_line_id'))
            ? $invoiceContext['id'] : null;
        $commercialV2 = $this->validateReservationCommercialRequest($data);

        $idempotencyPayloads = $this->saleIdempotencyPayloadCandidates(
            $business,
            $data,
            $activeBranch->id,
            $request->user()->id,
        );
        $completedPayload = app(IdempotencyService::class)->matchingCompletedPayload(
            $business->id,
            $activeBranch->id,
            $request->user()->id,
            'pos_sale',
            $data['idempotency_key'],
            $idempotencyPayloads,
            fn () => array_filter(array_map(
                fn (array $candidate) => $this->salePayloadBeforeLineDiscounts(
                    array_replace($data, ['customer' => $candidate['customer']]),
                    $activeBranch->id, $business->id, $request->user()->id,
                ),
                $idempotencyPayloads,
            )),
        );
        $completedReplay = $completedPayload !== null;
        $idempotencyPayload = $completedPayload ?? $idempotencyPayloads[0];
        if ($commercialV2 && ! $completedReplay) {
            $this->authorizeReservationCommercialRequest($request, $data);
            if (! isset($data['reservation_preview_fingerprint'])) {
                throw ValidationException::withMessages([
                    'reservation_preview_fingerprint' => 'Actualiza la vista previa comercial de la reserva antes de confirmar.',
                ]);
            }
        }

        // Validate the owner of credit reservations before any fiscal identity
        // lookup or customer mutation. The transactional line locks remain in place.
        $this->assertCreditReservationCheckoutOwner(
            $business,
            $activeBranch,
            $data['items'],
            $data['customer'] ?? null,
            $completedReplay,
        );

        if (($data['document_type'] ?? null) === 'invoice' && ! $completedReplay) {
            // Resolve an unverified migrated NIT before validation and before the
            // commercial transaction begins. The browser's timestamp is never trusted.
            $data['customer'] = $this->prepareInvoiceFiscalIdentity($business, $data['customer'] ?? null);
            $this->validateInvoiceConfiguration($business, $data['customer'] ?? null, $felSettings, $felModuleEnabled);
        }

        $usesResilientFiscalIntent = $country === 'GT'
            && $felModuleEnabled
            && $data['document_type'] === 'invoice';

        $hasLineDiscount = collect($data['items'])->contains(
            fn (array $item): bool => (float) ($item['line_discount_amount'] ?? 0) > 0,
        );

        if ($hasLineDiscount) {
            if (! module_enabled('discounts')) {
                abort(403, 'Este modulo no esta habilitado para esta empresa.');
            }

            if (! Permissions::canApplyDiscounts($request->user())) {
                abort(403, 'No tienes permiso para aplicar descuentos.');
            }
        }

        if (collect($data['items'])->contains(fn (array $item) => filled($item['credit_line_id'] ?? null))
            && ! Permissions::userHas($request->user(), Permissions::CREDITS_INVOICE)) {
            abort(403, 'No tienes permiso para facturar créditos.');
        }

        if (collect($data['items'])->contains(fn (array $item) => filled($item['credit_line_id'] ?? null))
            && ! module_enabled('credits', $business->id)) {
            abort(403, 'El módulo de créditos no está habilitado.');
        }

        $saleTransactionStarted = microtime(true);
        $certifiedDocument = null;
        $pendingFelReconciliation = null;
        $idempotencyResult = null;

        try {
            $idempotency = app(IdempotencyService::class);
            $historicalReplay = $completedReplay && ! in_array($idempotencyPayload, $idempotencyPayloads, true);
            $idempotencyResult = $historicalReplay
                ? ($idempotency->replayCompleted($business->id, $activeBranch->id, $request->user()->id,
                    'pos_sale', $data['idempotency_key'], $idempotencyPayload)
                    ?? throw new IdempotencyConflictException(IdempotencyConflictException::PAYLOAD_MISMATCH, 'El resultado histórico ya no está disponible.'))
                : $idempotency->run(
                $business->id,
                $activeBranch->id,
                $request->user()->id,
                'pos_sale',
                $data['idempotency_key'],
                $idempotencyPayload,
                function () use ($request, $data, $business, $felSettings, $activeBranch, $isCreditSale, $creditCustomerId, $usesResilientFiscalIntent, $hasCreditReservationLine, $commercialV2, $saleRequestStarted, $saleTransactionStarted, $posTraceId, &$certifiedDocument, &$pendingFelReconciliation) {
            return DB::transaction(function () use ($request, $data, $business, $felSettings, $activeBranch, $isCreditSale, $creditCustomerId, $usesResilientFiscalIntent, $hasCreditReservationLine, $commercialV2, $saleRequestStarted, $saleTransactionStarted, $posTraceId, &$certifiedDocument, &$pendingFelReconciliation) {
            $businessId = currentBusinessId();
            $branch = $activeBranch;
            $sealedKey = $request->attributes->get('pos.sealed_key');
            if ($sealedKey) {
                DB::table('pos_checkout_submissions')->where('key_hash', $sealedKey)->update(['result_recorded_at' => now()]);
            }
            if ($commercialV2) {
                $this->authorizeReservationCommercialRequest($request, $data);
            }
            $quotation = filled($data['quotation_id'] ?? null)
                ? $this->lockedQuotationForCheckout($request, $business, $branch, (int) $data['quotation_id'], (bool) ($data['quotation_expired_confirmed'] ?? false))
                : null;
            $quotationHasLineDiscounts = $quotation
                ? $quotation->items->contains(
                    fn ($line): bool => (float) ($line->line_discount_amount ?? 0) > 0
                )
                : false;

            $submittedHasLineDiscounts = collect($data['items'])->contains(
                fn (array $item): bool => (float) ($item['line_discount_amount'] ?? 0) > 0
            );

            if (
                $quotation
                && ($quotationHasLineDiscounts || $submittedHasLineDiscounts)
                && ! $this->quotationCartIsExact($quotation, $data['items'])
            ) {
                throw ValidationException::withMessages([
                    'items' => 'Los descuentos y las líneas deben coincidir con la cotización original.',
                ]);
            }
            $openSession = $isCreditSale ? null : CashRegister::requireOpenSession(
                $businessId,
                'Debes abrir caja antes de registrar ventas.',
                true,
                $branch->id,
            );
            $cashAmount = $isCreditSale ? 0 : CashRegister::cashAmountFromPayments($data['payments'] ?? []);
            $customer = $this->resolveCustomer($request, $data['customer'] ?? null, $usesResilientFiscalIntent);
            $customerSnapshot = $this->saleCustomerSnapshot($customer, $data['customer'] ?? null, $usesResilientFiscalIntent);
            if ($sealedKey) {
                $originalCustomerId = $request->input('customer.id');
                $originalCustomerDocument = $request->input('customer.doc_number');
                if ((filled($originalCustomerId) && (int) $originalCustomerId !== (int) $customer?->id)
                    || (filled($originalCustomerDocument) && $this->normalizeDocument($originalCustomerDocument)
                        !== $this->normalizeDocument($customerSnapshot['customer_doc_number'] ?? null))) {
                    throw ValidationException::withMessages(['customer.id' => 'El cliente vigente difiere del envío original.']);
                }
            }

            if ($isCreditSale) {
                $isGenericFinalConsumer = $customer?->is_final_consumer
                    && CustomerIdentity::isGenericFinalConsumer(
                        $customer->normalized_tax_id,
                        $customer->name,
                        $customer->only([
                            'commercial_name',
                            'contact_name',
                            'address',
                            'address_reference',
                            'phone',
                            'postal_code',
                            'department',
                            'municipality',
                        ]),
                    );

                if (! $customer || ($creditCustomerId > 0 && (int) $customer->id !== $creditCustomerId) || $isGenericFinalConsumer) {
                    throw ValidationException::withMessages([
                        'customer.id' => 'Para una venta al crédito debes identificar un cliente distinto de Consumidor Final.',
                    ]);
                }
            }

            $creditReservationPlanByLine = collect();
            if ($hasCreditReservationLine) {
                if (! Credits::reservationsEnabled($businessId)) {
                    throw ValidationException::withMessages(['items' => 'Las reservas de crédito no están habilitadas para este negocio.']);
                }

                try {
                    $creditReservationPlan = app(CreditReservationInvoicePlanService::class)->prepare(
                        $businessId,
                        $branch->id,
                        collect($data['items'])
                            ->filter(fn (array $item): bool => filled($item['credit_line_id'] ?? null))
                            ->map(fn (array $item): array => [
                                'credit_line_id' => $item['credit_line_id'],
                                'quantity' => $item['quantity'],
                            ])
                            ->values()
                            ->all(),
                        lockForUpdate: true,
                    );
                } catch (ValidationException $exception) {
                    $message = collect($exception->errors())->flatten()->first()
                        ?? 'Una línea de reserva no está disponible para facturar.';
                    throw ValidationException::withMessages(['items' => $message]);
                }
                $creditReservationPlanByLine = collect($creditReservationPlan['lines'])->keyBy('credit_line_id');

                // A fiscal intent may still certify after a timeout while its
                // reservation quantities remain locally pending. Ordinary sales
                // must respect the same durable holds as new fiscal intents.
                // Reservation rows are already locked by prepare() above;
                // check the holds inside this transaction before any sale is written.
                if (! $usesResilientFiscalIntent) {
                    app(CreditReservationFiscalHoldService::class)->assertAvailable(
                        $businessId,
                        (int) $branch->id,
                        $creditReservationPlan['lines'],
                    );
                }
            }

            $saleAttributes = [
                'business_id' => $businessId,
                'business_number' => $usesResilientFiscalIntent || $commercialV2 ? null : BusinessCounter::next($businessId, 'sales'),
                'branch_id' => $branch->id,
                'quotation_id' => $quotation?->id,
                'customer_id' => $customer?->id,
                ...$customerSnapshot,
                'payment_method' => $isCreditSale ? 'credit' : $data['payments'][0]['method'],
                'payment_status' => $usesResilientFiscalIntent ? 'pending' : ($isCreditSale ? 'unpaid' : 'paid'),
                'amount_paid' => 0,
                'credit_balance' => 0,
                'is_credit_sale' => $isCreditSale,
                'due_date' => $isCreditSale ? ($data['due_date'] ?? null) : null,
                'document_type' => $data['document_type'],
                'status' => $usesResilientFiscalIntent ? 'fiscal_pending' : 'completed',
                'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
                'total' => 0,
            ];
            $sale = $usesResilientFiscalIntent || $commercialV2 ? new Sale($saleAttributes) : Sale::create($saleAttributes);
            $sale->setRelation('business', $business);
            $sale->setRelation('branch', $branch);
            $sale->setRelation('customer', $customer);

            $subtotalBeforeDiscount = 0;
            $saleLines = [];
            $usedQuotationItemIds = [];
            $requestedByProduct = [];
            $availableByProduct = [];
            $reservedCreditByProduct = [];
            $requestedByCreditLine = [];
            $productNames = [];

            foreach ($data['items'] as $itemIndex => $item) {
                $creditLine = null;
                $creditPlanLine = null;
                $product = Product::query()
                    ->where('business_id', $businessId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->find($item['product_id']);

                if (! $product) {
                    throw ValidationException::withMessages([
                        'items' => 'Uno o mas productos no estan disponibles para este negocio.',
                    ]);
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
                $requestedByProduct[$productId] = bcadd($requestedByProduct[$productId] ?? '0', $quantity, ProductQuantityPolicy::SCALE);
                $availableByProduct[$productId] ??= StockAvailability::availableStockExact($product, null, $branch->id);
                $productNames[$productId] = $product->name;

                $creditQuantity = '0';
                if (isset($item['credit_line_id'])) {
                    $creditLine = CreditReceiptLine::query()
                        ->with('receipt:id,customer_id')
                        ->where('business_id', $businessId)
                        ->where('branch_id', $branch->id)
                        ->where('product_id', $product->id)
                        ->whereIn('status', ['pending', 'partially_invoiced'])
                        ->lockForUpdate()
                        ->find($item['credit_line_id']);

                    if (! $creditLine || ! $customer || (int) $creditLine->receipt?->customer_id !== (int) $customer->id) {
                        throw ValidationException::withMessages([
                            'items' => 'La línea de crédito seleccionada ya no está disponible.',
                        ]);
                    }

                    $creditPlanLine = $creditReservationPlanByLine->get((int) $creditLine->id);
                    if ($creditPlanLine
                        && ((int) $creditPlanLine['product_id'] !== (int) $product->id
                            || ProductQuantityPolicy::compare($creditPlanLine['quantity'], $quantity) !== 0)) {
                        throw ValidationException::withMessages([
                            'items' => 'La reserva cambió mientras se preparaba la venta. Vuelve a intentarlo.',
                        ]);
                    }

                    $creditLineId = (int) $creditLine->id;
                    $creditQuantity = $quantity;
                    $requestedByCreditLine[$creditLineId] = bcadd(
                        $requestedByCreditLine[$creditLineId] ?? '0',
                        $creditQuantity,
                        ProductQuantityPolicy::SCALE,
                    );

                    if (bccomp($requestedByCreditLine[$creditLineId], (string) $creditLine->qty_pending, ProductQuantityPolicy::SCALE) > 0) {
                        throw ValidationException::withMessages([
                            'items' => 'La cantidad acumulada supera lo pendiente en la reserva seleccionada.',
                        ]);
                    }

                    if (Credits::reserveStockOnCreditReservations($businessId)
                        && bccomp((string) $creditLine->qty_reserved, '0', ProductQuantityPolicy::SCALE) > 0) {
                        $reservedCreditByProduct[$productId] = bcadd(
                            $reservedCreditByProduct[$productId] ?? '0',
                            ProductQuantityPolicy::minimum($creditQuantity, $creditLine->qty_reserved),
                            ProductQuantityPolicy::SCALE,
                        );
                    }
                }

                $trustedQuotationLine = $quotation
                    ? $this->trustedQuotationLine($quotation, $item, $usedQuotationItemIds)
                    : null;
                $commercial = $commercialV2 ? $this->reservationCommercialLine($request, $item, $product, $customer, $branch->id, $quantity, $creditLine, $creditPlanLine, isset($data['reservation_general_discount'])) : null;
                $resolvedPrice = $commercial['price'] ?? ($creditPlanLine && $creditPlanLine['commercial_mode'] === 'snapshot'
                    ? [
                        'unit_price' => (float) $creditPlanLine['unit_price'],
                        'original_price' => (float) $creditPlanLine['unit_price'],
                        'price_type_id' => null,
                        'price_source' => 'credit_reservation',
                        'manual_price' => false,
                    ]
                    : ($trustedQuotationLine
                        ? $this->quotedLinePrice($trustedQuotationLine)
                        : $this->resolveLinePrice($request, $product, $item, $customer, $branch->id, $creditLine)));

                $unitPrice = $resolvedPrice['unit_price'];
                if ($sealedKey && ! $commercialV2 && (! isset($item['unit_price'])
                    || round($unitPrice, 2) !== round((float) $item['unit_price'], 2))) {
                    throw ValidationException::withMessages(["items.{$itemIndex}.unit_price" => 'El precio vigente difiere del envío original.']);
                }
                $lineTotal = match (true) {
                    $commercial !== null => (float) $commercial['terms']['gross'],
                    $creditPlanLine && $creditPlanLine['commercial_mode'] === 'snapshot' => (float) $creditPlanLine['gross'],
                    $hasCreditReservationLine || $quotation !== null => $this->quantityLineAmount($unitPrice, $quantity),
                    default => CommercialMoney::lineGrossForLegacy($unitPrice, $quantity),
                };
                $lineDiscount = $commercial ? ['amount' => (float) $commercial['terms']['line_discount'], 'reason' => $commercial['reason']] : ($creditPlanLine && $creditPlanLine['commercial_mode'] === 'snapshot'
                    ? ['amount' => (float) $creditPlanLine['line_discount'], 'reason' => null]
                    : $this->resolveLineDiscount($item, $lineTotal));

                if (! $commercialV2 && $resolvedPrice['manual_price'] && $lineDiscount['amount'] > 0) {
                    $effectiveUnitPrice = round(($lineTotal - $lineDiscount['amount']) / (float) $quantity, 2);
                    ManualPricePolicy::validateUnitPrice(
                        TenantSetting::query()->where('business_id', $businessId)->first(),
                        $product,
                        $effectiveUnitPrice,
                        (float) $resolvedPrice['original_price'],
                    );
                }

                $subtotalBeforeDiscount = round($subtotalBeforeDiscount + $lineTotal, 2);
                $saleLines[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'original_price' => $resolvedPrice['original_price'],
                    'price_type_id' => $resolvedPrice['price_type_id'],
                    'price_source' => $resolvedPrice['price_source'],
                    'manual_price' => $resolvedPrice['manual_price'],
                    'line_total' => $lineTotal,
                    'line_discount' => $lineDiscount,
                    'line_total_after_line_discount' => round($lineTotal - $lineDiscount['amount'], 2),
                    'credit_line' => $creditLine,
                    'credit_quantity' => $creditQuantity,
                    'credit_plan_line' => $commercial['plan'] ?? $creditPlanLine,
                    ...($commercial ? ['commercial' => $commercial] : []),
                ];
            }

            if (! StockPolicy::allowsNegativeStock($business)) {
                foreach ($requestedByProduct as $productId => $requestedQuantity) {
                    $availableQuantity = bcadd(
                        (string) ($availableByProduct[$productId] ?? '0'),
                        (string) ($reservedCreditByProduct[$productId] ?? '0'),
                        ProductQuantityPolicy::SCALE,
                    );

                    if (bccomp($availableQuantity, $requestedQuantity, ProductQuantityPolicy::SCALE) < 0) {
                        throw ValidationException::withMessages([
                            'items' => ($productNames[$productId] ?? 'Producto').': no hay suficiente stock disponible para generar la venta.',
                        ]);
                    }
                }
            }

            if ($commercialV2) {
                $commercialLines = array_column($saleLines, 'commercial');
                $commercialTotals = $this->settleReservationCommercialCart($commercialLines, $data['discount'] ?? null, $data['reservation_general_discount'] ?? null);
                $fingerprint = $this->reservationPreviewFingerprint($businessId, $branch->id, $customer->id, $commercialLines, $commercialTotals);
                if (! hash_equals($fingerprint, $data['reservation_preview_fingerprint'])) {
                    throw ValidationException::withMessages([
                        'reservation_preview_fingerprint' => 'Los importes de la reserva cambiaron. Revisa la nueva vista previa antes de confirmar.',
                    ]);
                }
                foreach ($saleLines as $index => &$line) {
                    $settled = $commercialTotals['lines'][$index];
                    $plan = $settled['plan'];
                    if (($plan['credit_line_id'] ?? null) !== $line['credit_line']?->id
                        || ($plan !== null && ($plan['product_id'] !== (int) $line['product']->id
                            || ProductQuantityPolicy::compare($plan['quantity'], $line['quantity']) !== 0))) {
                        throw ValidationException::withMessages(['items' => 'Los importes no corresponden a la línea de reserva facturada.']);
                    }
                    $line['definitive'] = $settled['definitive'];
                    $line['credit_plan_line'] = $plan;
                    // The current list price is a validation reference, not the original reservation price.
                    if (isset($plan['original'])) {
                        $line['original_price'] = $plan['original']['unit_price'];
                    }
                }
                unset($line);
                $discount = $commercialTotals['discount'];
                $subtotalBeforeDiscount = (float) $commercialTotals['totals']['gross'];
                $total = (float) $commercialTotals['totals']['net'];
            } else {
                $subtotalAfterLineDiscount = round(collect($saleLines)->sum('line_total_after_line_discount'), 2);
                $snapshotGeneralDiscount = round(collect($saleLines)->sum(
                    fn (array $line): float => $line['credit_plan_line'] && $line['credit_plan_line']['commercial_mode'] === 'snapshot'
                        ? (float) $line['credit_plan_line']['general_discount']
                        : 0,
                ), 2);
                $discountEligibleLines = array_values(array_filter(
                    $saleLines,
                    fn (array $line): bool => ! $line['credit_plan_line'] || $line['credit_plan_line']['commercial_mode'] !== 'snapshot',
                ));
                $discountEligibleSubtotal = round(collect($discountEligibleLines)->sum('line_total_after_line_discount'), 2);

                $trustedDiscount = $this->trustedQuotationDiscount(
                    $quotation,
                    $data,
                    $discountEligibleSubtotal
                );

                if ($quotationHasLineDiscounts && $trustedDiscount === null) {
                    throw ValidationException::withMessages([
                        'discount' => 'El descuento general debe coincidir con la cotización original.',
                    ]);
                }

                $discount = $trustedDiscount
                    ?? $this->resolveSaleDiscount(
                        $request,
                        $data['discount'] ?? null,
                        $discountEligibleSubtotal
                    );

                $generalLineDiscounts = array_fill(0, count($saleLines), 0.0);
                $eligibleGeneralDiscounts = $this->distributeDiscount($discountEligibleLines, $discount['amount'], $discountEligibleSubtotal);
                $eligibleIndex = 0;
                foreach ($saleLines as $index => $line) {
                    if (! $line['credit_plan_line'] || $line['credit_plan_line']['commercial_mode'] !== 'snapshot') {
                        $generalLineDiscounts[$index] = $eligibleGeneralDiscounts[$eligibleIndex++] ?? 0.0;
                    }
                }
                $total = round($subtotalAfterLineDiscount - $snapshotGeneralDiscount - $discount['amount'], 2);
            }
            if ($sealedKey && round($total, 2) !== round((float) $request->input('checkout_expected_total'), 2)) {
                throw ValidationException::withMessages(['items' => 'El total vigente difiere del envío original.']);
            }
            $isCfInvoice = $this->isFinalConsumerSaleData($data['customer'] ?? null, $customer, $customerSnapshot);
            $shouldBlockCfLimit = $business->country === 'GT'
                && ($data['document_type'] ?? null) === 'invoice'
                && $isCfInvoice
                && round($total, 2) >= CustomerIdentity::GUATEMALA_CF_INVOICE_LIMIT;

            if (($data['document_type'] ?? null) === 'invoice' && ! $usesResilientFiscalIntent) {
                Log::info('GT FEL CF limit validation before certification', [
                    'business_id' => $businessId,
                    'sale_total' => round($total, 2),
                    'customer_doc_type' => $customerSnapshot['customer_doc_type'] ?? ($data['customer']['doc_type'] ?? null),
                    'customer_doc_number' => $customerSnapshot['customer_doc_number'] ?? ($data['customer']['doc_number'] ?? null),
                    'is_cf' => $isCfInvoice,
                    'should_block_cf_limit' => $shouldBlockCfLimit,
                ]);
            }

            $paymentsTotal = collect($data['payments'] ?? [])
                ->sum(fn (array $payment) => (float) $payment['amount']);

            if (! $isCreditSale && round($paymentsTotal, 2) !== round($total, 2)) {
                throw ValidationException::withMessages([
                    'payments' => 'La suma de los pagos debe ser igual al total de la venta.',
                ]);
            }

            if ($shouldBlockCfLimit) {
                throw ValidationException::withMessages([
                    'customer.doc_number' => 'No se puede emitir factura a Consumidor Final por Q 2,500.00 o más. Debes ingresar un NIT válido.',
                    'document_type' => 'No se puede emitir factura a Consumidor Final por Q 2,500.00 o más. Debes ingresar un NIT válido.',
                ]);
            }

            if ($isCreditSale && $customer) {
                AccountsReceivable::assertCanCharge($customer, $total, $branch->id);
            }

            $totals = [
                'total' => $total,
                'subtotal_before_discount' => round($subtotalBeforeDiscount, 2),
                'discount_type' => $discount['type'],
                'discount_value' => $discount['value'],
                'discount_amount' => $discount['amount'],
                'discount_reason' => $discount['reason'],
                'amount_paid' => $usesResilientFiscalIntent ? 0 : ($isCreditSale ? 0 : $total),
                'credit_balance' => $usesResilientFiscalIntent ? 0 : ($isCreditSale ? $total : 0),
            ];
            if ($commercialV2 && ! $usesResilientFiscalIntent) {
                $sale->forceFill($totals + ['business_number' => BusinessCounter::next($businessId, 'sales')])->save();
            } else {
                $usesResilientFiscalIntent ? $sale->fill($totals) : $sale->update($totals);
            }

            $intentItems = [];

            foreach ($saleLines as $index => $line) {
                /** @var Product $product */
                $product = $line['product'];
                $snapshotPlanLine = $line['credit_plan_line']
                    && $line['credit_plan_line']['commercial_mode'] === 'snapshot'
                    ? $line['credit_plan_line']
                    : null;
                $definitive = $line['definitive'] ?? null;
                $generalLineDiscount = $definitive ? (float) CreditReservationCommercialInvoice::effectiveGeneralDiscount($definitive) : ($snapshotPlanLine
                    ? (float) $snapshotPlanLine['general_discount']
                    : ($generalLineDiscounts[$index] ?? 0.0));
                $lineDiscount = $definitive ? (float) bcadd($definitive['line_discount'], (string) $generalLineDiscount, 2) : ($snapshotPlanLine
                    ? (float) bcadd($snapshotPlanLine['line_discount'], $snapshotPlanLine['general_discount'], 2)
                    : round($line['line_discount']['amount'] + $generalLineDiscount, 2));
                $lineTotalAfterDiscount = $definitive ? (float) $definitive['net'] : ($snapshotPlanLine
                    ? (float) $snapshotPlanLine['net']
                    : round($line['line_total'] - $lineDiscount, 2));
                $unitCost = round((float) $product->cost_price, 4);
                $totalCost = $this->quantityLineAmount($unitCost, $line['quantity']);

                $saleItemAttributes = [
                    'business_id' => $businessId,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => $line['quantity'],
                    'price_type_id' => $line['price_type_id'],
                    'unit_price' => $line['unit_price'],
                    'original_price' => $line['original_price'],
                    'price_source' => $line['price_source'],
                    'manual_price' => $line['manual_price'],
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'profit_amount' => round($lineTotalAfterDiscount - $totalCost, 2),
                    'total' => $lineTotalAfterDiscount,
                    'discount_amount' => $lineDiscount,
                    'line_discount_amount' => $definitive ? (float) $definitive['line_discount'] : ($snapshotPlanLine
                        ? (float) $snapshotPlanLine['line_discount']
                        : $line['line_discount']['amount']),
                    'line_discount_reason' => $line['line_discount']['reason'],
                    'general_discount_amount' => $generalLineDiscount,
                    'total_before_discount' => $line['line_total'],
                    'total_after_discount' => $lineTotalAfterDiscount,
                ];
                if ($usesResilientFiscalIntent) {
                    $saleItem = new \App\Models\SaleItem($saleItemAttributes);
                    $saleItem->setRelation('product', $product);
                    $intentItems[] = $saleItem;
                } else {
                    $saleItem = $sale->items()->create($saleItemAttributes);
                }

                if (! $usesResilientFiscalIntent) {
                [$previousStock, $newStock] = BranchInventory::decrease($product, $branch->id, $line['quantity']);

                StockMovement::create([
                    'business_id' => $businessId,
                    'branch_id' => $branch->id,
                    'product_id' => $product->id,
                    'type' => 'sale',
                    'quantity' => ProductQuantityPolicy::signed('-'.$line['quantity']),
                    'previous_stock' => $previousStock,
                    'new_stock' => $newStock,
                    'note' => stockMovementNote('sale', $sale->business_number ?: $sale->id),
                    'created_by' => $request->user()->id,
                ]);

                if ($line['credit_line']) {
                    /** @var CreditReceiptLine $creditLine */
                    $creditLine = $line['credit_line'];
                    if ($snapshotPlanLine) {
                        app(CreditReservationInvoiceAllocationService::class)->persist(
                            $sale,
                            $saleItem,
                            $creditLine,
                            $snapshotPlanLine,
                        );
                    } else {
                        $creditQuantity = ProductQuantityPolicy::canonical($line['credit_quantity']);
                        $creditLine->update([
                            'qty_invoiced' => bcadd((string) $creditLine->qty_invoiced, $creditQuantity, ProductQuantityPolicy::SCALE),
                        ]);
                        $creditLine = Credits::refreshLine($creditLine->refresh());
                        Credits::refreshReceipt($creditLine->receipt);

                        CreditReceiptLineInvoice::query()->create([
                            'business_id' => $businessId,
                            'credit_receipt_line_id' => $creditLine->id,
                            'sale_id' => $sale->id,
                            'sale_line_id' => $saleItem->id,
                            'quantity' => $creditQuantity,
                            'amount' => $this->creditLineInvoiceAmount($lineTotalAfterDiscount, $creditQuantity, $line['quantity']),
                        ]);
                    }
                }
                }
            }

            if (! $usesResilientFiscalIntent) {
            // Persist the decision at finalization time. A later product setting
            // change must never alter whether this historical sale needs review.
            app(\App\Services\ManualBillingControlService::class)->capture($sale);

            foreach ($data['payments'] ?? [] as $payment) {
                $details = $this->paymentDetails($payment['method'], $payment['details'] ?? []);

                $sale->payments()->create([
                    'business_id' => $businessId,
                    'method' => $payment['method'],
                    'amount' => round((float) $payment['amount'], 2),
                    'reference' => $this->paymentReference($payment['method'], $details, $payment['reference'] ?? null),
                    'details' => $details ?: null,
                    'cash_register_session_id' => $openSession?->id,
                ]);
            }

            if ($cashAmount > 0 && $openSession) {
                CashRegister::recordMovement(
                    $openSession,
                    'sale_cash',
                    $cashAmount,
                    'sale',
                    $sale->id,
                    stockMovementNote('sale', $sale->business_number ?: $sale->id),
                    $request->user()->id,
                );
            }
            }

            if (($data['document_type'] ?? null) === 'invoice' && ! $usesResilientFiscalIntent) {
                $document = ElectronicDocument::query()->create([
                    'business_id' => $businessId,
                    'sale_id' => $sale->id,
                    'provider' => 'digifact',
                    'environment' => $felSettings?->environment ?? 'test',
                    'document_type' => 'invoice',
                    'status' => 'pending',
                    'created_by' => $request->user()->id,
                ]);

                $sale->update([
                    'electronic_document_id' => $document->id,
                    'certification_status' => 'pending',
                ]);
            }

            if ($isCreditSale && ($data['document_type'] ?? null) === 'receipt') {
                AccountsReceivable::createCharge($sale->refresh(), $request->user()->id);
            }

            if ($isCreditSale && ($data['document_type'] ?? null) === 'invoice' && ! $usesResilientFiscalIntent) {
                $invoiceService = app(DigifactInvoiceService::class);
                $sale = $sale
                    ->refresh()
                    ->load(['business', 'customer', 'items.product', 'payments', 'electronicDocument']);

                try {
                    $certifiedDocument = $invoiceService->certifySale($sale, [
                        'sale_transaction_ms' => round((microtime(true) - $saleTransactionStarted) * 1000, 2),
                    ]);

                    AccountsReceivable::createCharge($sale->refresh(), $request->user()->id);

                    $invoiceService->recordSaleRequestTiming(
                        $sale,
                        round((microtime(true) - $saleRequestStarted) * 1000, 2),
                        $posTraceId,
                    );
                } catch (FelException $exception) {
                    $pendingFelReconciliation = [
                        'business_id' => $businessId,
                        'branch_id' => $branch->id,
                        'sale_id' => $sale->id,
                        'internal_reference' => $sale->fel_internal_reference ?: 'BLUNK-'.$sale->business_id.'-'.$sale->id,
                        'issued_date' => $sale->fel_issued_at ?: $sale->created_at,
                        'provider' => 'digifact',
                        'environment' => $felSettings?->environment ?? 'test',
                        'last_error' => $exception->getMessage() ?: 'No se pudo certificar la factura.',
                        'payload_snapshot' => [
                            'sale_id' => $sale->id,
                            'business_number' => $sale->business_number,
                            'customer_id' => $sale->customer_id,
                            'customer_name' => $sale->customer_name,
                            'customer_doc_number' => $sale->customer_doc_number,
                            'total' => $sale->total,
                            'is_credit_sale' => $sale->is_credit_sale,
                            'document_type' => $sale->document_type,
                            'items' => $sale->items()
                                ->get(['product_id', 'product_name', 'quantity', 'unit_price', 'total'])
                                ->toArray(),
                        ],
                        'created_by' => $request->user()->id,
                    ];

                    $invoiceService->recordSaleRequestTiming(
                        $sale,
                        round((microtime(true) - $saleRequestStarted) * 1000, 2),
                        $posTraceId,
                    );

                    throw ValidationException::withMessages([
                        'document_type' => $exception->getMessage() ?: 'No se pudo certificar la factura.',
                    ]);
                }
            }

            if ($usesResilientFiscalIntent) {
                $sale->setRelation('items', collect($intentItems));
                $intent = app(FiscalDocumentIntentService::class)->createForDraftSale(
                    $sale,
                    [
                        'payments' => $data['payments'] ?? [],
                        'cash_register_session_id' => $openSession?->id,
                        'draft_id' => $data['draft_id'] ?? null,
                        // This is internal operation context, not user input:
                        // a certified POS intent may retry only its own local
                        // completion after a recoverable local failure.
                        'commercial_finalization_authorized' => true,
                        'environment' => $felSettings?->environment ?? 'test',
                        // Versioned, positional associations preserve duplicate products from
                        // distinct reservations and the portion actually applied to each one.
                        'credit_line_associations' => [
                            // Version 4 is decimal-aware. Version 3 remains
                            // readable for historical integer reservations.
                            'version' => 4,
                            'by_item_index' => collect($saleLines)
                                ->map(fn (array $line) => $line['credit_line'] ? [
                                    'credit_line_id' => (int) $line['credit_line']->id,
                                    'quantity' => ProductQuantityPolicy::canonical($line['credit_quantity']),
                                    'stock_reserved_quantity' => Credits::reserveStockOnCreditReservations($businessId)
                                        ? ProductQuantityPolicy::minimum($line['credit_quantity'], $line['credit_line']->qty_reserved)
                                        : '0',
                                ] : null)
                                ->values()
                                ->all(),
                        ],
                        // The fiscal service revalidates this exact plan under
                        // the reservation locks before it becomes durable.
                        'credit_reservation_invoice_plan' => [
                            'version' => $commercialV2 ? CreditReservationCommercialInvoice::VERSION : 1,
                            'lines' => collect($saleLines)
                                ->map(fn (array $line, int $index) => $line['credit_plan_line'] ? [
                                    ...$line['credit_plan_line'],
                                    'item_index' => $index,
                                ] : null)
                                ->filter()
                                ->values()
                                ->all(),
                        ],
                        'credit_line_ids' => collect($saleLines)
                            ->filter(fn (array $line): bool => $line['credit_line'] !== null)
                            ->map(fn (array $line): int => (int) $line['credit_line']->id)
                            ->unique()
                            ->values()
                            ->all(),
                    ],
                    $data['idempotency_key'],
                    $request->user()->id,
                    traceId: $posTraceId,
                );

                PosFelTrace::record($businessId, $posTraceId, 'fiscal_intent_created', [
                    'branch_id' => $branch->id,
                    'intent_id' => $intent->id,
                    'environment' => $intent->environment,
                    'duration_ms' => round((microtime(true) - $saleTransactionStarted) * 1000, 2),
                ]);

                return [
                    'result_id' => $intent->id,
                    'result_type' => 'fiscal_document_intent',
                    'response_payload' => ['fiscal_intent_id' => $intent->id, 'document_type' => 'invoice'],
                ];
            }

            if ($quotation) {
                $this->markQuotationConverted($quotation, $sale);
            }

            return [
                'result_id' => $sale->id,
                'response_payload' => [
                    'sale_id' => $sale->id,
                    'document_type' => $data['document_type'],
                ],
            ];
            });
                },
                'sale',
                beforeClaim: fn () => Credits::lockInventoryConfiguration($business->id, creditMutation: $hasCreditReservationLine),
            );
        } catch (ValidationException $exception) {
            if ($pendingFelReconciliation) {
                $request->attributes->set('pos.verify_outcome', true);
                $this->createFelReconciliationRequest($pendingFelReconciliation);
            }

            OperationsLog::event('pos.sale.rejected', $business->id, [
                'branch_id' => $activeBranch->id,
                'user_id' => $request->user()?->id,
                'document_type' => $data['document_type'] ?? 'receipt',
                'reason_code' => $this->saleValidationReasonCode($exception),
            ]);

            throw $exception;
        } catch (FelException $exception) {
            throw ValidationException::withMessages([
                'document_type' => $exception->getMessage() ?: 'No se pudo preparar la factura FEL.',
            ]);
        }

        $request->attributes->set('pos.verify_outcome', true);
        $saleId = $idempotencyResult->resultId;
        $saleTransactionMs = round((microtime(true) - $saleTransactionStarted) * 1000, 2);

        OperationsLog::bestEffort(fn () => Log::info('Sale transaction completed', [
            'business_id' => $business->id,
            'result_id' => $saleId,
            'result_type' => $idempotencyResult->resultType,
            'document_type' => $data['document_type'],
            'idempotency_replayed' => $idempotencyResult->replayed,
            'sale_transaction_ms' => $saleTransactionMs,
        ]));

        OperationsLog::event('pos.sale.operation_completed', $business->id, [
            'branch_id' => $activeBranch->id,
            'user_id' => $request->user()?->id,
            'sale_id' => $idempotencyResult->resultType === 'sale' ? $saleId : null,
            'intent_id' => $idempotencyResult->resultType === 'fiscal_document_intent' ? $saleId : null,
            'document_type' => $data['document_type'] ?? 'receipt',
            'operation_type' => $idempotencyResult->resultType,
            'replayed' => $idempotencyResult->replayed,
            'duration_ms' => $saleTransactionMs,
            'trace_id' => $posTraceId,
        ]);

        PosFelTrace::record($business->id, $posTraceId, 'initial_transaction_completed', [
            'branch_id' => $activeBranch->id,
            'intent_id' => $idempotencyResult->resultType === 'fiscal_document_intent' ? $saleId : null,
            'sale_id' => $idempotencyResult->resultType === 'sale' ? $saleId : null,
            'environment' => $felSettings?->environment,
            'duration_ms' => $saleTransactionMs,
        ]);

        if ($idempotencyResult->resultType === 'fiscal_document_intent') {
            $intent = FiscalDocumentIntent::query()
                ->where('business_id', $business->id)
                ->findOrFail($saleId);
            $intentService = app(FiscalDocumentIntentService::class);

            if ($intent->status === FiscalDocumentIntent::PENDING && ! $idempotencyResult->replayed) {
                $intent = $intentService->certify($intent, allowCommercialFinalization: true, traceId: $posTraceId,
                    posDeadlineNs: $commercialV2 ? null : $posDeadlineNs);
            } elseif ($intent->status === FiscalDocumentIntent::CERTIFIED && ! $jsonCheckout) {
                $intent = $intentService->finalize($intent, traceId: $posTraceId);
            }

            if ($jsonCheckout && $intent->status !== FiscalDocumentIntent::FINALIZED) {
                if ($intent->hasDefinitiveCheckoutRejection()) {
                    return response()->json([
                        'status' => 'fiscal_rejected', 'fiscal_intent_id' => $intent->id, 'safe_to_edit' => true,
                        'errors' => ['fiscal_intent_status' => ['rejected'], 'document_type' => ['Digifact rechazó explícitamente la certificación.']],
                    ], 422);
                }

                return response()->json(['status' => 'fiscal_'.$intent->status, 'fiscal_intent_id' => $intent->id], 202);
            }

            if ($intent->status === FiscalDocumentIntent::UNKNOWN) {
                $message = data_get($intent->last_reconciliation_result, 'outcome') === 'dispatch_reserved'
                    ? 'La certificación FEL sigue en curso o pendiente de conciliación.'
                    : 'La certificación FEL está en verificación. Puedes entregar el comprobante provisional no fiscal.';
                $redirect = redirect()->route('sales.create')
                    ->with('warning', $message)
                    ->with('fiscal_intent_id', $intent->id);

                return $this->withPosTrace($redirect, $posTraceId);
            }

            if ($intent->status === FiscalDocumentIntent::REJECTED) {
                throw ValidationException::withMessages([
                    'fiscal_intent_status' => 'rejected',
                    'document_type' => 'Digifact rechazó explícitamente la certificación. No se registraron efectos de venta.',
                ]);
            }

            if ($intent->status !== FiscalDocumentIntent::FINALIZED) {
                throw ValidationException::withMessages([
                    'document_type' => 'La intención fiscal requiere revisión de Super Admin antes de finalizar la venta.',
                ]);
            }

            if (! $idempotencyResult->replayed) {
                OperationDrafts::markConverted($data['draft_id'] ?? null, 'pos_sale', 'sale', $intent->finalized_sale_id, $request);
            }

            $sale = $intent->finalizedSale()->firstOrFail();
            if ($completedInvoiceContext && ! $idempotencyResult->replayed) {
                PosReservationInvoiceContext::clear($request, $business->id, $activeBranch->id, $completedInvoiceContext);
            }
            $document = $sale->electronicDocument;
            $message = 'Factura FEL certificada correctamente.';
            if (filled($document?->series) || filled($document?->number)) {
                $message .= ' Serie '.($document?->series ?: '-').' Número '.($document?->number ?: '-').'.';
            }

            if ($jsonCheckout) {
                return $this->posCheckoutResult($sale, $business->id, $activeBranch->id, $idempotencyResult->replayed, $posTraceId, $message);
            }

            $redirect = redirect()->route('sales.create')
                ->with('success', $message)
                ->with('fel_success_message', $message)
                ->with('fel_print_sale_id', $sale->id)
                ->with('fel_print_url', URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id, 'trace_id' => $posTraceId]));

            return $this->withPosTrace($redirect, $posTraceId);
        }

        if ($idempotencyResult->resultType !== 'sale') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'La operación idempotente tiene un tipo de resultado no compatible.',
            ]);
        }

        if ($idempotencyResult->replayed && ! Sale::query()
            ->where('business_id', $business->id)
            ->whereKey($saleId)
            ->exists()) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'La venta asociada a esta operación ya no está disponible.',
            ]);
        }

        if (($data['document_type'] ?? null) === 'invoice' && $idempotencyResult->replayed) {
            $certifiedDocument = ElectronicDocument::query()
                ->where('business_id', $business->id)
                ->where('sale_id', $saleId)
                ->where('status', 'certified')
                ->first();

            if (! $certifiedDocument) {
                if ($jsonCheckout) {
                    return response()->json(['status' => 'verification_required'], 202);
                }
                throw ValidationException::withMessages([
                    'document_type' => 'La venta ya fue registrada, pero la factura FEL no esta certificada. Revisa la venta antes de reintentar.',
                ]);
            }
        }

        if (($data['document_type'] ?? null) === 'invoice' && ! $isCreditSale && ! $idempotencyResult->replayed) {
            $sale = Sale::query()
                ->with(['business', 'customer', 'items.product', 'payments', 'electronicDocument'])
                ->findOrFail($saleId);
            $invoiceService = app(DigifactInvoiceService::class);

            try {
                $certifiedDocument = $invoiceService->certifySale($sale, [
                    'sale_transaction_ms' => $saleTransactionMs,
                ]);
                $invoiceService->recordSaleRequestTiming(
                    $sale,
                    round((microtime(true) - $saleRequestStarted) * 1000, 2),
                    $posTraceId,
                );
            } catch (FelException $exception) {
                $invoiceService->recordSaleRequestTiming(
                    $sale,
                    round((microtime(true) - $saleRequestStarted) * 1000, 2),
                    $posTraceId,
                );

                $this->createFelReconciliationRequest([
                    'business_id' => $sale->business_id,
                    'branch_id' => $sale->branch_id,
                    'sale_id' => $sale->id,
                    'internal_reference' => $sale->fel_internal_reference ?: 'BLUNK-'.$sale->business_id.'-'.$sale->id,
                    'issued_date' => $sale->fel_issued_at ?: $sale->created_at,
                    'provider' => 'digifact',
                    'environment' => $felSettings?->environment ?? 'test',
                    'last_error' => $exception->getMessage() ?: 'No se pudo certificar la factura.',
                    'payload_snapshot' => [
                        'sale_id' => $sale->id,
                        'business_number' => $sale->business_number,
                        'customer_id' => $sale->customer_id,
                        'customer_name' => $sale->customer_name,
                        'customer_doc_number' => $sale->customer_doc_number,
                        'total' => $sale->total,
                        'is_credit_sale' => $sale->is_credit_sale,
                        'document_type' => $sale->document_type,
                    ],
                    'created_by' => $request->user()->id,
                ]);

                if ($jsonCheckout) {
                    return response()->json(['status' => 'verification_required'], 202);
                }

                throw ValidationException::withMessages([
                    'document_type' => $exception->getMessage() ?: 'No se pudo certificar la factura.',
                ]);
            }
        }

        if (! $idempotencyResult->replayed) {
            OperationDrafts::markConverted($data['draft_id'] ?? null, 'pos_sale', 'sale', $saleId, $request);
        }
        if ($completedInvoiceContext && ! $idempotencyResult->replayed) {
            PosReservationInvoiceContext::clear($request, $business->id, $activeBranch->id, $completedInvoiceContext);
        }

        if ($jsonCheckout) {
            $sale = Sale::query()->where('business_id', $business->id)->where('branch_id', $activeBranch->id)->findOrFail($saleId);

            return $this->posCheckoutResult($sale, $business->id, $activeBranch->id, $idempotencyResult->replayed, $posTraceId, 'Venta finalizada.');
        }

        $redirect = redirect()->route('sales.create')->with('success', 'Venta finalizada.');
        $this->withPosTrace($redirect, $posTraceId);

        if (($data['document_type'] ?? null) === 'receipt') {
            $redirect->with('receipt_sale_id', $saleId);
        }

        if (($data['document_type'] ?? null) === 'invoice' && $certifiedDocument) {
            $message = 'Factura FEL certificada correctamente.';

            if (filled($certifiedDocument->series) || filled($certifiedDocument->number)) {
                $message .= ' Serie '.($certifiedDocument->series ?: '-').' Número '.($certifiedDocument->number ?: '-').'.';
            }

            $redirect
                ->with('success', $message)
                ->with('fel_success_message', $message)
                ->with('fel_print_sale_id', $saleId)
                ->with('fel_print_url', URL::temporarySignedRoute(
                    'sales.fel-document',
                    now()->addMinutes(10),
                    ['sale' => $saleId, 'trace_id' => $posTraceId],
                ));
        }

        if (($data['document_type'] ?? null) === 'receipt') {
            OperationsLog::bestEffort(fn () => Log::info('Sale request timing', [
                'business_id' => $business->id,
                'sale_id' => $saleId,
                'document_type' => $data['document_type'],
                'sale_transaction_ms' => $saleTransactionMs,
                'total_sale_request_ms' => round((microtime(true) - $saleRequestStarted) * 1000, 2),
            ]));
        }

        return $redirect;
    }

    private function posCheckoutResult(Sale $sale, int $businessId, int $branchId, bool $replayed, ?string $traceId, string $message): JsonResponse
    {
        abort_unless((int) $sale->business_id === $businessId && (int) $sale->branch_id === $branchId, 404);
        if ($sale->status !== 'completed' || ($sale->document_type === 'invoice'
            && ($sale->certification_status !== 'certified' || $sale->electronicDocument?->status !== 'certified'
                || ! filled($sale->electronicDocument->uuid)))) {
            return response()->json(['status' => 'verification_required'], 202);
        }

        $url = $sale->document_type === 'invoice'
            ? URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id, 'trace_id' => $traceId])
            : (Permissions::userHas(request()->user(), Permissions::SALES_PRINT) ? route('sales.receipt', $sale) : null);

        return response()->json([
            'status' => 'finalized', 'sale_id' => $sale->id, 'document_type' => $sale->document_type,
            'print_url' => $url, 'replayed' => $replayed, 'trace_id' => $traceId, 'message' => $message,
        ])->header('Cache-Control', 'no-store');
    }

    public function prewarmFelToken(): JsonResponse
    {
        $businessId = currentBusinessId();
        $business = Business::query()->select('id', 'country')->findOrFail($businessId);

        if ($business->country !== 'GT' || ! module_enabled('fel_gt', $businessId)) {
            return response()->json(['prewarmed' => false]);
        }

        $settings = TenantFelSetting::query()->where('business_id', $businessId)->first();

        if (! $settings?->enabled || ! $settings->isConfigured()) {
            return response()->json(['prewarmed' => false]);
        }

        if ($settings->token && $settings->token_expires_at?->gt(now()->addMinutes(2))) {
            return response()->json(['prewarmed' => false, 'token_source' => 'cached']);
        }

        try {
            $client = DigifactClient::forBusiness($business, $settings);
            $client->getToken($settings);
            $timings = $client->timingSummary();

            Log::info('Digifact token prewarmed for POS', [
                'business_id' => $businessId,
                'environment' => $settings->environment,
                'token_source' => 'prewarmed',
                'token_ms' => $timings['token_ms'] ?? null,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Digifact POS token prewarm failed', [
                'business_id' => $businessId,
                'environment' => $settings->environment,
                'message' => $exception->getMessage(),
            ]);

            return response()->json(['prewarmed' => false]);
        }

        return response()->json(['prewarmed' => true, 'token_source' => 'prewarmed']);
    }

    public function show(Request $request, Sale $sale): Response
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        $this->authorizeSaleBranch($request, $sale);

        $businessId = currentBusinessId();
        $timezone = tenantTimezone($businessId);

        $sale->load([
            'customer:id,name,doc_type,doc_number,address,phone',
            'branch:id,name',
            'createdBy:id,name',
            'cancelledBy:id,name',
            'items.product:id,code,barcode',
            'items.priceType:id,name',
            'payments:id,sale_id,method,amount,reference,details',
            'electronicDocument.cancellationRequest',
        ]);
        $felCancellation = $sale->electronicDocument?->cancellationRequest;
        $canViewFelDocuments = $this->userCanViewFelDocuments($request);
        $isSuperAdmin = (bool) $request->user()?->is_super_admin;
        $felResponseMetadata = is_array($sale->fel_raw_response)
            ? $sale->fel_raw_response
            : ($sale->electronicDocument?->response_payload ?? []);
        $certificationDate = $sale->electronicDocument?->certification_date;
        if ($certificationDate === null && $this->hasCertifiedFelDocument($sale)) {
            $identity = FelPrintIdentity::forDocument($sale->electronicDocument, (string) ($sale->fel_uuid ?: $sale->electronicDocument?->uuid));
            if (($identity['xml_status'] ?? null) === 'matched') {
                $certificationDate = FelPrintIdentity::parseIssueDate($identity['certification_date'] ?? null);
            }
        }

        return Inertia::render('Sales/Show', [
            'return_to' => ContextReturn::confirmation($request, $businessId, [$sale->branch_id], 'sale', ['operation_id' => $sale->id])
                ?? ContextReturn::resolve($request, [
                route('manual-billing.index', absolute: false) => 'manual_billing.view',
                ...($sale->customer_id && module_enabled('credits', $businessId) ? [
                    route('credits.accounts.statement', $sale->customer_id, absolute: false) => Permissions::CREDITS_STATEMENT_VIEW,
                ] : []),
            ]),
            'paymentConfirmations' => app(\App\Services\PaymentConfirmationService::class)
                ->documentLinks('sale', $sale->business_id, $sale->branch_id, [$sale->id])[$sale->id] ?? [],
            'contingencyOffer' => $felCancellation
                ? app(FelCancellationFinalizer::class)->offer($felCancellation, $sale, $request->user())
                : null,
            'sale' => [
                'id' => $sale->id,
                'business_number' => $sale->business_number,
                'display_number' => format_sale_number($sale),
                'status' => $sale->status ?? 'completed',
                'document_type' => $sale->document_type ?? 'receipt',
                'created_at_local' => $sale->created_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                'cancelled_at_local' => $sale->cancelled_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                'cancellation_reason' => $sale->cancellation_reason,
                'fel_cancellation_label' => $felCancellation?->commercialStatusLabel(),
                'fel_cancellation_closure_pending' => $felCancellation?->hasContingencyReversal()
                    && $felCancellation->canFinalizeLocally() && ! $felCancellation->finalized_at,
                'total' => (float) $sale->total,
                'subtotal_before_discount' => (float) ($sale->subtotal_before_discount ?? $sale->total),
                'discount_type' => $sale->discount_type,
                'discount_value' => (float) ($sale->discount_value ?? 0),
                'discount_amount' => (float) ($sale->discount_amount ?? 0),
                'discount_reason' => $sale->discount_reason,
                'payment_method' => $sale->payment_method,
                'branch' => $sale->branch ? ['id' => $sale->branch->id, 'name' => $sale->branch->name] : null,
                'note' => $sale->note,
                'created_by' => $sale->createdBy?->name,
                'cancelled_by' => $sale->cancelledBy?->name,
                'certification_status' => $sale->certification_status,
                'fel_uuid' => $sale->fel_uuid,
                'fel_series' => $sale->fel_series,
                'fel_number' => $sale->fel_number,
                'fel_internal_reference' => $isSuperAdmin ? $sale->fel_internal_reference : null,
                'fel_issued_at' => $isSuperAdmin ? $sale->fel_issued_at?->copy()->timezone($timezone)->format('Y-m-d H:i') : null,
                'has_fel_xml' => (bool) ($felResponseMetadata['has_xml'] ?? false) || filled($sale->fel_xml_path),
                'has_fel_html' => (bool) ($felResponseMetadata['has_html'] ?? false) || filled($sale->fel_html_path),
                'has_fel_pdf' => (bool) ($felResponseMetadata['has_pdf'] ?? false) || filled($sale->fel_pdf_path) || filled($sale->fel_pdf_url),
                'fel_certified_at' => $sale->fel_certified_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                'customer' => $sale->customer ? [
                    'name' => $sale->customer_name ?: $sale->customer->name,
                    'doc_type' => $sale->customer_doc_type ?: $sale->customer->doc_type,
                    'doc_number' => $sale->customer_doc_number ?: $sale->customer->doc_number,
                    'address' => $sale->customer_address ?: $sale->customer->address,
                    'address_reference' => $sale->customer_address_reference ?: $sale->customer->address_reference,
                    'phone' => $sale->customer_phone ?: $sale->customer->phone,
                ] : ($sale->customer_name ? [
                    'name' => $sale->customer_name,
                    'doc_type' => $sale->customer_doc_type,
                    'doc_number' => $sale->customer_doc_number,
                    'address' => $sale->customer_address,
                    'address_reference' => $sale->customer_address_reference,
                    'phone' => $sale->customer_phone,
                ] : null),
                'items' => $sale->items->map(fn ($item) => [
                    'id' => $item->id,
                    'product_name' => $item->product_name,
                    'code' => $item->product?->barcode ?: $item->product?->code,
                    'quantity' => ProductQuantityPolicy::canonical($item->quantity),
                    'unit_price' => (float) $item->unit_price,
                    'price_type_name' => $item->priceType?->name,
                    'price_source' => $item->price_source,
                    'manual_price' => (bool) $item->manual_price,
                    'discount_amount' => (float) ($item->discount_amount ?? 0),
                    'total_before_discount' => (float) ($item->total_before_discount ?? $item->total),
                    'total_after_discount' => (float) ($item->total_after_discount ?? $item->total),
                    'total' => (float) $item->total,
                ]),
                'payments' => $sale->payments->map(fn ($payment) => [
                    'id' => $payment->id,
                    'method' => $payment->method,
                    'amount' => (float) $payment->amount,
                    'reference' => $payment->reference,
                    'details' => $payment->details ?? [],
                ]),
                'electronic_document' => $sale->electronicDocument ? [
                    'id' => $sale->electronicDocument->id,
                    'status' => $sale->electronicDocument->status,
                    'uuid' => $sale->electronicDocument->uuid,
                    'series' => $sale->electronicDocument->series,
                    'number' => $sale->electronicDocument->number,
                    'internal_reference' => $isSuperAdmin ? $sale->electronicDocument->internal_reference : null,
                    'issued_at' => $isSuperAdmin ? $sale->electronicDocument->issued_at?->copy()->timezone($timezone)->format('Y-m-d H:i') : null,
                    'certification_date' => $certificationDate?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                    'error_message' => $sale->electronicDocument->error_message,
                    'cancelled_at' => $sale->electronicDocument->cancelled_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                    'has_printable_document' => filled($sale->fel_uuid)
                        || (bool) ($felResponseMetadata['has_pdf'] ?? false)
                        || (bool) ($felResponseMetadata['has_html'] ?? false)
                        || filled($sale->electronicDocument->pdf_base64)
                        || filled($sale->electronicDocument->html),
                    'technical_response' => $canViewFelDocuments
                        ? $sale->electronicDocument->response_payload
                        : null,
                ] : null,
                'fel_attempts' => $isSuperAdmin
                    ? $sale->felCertificationAttempts()
                        ->latest('started_at')
                        ->limit(10)
                        ->get()
                        ->map(fn ($attempt) => [
                            'id' => $attempt->id,
                            'status' => $attempt->status,
                            'internal_reference' => $attempt->internal_reference,
                            'issued_at' => $attempt->issued_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                            'started_at' => $attempt->started_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                            'finished_at' => $attempt->finished_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                            'error_message' => $attempt->error_message,
                        ])
                    : [],
                'fel_incidents' => $isSuperAdmin
                    ? $sale->felIncidents()
                        ->latest()
                        ->limit(10)
                        ->get()
                        ->map(fn ($incident) => [
                            'id' => $incident->id,
                            'type' => $incident->type,
                            'severity' => $incident->severity,
                            'status' => $incident->status,
                            'message' => $incident->message,
                            'created_at' => $incident->created_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
                        ])
                    : [],
            ],
            'canViewFelDocuments' => $canViewFelDocuments,
            'canCancel' => $this->userCanCancelSale($request, $sale)
                && ($sale->status ?? 'completed') !== 'cancelled',
        ]);
    }

    public function retryFelCertification(Request $request, Sale $sale): RedirectResponse
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        $this->authorizeSaleBranch($request, $sale);
        abort_unless($sale->document_type === 'invoice', 404);

        $sale->load('electronicDocument');
        $status = $sale->certification_status ?: $sale->electronicDocument?->status;

        abort_unless(in_array($status, ['unknown', 'failed'], true), 403);

        try {
            $document = app(DigifactInvoiceService::class)->retryCertification($sale);
            AccountsReceivable::createCharge($sale->refresh(), $request->user()->id);
            $message = 'Factura FEL certificada correctamente.';

            if (filled($document->series) || filled($document->number)) {
                $message .= ' Serie '.($document->series ?: '-').' Número '.($document->number ?: '-').'.';
            }

            return back()
                ->with('success', $message)
                ->with('fel_success_message', $message)
                ->with('fel_print_sale_id', $sale->id)
                ->with('fel_print_url', URL::temporarySignedRoute(
                    'sales.fel-document',
                    now()->addMinutes(10),
                    ['sale' => $sale->id],
                ));
        } catch (FelException $exception) {
            return back()->withErrors([
                'document_type' => $exception->getMessage() ?: 'No se pudo certificar la factura.',
            ]);
        }
    }

    public function recordTraceTiming(Request $request): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 8192, 413);
        $eventRules = [
            'phase' => ['required', 'string', 'in:'.implode(',', PosFelTrace::BROWSER_PHASES)],
            'duration_ms' => ['required', 'numeric', 'min:0', 'max:300000'],
        ];
        $batch = $request->has('events');
        $data = $request->validate([
            'trace_id' => ['required', 'uuid'],
            ...($batch ? [
                'events' => ['required', 'array', 'list', 'min:1', 'max:8'],
                'events.*' => ['required', 'array:phase,duration_ms'],
                'events.*.phase' => $eventRules['phase'],
                'events.*.duration_ms' => $eventRules['duration_ms'],
            ] : $eventRules),
        ]);

        $businessId = currentBusinessId();
        if (! OperationsLog::enabledForBusiness($businessId)) {
            return response()->json([], 204);
        }

        $userId = (int) ($request->user()?->id ?? 0);
        $key = "pos-trace:{$businessId}:{$userId}:{$data['trace_id']}";
        $userKey = "pos-trace:{$businessId}:{$userId}";

        foreach ($batch ? $data['events'] : [$data] as $event) {
            if (RateLimiter::tooManyAttempts($key, 12) || RateLimiter::tooManyAttempts($userKey, 480)) {
                break;
            }
            RateLimiter::hit($key, 60);
            RateLimiter::hit($userKey, 60);
            PosFelTrace::record($businessId, $data['trace_id'], $event['phase'], [
                'user_id' => $userId ?: null,
                'duration_ms' => round((float) $event['duration_ms'], 2),
            ]);
        }

        return response()->json([], 204);
    }

    private function withPosTrace(RedirectResponse $redirect, ?string $posTraceId): RedirectResponse
    {
        if ($posTraceId !== null) {
            $redirect->with('pos_trace_id', $posTraceId);
        }

        return $redirect;
    }

    public function cancel(Request $request, Sale $sale): RedirectResponse
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        abort_unless($this->userCanCancelSale($request, $sale), 403);

        $sale->loadMissing(['business', 'electronicDocument.cancellationRequest', 'fiscalDocumentIntent']);
        $cancellationRequest = $sale->electronicDocument?->cancellationRequest;
        if (! $request->user()->is_super_admin || (! $cancellationRequest && ! $this->hasCertifiedGuatemalaFelDocument($sale))) {
            $this->authorizeSaleBranch($request, $sale);
        }
        $fiscalStatus = $sale->fiscalDocumentIntent?->status
            ?: $sale->certification_status
            ?: $sale->electronicDocument?->status;
        if (in_array($fiscalStatus, [FiscalDocumentIntent::PENDING, FiscalDocumentIntent::UNKNOWN, 'pending', 'unknown'], true)) {
            throw ValidationException::withMessages([
                'sale' => 'No se puede anular una operación mientras su estado fiscal está pendiente o desconocido.',
            ]);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ]);

        $businessId = currentBusinessId();
        if (! $cancellationRequest && $this->hasCertifiedGuatemalaFelDocument($sale)) {
            $this->assertGuatemalaFelCancellationIsSafe($sale);

            try {
                $cancellationRequest = app(FelCancellationRequestService::class)->request(
                    $sale->electronicDocument,
                    $data['reason'],
                    $request->user()->id,
                );
            } catch (FelException $exception) {
                throw ValidationException::withMessages(['sale' => $exception->getMessage()]);
            }
        }

        if ($cancellationRequest) {
            if (! $cancellationRequest->canFinalizeLocally()) {
                $message = match ($cancellationRequest->status) {
                    FelCancellationRequest::REJECTED => 'Digifact rechazó la anulación fiscal. La venta continúa sin cambios.',
                    FelCancellationRequest::UNKNOWN => 'No se pudo confirmar la anulación fiscal. La venta continúa sin cambios hasta resolver la incidencia.',
                    FelCancellationRequest::MANUAL_RESOLUTION_REQUIRED => 'La anulación fiscal requiere resolución manual antes de aplicar efectos comerciales.',
                    default => 'La anulación fiscal sigue en proceso. La venta continúa sin cambios.',
                };

                throw ValidationException::withMessages([
                    'sale' => $message,
                ]);
            }

            try {
                app(FelCancellationFinalizer::class)->finalize(
                    $cancellationRequest, $request->user(), $businessId, $data['idempotency_key'],
                );
            } catch (\Throwable $exception) {
                if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    throw $exception;
                }
                if ($cancellationRequest->hasContingencyReversal() && $cancellationRequest->canFinalizeLocally()) {
                    return back()->with('warning', FelCancellationRequest::CONTINGENCY_CLOSURE_PENDING);
                }
                if (! $exception instanceof FelException) {
                    throw $exception;
                }
                throw ValidationException::withMessages([
                    'sale' => $exception->getMessage() ?: 'No se pudo finalizar localmente la anulación fiscal.',
                ]);
            }

            return redirect()->route('sales.show', $sale)->with('success', 'Venta anulada correctamente.');
        }

        $branchId = (int) ($sale->branch_id ?: BranchInventory::defaultBranch($businessId)->id);
        $this->assertGuatemalaFelCancellationIsSafe($sale);

        app(IdempotencyService::class)->run(
            $businessId,
            $branchId,
            $request->user()->id,
            'sale_cancel',
            $data['idempotency_key'],
            [
                'business_id' => $businessId,
                'branch_id' => $branchId,
                'user_id' => $request->user()->id,
                'operation_type' => 'sale_cancel',
                'sale_id' => $sale->id,
                'reason' => $data['reason'],
            ],
            function () use ($request, $sale, $data, $businessId) {
                DB::transaction(function () use ($request, $sale, $data, $businessId) {

            $sale = Sale::query()
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->with(['business', 'items', 'payments', 'electronicDocument'])
                ->findOrFail($sale->id);

            if (($sale->status ?? 'completed') === 'cancelled') {
                throw ValidationException::withMessages([
                    'reason' => 'Esta venta ya fue anulada.',
                ]);
            }

            $this->assertGuatemalaFelCancellationIsSafe($sale);

            if ($sale->commercialCorrection()->whereNotNull('financial_snapshot->payment_id')->exists()) {
                throw ValidationException::withMessages(['sale' => 'La venta conserva un cobro histórico de ruta y requiere una reversa comercial específica.']);
            }

            if ($sale->is_credit_sale && (float) $sale->amount_paid > 0) {
                throw ValidationException::withMessages([
                    'reason' => 'No se puede anular una venta al crédito con abonos registrados.',
                ]);
            }

            $branchId = (int) ($sale->branch_id ?: BranchInventory::defaultBranch($businessId)->id);
            $cashAmount = CashRegister::cashAmountFromPayments($sale->payments);
            $cashSession = null;

            if ($cashAmount > 0) {
                CashRegister::requireOpenSession(
                    $businessId,
                    'Debes abrir caja antes de anular una venta con pago en efectivo.',
                    true,
                    $branchId,
                );
            }

            if ($sale->electronicDocument && $sale->electronicDocument->status === 'certified') {
                throw ValidationException::withMessages([
                    'sale' => 'La anulación FEL debe confirmarse fiscalmente antes de aplicar efectos comerciales.',
                ]);
            }

            AccountsReceivable::cancelSaleCharge($sale, $request->user());

            app(SaleStockCancellationService::class)->restore($sale, $request->user());
            app(CreditReservationInvoiceAllocationService::class)->reverseSale($sale);

            if ($cashAmount > 0) {
                $cashSession = CashRegister::requireOpenSession(
                    $businessId,
                    'Debes abrir caja antes de anular una venta con pago en efectivo.',
                    true,
                    (int) ($sale->branch_id ?: BranchInventory::defaultBranch($businessId)->id),
                );

                CashRegister::recordMovement(
                    $cashSession,
                    'sale_cash_cancel',
                    -1 * $cashAmount,
                    'sale',
                    $sale->id,
                    stockMovementNote('sale_cancel', $sale->business_number ?: $sale->id),
                    $request->user()->id,
                );
            }

            $sale->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
                'cancellation_reason' => $data['reason'],
            ]);
            app(\App\Services\ManualBillingControlService::class)->cancel($sale);

            CashRegisterClosingCorrections::recordSaleCancellation(
                $sale,
                $cashSession ?: CashRegister::currentOpenSession($businessId, true, $branchId),
                $request->user()->id,
                $data['reason'],
            );
                });

                return [
                    'result_id' => $sale->id,
                    'response_payload' => ['sale_id' => $sale->id],
                ];
            },
            'sale',
            beforeClaim: fn () => Credits::lockSaleInventoryConfiguration($businessId, (int) $sale->id),
        );

        return redirect()->route('sales.show', $sale)->with('success', 'Venta anulada correctamente.');
    }

    public function cancelFelContingency(Request $request, Sale $sale, FelCancellationFinalizer $finalizer): RedirectResponse
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        $data = $request->validate([
            'request_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'confirmed' => ['accepted'],
        ]);
        $cancellation = FelCancellationRequest::query()->where('business_id', $sale->business_id)
            ->where('sale_id', $sale->id)->findOrFail($data['request_id']);
        try {
            $finalizer->cancelInternally($sale, $cancellation, $request->user(), $data['reason']);
        } catch (FelException $exception) {
            return back()->withErrors(['contingency' => $exception->getMessage()]);
        }

        return redirect()->route('sales.show', $sale)->with('success', 'Reversión comercial registrada. Consulta el estado fiscal de la venta.');
    }

    public function receipt(Sale $sale)
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        $this->authorizeSaleBranch(request(), $sale);

        $businessId = currentBusinessId();
        $business = \App\Models\Business::query()->select('id', 'name', 'country', 'phone', 'logo_url')->find($businessId);
        $timezone = tenantTimezone($business);
        $settings = TenantSetting::query()->where('business_id', $businessId)->first();

        $sale->load([
            'customer:id,name,doc_type,doc_number,address,municipality,department,phone,is_final_consumer',
            'createdBy:id,name',
            'cancelledBy:id,name',
            'items.product:id,code,barcode',
            'payments:id,sale_id,method,amount,reference,details',
            'branch:id,business_id,name,address,municipality,department,phone,logo_url',
            'electronicDocument.cancellationRequest',
        ]);

        $receiptFormat = $settings?->receipt_format === 'document' ? 'document' : 'ticket';
        $printDetails = $this->salePrintDetails($sale);
        $company = DocumentCompanyHeader::make($business, $sale->branch, $settings, [
            'show_logo' => $receiptFormat === 'document',
        ]);

        return view("sales.receipt-{$receiptFormat}", [
            'paperSize' => ($business?->country ?? 'GT') === 'AR' ? 'A4' : 'Letter',
            'company' => array_replace($company, BusinessLogo::printSources($company['logo_url'], $receiptFormat)),
            'customerDisplayName' => DocumentCustomerDisplay::nameOnly($sale->customer, $sale->customer_name, $sale->customer_doc_number),
            'business' => $business,
            'settings' => $settings,
            'sale' => $sale,
            'items' => $sale->items,
            'payments' => $sale->payments,
            'attendedBy' => $printDetails['attended_by'],
            'customerLocation' => $printDetails['customer_location'],
            'delivery' => $printDetails['delivery'],
            'createdAtLocal' => $sale->created_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
            'cancelledAtLocal' => $sale->cancelled_at?->copy()->timezone($timezone)->format('Y-m-d H:i'),
            'felCancellationLabel' => $sale->electronicDocument?->cancellationRequest?->commercialStatusLabel(),
        ]);
    }

    public function invoiceDocument(Sale $sale)
    {
        return $this->felDocument(request(), $sale);
    }

    public function lastCustomerProductPrice(Request $request, Customer $customer, Product $product)
    {
        $businessId = currentBusinessId();
        abort_unless((int) $customer->business_id === (int) $businessId, 403);
        abort_unless((int) $product->business_id === (int) $businessId, 403);

        $settings = TenantSetting::query()->where('business_id', $businessId)->first();

        if (! (bool) ($settings?->remember_last_customer_product_price ?? false) || $this->isFinalConsumerModel($customer)) {
            return response()->json(['price' => null]);
        }

        $line = PriceLists::lastCustomerProductPrice($businessId, $customer->id, $product->id);

        return response()->json([
            'price' => $line ? (float) $line->unit_price : null,
            'price_type_id' => $line?->price_type_id,
            'sale_date' => $line?->sale?->created_at?->toDateString(),
        ]);
    }

    public function felPrint(Request $request, Sale $sale)
    {
        return $this->felDocument($request, $sale);
    }

    public function felDocument(Request $request, Sale $sale)
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        $this->authorizeSaleBranch($request, $sale);
        $this->authorizeFelDocumentAccess($request, allowSignedUrl: true);

        return $this->renderFelDocument($request, $sale);
    }

    public function recoveredProvisionalInvoice(Request $request, FiscalDocumentIntent $intent, FiscalDocumentIntentService $service)
    {
        abort_unless($request->user()?->is_super_admin && $request->user()->is_active, 403);
        $this->authorizeFelDocumentAccess($request);
        abort_unless($intent->hasRecoveredProvisionalInvoice(), 404);
        abort_unless($intent->business?->is_active && module_enabled('fel_gt', (int) $intent->business_id), 403);

        $sale = $intent->finalizedSale;
        $document = $sale->electronicDocument;
        abort_unless($service->hasVerifiedRecovery($intent), 409);
        abort_unless((int) $intent->branch?->business_id === (int) $intent->business_id
            && $document && (int) $document->business_id === (int) $intent->business_id
            && (int) $document->sale_id === (int) $sale->id && $document->status === 'certified'
            && $document->provider === $intent->provider && $document->environment === $intent->environment
            && $document->internal_reference === $intent->internal_reference
            && $sale->fel_internal_reference === $intent->internal_reference
            && strcasecmp((string) $document->uuid, (string) $sale->fel_uuid) === 0, 404);

        return $this->renderFelDocument($request, $sale);
    }

    private function renderFelDocument(Request $request, Sale $sale)
    {
        $documentStarted = microtime(true);
        abort_unless($this->hasCertifiedFelDocument($sale), 404);

        $businessId = (int) $sale->business_id;
        $business = Business::query()
            ->with(['tenantSetting', 'tenantFelSetting'])
            ->findOrFail($businessId);
        $settings = $business->tenantSetting;
        $felSettings = $business->tenantFelSetting;
        $timezone = tenantTimezone($business);
        $posTraceId = $request->query('trace_id');

        if (PosFelTrace::isTraceId($posTraceId) && $request->hasValidSignature()) {
            app()->terminating(function () use ($businessId, $sale, $felSettings, $posTraceId, $documentStarted): void {
                PosFelTrace::record($businessId, $posTraceId, 'print_document_get_finished', [
                    'branch_id' => $sale->branch_id,
                    'sale_id' => $sale->id,
                    'environment' => $felSettings?->environment,
                    'duration_ms' => round((microtime(true) - $documentStarted) * 1000, 2),
                ]);
            });
        }

        $sale->load([
            'customer:id,name,doc_type,doc_number,address,municipality,department,phone',
            'createdBy:id,name',
            'items.product:id,code,barcode',
            'payments:id,sale_id,method,amount,reference,details',
            'electronicDocument.cancellationRequest',
            'branch:id,business_id,name,logo_url,fel_establishment_code,fel_establishment_name,fel_address,fel_postal_code,fel_municipality,fel_department,fel_country',
        ]);

        $receiptFormat = $settings?->receipt_format === 'document' ? 'document' : 'ticket';
        $uuid = $sale->fel_uuid ?: $sale->electronicDocument?->uuid;
        $identity = FelPrintIdentity::forPrinting($sale, (string) $uuid);
        $identityIssue = match ($identity['xml_status'] ?? null) {
            'conflict' => 'Hay datos fiscales contradictorios; se requiere reconciliación.',
            'invalid', 'unclassified' => 'La evidencia XML requiere revisión.',
            default => null,
        };
        if (($identity['issue_date_status'] ?? null) === 'invalid') {
            $identityIssue ??= 'La fecha de emisión fiscal requiere revisión.';
        }
        if ($identityIssue !== null) {
            return response()->view('sales.fel-print-unavailable', ['reason' => $identityIssue], 409);
        }
        $issuerNit = DigifactNit::cleanIssuerNitForPayload($identity['nit'] ?? null);
        [$primaryName, $secondaryName] = FelPrintIdentity::headings($identity, $sale->electronicDocument?->request_payload ?? []);
        $receiverNit = isset($identity['receiver']) ? DigifactNit::cleanReceiverNit((string) $identity['receiver']) : '';
        $subtotal = round((float) ($sale->subtotal_before_discount ?? $sale->total), 2);
        $total = round((float) ($sale->total), 2);
        $qrTotal = FelFiscalTotal::cents($identity['total'] ?? null) ?? FelFiscalTotal::cents($sale->total);
        $printDetails = $this->salePrintDetails($sale);
        $taxable = round($total / 1.12, 2);
        $iva = round($total - $taxable, 2);
        $verificationUrl = 'https://felpub.c.sat.gob.gt/verificador-web/publico/vistas/verificacionDte.jsf'
            .'?tipo=autorizacion|numero='.$uuid
            .'|emisor='.$issuerNit
            .'|receptor='.$receiverNit
            .'|monto='.$qrTotal;

        try {
            $qrDataUri = FelPrintIdentity::usable($identity) ? app(FelVerificationQr::class)->pngDataUri($verificationUrl) : null;
        } catch (\Throwable $exception) {
            Log::warning('FEL print QR generation failed', [
                'business_id' => $businessId,
                'sale_id' => $sale->id,
                'exception_type' => $exception::class,
            ]);

            return response()->view('sales.fel-print-unavailable', ['retryUrl' => $request->getRequestUri()], 503);
        }

        return view("sales.fel-{$receiptFormat}", [
            'paperSize' => 'Letter',
            'company' => [
                ...BusinessLogo::printSources(BusinessLogo::forPrint($business, $sale->branch), $receiptFormat),
                'name' => $this->felPrintHeading($primaryName),
                'establishment_name' => $this->felPrintHeading($secondaryName),
                'tax_id' => $issuerNit ?: 'No disponible',
                'establishment_code' => $identity['code'] ?? null,
                'address' => $identity['address'] ?? null,
                'municipality' => $identity['municipality'] ?? null,
                'department' => $identity['department'] ?? null,
                'postal_code' => $identity['postal_code'] ?? null,
                'country' => $identity['country'] ?? null,
                'phone' => null,
            ],
            'business' => $business,
            'settings' => $settings,
            'sale' => $sale,
            'items' => $sale->items,
            'payments' => $sale->payments,
            'attendedBy' => $printDetails['attended_by'],
            'delivery' => $printDetails['delivery'],
            'customer' => [
                'name' => $sale->customer_name ?: $sale->customer?->name ?: 'Consumidor Final',
                'tax_id' => $receiverNit ?: 'No disponible',
                'address' => $printDetails['customer_location']['display'],
                'municipality' => $printDetails['customer_location']['municipality'],
                'department' => $printDetails['customer_location']['department'],
            ],
            'fel' => [
                'uuid' => $uuid,
                'series' => $sale->fel_series ?: $sale->electronicDocument?->series,
                'number' => $sale->fel_number ?: $sale->electronicDocument?->number,
                'certified_at' => ($sale->fel_certified_at ?: $sale->electronicDocument?->certification_date
                    ?: (($identity['xml_status'] ?? null) === 'matched' ? FelPrintIdentity::parseIssueDate($identity['certification_date'] ?? null) : null))
                    ?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
                'status' => $sale->electronicDocument?->status,
                'cancellation_label' => $sale->electronicDocument?->cancellationRequest?->commercialStatusLabel(),
                'cancelled_at' => $sale->electronicDocument?->cancelled_at
                    ?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
                'cancellation_reason' => $sale->cancellation_reason,
                'certifier_tax_id' => $identity['certifier_nit'] ?? 'No disponible',
                'certifier_name' => $identity['certifier_name'] ?? 'No disponible',
                'qr_url' => $qrDataUri,
                'qr_unavailable_reason' => blank($identity['nit'] ?? null)
                    ? 'QR no disponible. Falta el NIT histórico del emisor.'
                    : 'QR no disponible. El identificador histórico del emisor o receptor requiere revisión.',
            ],
            'subtotal' => $subtotal,
            'discount' => round((float) ($sale->discount_amount ?? 0), 2),
            'iva' => $iva,
            'total' => $total,
            'visibleFelPhrases' => $identity['phrases'] ?? [],
            'historicalIdentityIncomplete' => (! FelPrintIdentity::usable($identity)) || collect(['nit', 'issuer_name', 'trade_name', 'code', 'address', 'municipality', 'department', 'postal_code', 'country', 'certifier_nit', 'certifier_name', 'phrases'])
                ->contains(fn ($key) => blank($identity[$key] ?? null)),
            'createdAtLocal' => $sale->created_at?->copy()->timezone($timezone)->format('Y-m-d H:i:s'),
        ]);
    }

    private function felPrintHeading(?string $heading): ?string
    {
        if ($heading === null) {
            return null;
        }

        // Accept one extra encoding layer for ampersands without recursively decoding other entities.
        $heading = preg_replace('/&(?:(?:amp|#0*38|#x0*26);)?(?:amp|#0*38|#x0*26);/i', '&amp;', $heading) ?? $heading;

        return html_entity_decode($heading, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function felDownload(Request $request, Sale $sale, string $format)
    {
        $this->ensureSaleBelongsToCurrentBusiness($sale);
        $this->authorizeSaleBranch($request, $sale);
        $this->authorizeFelDocumentAccess($request);

        abort_unless($this->hasCertifiedFelDocument($sale), 404);

        $sale->load('electronicDocument');
        $format = strtoupper($format);

        abort_unless(in_array($format, ['XML', 'PDF'], true), 404);

        try {
            $traceId = $request->query('trace_id');
            $document = app(DigifactInvoiceService::class)->getDocumentContent(
                $sale,
                $format,
                false,
                PosFelTrace::isTraceId($traceId) ? $traceId : null,
            );

            return response($document['content'], 200, [
                'Content-Type' => $document['content_type'],
                'Content-Disposition' => 'attachment; filename="fel-'.$this->safeFilename($sale->fel_uuid).'.'.$document['extension'].'"',
            ]);
        } catch (FelException) {
            return response('No se pudo obtener el documento imprimible desde Digifact.', 404);
        }
    }

    private function hasCertifiedFelDocument(Sale $sale): bool
    {
        if (in_array($sale->electronicDocument?->status, ['certified', 'cancelled'], true)) {
            return filled($sale->fel_uuid ?: $sale->electronicDocument->uuid);
        }

        // Legacy POS invoices created before electronic_documents was consistently persisted remain printable.
        return $sale->document_type === 'invoice'
            && in_array($sale->certification_status, ['certified', 'cancelled'], true)
            && filled($sale->fel_uuid);
    }

    /** @return array{attended_by: string, customer_location: array{address: string, municipality: string, department: string, display: string}, delivery: array{address_reference: string, phone: string}} */
    private function salePrintDetails(Sale $sale): array
    {
        $routePreSale = PreSale::query()
            ->where('business_id', $sale->business_id)
            ->where('converted_sale_id', $sale->id)
            ->with('seller:id,name')
            ->first();

        $attendedBy = $routePreSale
            ? ($routePreSale->seller?->name ?: 'No registrado')
            : ($sale->createdBy?->name ?: 'No registrado');

        $customerLocation = [
            'address' => trim((string) $sale->customer_address) ?: trim((string) $sale->customer?->address),
            'municipality' => trim((string) $sale->customer_municipality) ?: trim((string) $sale->customer?->municipality),
            'department' => trim((string) $sale->customer_department) ?: trim((string) $sale->customer?->department),
        ];
        $customerLocation['display'] = CustomerPrintLocation::format($customerLocation);

        return [
            'attended_by' => $attendedBy,
            'customer_location' => $customerLocation,
            'delivery' => [
                'address_reference' => trim((string) $sale->customer_address_reference),
                'phone' => trim((string) $sale->customer_phone),
            ],
        ];
    }

    private function reservationCommercialRules(): array
    {
        return [
            'reservation_invoice_version' => ['sometimes', 'required', 'integer', 'in:2'],
            'reservation_preview_fingerprint' => ['sometimes', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'reservation_general_discount' => ['sometimes', 'required', 'array:type,value,reason', 'required_array_keys:type,value,reason'],
            'reservation_general_discount.type' => ['in:fixed,percent'],
            'reservation_general_discount.value' => ['numeric', 'decimal:0,2', 'min:0'],
            'reservation_general_discount.reason' => ['required_with:reservation_general_discount', 'string', 'max:1000'],
            'items.*.reservation_commercial' => ['sometimes', 'required', 'array:unit_price,line_discount'],
            'items.*.reservation_commercial.unit_price' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'gt:0'],
            'items.*.reservation_commercial.line_discount' => ['sometimes', 'required', 'array:type,value,reason', 'required_array_keys:type,value,reason'],
            'items.*.reservation_commercial.line_discount.type' => ['in:fixed,percent'],
            'items.*.reservation_commercial.line_discount.value' => ['numeric', 'decimal:0,2', 'min:0'],
            'items.*.reservation_commercial.line_discount.reason' => ['required_with:items.*.reservation_commercial.line_discount', 'string', 'max:1000'],
        ];
    }

    private function validateReservationCommercialRequest(array $data): bool
    {
        $v2 = isset($data['reservation_invoice_version']);
        if (! $v2 && isset($data['reservation_general_discount'])) {
            throw ValidationException::withMessages(['reservation_general_discount' => 'El descuento general heredado solo se puede modificar con el plan de facturación v2.']);
        }
        $items = collect($data['items']);
        if ($items->contains(fn ($item) => isset($item['reservation_commercial']) && (! $v2 || ! filled($item['credit_line_id'] ?? null)))) {
            throw ValidationException::withMessages(['items' => 'Los cambios comerciales de reserva requieren una línea de reserva y un plan v2.']);
        }
        if ($v2 && (filled($data['quotation_id'] ?? null) || ! $items->contains(fn ($item) => filled($item['credit_line_id'] ?? null)))) {
            throw ValidationException::withMessages(['items' => 'El plan de facturación v2 se aplica a reservas y no se combina con cotizaciones.']);
        }

        return $v2;
    }

    private function authorizeReservationCommercialRequest(Request $request, array $data): void
    {
        abort_unless(CreditReservationCommercialInvoice::enabled(), 403, 'La edición comercial de reservas todavía no está habilitada.');
        abort_unless(Permissions::userHas($request->user(), Permissions::POS_SELL)
            && Permissions::userHas($request->user(), Permissions::CREDITS_INVOICE), 403);
        $hasDiscount = isset($data['discount']) || isset($data['reservation_general_discount']) || collect($data['items'])->contains(fn ($item) =>
            isset($item['reservation_commercial']['line_discount']) || (float) ($item['line_discount_amount'] ?? 0) > 0);
        abort_if($hasDiscount && (! module_enabled('discounts') || ! Permissions::canApplyDiscounts($request->user())), 403,
            'No tienes permiso para modificar descuentos.');
    }

    public function reservationCommercialPreview(Request $request): JsonResponse
    {
        abort_unless(module_enabled('pos') && Credits::reservationsEnabled(currentBusinessId()), 403);
        $data = $request->validate([
            'reservation_invoice_version' => ['required', 'integer', 'in:2'],
            'customer_id' => ['required', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.credit_line_id' => ['nullable', 'integer'],
            'items.*.price_type_id' => ['nullable', 'integer'],
            'items.*.unit_price' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0'],
            'items.*.price_source' => ['nullable', 'in:price_list,last_customer_price,manual,credit_reservation'],
            'items.*.manual_price' => ['nullable', 'boolean'],
            'items.*.line_discount_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'items.*.line_discount_reason' => ['nullable', 'string', 'max:1000'],
            // Match checkout order, including ordinary products interleaved with reservations.
            ...$this->reservationCommercialRules(),
            'discount' => ['nullable', 'array:type,value,reason', 'required_array_keys:type,value,reason'],
            'discount.type' => ['in:fixed,percent'],
            'discount.value' => ['numeric', 'decimal:0,2', 'min:0'],
            'discount.reason' => ['required_with:discount', 'string', 'max:1000'],
        ]);
        $this->validateReservationCommercialRequest($data);
        $this->authorizeReservationCommercialRequest($request, $data);
        $businessId = currentBusinessId();
        $branch = BranchInventory::activeBranch($businessId);
        if (isset($data['branch_id']) && (int) $data['branch_id'] !== (int) $branch->id) {
            throw ValidationException::withMessages(['branch_id' => 'La sucursal de la vista previa no coincide con la sucursal activa.']);
        }
        $customer = Customer::query()->where('business_id', $businessId)->findOrFail($data['customer_id']);

        return DB::transaction(function () use ($request, $data, $businessId, $branch, $customer) {
            Credits::lockInventoryConfiguration($businessId, creditMutation: true);
            $reserved = collect($data['items'])->filter(fn ($item) => filled($item['credit_line_id'] ?? null));
            $plan = app(CreditReservationInvoicePlanService::class)->prepare($businessId, $branch->id, $reserved->all(), lockForUpdate: true);
            app(CreditReservationFiscalHoldService::class)->assertAvailable($businessId, $branch->id, $plan['lines']);
            $planByLine = collect($plan['lines'])->keyBy('credit_line_id');
            $lines = [];
            foreach ($data['items'] as $item) {
                $product = Product::query()->where('business_id', $businessId)->where('is_active', true)->findOrFail($item['product_id']);
                BranchInventory::ensureProductInBranch($product, $branch->id);
                $quantity = ProductQuantityPolicy::positive($product, $item['quantity']);
                $creditLine = null;
                $planLine = $planByLine->get($item['credit_line_id'] ?? 0);
                if (isset($item['credit_line_id']) && ! $planLine) {
                    throw ValidationException::withMessages(['items' => 'No se encontró el detalle de reserva para este producto.']);
                }
                if ($planLine) {
                    $creditLine = CreditReceiptLine::query()->with('receipt:id,customer_id')->findOrFail($planLine['credit_line_id']);
                    if ((int) $creditLine->receipt?->customer_id !== (int) $customer->id || (int) $planLine['product_id'] !== (int) $product->id) {
                        throw ValidationException::withMessages(['items' => 'La reserva no corresponde al cliente o producto seleccionado.']);
                    }
                }
                $lines[] = $this->reservationCommercialLine($request, $item, $product, $customer, $branch->id, $quantity, $creditLine, $planLine, isset($data['reservation_general_discount']));
            }

            $settlement = $this->settleReservationCommercialCart($lines, $data['discount'] ?? null, $data['reservation_general_discount'] ?? null);

            return response()->json(['data' => $settlement + [
                'fingerprint' => $this->reservationPreviewFingerprint($businessId, $branch->id, $customer->id, $lines, $settlement),
            ]]);
        });
    }

    private function reservationCommercialLine(Request $request, array $item, Product $product, ?Customer $customer, int $branchId, string $quantity, ?CreditReceiptLine $creditLine, ?array $plan, bool $replaceGeneral): array
    {
        $changes = $this->normalizeReservationCommercialChanges($item['reservation_commercial'] ?? []);
        if (($plan['commercial_mode'] ?? null) === 'snapshot') {
            if (($item['manual_price'] ?? false) || ($item['price_source'] ?? null) === 'manual' || (float) ($item['line_discount_amount'] ?? 0) > 0) {
                throw ValidationException::withMessages(['items' => 'Usa únicamente los campos de edición del plan v2 para modificar una reserva.']);
            }
            $manual = isset($changes['unit_price']);
            $price = $manual ? $this->resolveLinePrice($request, $product, ['price_source' => 'manual', 'unit_price' => $changes['unit_price']], $customer, $branchId) : [
                'unit_price' => (float) $plan['unit_price'], 'original_price' => (float) $plan['unit_price'],
                'price_type_id' => null, 'price_source' => 'credit_reservation', 'manual_price' => false,
            ];
            if ($manual) {
                $changes['unit_price'] = number_format($price['unit_price'], 2, '.', '');
            }
            $plan = array_diff_key($plan, array_flip(CreditReservationCommercialInvoice::ORIGINAL_FIELDS))
                + app(CreditReservationCommercialInvoice::class)->reservationTerms($plan, $changes, $replaceGeneral);
            $terms = $plan['definitive'];
            $reason = $changes['line_discount']['reason'] ?? $creditLine?->line_discount_reason;
        } else {
            if ($changes !== []) {
                throw ValidationException::withMessages(['items' => 'Solo se pueden editar reservas con un snapshot comercial íntegro.']);
            }
            $price = $this->resolveLinePrice($request, $product, $item, $customer, $branchId, $creditLine);
            $gross = $this->quantityLineAmount($price['unit_price'], $quantity);
            $discount = $this->resolveLineDiscount($item, $gross);
            $reason = $discount['reason'];
            $terms = [
                'unit_price' => number_format($price['unit_price'], 2, '.', ''), 'gross' => number_format($gross, 2, '.', ''),
                'line_discount' => number_format($discount['amount'], 2, '.', ''), 'original_general_discount' => '0.00',
                'net' => number_format($gross - $discount['amount'], 2, '.', ''),
            ];
        }
        if ($price['manual_price'] && bccomp($terms['line_discount'], '0', 2) > 0) {
            ManualPricePolicy::validateUnitPrice(
                TenantSetting::query()->where('business_id', $product->business_id)->first(), $product,
                round((float) bcdiv(bcsub($terms['gross'], $terms['line_discount'], 2), $quantity, 6), 2),
                $price['original_price'],
            );
        }

        return [
            'key' => implode('|', [(int) $product->id, $plan['credit_line_id'] ?? 0, $quantity, $terms['unit_price'], $terms['line_discount'], $reason]),
            'terms' => $terms, 'price' => $price, 'reason' => $reason, 'plan' => $plan,
            'reservation_balance' => $creditLine?->only(['qty_pending', 'pending_total']),
            ...(($plan['definitive']['unit_price_overridden'] ?? false) ? ['manual_price_product' => $product] : []),
        ];
    }

    private function settleReservationCommercialCart(array $lines, ?array $discount, ?array $replacement): array
    {
        if ($discount !== null) {
            $discount['value'] = bcadd((string) $discount['value'], '0', 2);
        }
        if ($replacement !== null) {
            $replacement['value'] = bcadd((string) $replacement['value'], '0', 2);
        }
        $result = app(CreditReservationCommercialInvoice::class)->settle($lines, $discount, $replacement);
        $manualPriceSettings = null;

        return [
            'version' => CreditReservationCommercialInvoice::VERSION,
            'lines' => array_map(function ($line, $terms) use (&$manualPriceSettings) {
                $plan = $line['plan'];
                if (isset($plan['original'])) {
                    if (isset($line['manual_price_product'])) {
                        $product = $line['manual_price_product'];
                        $manualPriceSettings ??= TenantSetting::query()->where('business_id', $product->business_id)->first();
                        $effectiveUnitPrice = round((float) bcdiv($terms['net'], $plan['quantity'], 6), 2);
                        ManualPricePolicy::validateUnitPrice(
                            $manualPriceSettings, $product, $effectiveUnitPrice, $line['price']['original_price'],
                        );
                    }
                    $plan['definitive'] = $terms;
                }
                return ['plan' => $plan, 'definitive' => $terms];
            }, $lines, $result['lines']),
            'totals' => $result['totals'],
            'discount' => [
                'type' => $discount['type'] ?? null, 'value' => $discount['value'] ?? 0,
                'reason' => $discount['reason'] ?? null, 'amount' => (float) $result['totals']['additional_general_discount'],
            ],
        ];
    }

    private function normalizeReservationCommercialChanges(array $changes): array
    {
        if (isset($changes['unit_price'])) {
            $changes['unit_price'] = bcadd((string) $changes['unit_price'], '0', 2);
        }
        if (isset($changes['line_discount'])) {
            $changes['line_discount']['value'] = bcadd((string) $changes['line_discount']['value'], '0', 2);
        }

        return $changes;
    }

    private function reservationPreviewFingerprint(int $businessId, int $branchId, int $customerId, array $lines, array $settlement): string
    {
        return hash_hmac('sha256', json_encode([
            $businessId, $branchId, $customerId,
            array_map(fn (array $line) => [$line['key'], $line['price'], $line['reservation_balance']], $lines),
            $settlement,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function salePayloadBeforeLineDiscounts(array $data, int $branchId, int $businessId, int $userId): ?array
    {
        if (isset($data['reservation_invoice_version']) || isset($data['reservation_general_discount'])) {
            return null;
        }
        foreach ($data['items'] as $item) {
            // Before c7a2587 the request accepted integral quantities and had
            // neither of these keys. Never truncate a decimal or remove a discount.
            if (! is_int(ProductQuantityPolicy::canonicalForIdempotency($item['quantity']))
                || (float) ($item['line_discount_amount'] ?? 0) !== 0.0
                || isset($item['line_discount_reason']) || isset($item['reservation_commercial'])) {
                return null;
            }
        }

        return $this->saleIdempotencyPayload($data, $branchId, $businessId, $userId, legacy: true);
    }

    private function saleIdempotencyPayload(array $data, int $branchId, int $businessId, int $userId, bool $legacy = false): array
    {
        return [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'operation_type' => 'pos_sale',
            ...(isset($data['reservation_invoice_version']) ? ['reservation_invoice_version' => (int) $data['reservation_invoice_version']] : []),
            ...(isset($data['reservation_invoice_version'], $data['reservation_preview_fingerprint'])
                ? ['reservation_preview_fingerprint' => $data['reservation_preview_fingerprint']] : []),
            'document_type' => $data['document_type'] ?? null,
            'payment_condition' => $data['payment_condition'] ?? 'paid',
            'due_date' => $data['due_date'] ?? null,
            'note' => $data['note'] ?? null,
            'customer' => $data['customer'] ?? null,
            'payments' => $data['payments'] ?? [],
            'items' => collect($data['items'] ?? [])
                ->map(fn (array $item) => [
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    // Keeps historical integer payload types for existing hashes,
                    // while canonical decimal quantities remain distinguishable.
                    'quantity' => $legacy ? (int) $item['quantity'] : ProductQuantityPolicy::canonicalForIdempotency($item['quantity'] ?? 0),
                    'price_type_id' => $item['price_type_id'] ?? null,
                    'unit_price' => isset($item['unit_price']) ? round((float) $item['unit_price'], 4) : null,
                    'price_source' => $item['price_source'] ?? null,
                    'manual_price' => (bool) ($item['manual_price'] ?? false),
                    'quotation_item_id' => $item['quotation_item_id'] ?? null,
                    'credit_line_id' => $item['credit_line_id'] ?? null,
                    ...($legacy ? [] : [
                        'line_discount_amount' => isset($item['line_discount_amount']) ? round((float) $item['line_discount_amount'], 2) : null,
                        'line_discount_reason' => $item['line_discount_reason'] ?? null,
                    ]),
                    ...(isset($item['reservation_commercial']) ? [
                        'reservation_commercial' => $this->normalizeReservationCommercialChanges($item['reservation_commercial']),
                    ] : []),
                ])
                ->sortBy(fn (array $item) => implode('|', [
                    $item['product_id'],
                    $item['quotation_item_id'] ?? '',
                    $item['credit_line_id'] ?? '',
                    $item['price_type_id'] ?? '',
                    $item['unit_price'] ?? '',
                    $item['quantity'],
                    ...($legacy ? [] : [$item['line_discount_amount'] ?? '', $item['line_discount_reason'] ?? '']),
                ]))
                ->values()
                ->all(),
            'discount' => $data['discount'] ?? null,
            ...(isset($data['reservation_general_discount']) ? ['reservation_general_discount' => [
                'value' => bcadd((string) $data['reservation_general_discount']['value'], '0', 2),
            ] + $data['reservation_general_discount']] : []),
            'quotation_id' => $data['quotation_id'] ?? null,
            'quotation_expired_confirmed' => (bool) ($data['quotation_expired_confirmed'] ?? false),
        ];
    }

    /**
     * Applies monetary rounding only after multiplying the exact quantity.
     */
    private function quantityLineAmount(float|string $unitAmount, string $quantity): float
    {
        $amount = bcmul((string) $unitAmount, $quantity, 8);

        return (float) bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }

    private function creditLineInvoiceAmount(float|string $lineTotal, string $creditQuantity, string $saleQuantity): string
    {
        if (bccomp($saleQuantity, '0', ProductQuantityPolicy::SCALE) <= 0) {
            throw new \LogicException('La línea de venta vinculada a una reserva no tiene una cantidad válida.');
        }

        $amount = bcdiv(
            bcmul((string) $lineTotal, $creditQuantity, 8),
            $saleQuantity,
            8,
        );

        return bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }

    /**
     * Produces the only two payload representations that can legitimately
     * describe the same submitted sale: the browser request and, for a
     * previously verified Guatemala identity, the server-normalized form that
     * older sales stored after fiscal preparation. This lets completed replays
     * bypass mutable fiscal preparation without accepting a changed payload.
     *
     * @return array<int, array<string, mixed>>
     */
    private function saleIdempotencyPayloadCandidates(Business $business, array $data, int $branchId, int $userId): array
    {
        $payloads = [
            $this->saleIdempotencyPayload($data, $branchId, $business->id, $userId),
        ];

        if ($business->country !== 'GT' || ($data['document_type'] ?? null) !== 'invoice') {
            return $payloads;
        }

        $customerData = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $docType = CustomerIdentity::normalizeGuatemalaDocType($customerData['doc_type'] ?? null);
        $docNumber = CustomerIdentity::normalizeDocument($docType ?? '', $customerData['doc_number'] ?? null) ?? '';

        if (! in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true) || $docNumber === '') {
            return $payloads;
        }

        $customer = filled($customerData['id'] ?? null)
            ? Customer::query()->where('business_id', $business->id)->find($customerData['id'])
            : Customer::query()
                ->where('business_id', $business->id)
                ->where('normalized_tax_id', $docNumber)
                ->first();

        if (! $customer || ! $this->customerHasCurrentVerifiedFiscalIdentity($customer)) {
            return $payloads;
        }

        $submittedCustomerId = (int) ($customerData['id'] ?? 0);

        if ($submittedCustomerId > 0 && $submittedCustomerId !== (int) $customer->id) {
            return $payloads;
        }

        $verifiedType = CustomerIdentity::normalizeGuatemalaDocType($customer->doc_type);
        $verifiedNumber = CustomerIdentity::normalizeDocument($verifiedType ?? '', $customer->doc_number) ?? '';

        if ($verifiedType !== $docType || $verifiedNumber !== $docNumber) {
            return $payloads;
        }

        $normalizedData = $data;
        $normalizedData['customer'] = [
            ...$customerData,
            'id' => $customer->id,
            'consumidor_final' => false,
            'doc_type' => $verifiedType,
            'doc_number' => $verifiedNumber,
            'name' => $customer->name,
            'name_locked' => true,
            'tax_lookup_verified_at' => $customer->tax_lookup_verified_at?->toIso8601String(),
        ];
        $payloads[] = $this->saleIdempotencyPayload($normalizedData, $branchId, $business->id, $userId);

        return $payloads;
    }

    /** The POS only receives a server-authenticated, immutable quotation snapshot. */
    private function quotationSource(Request $request, Business $business, Branch $activeBranch): ?array
    {
        $quotationId = $request->integer('quotation_id');
        if (! $quotationId) {
            return null;
        }

        $quotation = $this->assertQuotationCanBeUsed(
            $request,
            $business,
            $activeBranch,
            $quotationId,
            $request->boolean('confirm_expired'),
        )->load('items');

        OperationsLog::event('pos.quotation.loaded', $business->id, [
            'branch_id' => $activeBranch->id,
            'user_id' => $request->user()?->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'operation_type' => 'quotation_conversion',
        ]);

        return [
            'id' => $quotation->id,
            'number' => $quotation->visible_number,
            'branch_id' => $quotation->branch_id,
            'expired' => $quotation->isExpired(tenantTimezone($business)),
            'expired_confirmed' => $request->boolean('confirm_expired'),
            'note' => $quotation->note,
            'customer' => $this->quotationCustomerPayload($quotation),
            'items' => $quotation->items->map(fn ($item) => [
                'quotation_item_id' => $item->id,
                'product_id' => $item->product_id,
                'quantity' => (string) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'original_price' => (float) ($item->original_price ?? $item->unit_price),
                'price_type_id' => $item->price_type_id,
                'line_discount_amount' => (float) ($item->line_discount_amount ?? 0),
                'line_discount_reason' => $item->line_discount_reason,
            ])->values(),
            'discount' => $quotation->discount_amount > 0 ? [
                'type' => $quotation->discount_type,
                'value' => (float) $quotation->discount_value,
                'reason' => $quotation->discount_reason,
            ] : null,
        ];
    }

    /** The edit source is separate from quotation conversion and remains mutable only through quotations.update. */
    private function quotationEditSource(Request $request, Business $business, Branch $activeBranch): ?array
    {
        $quotationId = $request->integer('edit_quotation_id');
        if (! $quotationId) {
            return null;
        }

        abort_unless(Permissions::userHas($request->user(), Permissions::QUOTATIONS_CREATE), 403);
        $quotation = Quotation::query()
            ->where('business_id', $business->id)
            ->with('items')
            ->findOrFail($quotationId);
        app(BranchAccessService::class)->assertCanAccessBranch($request->user(), (int) $quotation->branch_id, $business->id);

        if ((int) $quotation->branch_id !== (int) $activeBranch->id) {
            throw ValidationException::withMessages(['edit_quotation_id' => 'Cambia a la sucursal de la cotización antes de editarla.']);
        }
        if ($quotation->status !== Quotation::OPEN) {
            throw ValidationException::withMessages(['edit_quotation_id' => 'Sólo se puede editar una cotización abierta.']);
        }

        OperationsLog::event('pos.quotation.loaded', $business->id, [
            'branch_id' => $activeBranch->id,
            'user_id' => $request->user()?->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'operation_type' => 'quotation_edit',
        ]);

        return [
            'id' => $quotation->id,
            'number' => $quotation->visible_number,
            'branch_id' => $quotation->branch_id,
            'valid_until' => $quotation->valid_until?->toDateString(),
            'note' => $quotation->note,
            'customer' => $this->quotationCustomerPayload($quotation),
            'items' => $quotation->items->map(fn ($item) => [
                'quotation_item_id' => $item->id,
                'product_id' => $item->product_id,
                'quantity' => (string) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'original_price' => (float) ($item->original_price ?? $item->unit_price),
                'price_type_id' => $item->price_type_id,
                'line_discount_amount' => (float) ($item->line_discount_amount ?? 0),
                'line_discount_reason' => $item->line_discount_reason,
                'price_source' => $item->price_source,
                'manual_price' => (bool) $item->manual_price,
            ])->values(),
            'discount' => $quotation->discount_amount > 0 ? [
                'type' => $quotation->discount_type,
                'value' => (float) $quotation->discount_value,
                'reason' => $quotation->discount_reason,
            ] : null,
        ];
    }

    /**
     * A quotation snapshot is commercial evidence, not fiscal-validation evidence.
     * Only the current customer record may restore the locked fiscal identity in POS.
     */
    private function quotationCustomerPayload(Quotation $quotation): array
    {
        $payload = [
            'id' => $quotation->customer_id,
            'name' => $quotation->customer_name,
            'commercial_name' => $quotation->customer_commercial_name,
            'doc_type' => $quotation->customer_doc_type,
            'doc_number' => $quotation->customer_doc_number,
            'address' => $quotation->customer_address,
            'address_reference' => $quotation->customer_address_reference,
            'postal_code' => $quotation->customer_postal_code,
            'department' => $quotation->customer_department,
            'municipality' => $quotation->customer_municipality,
            'country' => $quotation->customer_country,
            'phone' => $quotation->customer_phone,
            'name_locked' => false,
            'tax_lookup_verified_at' => null,
            'tax_lookup_verified_doc_number' => null,
        ];

        if (! $quotation->customer_id) {
            return $payload;
        }

        $customer = Customer::query()
            ->where('business_id', $quotation->business_id)
            ->find($quotation->customer_id);

        if (! $customer || ! $this->quotationMatchesCurrentFiscalIdentity($quotation, $customer)) {
            return $payload;
        }

        $payload['name_locked'] = true;
        $payload['tax_lookup_verified_at'] = $customer->tax_lookup_verified_at?->toIso8601String();
        $payload['tax_lookup_verified_doc_number'] = $this->normalizeDocument($customer->doc_number);

        return $payload;
    }

    private function quotationMatchesCurrentFiscalIdentity(Quotation $quotation, Customer $customer): bool
    {
        $quotationType = CustomerIdentity::normalizeGuatemalaDocType($quotation->customer_doc_type);
        $customerType = CustomerIdentity::normalizeGuatemalaDocType($customer->doc_type);

        if (! in_array($quotationType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)
            || $quotationType !== $customerType
            || ! $this->customerHasCurrentVerifiedFiscalIdentity($customer)
            || $this->normalizeDocument($quotation->customer_doc_number) !== $this->normalizeDocument($customer->doc_number)
            || trim((string) $quotation->customer_name) !== trim((string) $customer->name)) {
            return false;
        }

        return true;
    }

    private function customerHasCurrentVerifiedFiscalIdentity(Customer $customer): bool
    {
        $docType = CustomerIdentity::normalizeGuatemalaDocType($customer->doc_type);

        return in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)
            && $this->normalizeDocument($customer->doc_number) !== ''
            && (bool) $customer->name_locked
            && $customer->tax_lookup_verified_at !== null;
    }

    private function saleValidationReasonCode(ValidationException $exception): string
    {
        $fields = array_keys($exception->errors());

        return match (true) {
            in_array('document_type', $fields, true) => 'document_validation',
            in_array('customer.doc_number', $fields, true) => 'customer_identity_validation',
            in_array('payments', $fields, true) => 'payment_validation',
            in_array('items', $fields, true) => 'line_validation',
            in_array('quotation_id', $fields, true) => 'quotation_validation',
            default => 'validation_failed',
        };
    }

    private function assertQuotationCanBeUsed(Request $request, Business $business, Branch $activeBranch, int $quotationId, bool $expiredConfirmed): Quotation
    {
        abort_unless(Permissions::userHas($request->user(), Permissions::QUOTATIONS_CONVERT), 403);
        $quotation = Quotation::query()
            ->where('business_id', $business->id)
            ->findOrFail($quotationId);
        app(BranchAccessService::class)->assertCanAccessBranch($request->user(), (int) $quotation->branch_id, $business->id);

        if ((int) $quotation->branch_id !== (int) $activeBranch->id) {
            throw ValidationException::withMessages(['quotation_id' => 'La cotización pertenece a otra sucursal. Cambia a su sucursal antes de convertirla.']);
        }
        if ($quotation->status !== Quotation::OPEN) {
            throw ValidationException::withMessages(['quotation_id' => 'Esta cotización ya no puede convertirse en una venta.']);
        }
        if ($quotation->isExpired(tenantTimezone($business)) && ! $expiredConfirmed) {
            throw ValidationException::withMessages(['quotation_id' => 'Esta cotización ha vencido. Confirma explícitamente para continuar.']);
        }

        return $quotation;
    }

    private function lockedQuotationForCheckout(Request $request, Business $business, Branch $activeBranch, int $quotationId, bool $expiredConfirmed): Quotation
    {
        $this->assertQuotationCanBeUsed($request, $business, $activeBranch, $quotationId, $expiredConfirmed);
        $quotation = Quotation::query()
            ->where('business_id', $business->id)
            ->with('items')
            ->lockForUpdate()
            ->findOrFail($quotationId);

        if ($quotation->status !== Quotation::OPEN) {
            throw ValidationException::withMessages(['quotation_id' => 'Esta cotización ya no puede convertirse en una venta.']);
        }
        if ((int) $quotation->branch_id !== (int) $activeBranch->id) {
            throw ValidationException::withMessages(['quotation_id' => 'La cotización pertenece a otra sucursal.']);
        }
        if ($quotation->isExpired(tenantTimezone($business)) && ! $expiredConfirmed) {
            throw ValidationException::withMessages(['quotation_id' => 'Esta cotización ha vencido. Confirma explícitamente para continuar.']);
        }

        return $quotation;
    }

    /** A trusted quoted unit price can only be reconstructed from the locked DB snapshot. */
    private function trustedQuotationLine(Quotation $quotation, array $item, array &$usedQuotationItemIds): ?\App\Models\QuotationItem
    {
        $quotationItemId = (int) ($item['quotation_item_id'] ?? 0);
        if ($quotationItemId < 1 || in_array($quotationItemId, $usedQuotationItemIds, true)) {
            return null;
        }

        $productId = (int) ($item['product_id'] ?? 0);
        $quantity = ProductQuantityPolicy::canonical($item['quantity'] ?? 0);
        $submittedUnitPrice = round((float) ($item['unit_price'] ?? 0), 2);

        $line = $quotation->items->firstWhere('id', $quotationItemId);
        if (! $line
            || (int) $line->product_id !== $productId
            || ProductQuantityPolicy::compare($line->quantity, $quantity) !== 0
            || round((float) $line->unit_price, 2) !== $submittedUnitPrice) {
            return null;
        }

        $usedQuotationItemIds[] = $quotationItemId;

        return $line;
    }

    private function quotationCartIsExact(Quotation $quotation, array $submittedItems): bool
    {
        if (count($submittedItems) !== $quotation->items->count()) {
            return false;
        }

        $snapshot = $quotation->items
            ->map(fn ($item) => implode('|', [(int) $item->id, (int) $item->product_id, ProductQuantityPolicy::canonical($item->quantity), number_format((float) $item->unit_price, 2, '.', ''), number_format((float) ($item->line_discount_amount ?? 0), 2, '.', ''), trim((string) ($item->line_discount_reason ?? ''))]))
            ->sort()->values()->all();
        $submitted = collect($submittedItems)
            ->map(fn (array $item) => implode('|', [(int) ($item['quotation_item_id'] ?? 0), (int) ($item['product_id'] ?? 0), ProductQuantityPolicy::canonical($item['quantity'] ?? 0), number_format((float) ($item['unit_price'] ?? 0), 2, '.', ''), number_format((float) ($item['line_discount_amount'] ?? 0), 2, '.', ''), trim((string) ($item['line_discount_reason'] ?? ''))]))
            ->sort()->values()->all();

        return $snapshot === $submitted;
    }

    private function quotedLinePrice(\App\Models\QuotationItem $line): array
    {
        return [
            'unit_price' => round((float) $line->unit_price, 2),
            'original_price' => round((float) ($line->original_price ?? $line->unit_price), 2),
            'price_type_id' => $line->price_type_id,
            'price_source' => 'quotation',
            'manual_price' => false,
        ];
    }

    /** A quotation discount is trusted only when the original cart and terms are reproduced exactly. */
    private function trustedQuotationDiscount(?Quotation $quotation, array $data, float $subtotal): ?array
    {
        if (! $quotation) {
            return null;
        }

        $submitted = $data['discount'] ?? null;
        $quotationDiscounted = round((float) $quotation->discount_amount, 2) > 0;
        if (! $quotationDiscounted && ! $submitted) {
            return ['type' => null, 'value' => 0.0, 'amount' => 0.0, 'reason' => null];
        }
        if (! $quotationDiscounted || ! is_array($submitted) || count($data['items'] ?? []) !== $quotation->items->count()) {
            return null;
        }

        if (! $this->quotationCartIsExact($quotation, $data['items'] ?? [])
            || ($submitted['type'] ?? null) !== $quotation->discount_type
            || round((float) ($submitted['value'] ?? 0), 2) !== round((float) $quotation->discount_value, 2)
            || trim((string) ($submitted['reason'] ?? '')) !== trim((string) $quotation->discount_reason)) {
            return null;
        }

        return [
            'type' => $quotation->discount_type,
            'value' => round((float) $quotation->discount_value, 2),
            'amount' => round((float) $quotation->discount_amount, 2),
            'reason' => $quotation->discount_reason,
        ];
    }

    private function markQuotationConverted(Quotation $quotation, Sale $sale): void
    {
        if ($quotation->status !== Quotation::OPEN) {
            throw ValidationException::withMessages(['quotation_id' => 'La cotización ya fue convertida o anulada por otra operación.']);
        }
        $quotation->update(['status' => Quotation::CONVERTED, 'converted_at' => now()]);
    }

    private function resolveSaleDiscount(Request $request, ?array $discountData, float $subtotal): array
    {
        if (! $discountData) {
            return [
                'type' => null,
                'value' => 0.0,
                'amount' => 0.0,
                'reason' => null,
            ];
        }

        if (! module_enabled('discounts')) {
            abort(403, 'Este modulo no esta habilitado para esta empresa.');
        }

        if (! Permissions::canApplyDiscounts($request->user())) {
            abort(403, 'No tienes permiso para aplicar descuentos.');
        }

        $type = $discountData['type'] ?? null;
        $value = round((float) ($discountData['value'] ?? 0), 2);
        $reason = trim((string) ($discountData['reason'] ?? ''));
        $amount = $type === 'percent'
            ? round($subtotal * ($value / 100), 2)
            : $value;

        if ($amount <= 0 || $amount >= $subtotal) {
            throw ValidationException::withMessages([
                'discount.value' => 'El descuento no puede ser mayor o igual al total.',
            ]);
        }

        return [
            'type' => $type,
            'value' => $value,
            'amount' => round($amount, 2),
            'reason' => $reason,
        ];
    }

    /** @return array{amount: float, reason: ?string} */
    private function resolveLineDiscount(array $item, float $lineSubtotal): array
    {
        $amount = round((float) ($item['line_discount_amount'] ?? 0), 2);
        $reason = trim((string) ($item['line_discount_reason'] ?? ''));

        if ($amount <= 0) {
            return ['amount' => 0.0, 'reason' => null];
        }

        if ($amount >= $lineSubtotal) {
            throw ValidationException::withMessages([
                'items' => 'El descuento de línea debe ser mayor que cero y menor que el subtotal de la línea.',
            ]);
        }

        if ($reason === '') {
            throw ValidationException::withMessages([
                'items' => 'El motivo del descuento de línea es obligatorio.',
            ]);
        }

        return ['amount' => $amount, 'reason' => $reason];
    }

    private function distributeDiscount(array $saleLines, float $discountAmount, float $subtotal): array
    {
        if ($discountAmount <= 0 || $subtotal <= 0 || $saleLines === []) {
            return array_fill(0, count($saleLines), 0.0);
        }

        $discounts = [];
        $allocated = 0.0;
        $lastIndex = count($saleLines) - 1;

        foreach ($saleLines as $index => $line) {
            $lineSubtotal = round((float) $line['line_total_after_line_discount'], 2);

            if ($index === $lastIndex) {
                $lineDiscount = round($discountAmount - $allocated, 2);
            } else {
                $lineDiscount = round(($lineSubtotal / $subtotal) * $discountAmount, 2);
                $allocated += $lineDiscount;
            }

            if ($lineDiscount < 0 || ($lineDiscount > 0 && $lineDiscount >= $lineSubtotal)) {
                throw ValidationException::withMessages([
                    'discount.value' => 'El descuento no puede ser mayor o igual al total.',
                ]);
            }

            $discounts[$index] = $lineDiscount;
        }

        return $discounts;
    }

    private function resolveLinePrice(Request $request, Product $product, array $item, ?Customer $customer, int $branchId, ?CreditReceiptLine $creditLine = null): array
    {
        $businessId = (int) $product->business_id;
        $settings = TenantSetting::query()->where('business_id', $businessId)->first();
        $priceSource = $item['price_source'] ?? PriceLists::SOURCE_PRICE_LIST;
        $manualPrice = (bool) ($item['manual_price'] ?? false) || $priceSource === PriceLists::SOURCE_MANUAL;
        $priceTypeId = $item['price_type_id'] ?? null;
        $defaultPrice = PriceLists::priceForProduct($product, $priceTypeId ? (int) $priceTypeId : null, $branchId);
        $unitPrice = (float) $defaultPrice['price'];
        $originalPrice = $unitPrice;

        // A price loaded from a persisted reservation is an historical commercial
        // condition.  It is trusted only after the credit line itself has been locked
        // and scoped above; it does not turn into a new manual-price action.
        if ($priceSource === 'credit_reservation') {
            if (! $creditLine) {
                throw ValidationException::withMessages([
                    'items' => 'El precio heredado de la reserva ya no está disponible.',
                ]);
            }

            $historicalPrice = round((float) $creditLine->unit_price, 2);

            return [
                'unit_price' => $historicalPrice,
                'original_price' => $historicalPrice,
                'price_type_id' => null,
                'price_source' => 'credit_reservation',
                'manual_price' => false,
            ];
        }

        if ($manualPrice) {
            if (! (bool) ($settings?->allow_manual_price ?? false)) {
                abort(403, 'No tienes permiso para aplicar precio manual.');
            }

            if (! Permissions::canUseManualPrice($request->user())) {
                abort(403, 'No tienes permiso para aplicar precio manual.');
            }

            $unitPrice = round((float) ($item['unit_price'] ?? 0), 2);
            ManualPricePolicy::validateUnitPrice($settings, $product, $unitPrice, $originalPrice);

            if ($unitPrice <= 0) {
                throw ValidationException::withMessages([
                    'items' => 'Este precio no está permitido.',
                ]);
            }

            $minMarginPercent = max(0.0, (float) ($settings?->manual_price_min_margin_percent ?? 0));
            $cost = round((float) ($product->cost_price ?? 0), 2);
            $minimumPrice = 0.0;

            if ($minimumPrice > 0 && $unitPrice < $minimumPrice) {
                throw ValidationException::withMessages([
                    'items' => 'Este precio no está permitido.',
                ]);
            }

            return [
                'unit_price' => $unitPrice,
                'original_price' => $originalPrice,
                'price_type_id' => $defaultPrice['price_type_id'],
                'price_source' => PriceLists::SOURCE_MANUAL,
                'manual_price' => true,
            ];
        }

        if ($priceSource === PriceLists::SOURCE_LAST_CUSTOMER) {
            if (! (bool) ($settings?->remember_last_customer_product_price ?? false)) {
                throw ValidationException::withMessages([
                    'items' => 'La opcion de recordar ultimo precio por cliente no esta habilitada.',
                ]);
            }

            if (! $customer || $this->isFinalConsumerModel($customer)) {
                throw ValidationException::withMessages([
                    'items' => 'El ultimo precio por cliente no aplica para Consumidor Final.',
                ]);
            }

            $lastLine = PriceLists::lastCustomerProductPrice($businessId, $customer->id, $product->id);

            if ($lastLine) {
                return [
                    'unit_price' => round((float) $lastLine->unit_price, 2),
                    'original_price' => $originalPrice,
                    'price_type_id' => $lastLine->price_type_id ?: $defaultPrice['price_type_id'],
                    'price_source' => PriceLists::SOURCE_LAST_CUSTOMER,
                    'manual_price' => false,
                ];
            }
        }

        return [
            'unit_price' => $unitPrice,
            'original_price' => $originalPrice,
            'price_type_id' => $defaultPrice['price_type_id'],
            'price_source' => PriceLists::SOURCE_PRICE_LIST,
            'manual_price' => false,
        ];
    }

    private function posProductPayload(
        Collection $products,
        int $businessId,
        int $branchId,
        bool $includeOtherBranches = false,
        bool $includeCostPrice = false,
    ): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $productIds = $products->pluck('id')->map(fn ($id) => (int) $id)->all();
        $priceTypes = PriceLists::active($businessId);
        $priceTypeIds = $priceTypes->pluck('id')->map(fn ($id) => (int) $id)->all();
        $defaultPriceType = $priceTypes->firstWhere('is_default', true) ?: $priceTypes->first();

        $stockBreakdown = StockAvailability::getBreakdownForProducts($businessId, $branchId, $productIds);
        $otherBranchAvailability = $includeOtherBranches
            ? $this->otherBranchAvailabilityPayload($businessId, $branchId, $productIds)
            : collect();

        $globalPrices = $priceTypeIds === []
            ? collect()
            : DB::table('product_prices')
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->whereIn('product_id', $productIds)
                ->whereIn('price_type_id', $priceTypeIds)
                ->get(['product_id', 'price_type_id', 'price'])
                ->groupBy('product_id');

        $branchPrices = $priceTypeIds !== [] && BranchInventory::pricingScope($businessId) === 'branch'
            ? DB::table('branch_product_prices')
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->whereIn('product_id', $productIds)
                ->whereIn('price_type_id', $priceTypeIds)
                ->get(['product_id', 'price_type_id', 'price'])
                ->groupBy('product_id')
            : collect();

        return $products->map(function (Product $product) use (
            $stockBreakdown,
            $globalPrices,
            $branchPrices,
            $priceTypes,
            $defaultPriceType,
            $otherBranchAvailability,
            $includeOtherBranches,
            $includeCostPrice,
        ) {
            $productId = (int) $product->id;
            $breakdown = $stockBreakdown->get($productId, []);
            $stock = ProductQuantityPolicy::signed($breakdown['physical_stock'] ?? 0);
            $reserved = ProductQuantityPolicy::canonical($breakdown['reserved_total'] ?? 0);
            $globalByType = $globalPrices->get($productId, collect())->keyBy('price_type_id');
            $branchByType = $branchPrices->get($productId, collect())->keyBy('price_type_id');
            $prices = $priceTypes->map(function (PriceType $priceType) use ($globalByType, $branchByType, $product, $defaultPriceType) {
                $branchPrice = $branchByType->get($priceType->id);
                $globalPrice = $globalByType->get($priceType->id);
                $price = $branchPrice?->price ?? $globalPrice?->price;

                if ($price === null && $defaultPriceType && (int) $priceType->id === (int) $defaultPriceType->id) {
                    $price = $product->sale_price;
                }

                if ($price === null) {
                    return null;
                }

                return [
                    'id' => null,
                    'product_id' => $product->id,
                    'price_type_id' => $priceType->id,
                    'price' => round((float) $price, 2),
                    'source' => $branchPrice ? 'branch_specific' : 'fallback',
                ];
            })->filter()->values();
            $defaultPayloadPrice = $defaultPriceType
                ? $prices->firstWhere('price_type_id', $defaultPriceType->id)
                : $prices->first();
            $salePrice = $defaultPayloadPrice['price'] ?? (float) $product->sale_price;

            $payload = [
                'id' => $product->id,
                'category_id' => $product->category_id,
                'brand_id' => $product->brand_id,
                'category_name' => $product->category?->name,
                'brand_name' => $product->brand?->name,
                'name' => $product->name,
                'code' => $product->code,
                'barcode' => $product->barcode,
                'sale_price' => (string) $salePrice,
                'allow_decimal_quantity' => (bool) $product->allow_decimal_quantity,
                'stock' => $stock,
                'physical_stock' => $stock,
                'reserved_stock' => $reserved,
                'reserved_total' => $reserved,
                'reserved_pre_sales' => ProductQuantityPolicy::canonical($breakdown['reserved_pre_sales'] ?? 0),
                'reserved_credit_reservations' => ProductQuantityPolicy::canonical($breakdown['reserved_credit_reservations'] ?? 0),
                'reserved_other' => ProductQuantityPolicy::canonical($breakdown['reserved_other'] ?? 0),
                'available_stock' => ProductQuantityPolicy::signed(
                    $breakdown['available_stock'] ?? ProductQuantityPolicy::subtract($stock, $reserved),
                ),
                'min_stock' => $product->min_stock === null ? null : ProductQuantityPolicy::canonical($product->min_stock),
                'location' => $product->location,
                'image_url' => $product->image_url,
                'prices' => $prices,
                'branch_price_applied' => $defaultPayloadPrice && ($defaultPayloadPrice['source'] ?? null) === 'branch_specific',
            ];

            if ($includeCostPrice) {
                $payload['cost_price'] = (string) $product->cost_price;
            }

            if ($includeOtherBranches) {
                $payload['other_branch_availability'] = $otherBranchAvailability->get($productId, []);
            }

            return $payload;
        })->values()->all();
    }

    private function otherBranchAvailabilityPayload(int $businessId, int $activeBranchId, array $productIds): Collection
    {
        $branches = Branch::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->whereKeyNot($activeBranchId)
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($branches->isEmpty()) {
            return collect();
        }

        $availability = collect($productIds)->mapWithKeys(fn (int $productId) => [$productId => []]);

        foreach ($branches as $branch) {
            $breakdown = StockAvailability::getBreakdownForProducts($businessId, (int) $branch->id, $productIds);

            foreach ($breakdown as $productId => $stock) {
                $availability->put((int) $productId, [
                    ...($availability->get((int) $productId, [])),
                    [
                        'branch_id' => (int) $branch->id,
                        'branch_name' => $branch->name,
                        'physical_stock' => ProductQuantityPolicy::signed($stock['physical_stock'] ?? 0),
                        'reserved_total' => ProductQuantityPolicy::canonical($stock['reserved_total'] ?? 0),
                        'available_stock' => ProductQuantityPolicy::signed($stock['available_stock'] ?? 0),
                    ],
                ]);
            }
        }

        return $availability;
    }

    private function normalizeProductSearchTerm(string $value): string
    {
        return mb_strtoupper(preg_replace('/\s+/', ' ', trim($value)) ?? '');
    }

    private function normalizedSql(string $column): string
    {
        return "UPPER(REGEXP_REPLACE(TRIM({$column}), '\\s+', ' ', 'g'))";
    }

    private function applyBranchPriceListPayload($products, int $businessId, int $branchId): void
    {
        if (BranchInventory::pricingScope($businessId) !== 'branch' || $products->isEmpty()) {
            return;
        }

        $branchPrices = DB::table('branch_product_prices')
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->whereIn('product_id', $products->pluck('id')->all())
            ->get(['product_id', 'price_type_id', 'price'])
            ->groupBy('product_id');

        $products->each(function (Product $product) use ($branchPrices) {
            $prices = collect($product->prices ?? [])
                ->map(fn ($price) => [
                    'id' => $price->id ?? null,
                    'product_id' => $price->product_id,
                    'price_type_id' => $price->price_type_id,
                    'price' => $price->price,
                ])
                ->keyBy('price_type_id');

            foreach ($branchPrices->get($product->id, collect()) as $branchPrice) {
                if ($branchPrice->price_type_id) {
                    $prices->put($branchPrice->price_type_id, [
                        'id' => null,
                        'product_id' => $product->id,
                        'price_type_id' => $branchPrice->price_type_id,
                        'price' => $branchPrice->price,
                    ]);
                }
            }

            $product->setRelation('prices', $prices->values());
        });
    }

    private function creditInvoicePayload(Request $request, int $businessId): ?array
    {
        $inertiaVersionMismatch = $request->isMethod('GET')
            && $request->header('X-Inertia') === 'true'
            && $request->headers->has('X-Inertia-Version')
            && (string) $request->header('X-Inertia-Version') !== (string) Inertia::getVersion();

        if ($inertiaVersionMismatch) {
            // Preserve flash data for the full-page reload after Inertia 409.
            $request->session()->keep(['credit_invoice_line_ids']);
            $selectedLineIds = $request->session()->get('credit_invoice_line_ids', []);
        } else {
            $selectedLineIds = $request->session()->pull('credit_invoice_line_ids', []);
        }

        $lineIds = array_values(array_filter(array_map('intval', (array) $selectedLineIds)));

        if ($lineIds === []) {
            return null;
        }

        $activeBranchId = BranchInventory::activeBranch($businessId)->id;
        $lines = CreditReceiptLine::query()
            ->with(['receipt.customer', 'product'])
            ->where('business_id', $businessId)
            ->where('branch_id', $activeBranchId)
            ->whereIn('id', $lineIds)
            ->where('qty_pending', '>', 0)
            ->orderBy('id')
            ->get();

        if ($lines->isEmpty()) {
            return null;
        }

        $receipt = $lines->first()->receipt;
        $customer = $receipt->customer;

        if (! $customer || $lines->contains(fn (CreditReceiptLine $line) => (int) $line->receipt?->customer_id !== (int) $customer->id)) {
            // Never prefill a POS invoice with reservation lines from more than one customer.
            return null;
        }

        $hasCurrentVerifiedFiscalIdentity = $this->customerHasCurrentVerifiedFiscalIdentity($customer);

        return [
            'source' => 'credit',
            'customer' => [
                'id' => $customer?->id,
                'consumidor_final' => false,
                'doc_type' => $hasCurrentVerifiedFiscalIdentity ? $customer->doc_type : ($receipt->customer_doc_type ?: 'NIT'),
                'doc_number' => $hasCurrentVerifiedFiscalIdentity ? $customer->doc_number : $receipt->customer_doc_number,
                'tax_condition' => $customer?->tax_condition ?? '',
                'name' => $hasCurrentVerifiedFiscalIdentity ? $customer->name : $receipt->customer_name,
                'address' => $receipt->customer_address ?: ($customer?->address ?? ''),
                'address_reference' => $receipt->customer_address_reference ?: ($customer?->address_reference ?? ''),
                'department' => $receipt->customer_department ?: ($customer?->department ?? ''),
                'municipality' => $receipt->customer_municipality ?: ($customer?->municipality ?? ''),
                'phone' => $customer?->phone ?? '',
                'country' => $customer?->country ?? 'GT',
                'name_locked' => $hasCurrentVerifiedFiscalIdentity,
                'tax_lookup_verified_at' => $hasCurrentVerifiedFiscalIdentity ? $customer->tax_lookup_verified_at?->toIso8601String() : null,
                'tax_lookup_verified_doc_number' => $hasCurrentVerifiedFiscalIdentity ? $this->normalizeDocument($customer->doc_number) : null,
            ],
            'lines' => $lines->map(fn (CreditReceiptLine $line) => [
                'credit_line_id' => $line->id,
                'product_id' => $line->product_id,
                'quantity' => (string) $line->qty_pending,
                'max_quantity' => (string) $line->qty_pending,
                'reserved_quantity' => ProductQuantityPolicy::minimum($line->qty_pending, $line->qty_reserved),
                'unit_price' => (float) $line->unit_price,
                'receipt_number' => Credits::formatNumber($line->receipt),
            ])->values(),
        ];
    }

    private function saleCustomerSnapshot(?Customer $customer, ?array $customerData, bool $useFelLocationFallback = false): array
    {
        $customerData ??= [];
        $customerCountry = $customerData['country'] ?? $customer?->country ?? 'GT';
        $document = $customerData['doc_number'] ?? $customer?->doc_number;
        $documentType = $customerData['doc_type'] ?? $customer?->doc_type;

        [$customerDepartment, $customerMunicipality] = $this->saleCustomerLocationSnapshot(
            $customer,
            $customerData,
            $useFelLocationFallback,
        );

        return [
            'customer_name' => trim((string) ($customerData['name'] ?? '')) ?: $customer?->name,
            'customer_doc_type' => $documentType,
            'customer_doc_number' => $customerCountry === 'GT'
                ? (CustomerIdentity::normalizeDocument((string) $documentType, $document)
                    ?? CustomerIdentity::normalizeTaxId($document)
                    ?? '')
                : $this->normalizeDocument($document),
            'customer_address' => trim((string) ($customerData['address'] ?? '')) ?: $customer?->address,
            'customer_address_reference' => trim((string) ($customerData['address_reference'] ?? '')) ?: $customer?->address_reference,
            'customer_postal_code' => $customer?->postal_code,
            'customer_municipality' => $customerMunicipality,
            'customer_department' => $customerDepartment,
            'customer_country' => $customerCountry,
            'customer_phone' => trim((string) ($customerData['phone'] ?? '')) ?: $customer?->phone,
        ];
    }

    /** @return array{?string, ?string} */
    private function saleCustomerLocationSnapshot(?Customer $customer, array $customerData, bool $useFelLocationFallback): array
    {
        $submittedDepartment = trim((string) ($customerData['department'] ?? ''));
        $submittedMunicipality = trim((string) ($customerData['municipality'] ?? ''));

        if (! $useFelLocationFallback) {
            return [
                $submittedDepartment ?: $customer?->department,
                $submittedMunicipality ?: $customer?->municipality,
            ];
        }

        if ($submittedDepartment !== '' && $submittedMunicipality !== '') {
            return [$submittedDepartment, $submittedMunicipality];
        }

        $customerDepartment = trim((string) $customer?->department);
        $customerMunicipality = trim((string) $customer?->municipality);

        if ($customerDepartment !== '' && $customerMunicipality !== '') {
            return [$customerDepartment, $customerMunicipality];
        }

        return [null, null];
    }

    private function resolveCustomer(Request $request, ?array $customerData, bool $allowMissingGuatemalaLocation = false): ?Customer
    {
        $businessId = currentBusinessId();
        $country = \App\Models\Business::query()->whereKey($businessId)->value('country') ?: 'GT';
        $customerData ??= [];
        $customerCountry = $customerData['country'] ?? $country;
        $submittedDocType = trim((string) ($customerData['doc_type'] ?? ''));
        $docType = $submittedDocType !== '' ? $submittedDocType : null;
        $docNumber = CustomerIdentity::normalizeTaxId($customerData['doc_number'] ?? null) ?? '';
        $name = trim((string) ($customerData['name'] ?? ''));
        $commercialName = trim((string) ($customerData['commercial_name'] ?? ''));
        $department = trim((string) ($customerData['department'] ?? ''));
        $municipality = trim((string) ($customerData['municipality'] ?? ''));
        $hasValidGuatemalaLocation = $department !== ''
            && $municipality !== ''
            && \App\Support\GuatemalaLocations::isValidDepartment($department)
            && \App\Support\GuatemalaLocations::isValidMunicipality($department, $municipality);
        $preserveFelCustomerLocation = $allowMissingGuatemalaLocation
            && $customerCountry === 'GT'
            && ! $hasValidGuatemalaLocation;
        $selectedCustomer = filled($customerData['id'] ?? null)
            ? Customer::query()
                ->where('business_id', $businessId)
                ->find($customerData['id'])
            : null;

        $submittedLocationChanged = $selectedCustomer === null
            || $department !== trim((string) $selectedCustomer->department)
            || $municipality !== trim((string) $selectedCustomer->municipality);
        $hasSubmittedLocation = $department !== '' || $municipality !== '';

        if (! ($allowMissingGuatemalaLocation && $customerCountry === 'GT')
            && $hasSubmittedLocation
            && $submittedLocationChanged) {
            $this->validateCustomerLocation($customerCountry, $department, $municipality);
        }

        if ($customerCountry === 'GT') {
            $canonicalDocType = CustomerIdentity::normalizeGuatemalaDocType($docType);

            if ($submittedDocType !== '' && $canonicalDocType === null) {
                throw ValidationException::withMessages([
                    'customer.doc_type' => 'El tipo de documento debe ser NIT, CUI o CF.',
                ]);
            }

            $docType = $canonicalDocType;

            if ($docType !== null) {
                $docNumber = CustomerIdentity::normalizeDocument($docType, $customerData['doc_number'] ?? null) ?? '';
            }
        }

        $isFinalConsumerRequest = $customerCountry === 'GT'
            && ((bool) ($customerData['consumidor_final'] ?? false) || $docType === 'CF' || $docNumber === 'CF');

        if ($isFinalConsumerRequest) {
            $name = $name !== '' ? $name : ($commercialName !== '' ? $commercialName : 'Consumidor Final');
            $isGenericFinalConsumerIdentity = CustomerIdentity::normalizeName($name) === 'CONSUMIDOR FINAL'
                && $commercialName === '';
            $isSelectedGenericFinalConsumer = $selectedCustomer !== null
                && $selectedCustomer->is_final_consumer
                && CustomerIdentity::isGenericFinalConsumer(
                    $selectedCustomer->normalized_tax_id,
                    $selectedCustomer->name,
                    $selectedCustomer->only([
                        'commercial_name',
                        'contact_name',
                        'address',
                        'address_reference',
                        'phone',
                        'postal_code',
                        'department',
                        'municipality',
                    ]),
                );

            if ($isGenericFinalConsumerIdentity
                && ($selectedCustomer === null || $isSelectedGenericFinalConsumer)) {
                return Customer::getOrCreateGenericFinalConsumer($businessId);
            }

            $payload = [
                'name' => $name,
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'tax_condition' => null,
                'address' => $customerData['address'] ?? null,
                'address_reference' => $customerData['address_reference'] ?? null,
                'department' => $preserveFelCustomerLocation ? null : ($department !== '' ? $department : null),
                'municipality' => $preserveFelCustomerLocation ? null : ($municipality !== '' ? $municipality : null),
                'phone' => $customerData['phone'] ?? null,
                'country' => 'GT',
                'is_final_consumer' => true,
                'name_locked' => false,
            ];

            if ($selectedCustomer && ! $isSelectedGenericFinalConsumer) {
                if ($preserveFelCustomerLocation) {
                    unset($payload['department'], $payload['municipality']);
                }

                if ($commercialName !== '') {
                    $payload['commercial_name'] = $commercialName;
                }

                $selectedCustomer->update($payload);

                return $selectedCustomer;
            }

            return Customer::create([
                'business_id' => $businessId,
                'commercial_name' => $commercialName !== '' ? $commercialName : null,
                ...$payload,
            ]);
        }

        if ($customerCountry === 'AR' && $docType === 'Consumidor Final') {
            return Customer::query()->firstOrCreate(
                [
                    'business_id' => $businessId,
                    'doc_type' => 'Consumidor Final',
                    'doc_number' => null,
                ],
                [
                    'name' => $name ?: 'Consumidor Final',
                    'tax_condition' => $customerData['tax_condition'] ?? 'Consumidor Final',
                    'country' => 'AR',
                ],
            );
        }

        if ($customerCountry === 'GT') {
            if ($docNumber === '' && $name === '' && $commercialName === '') {
                return null;
            }
            $existingCustomer = filled($customerData['id'] ?? null)
                ? Customer::query()->where('business_id', $businessId)->find($customerData['id'])
                : null;
            try {
                $identity = app(GuatemalaCustomerIdentityPolicy::class)->resolve(
                    Business::query()->findOrFail($businessId),
                    $submittedDocType,
                    $customerData['doc_number'] ?? null,
                    $existingCustomer,
                );
            } catch (ValidationException $exception) {
                $errors = [];

                if (isset($exception->errors()['doc_type'][0])) {
                    $errors['customer.doc_type'] = $exception->errors()['doc_type'][0];
                }

                if (isset($exception->errors()['doc_number'][0])) {
                    $errors['customer.doc_number'] = $exception->errors()['doc_number'][0];
                }

                throw ValidationException::withMessages($errors ?: ['customer.doc_number' => 'No se pudo validar la identidad fiscal.']);
            }
            $docType = $identity['doc_type'];
            $docNumber = $identity['doc_number'];

            if (in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)) {
                $name = $identity['name'];
                $verifiedCustomer = $existingCustomer;
            }
        }

        if ($customerCountry === 'AR') {
            if ($docType !== 'Consumidor Final' && $docNumber === '') {
                throw ValidationException::withMessages([
                    'customer.doc_number' => 'El número de documento es obligatorio.',
                ]);
            }

            if ($docType === 'CUIT' && ! $this->isValidCuit($docNumber)) {
                throw ValidationException::withMessages([
                    'customer.doc_number' => 'El CUIT no es válido.',
                ]);
            }
        }

        if ($name === '') {
            $name = $commercialName !== '' ? $commercialName : ($docNumber !== '' ? "Cliente {$docNumber}" : 'Cliente');
        }

        $query = Customer::query()->where('business_id', $businessId);

        if (! empty($customerData['id'])) {
            $customer = $existingCustomer ?? (clone $query)->find($customerData['id']);
        } elseif (CustomerIdentity::isRealTaxId($docNumber)) {
            $customer = Customer::findOrCreateByNormalizedTaxId($businessId, [
                'name' => $name ?: ($commercialName !== '' ? $commercialName : "Cliente {$docNumber}"),
                'commercial_name' => $commercialName !== '' ? $commercialName : null,
                'doc_type' => $docType,
                'doc_number' => $docNumber,
                'tax_condition' => $customerData['tax_condition'] ?? null,
                'address' => $customerData['address'] ?? null,
                'address_reference' => $customerData['address_reference'] ?? null,
                'department' => $preserveFelCustomerLocation ? null : ($department !== '' ? $department : null),
                'municipality' => $preserveFelCustomerLocation ? null : ($municipality !== '' ? $municipality : null),
                'phone' => $customerData['phone'] ?? null,
                'country' => $customerCountry,
                'is_final_consumer' => false,
                'name_locked' => true,
                'tax_lookup_payload' => $identity['tax_lookup_payload'],
                'tax_lookup_verified_at' => $identity['tax_lookup_verified_at'],
            ]);
        }

        $payload = [
            'name' => $name,
            'doc_type' => $docType,
            'doc_number' => $docNumber !== '' ? $docNumber : null,
            'tax_condition' => $customerData['tax_condition'] ?? null,
            'address' => $customerData['address'] ?? null,
            'department' => $preserveFelCustomerLocation ? null : ($department !== '' ? $department : null),
            'municipality' => $preserveFelCustomerLocation ? null : ($municipality !== '' ? $municipality : null),
            'phone' => $customerData['phone'] ?? null,
            'country' => $customerCountry,
            'is_final_consumer' => $customerCountry === 'GT' ? false : ($docType === 'Consumidor Final'),
            'name_locked' => $customerCountry === 'GT' && in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)
                ? true
                : false,
        ];

        if (array_key_exists('address_reference', $customerData)) {
            $payload['address_reference'] = trim((string) $customerData['address_reference']) ?: null;
        }

        if ($customerCountry === 'GT' && in_array($docType, [CustomerIdentity::NIT, CustomerIdentity::CUI], true)) {
            $payload['tax_lookup_payload'] = $identity['tax_lookup_payload'];
            $payload['tax_lookup_verified_at'] = $identity['tax_lookup_verified_at'];
        }

        if (isset($customer)) {
            if ($preserveFelCustomerLocation) {
                unset($payload['department'], $payload['municipality']);
            }

            if ($commercialName !== '') {
                $payload['commercial_name'] = $commercialName;
            }

            $customer->update($payload);

            return $customer;
        }

        return Customer::create([
            'business_id' => $businessId,
            'commercial_name' => $commercialName !== '' ? $commercialName : null,
            ...$payload,
        ]);
    }

    private function ensureSaleBelongsToCurrentBusiness(Sale $sale): void
    {
        abort_unless((int) $sale->business_id === (int) currentBusinessId(), 403);
    }

    private function authorizeSaleBranch(Request $request, Sale $sale): void
    {
        $businessId = currentBusinessId();

        if ($sale->branch_id === null) {
            $sale->loadMissing('electronicDocument.cancellationRequest');
            $cancellation = $sale->electronicDocument?->cancellationRequest;
            if ($cancellation?->hasContingencyReversal()) {
                app(BranchAccessService::class)->assertCanAccessBranch($request->user(), (int) $cancellation->commercial_branch_id, $businessId);
            }
        }

        if (BranchInventory::branchesEnabled($businessId) && $sale->branch_id) {
            app(BranchAccessService::class)->assertCanAccessBranch($request->user(), (int) $sale->branch_id, $businessId);
        }
    }

    private function validateCustomerLocation(string $country, ?string $department, ?string $municipality): void
    {
        if ($country !== 'GT') {
            return;
        }

        if (! GuatemalaLocations::isValidDepartment($department)) {
            throw ValidationException::withMessages([
                'customer.department' => 'Selecciona un departamento válido.',
            ]);
        }

        if (! GuatemalaLocations::isValidMunicipality($department, $municipality)) {
            throw ValidationException::withMessages([
                'customer.municipality' => 'Selecciona un municipio válido para el departamento.',
            ]);
        }
    }

    private function createFelReconciliationRequest(array $payload): void
    {
        FelReconciliationRequest::query()->updateOrCreate(
            [
                'business_id' => $payload['business_id'],
                'provider' => $payload['provider'],
                'environment' => $payload['environment'],
                'internal_reference' => $payload['internal_reference'],
            ],
            [
                'branch_id' => $payload['branch_id'] ?? null,
                'sale_id' => ! empty($payload['sale_id']) && Sale::query()->whereKey($payload['sale_id'])->exists()
                    ? $payload['sale_id']
                    : null,
                'issued_date' => $payload['issued_date'] ?? null,
                'status' => 'pending',
                'last_error' => $payload['last_error'] ?? null,
                'payload_snapshot' => $payload['payload_snapshot'] ?? null,
                'created_by' => $payload['created_by'] ?? null,
            ],
        );
    }

    private function availableDocumentTypes(
        Business $business,
        ?TenantSetting $tenantSettings = null,
        ?TenantFelSetting $felSettings = null,
        ?bool $felModuleEnabled = null,
    ): array {
        $tenantSettings ??= TenantSetting::query()->where('business_id', $business->id)->first();
        $available = [];

        if ((bool) ($tenantSettings?->allow_receipts ?? true)) {
            $available[] = 'receipt';
        }

        if (! (bool) ($tenantSettings?->allow_invoices ?? false) || $business->country !== 'GT') {
            return $available;
        }

        $felModuleEnabled ??= module_enabled('fel_gt', $business->id);
        $felSettings ??= TenantFelSetting::query()->where('business_id', $business->id)->first();

        if ($felModuleEnabled && (bool) $felSettings?->enabled && (bool) $felSettings?->isConfigured()) {
            $available[] = 'invoice';
        }

        return $available;
    }

    /**
     * Refuses a reservation checkout when the submitted customer or fiscal
     * identity differs from the current owner of any linked reservation line.
     * The locked checks inside the sale transaction remain authoritative.
     */
    private function assertCreditReservationCheckoutOwner(
        Business $business,
        Branch $branch,
        array $items,
        ?array $customerData,
        bool $completedReplay,
    ): void {
        $reservedItems = collect($items)->filter(
            fn (array $item): bool => filled($item['credit_line_id'] ?? null)
        );

        if ($reservedItems->isEmpty()) {
            return;
        }

        if ($completedReplay) {
            return;
        }

        $customerId = (int) ($customerData['id'] ?? 0);
        $lineIds = $reservedItems->pluck('credit_line_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $lines = CreditReceiptLine::query()
            ->with('receipt:id,business_id,branch_id,customer_id,customer_name,customer_doc_type,customer_doc_number')
            ->where('business_id', $business->id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $lineIds)
            ->get()
            ->keyBy('id');

        foreach ($reservedItems as $item) {
            $line = $lines->get((int) $item['credit_line_id']);

            if (
                $customerId <= 0
                || ! $line
                || (int) $line->product_id !== (int) $item['product_id']
                || (int) $line->receipt?->business_id !== (int) $business->id
                || (int) $line->receipt?->branch_id !== (int) $branch->id
                || (int) $line->receipt?->customer_id !== $customerId
                || ! in_array($line->status, ['pending', 'partially_invoiced'], true)
                || bccomp((string) $line->qty_pending, '0', ProductQuantityPolicy::SCALE) <= 0
            ) {
                throw ValidationException::withMessages([
                    'customer.id' => 'Esta reserva pertenece a otro cliente o ya no está disponible. Para cambiar de cliente, utiliza la transferencia desde Reservas de Crédito y vuelve a abrirla.',
                ]);
            }
        }

        $customer = Customer::query()
            ->where('business_id', $business->id)
            ->find($customerId);

        if (! $customer) {
            throw ValidationException::withMessages([
                'customer.id' => 'No se encontró el cliente propietario de la reserva.',
            ]);
        }

        if ($business->country === 'GT') {
            $submittedType = CustomerIdentity::normalizeGuatemalaDocType($customerData['doc_type'] ?? null);
            $submittedDocument = CustomerIdentity::normalizeDocument($submittedType ?? '', $customerData['doc_number'] ?? null) ?? '';
            $submittedName = CustomerIdentity::normalizeName($customerData['name'] ?? null);
            $submittedCommercialName = CustomerIdentity::normalizeName($customerData['commercial_name'] ?? null);
            $submittedCountry = mb_strtoupper(trim((string) ($customerData['country'] ?? $customer->country ?? $business->country)));
            $expectedCountry = mb_strtoupper(trim((string) ($customer->country ?: $business->country)));
            $submittedIsFinalConsumer = (bool) ($customerData['consumidor_final'] ?? false);
            $currentIdentity = [
                'type' => CustomerIdentity::normalizeGuatemalaDocType($customer->doc_type),
                'document' => CustomerIdentity::normalizeDocument((string) $customer->doc_type, $customer->doc_number) ?? '',
                'name' => CustomerIdentity::normalizeName($customer->name),
            ];
            $historicalIdentities = $lines
                ->map(fn (CreditReceiptLine $line) => [
                    'type' => CustomerIdentity::normalizeGuatemalaDocType($line->receipt?->customer_doc_type),
                    'document' => CustomerIdentity::normalizeDocument((string) $line->receipt?->customer_doc_type, $line->receipt?->customer_doc_number) ?? '',
                    'name' => CustomerIdentity::normalizeName($line->receipt?->customer_name),
                ])
                ->filter(fn (array $identity) => $identity['type'] !== null && $identity['document'] !== '' && $identity['name'] !== '')
                ->unique(fn (array $identity) => $identity['type'].'|'.$identity['document'].'|'.$identity['name'])
                ->values();

            // A verified current identity is authoritative. Historical
            // reservation snapshots are accepted only for legacy customers
            // whose current fiscal identity has not yet been verified.
            $expectedIdentities = $this->customerHasCurrentVerifiedFiscalIdentity($customer)
                ? collect([$currentIdentity])
                : $historicalIdentities;
            $expectedCommercialName = CustomerIdentity::normalizeName($customer->commercial_name);
            $expectedIdentity = $expectedIdentities->first();
            $expectedIsFinalConsumer = is_array($expectedIdentity)
                && $expectedIdentity['type'] === CustomerIdentity::CF;

            if (
                $expectedIdentities->count() !== 1
                || $submittedType === null
                || $submittedDocument === ''
                || $submittedName === ''
                || $submittedCountry !== $expectedCountry
                || $submittedIsFinalConsumer !== $expectedIsFinalConsumer
                || ($submittedCommercialName !== '' && $submittedCommercialName !== $expectedCommercialName)
                || $expectedIdentities->doesntContain(
                    fn (array $identity) => $identity['type'] === $submittedType
                        && $identity['document'] === $submittedDocument
                        && $identity['name'] === $submittedName
                )
            ) {
                throw ValidationException::withMessages([
                    'customer.doc_number' => 'No puedes modificar la identidad fiscal de una reserva desde el POS. Utiliza la transferencia de cliente en Reservas de Crédito.',
                ]);
            }
        }
    }

    /**
     * Validates a legacy NIT through the authoritative resolver before the sale
     * transaction starts. Only fiscal identity fields are refreshed; commercial
     * names, location and reservation snapshots remain untouched.
     */
    private function prepareInvoiceFiscalIdentity(Business $business, ?array $customerData): array
    {
        $customerData ??= [];
        if ($business->country !== 'GT') {
            return $customerData;
        }

        $docType = CustomerIdentity::normalizeGuatemalaDocType($customerData['doc_type'] ?? null);
        $docNumber = CustomerIdentity::normalizeDocument($docType ?? '', $customerData['doc_number'] ?? null) ?? '';
        $isFinalConsumer = (bool) ($customerData['consumidor_final'] ?? false) || $docType === CustomerIdentity::CF || $docNumber === CustomerIdentity::CF;

        if ($isFinalConsumer) {
            // Canonicalize only a genuine CF identity. Contradictory NIT/CF input
            // remains for validateInvoiceConfiguration() to reject explicitly.
            if ($docType === CustomerIdentity::CF || $docNumber === CustomerIdentity::CF) {
                $customerData['consumidor_final'] = true;
                $customerData['doc_type'] = CustomerIdentity::CF;
                $customerData['doc_number'] = CustomerIdentity::CF;
            }

            return $customerData;
        }

        if ($docType !== CustomerIdentity::NIT || $docNumber === '') {
            return $customerData;
        }

        $hasSelectedCustomer = filled($customerData['id'] ?? null);
        $existing = $hasSelectedCustomer
            ? Customer::query()->where('business_id', $business->id)->find($customerData['id'])
            : Customer::query()
                ->where('business_id', $business->id)
                ->where('normalized_tax_id', $docNumber)
                ->first();

        if ($hasSelectedCustomer && $existing?->tax_lookup_verified_at) {
            $persistedDocType = CustomerIdentity::normalizeGuatemalaDocType($existing->doc_type)
                ?? CustomerIdentity::NIT;
            $persistedDocNumber = CustomerIdentity::normalizeDocument($persistedDocType, $existing->doc_number) ?? '';

            if ($persistedDocNumber !== '' && ($persistedDocType !== CustomerIdentity::NIT || $persistedDocNumber !== $docNumber)) {
                throw ValidationException::withMessages([
                    'customer.doc_number' => 'El NIT fue modificado después de la validación. Valídalo nuevamente.',
                ]);
            }
        }

        $identity = app(GuatemalaCustomerIdentityPolicy::class)->resolve(
            $business,
            CustomerIdentity::NIT,
            $docNumber,
            $existing,
        );

        if ($existing) {
            $existing->forceFill([
                'doc_type' => $identity['doc_type'],
                'doc_number' => $identity['doc_number'],
                'name' => $identity['name'],
                'name_locked' => true,
                'tax_lookup_payload' => $identity['tax_lookup_payload'],
                'tax_lookup_verified_at' => $identity['tax_lookup_verified_at'],
            ])->save();
        }

        $customerData['id'] = $existing?->id ?? ($customerData['id'] ?? null);
        $customerData['consumidor_final'] = false;
        $customerData['doc_type'] = $identity['doc_type'];
        $customerData['doc_number'] = $identity['doc_number'];
        $customerData['name'] = $identity['name'];
        $customerData['name_locked'] = true;
        $customerData['tax_lookup_verified_at'] = $identity['tax_lookup_verified_at']?->toIso8601String();

        return $customerData;
    }

    private function validateInvoiceConfiguration(
        Business $business,
        ?array $customerData,
        ?TenantFelSetting $settings = null,
        ?bool $felModuleEnabled = null,
    ): void
    {
        if ($business->country !== 'GT') {
            throw ValidationException::withMessages([
                'document_type' => 'La facturación electrónica FEL está disponible solo para Guatemala.',
            ]);
        }

        if (! ($felModuleEnabled ?? module_enabled('fel_gt', $business->id))) {
            throw ValidationException::withMessages([
                'document_type' => 'La facturación electrónica FEL no está habilitada.',
            ]);
        }

        $settings ??= TenantFelSetting::query()->where('business_id', $business->id)->first();

        if (! $settings || ! $settings->enabled) {
            throw ValidationException::withMessages([
                'document_type' => 'La facturación electrónica FEL no está habilitada.',
            ]);
        }

        if (! $settings || ! $settings->isConfigured()) {
            throw ValidationException::withMessages([
                'document_type' => $settings?->configurationErrorMessage() ?: 'FEL no configurada: falta configurar Digifact para este negocio.',
            ]);
        }

        $customerData ??= [];
        $isFinalConsumer = (bool) ($customerData['consumidor_final'] ?? false);
        $docType = CustomerIdentity::normalizeGuatemalaDocType($customerData['doc_type'] ?? null)
            ?? $customerData['doc_type']
            ?? null;
        $docNumber = $this->normalizeDocument($customerData['doc_number'] ?? null);
        $name = trim((string) ($customerData['name'] ?? ''));
        $submittedCustomer = null;

        if ($isFinalConsumer || $docType === 'CF') {
            if ($docNumber !== '' && strtoupper($docNumber) !== 'CF') {
                throw ValidationException::withMessages([
                    'customer.doc_number' => 'El documento de Consumidor Final debe ser CF.',
                ]);
            }

            return;
        }

        $isCui = $docType === CustomerIdentity::CUI;

        if ($isCui && ! CustomerIdentity::isValidCui($docNumber)) {
            throw ValidationException::withMessages([
                'customer.doc_number' => 'El CUI/DPI debe tener 13 digitos.',
            ]);
        }

        if (! $isCui && ($docNumber === '' || ! preg_match('/^[A-Za-z0-9]+$/', $docNumber))) {
            throw ValidationException::withMessages([
                'customer.doc_number' => 'El NIT debe validarse antes de emitir factura FEL.',
            ]);
        }

        if (filled($customerData['id'] ?? null)) {
            $submittedCustomer = Customer::query()
                ->where('business_id', $business->id)
                ->find($customerData['id']);

            if ($submittedCustomer) {
                $submittedCustomerDocument = $this->normalizeDocument($submittedCustomer->doc_number);
                $identityLabel = $isCui ? 'CUI/DPI' : 'NIT';

                if ($submittedCustomer->tax_lookup_verified_at && $submittedCustomerDocument !== '' && $submittedCustomerDocument !== $docNumber) {
                    throw ValidationException::withMessages([
                        'customer.doc_number' => "El {$identityLabel} fue modificado después de la validación. Valídalo nuevamente.",
                    ]);
                }

                if (! $submittedCustomer->tax_lookup_verified_at) {
                    throw ValidationException::withMessages([
                        'customer.doc_number' => "Este cliente ya existe, pero su {$identityLabel} no ha sido validado fiscalmente. Valídalo nuevamente antes de emitir factura FEL.",
                    ]);
                }
            }
        }

        $verifiedCustomer = $this->verifiedFiscalCustomer($business->id, $isCui ? CustomerIdentity::CUI : CustomerIdentity::NIT, $docNumber);
        $identityLabel = $isCui ? 'CUI/DPI' : 'NIT';

        if (! $verifiedCustomer) {
            if ($this->customerByNormalizedFiscalIdentity($business->id, $isCui ? CustomerIdentity::CUI : CustomerIdentity::NIT, $docNumber)) {
                throw ValidationException::withMessages([
                    'customer.doc_number' => "Este cliente ya existe, pero su {$identityLabel} no ha sido validado fiscalmente. Valídalo nuevamente antes de emitir factura FEL.",
                ]);
            }

            throw ValidationException::withMessages([
                'customer.doc_number' => "El {$identityLabel} debe validarse antes de emitir factura FEL.",
            ]);
        }

        if ($name === '' || $name !== $verifiedCustomer->name || ! $verifiedCustomer->name_locked) {
            throw ValidationException::withMessages([
                'customer.name' => $isCui
                    ? 'El nombre del cliente debe obtenerse automaticamente desde la consulta CUI/DPI.'
                    : 'El nombre del cliente debe obtenerse automaticamente desde la consulta NIT.',
            ]);
        }
    }

    private function isFinalConsumerCustomer(?array $customerData): bool
    {
        $customerData ??= [];
        $docType = strtoupper((string) ($customerData['doc_type'] ?? ''));
        $docNumber = $this->normalizeDocument($customerData['doc_number'] ?? null);

        return (bool) ($customerData['consumidor_final'] ?? false)
            || $docType === 'CF'
            || $docNumber === 'CF';
    }

    private function verifiedNitCustomer(int $businessId, string $docNumber): ?Customer
    {
        return $this->verifiedFiscalCustomer($businessId, CustomerIdentity::NIT, $docNumber);
    }

    private function verifiedFiscalCustomer(int $businessId, string $docType, string $docNumber): ?Customer
    {
        $normalized = CustomerIdentity::normalizeDocument($docType, $docNumber) ?? '';

        if ($normalized === '') {
            return null;
        }

        return Customer::query()
            ->where('business_id', $businessId)
            ->where(function ($query) use ($docType) {
                $query->where('doc_type', $docType);

                if ($docType === CustomerIdentity::NIT) {
                    $query->orWhereNull('doc_type');
                }
            })
            ->whereRaw("UPPER(REPLACE(REPLACE(doc_number, '-', ''), ' ', '')) = ?", [$normalized])
            ->whereNotNull('tax_lookup_verified_at')
            ->where('name_locked', true)
            ->first();
    }

    private function customerByNormalizedNit(int $businessId, string $docNumber): ?Customer
    {
        return $this->customerByNormalizedFiscalIdentity($businessId, CustomerIdentity::NIT, $docNumber);
    }

    private function customerByNormalizedFiscalIdentity(int $businessId, string $docType, string $docNumber): ?Customer
    {
        $normalized = CustomerIdentity::normalizeDocument($docType, $docNumber) ?? '';

        if ($normalized === '') {
            return null;
        }

        return Customer::query()
            ->where('business_id', $businessId)
            ->where(function ($query) use ($docType) {
                $query->where('doc_type', $docType);

                if ($docType === CustomerIdentity::NIT) {
                    $query->orWhereNull('doc_type');
                }
            })
            ->whereRaw("UPPER(REPLACE(REPLACE(doc_number, '-', ''), ' ', '')) = ?", [$normalized])
            ->first();
    }

    private function isFinalConsumerSaleData(?array $customerData, ?Customer $customer, array $snapshot = []): bool
    {
        $values = [
            $customerData['doc_type'] ?? null,
            $customerData['doc_number'] ?? null,
            $snapshot['customer_doc_type'] ?? null,
            $snapshot['customer_doc_number'] ?? null,
            $customer?->doc_type,
            $customer?->doc_number,
        ];

        foreach ($values as $value) {
            if ($this->normalizeDocument($value) === 'CF') {
                return true;
            }
        }

        return (bool) ($customerData['consumidor_final'] ?? false)
            || (bool) ($customer?->is_final_consumer);
    }

    private function isFinalConsumerModel(Customer $customer): bool
    {
        return (bool) $customer->is_final_consumer
            || strtoupper((string) $customer->doc_type) === 'CF'
            || strtoupper((string) $customer->doc_number) === 'CF'
            || (int) $customer->id === 1;
    }

    private function assertGuatemalaFelCancellationIsSafe(Sale $sale): void
    {
        if (strtoupper((string) $sale->business?->country) !== 'GT') {
            return;
        }

        $document = $sale->electronicDocument;
        $hasCertifiedFelEvidence = filled($sale->fel_uuid)
            || $sale->certification_status === 'certified'
            || $document?->status === 'certified';

        if (! $hasCertifiedFelEvidence) {
            return;
        }

        if (! $document || $document->status !== 'certified') {
            throw ValidationException::withMessages([
                'sale' => 'No se puede anular localmente una venta FEL sin un documento certificado verificable.',
            ]);
        }

        if (! (bool) config('digifact.cancel_invoice_enabled', false)) {
            throw ValidationException::withMessages([
                'sale' => 'La anulación de facturas FEL certificadas está temporalmente bloqueada hasta validar el contrato Digifact en TEST.',
            ]);
        }
    }

    private function hasCertifiedGuatemalaFelDocument(Sale $sale): bool
    {
        return strtoupper((string) $sale->business?->country) === 'GT'
            && $sale->electronicDocument?->status === 'certified';
    }

    private function userCanCancelSale(Request $request, Sale $sale): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        if (! Permissions::userHas($user, Permissions::SALES_CANCEL)) {
            return false;
        }

        return (int) $sale->business_id === (int) currentBusinessId();
    }

    private function userCanViewFelDocuments(Request $request): bool
    {
        return Permissions::canViewFelDocuments($request->user());
    }

    private function authorizeFelDocumentAccess(Request $request, bool $allowSignedUrl = false): void
    {
        if ($allowSignedUrl && $request->hasValidSignature()) {
            return;
        }

        abort_unless($this->userCanViewFelDocuments($request), 403, 'No tienes permisos para ver documentos FEL.');
    }

    private function paymentDetails(string $method, array $details): array
    {
        $allowed = match ($method) {
            'card' => ['authorization'],
            'transfer' => ['bank', 'transfer_reference'],
            'check' => ['bank', 'check_number'],
            'mercadopago' => ['mercadopago_reference'],
            default => [],
        };

        return collect($details)
            ->only($allowed)
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn ($value) => $value !== '')
            ->all();
    }

    private function paymentReference(string $method, array $details, ?string $fallback = null): ?string
    {
        $reference = match ($method) {
            'card' => $details['authorization'] ?? null,
            'transfer' => $details['transfer_reference'] ?? null,
            'check' => $details['check_number'] ?? null,
            'mercadopago' => $details['mercadopago_reference'] ?? null,
            default => $fallback,
        };

        $reference = trim((string) ($reference ?? $fallback ?? ''));

        return $reference !== '' ? $reference : null;
    }

    private function normalizeDocument(?string $value): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', trim((string) $value)));
    }

    private function isValidCuit(string $value): bool
    {
        if (! preg_match('/^\d{11}$/', $value)) {
            return false;
        }

        $multipliers = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;

        foreach ($multipliers as $index => $multiplier) {
            $sum += (int) $value[$index] * $multiplier;
        }

        $check = 11 - ($sum % 11);
        $check = $check === 11 ? 0 : ($check === 10 ? 9 : $check);

        return $check === (int) $value[10];
    }

    private function safeFilename(?string $value): string
    {
        $filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $value);

        return $filename !== '' ? $filename : 'factura';
    }

}
