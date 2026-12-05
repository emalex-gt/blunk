<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemRolePermissionPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Permissions::syncDefaults();
    }

    public function test_system_role_permission_changes_survive_default_sync_and_seeding(): void
    {
        $business = $this->business();
        $superAdmin = User::factory()->create(['is_super_admin' => true, 'role' => 'super_admin']);
        $cashier = Role::query()->whereNull('business_id')->where('key', 'cashier')->firstOrFail();
        $permission = Permission::query()->where('key', Permissions::REPORTS_PROFIT_VIEW)->firstOrFail();
        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_super_admin' => false,
        ]);
        Permissions::assignRole($user, 'cashier');
        Permissions::assignDirectPermissions($user, [Permissions::USERS_VIEW]);

        $this->actingAs($superAdmin)
            ->put(route('super-admin.security.roles.update', $cashier), $this->rolePayload($cashier, [
                ...$cashier->permissions()->pluck('key')->all(),
                $permission->key,
            ]))
            ->assertRedirect();

        $this->assertTrue(Permissions::userHas($user->fresh(), $permission->key));

        Permissions::syncDefaults();
        $this->seed(PermissionSeeder::class);

        $this->assertTrue($cashier->fresh()->permissions()->whereKey($permission->id)->exists());
        $this->assertTrue(Permissions::userHas($user->fresh(), $permission->key));

        $this->actingAs($superAdmin)
            ->put(route('super-admin.security.roles.update', $cashier), $this->rolePayload(
                $cashier->fresh(),
                array_values(array_diff(
                    $cashier->fresh()->permissions()->pluck('key')->all(),
                    [$permission->key],
                )),
            ))
            ->assertRedirect();

        Permissions::syncDefaults();

        $this->assertFalse($cashier->fresh()->permissions()->whereKey($permission->id)->exists());
        $this->assertFalse(Permissions::userHas($user->fresh(), $permission->key));
        $this->assertTrue(Permissions::userHas($user->fresh(), Permissions::USERS_VIEW));
    }

    public function test_backfill_preserves_existing_custom_role_assignments(): void
    {
        $business = $this->business();
        $customRole = Role::query()->create([
            'business_id' => $business->id,
            'key' => 'custom_operations',
            'name' => 'Operaciones personalizadas',
            'is_system' => false,
            'is_active' => true,
        ]);
        $customRole->permissions()->sync(
            Permission::query()->where('key', Permissions::PRODUCTS_VIEW)->pluck('id')->all(),
        );
        $customizedUser = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_super_admin' => false,
        ]);
        $customizedUser->roles()->sync([$customRole->id]);
        $unassignedUser = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_super_admin' => false,
        ]);

        Permissions::backfillUserRoles();

        $this->assertTrue($customizedUser->fresh()->roles()->whereKey($customRole->id)->exists());
        $this->assertFalse($customizedUser->fresh()->roles()->where('key', 'cashier')->exists());
        $this->assertTrue($unassignedUser->fresh()->roles()->where('key', 'cashier')->exists());
    }

    public function test_super_admin_role_permissions_cannot_be_changed_over_http(): void
    {
        $superAdmin = User::factory()->create(['is_super_admin' => true, 'role' => 'super_admin']);
        $role = Role::query()->whereNull('business_id')->where('key', 'super_admin')->firstOrFail();
        $permissionIds = $role->permissions()->pluck('id')->sort()->values()->all();

        $this->actingAs($superAdmin)
            ->put(route('super-admin.security.roles.update', $role), $this->rolePayload($role, []))
            ->assertStatus(422);

        $this->assertSame($permissionIds, $role->fresh()->permissions()->pluck('id')->sort()->values()->all());
    }

    public function test_product_report_permissions_are_catalogued_without_granting_them_to_existing_roles(): void
    {
        $cashier = Role::query()->whereNull('business_id')->where('key', 'cashier')->firstOrFail();
        $permissions = [
            Permissions::REPORTS_PRODUCTS_WITHOUT_COST_VIEW,
            Permissions::REPORTS_ANOMALOUS_PRICES_VIEW,
            Permissions::REPORTS_PRODUCTS_WITHOUT_SALES_VIEW,
        ];

        foreach ($permissions as $permission) {
            $this->assertArrayHasKey($permission, Permissions::catalog());
            $this->assertTrue(Permission::query()->where('key', $permission)->exists());
            $this->assertFalse($cashier->permissions()->where('key', $permission)->exists());
        }

        Permissions::syncDefaults();

        foreach ($permissions as $permission) {
            $this->assertFalse($cashier->fresh()->permissions()->where('key', $permission)->exists());
        }
    }

    public function test_system_owners_inherit_catalog_permissions_without_new_role_assignments(): void
    {
        $business = $this->business();
        $before = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        Permissions::assignRole($before, 'owner');
        $role = $before->roles()->sole();
        $operational = 'payment_confirmations.confirm';
        $role->permissions()->detach(Permission::query()->where('key', $operational)->sole()->id);
        $this->assertFalse($role->permissions()->where('key', $operational)->exists());

        $after = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        Permissions::assignRole($after, 'owner');
        $admin = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        Permissions::assignRole($admin, 'admin');
        $lookalike = Role::query()->create([
            'business_id' => $business->id, 'key' => 'owner', 'name' => 'Propietario', 'is_system' => false, 'is_active' => true,
        ]);
        $custom = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false, 'role' => 'owner']);
        $custom->roles()->attach($lookalike);
        $reserved = array_keys(array_filter(Permissions::catalog(), fn (array $metadata) => ($metadata['scope'] ?? null) === 'super_admin'));
        $this->assertContains('payment_confirmations.configure', $reserved);
        $this->assertContains('supplier_payables.configure', $reserved);
        $this->assertSame([], array_values(array_intersect($reserved, Permissions::defaultRolePermissions()['owner'])));
        foreach ([$before, $after] as $owner) {
            Permissions::assignDirectPermissions($owner, $reserved);
            $this->assertTrue(Permissions::userHas($owner, $operational));
            $this->assertTrue(Permissions::userHas($owner, 'supplier_payables.pay'));
            $this->assertTrue(Permissions::userHas($owner, Permissions::MANUAL_BILLING_OPEN));
            $this->assertTrue(Permissions::userHas($owner, Permissions::ROUTES_REPORTS_SAP_VIEW));
            $this->assertSame([], array_values(array_intersect($reserved, Permissions::forUser($owner))));
        }
        $this->assertFalse(Permissions::userHas($admin, $operational));
        $this->assertFalse(Permissions::userHas($custom, $operational));
        $this->assertFalse(Permissions::userHas($custom, Permissions::MANUAL_BILLING_OPEN));
        $this->assertFalse(Permissions::userHas($custom, Permissions::FUEL_MANAGE_PUMPS));
        $this->assertFalse(Permissions::userHas($custom, Permissions::FUEL_MANAGE_TERMINALS));
    }

    public function test_fuel_administration_requires_explicit_grants_for_global_owner_and_super_admin_after_sync(): void
    {
        $pumps = Permissions::FUEL_MANAGE_PUMPS;
        $terminals = Permissions::FUEL_MANAGE_TERMINALS;
        $fuel = [$pumps, $terminals];
        $owner = User::factory()->create(['business_id' => $this->business()->id, 'is_super_admin' => false]);
        $superAdmin = User::factory()->create(['is_super_admin' => true]);
        Permissions::assignRole($owner, 'owner');
        Permissions::assignRole($superAdmin, 'super_admin');
        $ownerRole = $owner->roles()->sole();
        $superAdminRole = $superAdmin->roles()->sole();

        foreach (Permissions::defaultRolePermissions() as $defaults) {
            $this->assertSame([], array_intersect($fuel, $defaults));
        }
        Permissions::syncDefaults();
        foreach ([$owner, $superAdmin] as $user) {
            $this->assertSame([], array_intersect($fuel, Permissions::forUser($user)));
        }

        $ownerRole->permissions()->attach(Permission::query()->where('key', $pumps)->sole()->id);
        $superAdminRole->permissions()->attach(Permission::query()->where('key', $terminals)->sole()->id);
        $this->assertTrue(Permissions::userHas($owner, $pumps));
        $this->assertFalse(Permissions::userHas($owner, $terminals));
        $this->assertTrue(Permissions::userHas($superAdmin, $terminals));
        $this->assertFalse(Permissions::userHas($superAdmin, $pumps));

        Permissions::assignDirectPermissions($owner, [$terminals]);
        Permissions::assignDirectPermissions($superAdmin, [$pumps]);
        Permissions::syncDefaults();
        Permissions::syncDefaults();

        $this->assertSame([$pumps], $ownerRole->permissions()->whereIn('permissions.key', $fuel)->pluck('permissions.key')->all());
        $this->assertSame([$terminals], $superAdminRole->permissions()->whereIn('permissions.key', $fuel)->pluck('permissions.key')->all());
        foreach ([$owner, $superAdmin] as $user) {
            $this->assertContains($pumps, Permissions::forUser($user));
            $this->assertContains($terminals, Permissions::forUser($user));
        }
    }

    public function test_fel_contingency_permission_remains_explicit_after_synchronizing_roles(): void
    {
        $permission = Permissions::SALES_CANCEL_FEL_CONTINGENCY;
        $business = $this->business();
        $owner = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        $superAdmin = User::factory()->create(['is_super_admin' => true]);
        $cashier = User::factory()->create(['business_id' => $business->id, 'is_super_admin' => false]);
        Permissions::assignRole($owner, 'owner');
        Permissions::assignRole($superAdmin, 'super_admin');
        Permissions::assignRole($cashier, 'cashier');
        foreach ([$owner, $superAdmin, $cashier] as $user) {
            $this->assertFalse(Permissions::userHas($user, $permission));
        }
        $owner->roles()->sole()->permissions()->attach(Permission::query()->where('key', $permission)->sole()->id);
        Permissions::assignDirectPermissions($superAdmin, [$permission]);
        Permissions::syncDefaults();
        $this->assertTrue(Permissions::userHas($owner, $permission));
        $this->assertTrue(Permissions::userHas($superAdmin, $permission));
        $this->assertFalse(Permissions::userHas($cashier, $permission));
        foreach (Permissions::defaultRolePermissions() as $defaults) {
            $this->assertNotContains($permission, $defaults);
        }
    }

    public function test_permission_seeder_restores_operational_permissions_to_the_existing_global_owner(): void
    {
        $owner = Role::query()->whereNull('business_id')->where('key', 'owner')->sole();
        $owner->update(['name' => 'Propietario global']);
        $customOwner = Role::query()->create([
            'business_id' => $this->business()->id, 'key' => 'owner', 'name' => 'Propietario global',
            'is_system' => false, 'is_active' => true,
        ]);
        $operational = Permission::query()->where('key', 'payment_confirmations.confirm')->sole();
        $reserved = Permission::query()->where('key', 'payment_confirmations.configure')->sole();
        $owner->permissions()->detach($operational->id);
        $owner->permissions()->attach($reserved->id);
        $this->assertFalse($owner->permissions()->whereKey($operational->id)->exists());

        $expected = Permissions::defaultRolePermissions()['owner'];
        $this->assertContains($operational->key, $expected);
        $this->assertNotContains($reserved->key, $expected);

        $this->seed(PermissionSeeder::class);
        $this->assertEqualsCanonicalizing($expected, $owner->permissions()->pluck('key')->all());

        $this->seed(PermissionSeeder::class);
        $this->assertEqualsCanonicalizing($expected, $owner->permissions()->pluck('key')->all());
        $this->assertFalse($customOwner->permissions()->exists());
    }

    private function business(): Business
    {
        return Business::query()->create([
            'name' => 'Tenant roles '.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);
    }

    private function rolePayload(Role $role, array $permissions): array
    {
        return [
            'scope' => $role->business_id ? 'tenant' : 'global',
            'business_id' => $role->business_id,
            'key' => $role->key,
            'name' => $role->name,
            'is_active' => $role->is_active,
            'permissions' => $permissions,
        ];
    }
}
