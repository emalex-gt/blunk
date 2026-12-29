<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Models\ManualBillingAdjustment;
use App\Models\ManualBillingControl;
use App\Services\SupplierPayablesService;
use App\Services\PaymentConfirmationService;
use App\Models\MaintenanceAnnouncement;
use App\Services\BranchAccessService;
use App\Support\BranchInventory;
use App\Support\Credits;
use App\Models\TenantFelSetting;
use App\Models\TenantSetting;
use Illuminate\Http\Request;
use App\Support\Currency;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return array_merge(parent::share($request), [
                'auth' => [
                    'user' => null,
                    'permissions' => [],
                ],
                'current_business_id' => null,
                'current_business' => null,
                'available_businesses' => null,
                'business' => null,
                'tenant_settings' => null,
                'fel_settings' => null,
                'currency_format' => Currency::forCountry('GT'),
                'subscription_status' => null,
                'enabled_modules' => [],
                'features' => $this->guestFeatures(),
                'branches_enabled' => false,
                'branch_can_switch' => false,
                'active_branch' => null,
                'branches' => [],
                'navigation_brand' => [
                    'name' => null,
                    'logo_url' => null,
                    'subtitle' => 'Blunk v2.0',
                ],
                'use_product_images' => true,
                'maintenance_announcement' => null,
                'flash' => [
                    'success' => fn () => $request->session()->get('success'),
                    'created_product_id' => fn () => $request->session()->get('created_product_id'),
                    'receipt_sale_id' => fn () => $request->session()->get('receipt_sale_id'),
                    'fel_print_sale_id' => fn () => $request->session()->get('fel_print_sale_id'),
                    'fel_print_url' => fn () => $request->session()->get('fel_print_url'),
                    'fel_success_message' => fn () => $request->session()->get('fel_success_message'),
                    'warning' => fn () => $request->session()->get('warning'),
                    'fiscal_intent_id' => fn () => $request->session()->get('fiscal_intent_id'),
                    'provisional_receipt_url' => fn () => $request->session()->get('provisional_receipt_url'),
                    'credit_print_url' => fn () => $request->session()->get('credit_print_url'),
                    'credit_receipt_id' => fn () => $request->session()->get('credit_receipt_id'),
                    'credit_payment_print_url' => fn () => $request->session()->get('credit_payment_print_url'),
                    'cash_closing_print_id' => fn () => $request->session()->get('cash_closing_print_id'),
                    'global_preparation_result' => fn () => $request->session()->get('global_preparation_result'),
                    'global_sales_result' => fn () => $request->session()->get('global_sales_result'),
                ],
            ]);
        }

        $businessId = $user ? currentBusinessId() : null;
        $permissions = fn () => once(fn () => $user?->permissions() ?? []);

        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $user
                    ? $user->only('id', 'name', 'email', 'business_id', 'role', 'is_super_admin', 'is_active')
                    : null,
                'permissions' => $permissions,
            ],

            'current_business_id' => fn () => $businessId,

            'current_business' => function () use ($businessId) {
                if (! $businessId) {
                    return null;
                }

                return Business::query()
                    ->select('id', 'name', 'country', 'is_active', 'logo_url')
                    ->find($businessId);
            },

            'available_businesses' => function () use ($user) {
                if ($user?->id !== 1 || ! $user->is_super_admin) {
                    return null;
                }

                return Business::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name']);
            },

            'business' => function () use ($businessId) {
                if (! $businessId) {
                    return null;
                }

                return Business::query()
                    ->select('id', 'name', 'country', 'is_active', 'logo_url')
                    ->find($businessId);
            },

            'tenant_settings' => function () use ($businessId) {
                if (! $businessId) {
                    return null;
                }

                return TenantSetting::query()
                    ->where('business_id', $businessId)
                    ->first();
            },

            'fel_settings' => function () use ($businessId) {
                if (! $businessId) {
                    return null;
                }

                $business = Business::query()->select('id', 'country')->find($businessId);

                if ($business?->country !== 'GT') {
                    return null;
                }

                $settings = TenantFelSetting::query()
                    ->where('business_id', $businessId)
                    ->first();
                $moduleEnabled = module_enabled('fel_gt', $businessId);
                $felEnabled = (bool) ($settings?->enabled);
                $felConfigured = (bool) ($settings?->isConfigured());

                return [
                    'provider' => $settings?->provider ?? 'digifact',
                    'environment' => $settings?->environment ?? 'test',
                    'module_enabled' => $moduleEnabled,
                    'enabled' => $felEnabled,
                    'configured' => $felConfigured,
                    'available' => $moduleEnabled && $felConfigured,
                    'missing_fields' => $settings?->missingConfigurationFields() ?? [],
                ];
            },

            'currency_format' => function () use ($businessId) {
                if (! $businessId) {
                    return Currency::forCountry('GT');
                }

                $country = Business::query()
                    ->whereKey($businessId)
                    ->value('country') ?: 'GT';

                return Currency::forCountry($country);
            },

            'subscription_status' => fn () => $user && $businessId
                ? Business::query()->with('latestSubscription')->find($businessId)?->latestSubscription?->status
                : null,
            'enabled_modules' => fn () => $user && $businessId ? enabled_modules($businessId) : [],
            'features' => fn () => $user && $businessId ? $this->tenantFeatures($businessId, $permissions()) : $this->guestFeatures(),
            'branches_enabled' => fn () => $user && $businessId ? BranchInventory::branchesEnabled($businessId) : false,
            'branch_can_switch' => fn () => $user && $businessId ? BranchInventory::canSwitchBranches($user) : false,
            'active_branch' => function () use ($businessId, $user) {
                if ($this->authorizedBranches($user, $businessId)->isEmpty()) {
                    return null;
                }

                $branch = BranchInventory::activeBranch($businessId);

                return [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                    'logo_url' => $branch->logo_url,
                ];
            },
            'branches' => function () use ($businessId, $user) {
                return $this->authorizedBranches($user, $businessId)
                    ->map(fn ($branch) => [
                        'id' => $branch->id,
                        'name' => $branch->name,
                        'code' => $branch->code,
                    ])
                    ->values();
            },
            'navigation_brand' => function () use ($businessId, $user) {
                if (! $user || ! $businessId) {
                    return [
                        'business_name' => null,
                        'branch_name' => null,
                        'logo_url' => null,
                        'subtitle' => 'Blunk v2.0',
                    ];
                }

                $business = Business::query()
                    ->select('id', 'name', 'logo_url')
                    ->find($businessId);

                if (! $business) {
                    return [
                        'business_name' => null,
                        'branch_name' => null,
                        'logo_url' => null,
                        'subtitle' => 'Blunk v2.0',
                    ];
                }

                $tenantLogo = $business->logo_url
                    ?: TenantSetting::query()
                        ->where('business_id', $businessId)
                        ->value('company_logo_url');

                $branch = $this->authorizedBranches($user, $businessId)->isNotEmpty()
                    ? BranchInventory::activeBranch($businessId)
                    : null;

                return [
                    'business_name' => $business->name,
                    'branch_name' => $branch?->name,
                    'logo_url' => $branch?->logo_url
                                    ?: $tenantLogo
                                    ?: asset('images/blunk-logo.png'),
                    'subtitle' => 'Blunk v2.0',
                ];
            },
            'use_product_images' => fn () => $user && $businessId ? tenantSetting('use_product_images', true) : true,
            'maintenance_announcement' => function () use ($businessId) {
                $announcement = MaintenanceAnnouncement::query()
                    ->visible()
                    ->latest('starts_at')
                    ->first();

                if (! $announcement) {
                    return null;
                }

                return $announcement->publicPayload($businessId ? tenantTimezone($businessId) : 'UTC');
            },
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'created_product_id' => fn () => $request->session()->get('created_product_id'),
                'receipt_sale_id' => fn () => $request->session()->get('receipt_sale_id'),
                'fel_print_sale_id' => fn () => $request->session()->get('fel_print_sale_id'),
                'fel_print_url' => fn () => $request->session()->get('fel_print_url'),
                'fel_success_message' => fn () => $request->session()->get('fel_success_message'),
                'warning' => fn () => $request->session()->get('warning'),
                'fiscal_intent_id' => fn () => $request->session()->get('fiscal_intent_id'),
                'provisional_receipt_url' => fn () => $request->session()->get('provisional_receipt_url'),
                'credit_print_url' => fn () => $request->session()->get('credit_print_url'),
                'credit_receipt_id' => fn () => $request->session()->get('credit_receipt_id'),
                'credit_payment_print_url' => fn () => $request->session()->get('credit_payment_print_url'),
                'cash_closing_print_id' => fn () => $request->session()->get('cash_closing_print_id'),
                'global_preparation_result' => fn () => $request->session()->get('global_preparation_result'),
                'global_sales_result' => fn () => $request->session()->get('global_sales_result'),
            ],
        ]);
    }

    private function authorizedBranches($user, ?int $businessId): \Illuminate\Support\Collection
    {
        if (! $user || ! $businessId || ! BranchInventory::branchesEnabled($businessId)) {
            return collect();
        }

        return app(BranchAccessService::class)->authorizedBranches($user, $businessId);
    }

    /**
     * @return array<string, bool>
     */
    private function guestFeatures(): array
    {
        return [
            'enable_credit_sales' => false,
            'credit_collections_available' => false,
            'supplier_payables_enabled' => false,
            'supplier_payables_readable' => false,
            'manual_billing_control_enabled' => false,
            'manual_billing_readable' => false,
            'payment_confirmations_readable' => false,
            'payment_confirmations_report_enabled' => false,
            'manual_billing_inventory_readable' => false,
            'enable_credit_reservations' => false,
            'reserve_stock_on_credit_reservations' => false,
            'fel_enabled' => false,
            'routes_enabled' => false,
            'reports_enabled' => false,
            'inventory_enabled' => false,
            'branches_enabled' => false,
            'purchases_enabled' => false,
            'cash_register_enabled' => false,
            'pos_enabled' => false,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function tenantFeatures(int $businessId, array $permissions): array
    {
        $modules = enabled_modules($businessId);
        $hasModule = fn (string $module): bool => in_array($module, $modules, true);
        $settings = TenantSetting::query()
            ->where('business_id', $businessId)
            ->first();
        $business = Business::query()
            ->select('id', 'country')
            ->find($businessId);
        $felSettings = $business?->country === 'GT'
            ? TenantFelSetting::query()->where('business_id', $businessId)->first()
            : null;

        $creditReservationsEnabled = $hasModule('credits') && (bool) ($settings?->enable_credit_reservations);
        $confirmations = app(PaymentConfirmationService::class);
        $country = $business?->country ?? 'GT';
        $manualBillingEnabled = $hasModule('pos') && (bool) $settings?->manual_billing_control_enabled;
        $manualBillingReadable = $manualBillingEnabled;
        $inventoryOpenings = false;
        if (! $manualBillingReadable && $hasModule('pos') && in_array('manual_billing.view', $permissions, true)) {
            $branch = BranchInventory::branchesEnabled($businessId)
                ? $this->authorizedBranches(auth()->user(), $businessId)
                : collect([BranchInventory::defaultBranch($businessId)]);
            $preferred = (int) (session('active_branch_id') ?: auth()->user()?->current_branch_id);
            $activeBranch = $branch->firstWhere('id', $preferred) ?? $branch->first();
            $branchId = $activeBranch?->id;
            $manualBillingReadable = $branchId && (
                ManualBillingControl::query()->where('business_id', $businessId)->where('branch_id', $branchId)->exists()
                || ManualBillingAdjustment::query()->where('business_id', $businessId)->where('branch_id', $branchId)->exists()
            );
            $inventoryOpenings = ! $manualBillingReadable && $activeBranch
                && app(\App\Services\ManualBillingInventory::class)->openings($activeBranch)->exists();
        }

        return [
            'enable_credit_sales' => $hasModule('credits') && (bool) ($settings?->enable_credit_sales),
            'credit_collections_available' => in_array('credits.payments.create', $permissions, true)
                && Credits::collectionsAvailable($businessId),
            'supplier_payables_enabled' => (bool) ($settings?->supplier_payables_enabled),
            'supplier_payables_readable' => $settings?->supplier_payables_enabled || SupplierPayablesService::readable($businessId),
            'manual_billing_control_enabled' => $manualBillingEnabled,
            'manual_billing_readable' => (bool) $manualBillingReadable,
            'payment_confirmations_readable' => in_array('payment_confirmations.view', $permissions, true)
                && $confirmations->availableForMenu(auth()->user(), $businessId, $country, $settings, $modules),
            'payment_confirmations_report_enabled' => in_array('reports.confirmations.view', $permissions, true)
                && $confirmations->reportAvailable(auth()->user(), $businessId, $country, $settings, $modules),
            'manual_billing_inventory_readable' => $manualBillingReadable || $inventoryOpenings,
            'enable_credit_reservations' => $creditReservationsEnabled,
            'reserve_stock_on_credit_reservations' => $creditReservationsEnabled && (bool) ($settings?->reserve_stock_on_credit_reservations ?? true),
            'fel_enabled' => $hasModule('fel_gt') && (bool) ($felSettings?->enabled) && (bool) ($felSettings?->isConfigured()),
            'routes_enabled' => $hasModule('routes'),
            'reports_enabled' => $hasModule('reports'),
            'inventory_enabled' => $hasModule('inventory'),
            'branches_enabled' => $hasModule('branches'),
            'purchases_enabled' => $hasModule('purchases'),
            'cash_register_enabled' => $hasModule('cash_register'),
            'pos_enabled' => $hasModule('pos'),
        ];
    }
}
