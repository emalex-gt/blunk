<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantUserPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'Una-clave-nueva-348';

    public function test_owner_resets_password_without_email_and_revokes_recovery_credentials(): void
    {
        [$owner, $target] = $this->users();
        Notification::fake();
        Log::spy();
        $target->forceFill(['remember_token' => 'previous-remember-token'])->save();
        $recovery = Password::broker()->createToken($target);
        $otherRecovery = Password::broker()->createToken($owner);

        $response = $this->actingAs($owner)->from(route('users.index'))
            ->put(route('users.password', $target), $this->payload())
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success', 'Contraseña actualizada.')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');

        $response->assertDontSee(self::NEW_PASSWORD);
        $target->refresh();
        $this->assertNotSame(self::NEW_PASSWORD, $target->password);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $target->password));
        $this->assertFalse(Hash::check('password', $target->password));
        $this->assertNull($target->remember_token);
        $this->assertFalse(Password::broker()->tokenExists($target, $recovery));
        $this->assertTrue(Password::broker()->tokenExists($owner, $otherRecovery));
        Notification::assertNothingSent();
        Log::shouldHaveReceived('notice')->once()->withArgs(function (string $event, array $context) use ($owner, $target) {
            return $event === 'users.password.reset'
                && $context === [
                    'actor_id' => $owner->id,
                    'target_user_id' => $target->id,
                    'business_id' => $owner->business_id,
                    'reset_at' => $context['reset_at'],
                ];
        });

        $this->post(route('logout'));
        $this->post(route('login'), ['email' => $target->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('login'), ['email' => $target->email, 'password' => self::NEW_PASSWORD])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($target);
    }

    public function test_invalid_passwords_leave_credentials_unchanged_and_do_not_flash_passwords(): void
    {
        [$owner, $target] = $this->users();
        config(['hashing.driver' => 'bcrypt']);
        $original = $target->password;
        $this->actingAs($owner)->from(route('users.index'));

        foreach ([
            $this->payload('short'),
            ['password' => self::NEW_PASSWORD, 'password_confirmation' => 'incorrect-confirmation'],
            $this->payload(str_repeat('á', 37)),
        ] as $payload) {
            $this->put(route('users.password', $target), $payload)
                ->assertSessionHasErrors('password')
                ->assertSessionMissing('_old_input.password')
                ->assertSessionMissing('_old_input.password_confirmation')
                ->assertDontSee($payload['password']);
            $this->assertSame($original, $target->fresh()->password);
        }
    }

    public function test_only_system_owner_receives_the_permission_and_tenant_assignments_cannot_grant_it(): void
    {
        [$owner, $target, $branch] = $this->users();
        $admin = $this->user($owner->business_id, $branch, 'admin');
        $permission = Permission::query()->where('key', Permissions::USERS_RESET_PASSWORD)->firstOrFail();
        $systemOwner = Role::query()->whereNull('business_id')->where('key', 'owner')->firstOrFail();
        $this->assertTrue($systemOwner->permissions()->whereKey($permission->id)->exists());
        $this->assertTrue($admin->hasPermission(Permissions::USERS_UPDATE));
        $this->assertFalse($admin->hasPermission(Permissions::USERS_RESET_PASSWORD));
        $this->assertTrue($owner->hasPermission(Permissions::USERS_RESET_PASSWORD));
        $this->actingAs($target)->put(route('users.password', $owner), $this->payload())->assertForbidden();

        foreach ([$target, $owner] as $user) {
            $this->actingAs($admin)->put(route('users.password', $user), $this->payload())->assertForbidden();
        }
        $this->from(route('users.index'))->put(route('users.update', $admin), [
            'name' => $admin->name, 'role' => 'owner', 'is_active' => true,
        ])->assertSessionHasErrors('role');
        $this->post(route('users.store'), [
            'name' => 'Cuenta sintética', 'email' => 'new-owner@example.test', 'role' => 'owner',
            ...$this->payload(),
        ])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'new-owner@example.test']);
        $this->assertSame('admin', $admin->fresh()->role);

        $customRole = Role::query()->create([
            'key' => 'owner', 'name' => 'Propietario local', 'business_id' => $owner->business_id,
            'is_active' => true, 'is_system' => false,
        ]);
        $customRole->permissions()->attach($permission);
        $admin->roles()->attach($customRole);
        $admin->directPermissions()->attach($permission);
        $admin->forceFill(['role' => 'owner'])->save();
        $this->assertFalse($admin->hasPermission(Permissions::USERS_RESET_PASSWORD));
        $this->put(route('users.password', $target), $this->payload())->assertForbidden();
    }

    public function test_reset_action_and_endpoint_enforce_privileged_targets_and_branch_and_tenant_scope(): void
    {
        [$owner, $target, $branch] = $this->users();
        [, $foreignTarget] = $this->users();
        $otherOwner = $this->user($owner->business_id, $branch, 'owner');
        $otherOwner->forceFill(['role' => 'cashier'])->save();
        $platformUser = $this->user($owner->business_id, $branch, 'cashier');
        $platformUser->forceFill(['is_super_admin' => true])->save();
        $privileged = $this->user($owner->business_id, $branch, 'cashier');
        $privileged->directPermissions()->attach(Permission::query()->where('key', Permissions::FUEL_MANAGE_PUMPS)->firstOrFail());
        $otherBranch = Branch::query()->create([
            'business_id' => $owner->business_id, 'name' => 'Otra sucursal', 'code' => 'SECOND', 'is_active' => true,
        ]);
        $crossBranch = $this->user($owner->business_id, $branch, 'cashier');
        $crossBranch->branchAccesses()->create(['business_id' => $owner->business_id, 'branch_id' => $otherBranch->id]);
        $owner->forceFill(['all_branches_access' => false])->save();

        $this->withoutVite()->actingAs($owner)->get(route('users.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Users/Index')
                ->where('password_reset_user_ids', [$target->id]));

        foreach ([$owner, $otherOwner, $platformUser, $privileged, $crossBranch] as $denied) {
            $original = $denied->password;
            $this->put(route('users.password', $denied), $this->payload())->assertForbidden();
            $this->assertSame($original, $denied->fresh()->password);
        }
        $this->put(route('users.password', $foreignTarget), $this->payload())->assertNotFound();
        $this->actingAs($platformUser)->put(route('users.password', $target), $this->payload())->assertForbidden();
    }

    public function test_reset_removes_target_database_sessions_and_personal_mobile_tokens_only(): void
    {
        config(['session.driver' => 'database']);
        [$owner, $target] = $this->users();
        foreach (['target-session-a' => $target->id, 'target-session-b' => $target->id, 'owner-session' => $owner->id] as $id => $userId) {
            DB::table(config('session.table'))->insert([
                'id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => now()->timestamp,
            ]);
        }
        $mobile = $target->createToken('blunk-fuel:personal', ['fuel:read']);
        $trusted = $target->createToken('blunk-fuel:trusted', ['fuel:automatic']);
        $otherMobile = $owner->createToken('blunk-fuel:personal', ['fuel:read']);
        $this->actingAs($owner)->put(route('users.password', $target), $this->payload())->assertSessionHasNoErrors();

        $this->assertDatabaseMissing(config('session.table'), ['user_id' => $target->id]);
        $this->assertDatabaseHas(config('session.table'), ['id' => 'owner-session']);
        $this->assertModelMissing($mobile->accessToken);
        $this->assertModelExists($trusted->accessToken);
        $this->assertModelExists($otherMobile->accessToken);
        auth()->forgetGuards();
        $this->withToken($mobile->plainTextToken)->postJson('/api/fuel/v1/auth/logout')->assertUnauthorized();
    }

    private function users(): array
    {
        Permissions::syncDefaults();
        $business = Business::query()->create([
            'name' => 'Negocio de prueba', 'slug' => uniqid('password-'), 'country' => 'GT',
            'currency' => 'GTQ', 'is_active' => true,
        ]);
        TenantSetting::query()->create(['business_id' => $business->id, 'max_users' => 20]);
        $branch = BranchInventory::defaultBranchForBusiness($business);

        return [$this->user($business->id, $branch, 'owner'), $this->user($business->id, $branch, 'cashier'), $branch];
    }

    private function user(int $businessId, Branch $branch, string $role): User
    {
        $user = User::factory()->create([
            'business_id' => $businessId, 'current_branch_id' => $branch->id,
            'is_active' => true, 'all_branches_access' => false,
        ]);
        Permissions::assignRole($user, $role);
        $user->branchAccesses()->create(['business_id' => $businessId, 'branch_id' => $branch->id]);

        return $user;
    }

    private function payload(string $password = self::NEW_PASSWORD): array
    {
        return ['password' => $password, 'password_confirmation' => $password];
    }
}
