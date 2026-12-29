<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Brand;
use App\Models\BranchProductPrice;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\ProductLocation;
use App\Models\ProductPrice;
use App\Models\StockReservation;
use App\Models\StockMovement;
use App\Support\BranchInventory;
use App\Support\Credits;
use App\Support\IdempotencyService;
use App\Support\Inventory\ProductQuantityPolicy;
use App\Support\PriceLists;
use App\Support\ProductSupplierCostHistory;
use App\Support\Permissions;
use App\Support\StockAvailability;
use Cloudinary\Cloudinary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ProductController extends Controller
{
    private const PRODUCT_CODE_REQUIRED_MESSAGE = 'Debes ingresar código o código de barras.';
    private const PRODUCT_CODE_DUPLICATE_MESSAGE = 'Ya existe un producto con este código.';
    private const PRODUCT_BARCODE_DUPLICATE_MESSAGE = 'Ya existe un producto con este código de barras.';
    private const PRODUCT_CODE_DUPLICATE_WARNING = 'Ya existe otro producto con este código. Revisa las coincidencias antes de guardar.';
    private const PRODUCT_BARCODE_DUPLICATE_WARNING = 'Ya existe otro producto con este código de barras. Revisa las coincidencias antes de guardar.';
    private const PRODUCT_CODE_MATCHES_BARCODE_WARNING = 'El código ingresado coincide con el código de barras de otro producto. Revisa si ya existe.';
    private const PRODUCT_BARCODE_MATCHES_CODE_WARNING = 'El código de barras ingresado coincide con el código de otro producto. Revisa si ya existe.';

    public function index(Request $request): Response
    {
        $businessId = currentBusinessId();
        $canManageProducts = Permissions::userHas($request->user(), Permissions::PRODUCTS_CREATE)
            || Permissions::userHas($request->user(), Permissions::PRODUCTS_UPDATE);
        $canViewCosts = $canManageProducts
            || Permissions::userHas($request->user(), Permissions::REPORTS_PROFIT_VIEW);
        $canViewSupplierCostHistory = Permissions::userHas($request->user(), Permissions::REPORTS_PURCHASE_COST_HISTORY_VIEW);
        $search = $request->string('search')->toString();
        $perPage = in_array($request->integer('per_page', 25), [25, 50, 100], true)
            ? $request->integer('per_page', 25)
            : 25;
        $categoryId = $request->integer('category_id') ?: null;
        $brandId = $request->integer('brand_id') ?: null;
        $locationId = $request->integer('location_id') ?: null;
        $createdProductId = $request->integer('created_product_id') ?: null;
        $status = $request->string('status')->toString();

        $products = Product::query()
            ->where('business_id', $businessId)
            ->select([
                'id',
                'business_id',
                'category_id',
                'brand_id',
                'location_id',
                'name',
                'code',
                'barcode',
                'sale_price',
                'stock',
                'min_stock',
                'allow_decimal_quantity',
                'requires_manual_billing_control',
                'location',
                'is_active',
                'image_url',
                'image_public_id',
                'created_at',
            ])
            ->when($canViewCosts, fn ($query) => $query->addSelect('cost_price'))
            ->with([
                'category:id,name',
                'brand:id,name',
                'productLocation:id,name',
                'prices' => fn ($query) => $query
                    ->where('business_id', $businessId)
                    ->where('is_active', true)
                    ->select(['id', 'business_id', 'product_id', 'price_type_id', 'price']),
            ])
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'ilike', "%{$search}%")
                        ->orWhere('code', 'ilike', "%{$search}%")
                        ->orWhere('barcode', 'ilike', "%{$search}%")
                        ->orWhere('location', 'ilike', "%{$search}%")
                        ->orWhereHas('category', fn ($query) => $query->where('name', 'ilike', "%{$search}%"))
                        ->orWhereHas('productLocation', fn ($query) => $query->where('name', 'ilike', "%{$search}%"))
                        ->orWhereHas('brand', fn ($query) => $query->where('name', 'ilike', "%{$search}%"));
                });
            })
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->when($brandId, fn ($query) => $query->where('brand_id', $brandId))
            ->when($locationId, fn ($query) => $query->where('location_id', $locationId))
            ->when($createdProductId, fn ($query) => $query->whereKey($createdProductId))
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
        $activeBranch = BranchInventory::activeBranch($businessId);
        $pageProducts = $products->getCollection();
        BranchInventory::applyBranchStockAndPrices($pageProducts, $businessId, $activeBranch->id);
        PriceLists::applyBranchPricesToProducts($pageProducts, $businessId, $activeBranch->id);
        if ($canViewCosts) {
            $pageProducts->each(fn (Product $product) => $product->setAttribute('cost_price', $product->getRawOriginal('cost_price')));
        }

        if ($canViewSupplierCostHistory) {
            $supplierCostHistory = ProductSupplierCostHistory::forProducts(
                $businessId,
                $pageProducts->pluck('id')->all(),
            );

            $pageProducts->each(function (Product $product) use ($supplierCostHistory) {
                $product->setAttribute('supplier_cost_history', $supplierCostHistory->get($product->id, collect())->values());
            });
        }
        $products->setCollection($pageProducts);

        return Inertia::render('Products/Index', [
            'products' => $products,
            'priceTypes' => PriceLists::active($businessId)->values(),
            'pricingScope' => BranchInventory::pricingScope($businessId),
            'activeBranch' => BranchInventory::pricingScope($businessId) === 'branch' ? [
                'id' => $activeBranch->id,
                'name' => $activeBranch->name,
            ] : null,
            'categories' => Category::query()
                ->where('business_id', $businessId)
                ->orderBy('name')
                ->get(['id', 'name']),
            'brands' => Brand::query()
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'locations' => ProductLocation::query()
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
            'filters' => [
                'search' => $search,
                'category_id' => $categoryId,
                'brand_id' => $brandId,
                'location_id' => $locationId,
                'created_product_id' => $createdProductId,
                'status' => in_array($status, ['active', 'inactive'], true) ? $status : '',
                'per_page' => $perPage,
            ],
        ]);
    }

    public function checkIdentity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'ignore_product_id' => ['nullable', 'integer'],
        ]);

        $issues = $this->productIdentityIssues(
            $this->normalizeProductCode($data['code'] ?? null),
            $this->normalizeProductCode($data['barcode'] ?? null),
            isset($data['ignore_product_id']) ? (int) $data['ignore_product_id'] : null,
        );

        return response()->json([
            'errors' => (object) $issues['errors'],
            'warnings' => (object) $issues['warnings'],
            'matches' => $issues['matches'],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $idempotencyKey = (string) $request->validate([
            'idempotency_key' => ['required', 'uuid'],
        ])['idempotency_key'];
        $businessId = currentBusinessId();
        $branch = BranchInventory::activeBranch($businessId);
        $idempotencyPayload = $this->productIdempotencyPayload($request);
        $idempotency = app(IdempotencyService::class);

        $replayed = $idempotency->replayCompleted(
            $businessId,
            $branch->id,
            $request->user()->id,
            'product_create',
            $idempotencyKey,
            $idempotencyPayload,
        );
        if ($replayed) {
            return $this->productCreatedResponse($replayed->resultId);
        }

        $data = $this->validatedProduct($request);
        $categoryName = $data['category_name'] ?? null;
        $brandNameProvided = array_key_exists('brand_name', $data);
        $brandName = $data['brand_name'] ?? null;
        $brandId = isset($data['brand_id']) ? (int) $data['brand_id'] : null;
        $locationNameProvided = array_key_exists('location_name', $data);
        $locationName = $data['location_name'] ?? ($data['location'] ?? null);
        unset($data['category_name'], $data['brand_name'], $data['brand_id'], $data['location_name'], $data['image'], $data['idempotency_key']);
        $data['business_id'] = $businessId;
        $useProductImages = tenantSetting('use_product_images', true);

        $result = $idempotency->run(
            $businessId,
            $branch->id,
            $request->user()->id,
            'product_create',
            $idempotencyKey,
            $idempotencyPayload,
            function () use ($request, $data, $categoryName, $brandName, $brandId, $brandNameProvided, $locationName, $locationNameProvided, $useProductImages, $businessId, $branch): int {
                return DB::transaction(function () use ($request, $data, $categoryName, $brandName, $brandId, $brandNameProvided, $locationName, $locationNameProvided, $useProductImages, $businessId, $branch): int {
                    $data['category_id'] = $this->resolveCategoryId(
                        $businessId,
                        $categoryName,
                    );
                    $data['brand_id'] = $this->resolveBrandIdByName(
                        $businessId,
                        $brandName,
                        $brandId,
                        $brandNameProvided,
                    );
                    [$data['location_id'], $data['location']] = $this->resolveProductLocationByName(
                        $businessId,
                        $locationName,
                        $locationNameProvided || filled($locationName),
                    );

                    if ($useProductImages && $request->hasFile('image')) {
                        $data = [
                            ...$data,
                            ...$this->uploadProductImage($request),
                        ];
                    }

                    $prices = $data['prices'] ?? [];
                    unset($data['prices']);

                    $product = Product::create($data);
                    $this->syncProductPrices($product, $prices, (float) $product->sale_price, $branch->id);
                    BranchInventory::adjust($product, $branch->id, $product->stock);

                    if (ProductQuantityPolicy::compare($product->stock, '0') > 0) {
                        StockMovement::create([
                            'business_id' => $businessId,
                            'branch_id' => $branch->id,
                            'product_id' => $product->id,
                            'type' => 'initial',
                            'quantity' => $product->stock,
                            'note' => stockMovementNote('initial'),
                            'created_by' => $request->user()->id,
                        ]);
                    }

                    return $product->id;
                });
            },
            'product',
        );

        return $this->productCreatedResponse($result->resultId);
    }

    private function productCreatedResponse(int $productId): RedirectResponse
    {
        return redirect()->route('products.index', ['created_product_id' => $productId])
            ->with('success', 'Producto creado correctamente.')
            ->with('created_product_id', $productId);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        abort_unless($product->business_id === currentBusinessId(), 403);
        $useProductImages = tenantSetting('use_product_images', true);

        DB::transaction(function () use ($request, $product, $useProductImages) {
            Credits::lockInventoryConfiguration((int) $product->business_id);

            if ($request->has('requires_manual_billing_control')) {
                $product = Product::query()->where('business_id', $product->business_id)
                    ->lockForUpdate()->findOrFail($product->id);
            }

            $data = $this->validatedProduct($request, $product);
            $prices = $data['prices'] ?? [];
            $categoryName = $data['category_name'] ?? null;
            $brandNameProvided = array_key_exists('brand_name', $data);
            $brandName = $data['brand_name'] ?? null;
            $brandId = isset($data['brand_id']) ? (int) $data['brand_id'] : null;
            $locationNameProvided = array_key_exists('location_name', $data);
            $locationName = $data['location_name'] ?? ($data['location'] ?? null);
            unset($data['category_name'], $data['brand_name'], $data['brand_id'], $data['location_name'], $data['image'], $data['prices']);
            $branch = BranchInventory::activeBranch(currentBusinessId());
            $oldStock = ProductQuantityPolicy::signed(BranchInventory::stockMap(currentBusinessId(), [$product->id], $branch->id)[$product->id] ?? 0);
            $oldImagePublicId = $product->image_public_id;
            $data['category_id'] = $this->resolveCategoryId(
                currentBusinessId(),
                $categoryName,
            );
            $data['brand_id'] = $this->resolveBrandIdByName(
                currentBusinessId(),
                $brandName,
                $brandId,
                $brandNameProvided,
            );
            [$data['location_id'], $data['location']] = $this->resolveProductLocationByName(
                currentBusinessId(),
                $locationName,
                $locationNameProvided || filled($locationName),
            );

            if ($useProductImages && $request->hasFile('image')) {
                $data = [
                    ...$data,
                    ...$this->uploadProductImage($request),
                ];
            }

            $targetStock = $data['stock'] ?? $oldStock;
            $salePrice = (float) ($data['sale_price'] ?? $product->sale_price);
            unset($data['stock']);
            if (BranchInventory::pricingScope(currentBusinessId()) === 'branch') {
                unset($data['sale_price']);
            }
            $product->update($data);
            $this->syncProductPrices($product, $prices, $salePrice, $branch->id);
            [$previousStock, $newStock] = BranchInventory::adjust($product, $branch->id, $targetStock);

            if ($useProductImages && $request->hasFile('image') && $oldImagePublicId) {
                try {
                    $cloudinary = $this->cloudinaryClient();
                    $cloudinary->uploadApi()->destroy($oldImagePublicId);
                } catch (\Throwable $exception) {
                    Log::warning('Cloudinary product image deletion failed', [
                        'product_id' => $product->id,
                        'business_id' => currentBusinessId(),
                        'public_id' => $oldImagePublicId,
                        'exception_message' => $exception->getMessage(),
                    ]);
                }
            }

            $difference = ProductQuantityPolicy::subtract($newStock, $previousStock);

            if (ProductQuantityPolicy::compare($difference, '0') !== 0) {
                StockMovement::create([
                    'business_id' => currentBusinessId(),
                    'branch_id' => $branch->id,
                    'product_id' => $product->id,
                    'type' => 'manual',
                    'quantity' => $difference,
                    'note' => stockMovementNote('adjustment'),
                    'created_by' => $request->user()->id,
                ]);
            }
        });

        return back()->with('success', 'Producto actualizado.');
    }

    public function stockHistory(Request $request, Product $product): Response
    {
        abort_unless($product->business_id === currentBusinessId(), 403);
        $businessId = currentBusinessId();
        $activeBranch = BranchInventory::activeBranch($businessId);
        $filters = $request->validate(['cutoff_date' => ['nullable', 'date_format:Y-m-d']]);
        $cutoffDate = $filters['cutoff_date'] ?? null;
        $timezone = tenantTimezone($businessId);
        $stockBreakdown = $cutoffDate === null
            ? StockAvailability::getBreakdownForProducts($businessId, $activeBranch->id, [$product->id])->get($product->id, [])
            : null;

        $query = StockMovement::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $activeBranch->id)
            ->where('product_id', $product->id)
            ->with(['createdBy:id,name', 'user:id,name'])
            ->latest('created_at')->orderByDesc('id');

        if ($cutoffDate !== null) {
            $exclusiveEnd = Carbon::createFromFormat('!Y-m-d', $cutoffDate, $timezone)->addDay()->utc();
            $query->where('created_at', '<', $exclusiveEnd)
                ->select('stock_movements.*')
                ->selectRaw('FIRST_VALUE(new_stock) OVER (ORDER BY created_at DESC, id DESC) AS cutoff_stock');
        }
        $movements = $query->paginate(25)->withQueryString();
        $snapshotStock = $movements->getCollection()->first()?->getAttribute('cutoff_stock');
        if ($cutoffDate !== null) {
            $movements->getCollection()->each(fn (StockMovement $movement) => $movement->offsetUnset('cutoff_stock'));
        }

        return Inertia::render('Products/StockHistory', [
            'product' => [
                ...$product->only([
                'id',
                'name',
                'code',
                'barcode',
                'location',
                'image_url',
                ]),
                'stock' => $stockBreakdown === null ? null : ProductQuantityPolicy::signed($stockBreakdown['physical_stock'] ?? 0),
                'reserved_stock' => $stockBreakdown === null ? null : ProductQuantityPolicy::canonical($stockBreakdown['reserved_total'] ?? 0),
                'available_stock' => $stockBreakdown === null ? null : ProductQuantityPolicy::signed($stockBreakdown['available_stock'] ?? 0),
                'branch' => [
                    'id' => $activeBranch->id,
                    'name' => $activeBranch->name,
                ],
            ],
            'movements' => $movements,
            'cutoff_date' => $cutoffDate,
            'cutoff_stock' => $snapshotStock === null ? null : ProductQuantityPolicy::signed($snapshotStock),
            'timezone' => $timezone,
            'can_view_reservations' => Permissions::userHas($request->user(), Permissions::INVENTORY_VIEW)
                || Permissions::userHas($request->user(), Permissions::REPORTS_INVENTORY_VIEW),
        ]);
    }

    public function reservations(Request $request, Product $product): JsonResponse
    {
        $businessId = currentBusinessId();
        abort_unless((int) $product->business_id === $businessId, 403);

        $activeBranch = BranchInventory::activeBranch($businessId);

        return response()->json(StockAvailability::explainProductReservations(
            $businessId,
            (int) $activeBranch->id,
            $product,
        ));
    }

    private function validatedProduct(Request $request, ?Product $product = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'cost_price' => ['required', 'numeric', 'decimal:0,5', 'min:0'],
            'sale_price' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
            'stock' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            'min_stock' => ['required', 'numeric', 'decimal:0,4', 'min:0'],
            'allow_decimal_quantity' => ['sometimes', 'boolean'],
            'requires_manual_billing_control' => ['sometimes', 'boolean'],
            'location' => ['nullable', 'string', 'max:255'],
            'location_name' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'category_name' => ['nullable', 'string', 'max:255'],
            'brand_id' => ['nullable', 'integer'],
            'brand_name' => ['nullable', 'string', 'max:255'],
            'prices' => ['nullable', 'array'],
            'prices.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
        ];

        if (tenantSetting('use_product_images', true)) {
            $rules['image'] = ['nullable', 'image', 'max:5120'];
        }

        $data = $request->validate($rules, [
            'name.required' => 'El nombre es obligatorio.',
            'requires_manual_billing_control.boolean' => 'Indica si el producto requiere control manual de facturación.',
            'image.max' => 'La imagen no debe superar los 5MB después de comprimirse.',
        ]);
        $data['code'] = $this->normalizeProductCode($data['code'] ?? null);
        $data['barcode'] = $this->normalizeProductCode($data['barcode'] ?? null);
        if (array_key_exists('brand_name', $data)) {
            $data['brand_name'] = $this->normalizeCatalogName($data['brand_name']);
        }

        if (array_key_exists('location_name', $data)) {
            $data['location_name'] = $this->normalizeCatalogName($data['location_name']);
        }

        if (array_key_exists('location', $data)) {
            $data['location'] = $this->normalizeCatalogName($data['location']);
        }
        $data['brand_id'] = $data['brand_id'] ?? null;
        $data['allow_decimal_quantity'] = (bool) ($data['allow_decimal_quantity'] ?? $product?->allow_decimal_quantity ?? false);
        $currentControl = (bool) $product?->requires_manual_billing_control;
        $requestedControl = (bool) ($data['requires_manual_billing_control'] ?? $currentControl);
        if ($requestedControl !== $currentControl
            && (! module_enabled('pos') || ! tenantSetting('manual_billing_control_enabled', false))) {
            throw ValidationException::withMessages([
                'requires_manual_billing_control' => 'El control manual de facturación no está habilitado para este negocio.',
            ]);
        }
        if ($product && $requestedControl === $currentControl) {
            unset($data['requires_manual_billing_control']);
        } else {
            $data['requires_manual_billing_control'] = $requestedControl;
        }

        $quantityProduct = new Product(['allow_decimal_quantity' => $data['allow_decimal_quantity']]);
        $data['stock'] = ProductQuantityPolicy::absolute($quantityProduct, $data['stock']);
        $data['min_stock'] = ProductQuantityPolicy::absolute($quantityProduct, $data['min_stock']);

        if ($product?->allow_decimal_quantity && ! $data['allow_decimal_quantity'] && $this->hasActiveFractionalQuantity($product)) {
            throw ValidationException::withMessages([
                'allow_decimal_quantity' => 'No puedes desactivar cantidades decimales mientras existan existencias o reservas fraccionarias. Regulariza esas cantidades primero.',
            ]);
        }

        if ($data['code'] === null && $data['barcode'] === null) {
            throw ValidationException::withMessages([
                'code' => self::PRODUCT_CODE_REQUIRED_MESSAGE,
                'barcode' => self::PRODUCT_CODE_REQUIRED_MESSAGE,
            ]);
        }

        $identityIssues = $this->productIdentityIssues($data['code'] ?? null, $data['barcode'] ?? null, $product?->id);

        if ($identityIssues['errors'] !== []) {
            throw ValidationException::withMessages($identityIssues['errors']);
        }

        return $data;
    }

    private function hasActiveFractionalQuantity(Product $product): bool
    {
        return ProductBranchStock::query()
            ->where('business_id', $product->business_id)
            ->where('product_id', $product->id)
            ->whereRaw('stock <> trunc(stock)')
            ->exists()
            || StockReservation::query()
                ->where('business_id', $product->business_id)
                ->where('product_id', $product->id)
                ->where('status', 'active')
                ->whereRaw('quantity <> trunc(quantity)')
                ->exists()
            || Product::query()
                ->whereKey($product->id)
                ->where(fn ($query) => $query
                    ->whereRaw('stock <> trunc(stock)')
                    ->orWhereRaw('min_stock <> trunc(min_stock)'))
                ->exists();
    }

    private function productIdempotencyPayload(Request $request): array
    {
        $imagePath = $request->file('image')?->getRealPath();

        return [
            ...$request->except(['idempotency_key', 'image']),
            'image_sha256' => is_string($imagePath) && is_file($imagePath)
                ? hash_file('sha256', $imagePath)
                : null,
        ];
    }

    private function normalizeProductCode(?string $value): ?string
    {
        $normalized = preg_replace('/\s+/', ' ', trim((string) $value));

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeCatalogName(?string $value): ?string
    {
        $normalized = preg_replace('/\s+/', ' ', trim((string) $value));

        return $normalized === '' ? null : $normalized;
    }

    private function productIdentityIssues(?string $code, ?string $barcode, ?int $ignoreProductId = null): array
    {
        $errors = [];
        $warnings = [];
        $matches = collect();
        $allowDuplicateCodes = tenantSetting('allow_duplicate_product_codes', false);
        $allowDuplicateBarcodes = tenantSetting('allow_duplicate_product_barcodes', false);

        if ($code === null && $barcode === null) {
            return [
                'errors' => [
                    'code' => self::PRODUCT_CODE_REQUIRED_MESSAGE,
                    'barcode' => self::PRODUCT_CODE_REQUIRED_MESSAGE,
                ],
                'warnings' => [],
                'matches' => [],
            ];
        }

        if ($code !== null) {
            $codeDuplicates = $this->productsMatchingIdentityColumn('code', $code, $ignoreProductId);

            if ($codeDuplicates->isNotEmpty()) {
                if ($allowDuplicateCodes) {
                    $warnings['code'] = self::PRODUCT_CODE_DUPLICATE_WARNING;
                } else {
                    $errors['code'] = self::PRODUCT_CODE_DUPLICATE_MESSAGE;
                }
                $matches = $matches->merge($codeDuplicates);
            }

            $barcodeMatches = $this->productsMatchingIdentityColumn('barcode', $code, $ignoreProductId);

            if ($barcodeMatches->isNotEmpty()) {
                if (! isset($warnings['code'])) {
                    $warnings['code'] = self::PRODUCT_CODE_MATCHES_BARCODE_WARNING;
                }
                $matches = $matches->merge($barcodeMatches);
            }
        }

        if ($barcode !== null) {
            $barcodeDuplicates = $this->productsMatchingIdentityColumn('barcode', $barcode, $ignoreProductId);

            if ($barcodeDuplicates->isNotEmpty()) {
                if ($allowDuplicateBarcodes) {
                    $warnings['barcode'] = self::PRODUCT_BARCODE_DUPLICATE_WARNING;
                } else {
                    $errors['barcode'] = self::PRODUCT_BARCODE_DUPLICATE_MESSAGE;
                }
                $matches = $matches->merge($barcodeDuplicates);
            }

            $codeMatches = $this->productsMatchingIdentityColumn('code', $barcode, $ignoreProductId);

            if ($codeMatches->isNotEmpty()) {
                if (! isset($warnings['barcode'])) {
                    $warnings['barcode'] = self::PRODUCT_BARCODE_MATCHES_CODE_WARNING;
                }
                $matches = $matches->merge($codeMatches);
            }
        }

        return [
            'errors' => $errors,
            'warnings' => $warnings,
            'matches' => $matches
                ->unique('id')
                ->values()
                ->map(fn (Product $product) => $this->productIdentityMatchPayload($product))
                ->all(),
        ];
    }

    private function productsMatchingIdentityColumn(string $column, string $value, ?int $ignoreProductId = null)
    {
        abort_unless(in_array($column, ['code', 'barcode'], true), 500);

        $normalized = mb_strtoupper($value);
        $normalizedColumn = "UPPER(REPLACE(REPLACE(REPLACE(TRIM({$column}), '  ', ' '), '  ', ' '), '  ', ' '))";

        return Product::query()
            ->where('business_id', currentBusinessId())
            ->when($ignoreProductId, fn ($query) => $query->whereKeyNot($ignoreProductId))
            ->whereNotNull($column)
            ->whereRaw("{$normalizedColumn} = ?", [$normalized])
            ->with('category:id,name')
            ->limit(10)
            ->get(['id', 'business_id', 'category_id', 'name', 'code', 'barcode', 'stock', 'location', 'sale_price', 'image_url'])
            ->filter(fn (Product $existing) => mb_strtoupper($this->normalizeProductCode($existing->{$column}) ?? '') === $normalized)
            ->values();
    }

    private function productIdentityMatchPayload(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'code' => $product->code,
            'barcode' => $product->barcode,
            'category' => $product->category?->name,
            'stock' => $product->stock,
            'location' => $product->location,
            'price' => $product->sale_price,
            'image_url' => $product->image_url,
        ];
    }

    private function syncProductPrices(Product $product, array $prices, ?float $defaultSalePrice = null, ?int $branchId = null): void
    {
        $default = PriceLists::ensureDefaultPriceType((int) $product->business_id);
        $salePrice = round((float) ($defaultSalePrice ?? $product->sale_price), 2);
        $businessId = (int) $product->business_id;

        ProductPrice::query()->updateOrCreate(
            [
                'business_id' => $businessId,
                'product_id' => $product->id,
                'price_type_id' => $default->id,
            ],
            [
                'price' => $salePrice,
                'is_active' => true,
            ],
        );

        if (BranchInventory::pricingScope($businessId) === 'branch') {
            $branchId ??= BranchInventory::activeBranch($businessId)->id;

            BranchProductPrice::query()->updateOrCreate(
                [
                    'business_id' => $businessId,
                    'branch_id' => $branchId,
                    'product_id' => $product->id,
                    'price_type_id' => $default->id,
                ],
                [
                    'price' => $salePrice,
                    'is_active' => true,
                ],
            );
        }

        unset($prices[$default->id], $prices[(string) $default->id]);

        PriceLists::updatePricesForProduct($product, $prices, $branchId);
    }

    private function resolveCategoryId(int $businessId, ?string $categoryName): ?int
    {
        $categoryName = $this->normalizeCatalogName($categoryName);

        if ($categoryName === null) {
            return null;
        }

        $category = Category::query()
            ->where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [strtolower($categoryName)])
            ->first();

        if ($category) {
            return $category->id;
        }

        return Category::create([
            'business_id' => $businessId,
            'name' => $categoryName,
        ])->id;
    }

    private function resolveBrandIdByName(int $businessId, ?string $brandName, ?int $brandId = null, bool $brandNameProvided = true): ?int
    {
        if (! $brandNameProvided) {
            if (! $brandId) {
                return null;
            }

            return Brand::query()
                ->where('business_id', $businessId)
                ->where('is_active', true)
                ->findOrFail($brandId)
                ->id;
        }

        if ($brandName === null) {
            return null;
        }

        $brand = Brand::query()
            ->where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($brandName)])
            ->first();

        if ($brand) {
            if (! $brand->is_active) {
                $brand->update(['is_active' => true]);
            }

            return $brand->id;
        }

        return Brand::query()->create([
            'business_id' => $businessId,
            'name' => $brandName,
            'is_active' => true,
        ])->id;
    }

    private function resolveProductLocationByName(int $businessId, ?string $locationName, bool $locationNameProvided = true): array
    {
        if (! $locationNameProvided || $locationName === null) {
            return [null, null];
        }

        $location = ProductLocation::query()
            ->where('business_id', $businessId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($locationName)])
            ->first();

        if ($location) {
            if (! $location->is_active) {
                $location->update(['is_active' => true]);
            }

            return [$location->id, $location->name];
        }

        $location = ProductLocation::query()->create([
            'business_id' => $businessId,
            'name' => $locationName,
            'is_active' => true,
        ]);

        return [$location->id, $location->name];
    }

    private function uploadProductImage(Request $request): array
    {
        $file = $request->file('image');
        $businessId = currentBusinessId();
        $folder = "businesses/{$businessId}/products";
        $tempFilePath = null;

        try {
            if (! $file || ! $file->isValid()) {
                throw new RuntimeException('Invalid uploaded image.');
            }

            $tempDir = storage_path('app/tmp/cloudinary');

            if (! is_dir($tempDir)) {
                mkdir($tempDir, 0775, true);
            }

            Log::info('Cloudinary temp folder check', [
                'exists' => is_dir($tempDir),
                'is_writable' => is_writable($tempDir),
            ]);

            $extension = $file->getClientOriginalExtension() ?: 'jpg';
            $tempFileName = 'product_'.$businessId.'_'.uniqid('', true).'.'.$extension;
            $tempFilePath = $tempDir.DIRECTORY_SEPARATOR.$tempFileName;

            if (! copy($file->getPathname(), $tempFilePath)) {
                throw new RuntimeException('Could not copy uploaded image to temp folder.');
            }

            if (! file_exists($tempFilePath) || ! is_readable($tempFilePath)) {
                throw new RuntimeException('Cloudinary temp image is not readable.');
            }

            Log::info('Uploading product image to Cloudinary', [
                'business_id' => currentBusinessId(),
                'user_id' => $request->user()->id,
                'has_cloudinary_cloud_url' => filled(config('cloudinary.cloud_url')),
                'folder' => $folder,
                'original_name' => $file?->getClientOriginalName(),
                'mime_type' => $file?->getMimeType(),
                'size_bytes' => $file?->getSize(),
            ]);

            Log::info('Cloudinary temp file copied', [
                'path_exists' => file_exists($tempFilePath),
                'is_readable' => is_readable($tempFilePath),
                'size_bytes' => filesize($tempFilePath),
            ]);

            $cloudinary = $this->cloudinaryClient();

            $result = $cloudinary->uploadApi()->upload(
                $tempFilePath,
                [
                    'folder' => $folder,
                    'resource_type' => 'image',
                ]
            );

            $imageUrl = $result['secure_url'] ?? null;
            $publicId = $result['public_id'] ?? null;

            if (! $imageUrl || ! $publicId) {
                throw new RuntimeException('Cloudinary did not return secure_url or public_id.');
            }

            Log::info('Cloudinary product image upload response', [
                'business_id' => currentBusinessId(),
                'has_secure_url' => filled($imageUrl),
                'has_public_id' => filled($publicId),
                'bytes' => $result['bytes'] ?? null,
                'format' => $result['format'] ?? null,
            ]);
        } catch (\Throwable $exception) {
            Log::error('Cloudinary product image upload failed', [
                'business_id' => currentBusinessId(),
                'user_id' => $request->user()->id,
                'has_cloudinary_cloud_url' => filled(config('cloudinary.cloud_url')),
                'folder' => $folder,
                'original_name' => $file?->getClientOriginalName(),
                'size_bytes' => $file?->getSize(),
                'exception_message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            throw ValidationException::withMessages([
                'image' => 'No se pudo subir la imagen',
            ]);
        } finally {
            if ($tempFilePath && file_exists($tempFilePath)) {
                @unlink($tempFilePath);
            }
        }

        return [
            'image_url' => $imageUrl,
            'image_public_id' => $publicId,
        ];
    }

    private function cloudinaryClient(): Cloudinary
    {
        $cloudUrl = config('cloudinary.cloud_url') ?: env('CLOUDINARY_URL');

        if (! $cloudUrl) {
            throw new RuntimeException('CLOUDINARY_URL is not configured.');
        }

        return new Cloudinary($cloudUrl);
    }
}
