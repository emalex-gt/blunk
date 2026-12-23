<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NavigationFeatureVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_guest_shared_props_include_disabled_feature_flags(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('features.enable_credit_sales', false)
                ->where('features.enable_credit_reservations', false)
                ->where('features.credit_collections_available', false)
                ->where('features.payment_confirmations_report_enabled', false)
                ->where('features.reserve_stock_on_credit_reservations', false)
                ->where('features.fel_enabled', false));
    }

    public function test_credit_sales_disabled_preserves_authorized_access_to_existing_receivables(): void
    {
        [$user] = $this->tenantUser([
            'credits',
            'pos',
        ], [
            'enable_credit_sales' => false,
            'enable_credit_reservations' => true,
            'reserve_stock_on_credit_reservations' => true,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('features.enable_credit_sales', false)
                ->where('features.enable_credit_reservations', true)
                ->where('features.reserve_stock_on_credit_reservations', true));

        $this->actingAs($user)
            ->get(route('credits.accounts.index'))
            ->assertOk();

        $unprivileged = User::factory()->create(['business_id' => $user->business_id, 'role' => 'cashier']);
        Permissions::assignRole($unprivileged, 'cashier');
        $this->actingAs($unprivileged)->get(route('credits.accounts.index'))
            ->assertForbidden();
    }

    public function test_credit_sales_and_reservations_are_independent_across_tenants(): void
    {
        foreach ([[true, true], [false, true], [true, false], [false, false]] as [$sales, $reservations]) {
            [$user, $business] = $this->tenantUser(['credits', 'pos'], [
                'enable_credit_sales' => $sales,
                'enable_credit_reservations' => $reservations,
                'reserve_stock_on_credit_reservations' => true,
            ]);

            $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Dashboard')
                    ->where('current_business_id', $business->id)
                    ->where('features.enable_credit_sales', $sales)
                    ->where('features.enable_credit_reservations', $reservations)
                    ->where('features.reserve_stock_on_credit_reservations', $reservations)
                    ->where('features.credit_collections_available', $sales));

            $this->getJson(route('credits.payments.customers'))->assertStatus($sales ? 200 : 403);
            $this->postJson(route('credits.receipts.store'))->assertUnprocessable()
                ->assertJsonValidationErrors($reservations ? 'idempotency_key' : 'document_type')
                ->assertJsonMissingValidationErrors($reservations ? 'document_type' : 'idempotency_key');
        }
    }

    public function test_owner_cannot_switch_tenant_using_the_designated_admin_id(): void
    {
        [, $home] = $this->tenantUser(['reports'], []);
        [, $other] = $this->tenantUser(['credits'], ['enable_credit_sales' => true]);
        $settings = ['business_id' => $home->id, 'role' => 'owner', 'is_super_admin' => false, 'is_active' => true];
        $user = User::query()->find(1);
        if ($user) {
            $user->forceFill($settings)->save();
        } else {
            $user = User::factory()->create(['id' => 1] + $settings);
        }

        $this->actingAs($user)->post(route('tenant.switch'), ['business_id' => $other->id])->assertForbidden();
        $this->withSession(['active_business_id' => $other->id])->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('current_business_id', $home->id)
                ->where('available_businesses', null)->where('features.enable_credit_sales', false));
        $this->get(route('super-admin.tenants.index'))->assertForbidden();

        $user->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($user)->get(route('super-admin.tenants.index'))->assertOk();
        $this->get(route('reports.confirmations'))->assertForbidden();
        $this->post(route('tenant.switch'), ['business_id' => $other->id])->assertRedirect()
            ->assertSessionHas('active_business_id', $other->id);
    }

    public function test_credit_switches_do_not_enable_a_disabled_module_for_the_owner(): void
    {
        [$user] = $this->tenantUser(['pos'], ['enable_credit_sales' => true, 'enable_credit_reservations' => true]);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.enable_credit_sales', false)
                ->where('features.enable_credit_reservations', false)->where('features.credit_collections_available', false));
        $this->get(route('credits.accounts.index'))->assertForbidden();
        $this->getJson(route('credits.payments.customers'))->assertForbidden();
        $this->postJson(route('credits.receipts.store'))->assertForbidden();
    }

    public function test_reserve_stock_setting_alone_does_not_enable_reservation_feature(): void
    {
        [$user] = $this->tenantUser(['credits'], [
            'enable_credit_sales' => false,
            'enable_credit_reservations' => false,
            'reserve_stock_on_credit_reservations' => true,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('features.enable_credit_sales', false)
                ->where('features.enable_credit_reservations', false)
                ->where('features.reserve_stock_on_credit_reservations', false));

        $this->actingAs($user)
            ->post(route('credits.receipts.store'), [])
            ->assertSessionHasErrors('document_type');
    }

    public function test_tenant_navigation_source_uses_feature_flags_and_excludes_fel_reconciliation(): void
    {
        $source = file_get_contents(resource_path('js/Layouts/AuthenticatedLayout.tsx'));

        $this->assertStringContainsString("creditSalesEnabled && can('credits.accounts.view')", $source);
        $this->assertStringContainsString("creditSalesEnabled && (can('credits.payments.view') || can('credits.payments.create'))", $source);
        $this->assertStringContainsString('creditReservationsEnabled && canViewCredits', $source);
        $this->assertStringContainsString("features.credit_collections_available && can('credits.payments.create')", $source);
        $this->assertStringContainsString("features.payment_confirmations_report_enabled && can('reports.confirmations.view')", $source);
        $this->assertStringNotContainsString("route('fel.reconciliation.index')", $source);
    }

    public function test_tenant_navigation_source_requires_the_route_permissions_for_each_operational_item(): void
    {
        $source = file_get_contents(resource_path('js/Layouts/AuthenticatedLayout.tsx'));

        $this->assertStringContainsString("hasModule('pos') && can('pos.view')", $source);
        $this->assertStringContainsString("hasModule('inventory') && can('products.view')", $source);
        $this->assertStringContainsString("hasModule('customers') && can('customers.view')", $source);
        $this->assertStringContainsString("can('users.view')", $source);
        $this->assertStringContainsString("hasModule('inventory') && can('price_lists.view')", $source);
        $this->assertStringContainsString("hasModule('purchases') && can('purchases.view')", $source);
        $this->assertStringContainsString("hasModule('inventory') && can('inventory.view')", $source);
        $this->assertStringContainsString("branchesEnabled && activeBranch && can('inventory.transfers.view')", $source);
        $this->assertStringContainsString("hasModule('cash_register') && can('cash_register.view')", $source);
        $this->assertStringNotContainsString('canManageUsers', $source);
        $this->assertStringContainsString('const managementActive = managementItems.some((item) => item.active);', $source);
        $this->assertStringContainsString('const reportsActive = reportItems.some((item) => item.active);', $source);
    }

    private function tenantUser(array $modules, array $settings): array
    {
        Permissions::syncDefaults();

        $business = Business::query()->create([
            'name' => 'Navigation Tenant',
            'slug' => 'navigation-tenant-'.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);

        TenantSetting::query()->create(array_merge([
            'business_id' => $business->id,
            'use_product_images' => true,
            'max_users' => 10,
            'use_branches' => false,
            'products_shared_across_branches' => true,
            'pricing_scope' => 'global',
            'allow_manual_price' => false,
            'remember_last_customer_product_price' => false,
            'enable_credit_sales' => false,
            'enable_credit_reservations' => false,
            'reserve_stock_on_credit_reservations' => true,
            'allow_negative_stock' => false,
            'allow_receipts' => true,
            'allow_invoices' => false,
        ], $settings));

        foreach ($modules as $module) {
            TenantModule::query()->create([
                'business_id' => $business->id,
                'module' => $module,
                'is_enabled' => true,
                'enabled_at' => now(),
            ]);
        }

        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'owner',
            'is_super_admin' => false,
            'is_active' => true,
        ]);
        Permissions::assignRole($user, 'owner');

        return [$user, $business];
    }
}
