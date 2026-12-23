<?php

namespace App\Http\Controllers;

use App\Models\TenantSetting;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Support\BranchInventory;
use App\Support\OperationsLog;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TenantUserController extends Controller
{
    public function index(Request $request): Response
    {
        $businessId = currentBusinessId();
        Permissions::syncDefaults();
        $actor = $request->user();
        $resetScope = $this->passwordResetScope($actor);
        $settings = TenantSetting::query()->firstOrCreate(
            ['business_id' => $businessId],
            ['use_product_images' => true, 'max_users' => 1],
        );

        $users = User::query()
            ->where('business_id', $businessId)
            ->where('is_super_admin', false)
            ->with(['currentBranch:id,name,code', 'branchAccesses:business_id,user_id,branch_id'])
            ->when($resetScope !== null, fn ($query) => $query->with(['roles.permissions', 'directPermissions']))
            ->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'business_id', 'name', 'email', 'role', 'is_active', 'is_super_admin', 'current_branch_id', 'all_branches_access']);

        $resetUserIds = $resetScope === null ? [] : $users
            ->filter(fn (User $target) => $this->canResetPassword($actor, $target, $resetScope))
            ->values()
            ->modelKeys();
        $users->each(fn (User $target) => $target->unsetRelation('roles')->unsetRelation('directPermissions'));

        return Inertia::render('Users/Index', [
            'users' => $users,
            'limits' => [
                'active_users' => $users->where('is_active', true)->count(),
                'max_users' => $settings->max_users,
            ],
            'roles' => $this->assignableRoles(),
            'password_reset_user_ids' => $resetUserIds,
            'password_max_bytes' => $this->passwordMaxBytes(),
            'role_options' => $this->roleOptions(),
            'branches_enabled' => BranchInventory::branchesEnabled($businessId),
            'branches' => BranchInventory::branchOptions($businessId),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Permissions::userHas($request->user(), Permissions::USERS_CREATE), 403);
        abort_unless(Permissions::userHas($request->user(), Permissions::USERS_ASSIGN_ROLES), 403);

        $businessId = currentBusinessId();
        $branchesEnabled = BranchInventory::branchesEnabled($businessId);
        $branches = BranchInventory::branchOptions($businessId);
        $this->ensureUserLimitAllowsCreate($businessId);

        $data = $request->validate($this->rules($request, $businessId, $branchesEnabled, $branches->count()));
        $branchAssignment = $this->branchAssignment($data, $branches, $branchesEnabled);

        $user = User::create([
            'business_id' => $businessId,
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'password' => $data['password'],
            'is_super_admin' => false,
            'is_active' => true,
            'current_branch_id' => $branchAssignment['current_branch_id'],
        ]);
        Permissions::assignRole($user, $data['role']);

        $this->persistBranchAccess($user, $branchAssignment);

        return back()->with('success', 'Usuario creado.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        abort_unless(Permissions::userHas($request->user(), Permissions::USERS_UPDATE), 403);
        abort_unless(Permissions::userHas($request->user(), Permissions::USERS_ASSIGN_ROLES), 403);

        $this->authorizeTenantUser($request, $user);
        $isOwner = $this->isOwnerAccount($user->loadMissing('roles'));
        abort_if($isOwner && ! Permissions::userHas($request->user(), Permissions::USERS_RESET_PASSWORD), 403);
        $businessId = currentBusinessId();
        $branchesEnabled = BranchInventory::branchesEnabled($businessId);
        $branches = BranchInventory::branchOptions($businessId);

        $data = $request->validate($this->rules($request, $businessId, $branchesEnabled, $branches->count(), $user));
        $branchAssignment = $this->branchAssignment($data, $branches, $branchesEnabled);

        if ($user->id === $request->user()->id && ! $data['is_active']) {
            throw ValidationException::withMessages([
                'is_active' => 'No puedes desactivar tu propio usuario.',
            ]);
        }

        if ($user->role === 'owner' && $data['role'] !== 'owner') {
            $this->ensureAnotherActiveOwnerExists($businessId, $user->id);
        }

        if ($user->role === 'owner' && ! $data['is_active']) {
            $this->ensureAnotherActiveOwnerExists($businessId, $user->id);
        }

        if (! $user->is_active && $data['is_active']) {
            $this->ensureUserLimitAllowsCreate($businessId);
        }

        $user->update([
            'name' => $data['name'],
            'role' => $data['role'],
            'is_active' => $data['is_active'],
            'current_branch_id' => $branchAssignment['current_branch_id'],
        ]);
        if (! $isOwner) {
            Permissions::assignRole($user, $data['role']);
        }
        $this->persistBranchAccess($user, $branchAssignment);

        return back()->with('success', 'Usuario actualizado.');
    }

    private function rules(Request $request, int $businessId, bool $branchesEnabled, int $branchCount, ?User $user = null): array
    {
        $creating = $user === null;

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => $creating ? ['required', 'email', 'max:255', 'unique:users,email'] : ['nullable', 'email', 'max:255'],
            'role' => ['required', Rule::in($user && $this->isOwnerAccount($user) ? [$user->role] : $this->assignableRoles())],
            'password' => $creating ? ['required', 'string', 'min:8', 'confirmed'] : ['nullable', 'string', 'min:8'],
            'password_confirmation' => $creating ? ['required'] : ['nullable'],
            'is_active' => $creating ? ['nullable', 'boolean'] : ['required', 'boolean'],
            'current_branch_id' => [
                'nullable',
                Rule::excludeIf($branchCount === 1),
                Rule::requiredIf($branchCount > 1),
                'integer',
                Rule::exists('branches', 'id')
                    ->where('business_id', $businessId)
                    ->where('is_active', true),
            ],
            'branch_access_mode' => [
                'nullable',
                Rule::excludeIf(! $branchesEnabled || $branchCount === 1),
                Rule::requiredIf($branchesEnabled && $branchCount > 1),
                Rule::in(['all', 'selected']),
            ],
            'branch_ids' => [
                'nullable',
                Rule::excludeIf(! $branchesEnabled || $branchCount === 1),
                Rule::requiredIf($branchesEnabled && $branchCount > 1 && $request->input('branch_access_mode') === 'selected'),
                'array',
                'min:1',
            ],
            'branch_ids.*' => [
                Rule::excludeIf(! $branchesEnabled || $branchCount === 1),
                'integer',
                'distinct',
                Rule::exists('branches', 'id')
                    ->where('business_id', $businessId)
                    ->where('is_active', true),
            ],
        ];
    }

    private function branchAssignment(array $data, Collection $branches, bool $branchesEnabled): array
    {
        if ($branches->count() === 1) {
            $branchId = (int) $branches->first()->id;

            return [
                'current_branch_id' => $branchId,
                'all_branches_access' => false,
                'branch_ids' => [$branchId],
            ];
        }

        $currentBranchId = (int) ($data['current_branch_id'] ?? 0);
        abort_unless($branches->contains('id', $currentBranchId), 422);

        if (! $branchesEnabled) {
            return [
                'current_branch_id' => $currentBranchId,
                'all_branches_access' => false,
                'branch_ids' => [$currentBranchId],
            ];
        }

        $allBranchesAccess = ($data['branch_access_mode'] ?? null) === 'all';
        $branchIds = collect($data['branch_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();

        if (! $allBranchesAccess && ! in_array($currentBranchId, $branchIds, true)) {
            throw ValidationException::withMessages([
                'current_branch_id' => 'La sucursal asignada debe estar dentro de las sucursales seleccionadas.',
            ]);
        }

        return [
            'current_branch_id' => $currentBranchId,
            'all_branches_access' => $allBranchesAccess,
            'branch_ids' => $branchIds,
        ];
    }

    private function persistBranchAccess(User $user, array $branchAssignment): void
    {
        app(BranchAccessService::class)->replaceAccess(
            $user,
            $branchAssignment['all_branches_access'],
            $branchAssignment['branch_ids'],
            $branchAssignment['current_branch_id'],
        );
    }

    public function toggleActive(Request $request, User $user): RedirectResponse
    {
        $this->authorizeTenantUser($request, $user);
        $requiredPermission = $user->is_active ? Permissions::USERS_DELETE : Permissions::USERS_UPDATE;

        abort_unless(Permissions::userHas($request->user(), $requiredPermission), 403);

        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages([
                'user' => 'No puedes desactivar tu propio usuario.',
            ]);
        }

        if ($user->is_active && $user->role === 'owner') {
            $this->ensureAnotherActiveOwnerExists(currentBusinessId(), $user->id);
        }

        if (! $user->is_active) {
            $this->ensureUserLimitAllowsCreate(currentBusinessId());
        }

        $newStatus = ! $user->is_active;
        $user->update(['is_active' => $newStatus]);

        return back()->with('success', $newStatus ? 'Usuario activado.' : 'Usuario desactivado.');
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $this->authorizeTenantUser($request, $user);
        $actorId = $request->user()->id;
        $businessId = $user->business_id;

        DB::transaction(function () use ($request, $user, $actorId): void {
            $users = User::query()->whereKey([$actorId, $user->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actorId);
            $target = $users->get($user->id);
            abort_unless($actor && $target, 404);
            $scope = $this->passwordResetScope($actor);
            abort_unless($scope !== null && $this->canResetPassword($actor, $target->load([
                'roles.permissions', 'directPermissions', 'branchAccesses',
            ]), $scope), 403);

            $maxBytes = $this->passwordMaxBytes();
            $data = $request->validate([
                'password' => [
                    'bail', 'required', 'string', PasswordRule::defaults(), 'confirmed',
                    static function (string $attribute, string $value, \Closure $fail) use ($maxBytes): void {
                        if (str_contains($value, "\0")) {
                            $fail('La contraseña contiene un carácter no válido.');
                        } elseif ($maxBytes !== null && strlen($value) > $maxBytes) {
                            $fail("La contraseña no puede superar {$maxBytes} bytes.");
                        }
                    },
                ],
            ]);

            $target->forceFill([
                'password' => Hash::make($data['password']),
                'remember_token' => null,
            ])->save();
            Password::broker()->deleteToken($target);

            // Revoke mobile sign-ins while preserving trusted device credentials.
            $mobileTokens = $target->tokens()->where('name', 'like', 'blunk-fuel:%')->get(['id', 'abilities']);
            $target->tokens()->whereKey($mobileTokens->reject(fn ($token) => $token->can('fuel:automatic'))->modelKeys())->delete();

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $target->id)->delete();
            }
        });

        OperationsLog::bestEffort(fn () => Log::notice('users.password.reset', [
            'actor_id' => $actorId,
            'target_user_id' => $user->id,
            'business_id' => $businessId,
            'reset_at' => now()->toIso8601String(),
        ]));

        return back()->with('success', 'Contraseña actualizada.');
    }

    private function passwordResetScope(User $actor): ?array
    {
        $permissions = Permissions::forUser($actor);
        if (! $actor->is_active || $actor->is_super_admin || $actor->business_id !== currentBusinessId()
            || ! in_array(Permissions::USERS_RESET_PASSWORD, $permissions, true)) {
            return null;
        }

        return [
            'permissions' => $permissions,
            'branches' => app(BranchAccessService::class)->authorizedBranches($actor, $actor->business_id)->modelKeys(),
        ];
    }

    private function canResetPassword(User $actor, User $target, array $scope): bool
    {
        if ($target->id === $actor->id || $target->business_id !== $actor->business_id || $target->is_super_admin
            || $target->role === 'super_admin' || $this->isOwnerAccount($target)
            || $target->roles->contains('key', 'super_admin') || $scope['branches'] === []
            || ($target->all_branches_access && ! $actor->all_branches_access)) {
            return false;
        }

        $branches = $target->branchAccesses->pluck('branch_id')->push($target->current_branch_id)->filter()->unique();
        if (! $target->all_branches_access && ($branches->isEmpty() || $branches->diff($scope['branches'])->isNotEmpty())) {
            return false;
        }

        $permissions = $target->roles->flatMap(fn ($role) => $role->permissions->pluck('key'))
            ->merge($target->directPermissions->pluck('key'));

        return $permissions->diff($scope['permissions'])->isEmpty();
    }

    private function isOwnerAccount(User $user): bool
    {
        return $user->role === 'owner' || $user->roles->contains('key', 'owner');
    }

    private function passwordMaxBytes(): ?int
    {
        return config('hashing.driver') === 'bcrypt' ? min(72, (int) (config('hashing.bcrypt.limit') ?: 72)) : null;
    }

    private function authorizeTenantUser(Request $request, User $user): void
    {
        abort_unless($user->business_id === currentBusinessId(), 404);
        abort_if($user->is_super_admin, 403);
    }

    private function ensureUserLimitAllowsCreate(int $businessId): void
    {
        $settings = TenantSetting::query()->firstOrCreate(
            ['business_id' => $businessId],
            ['use_product_images' => true, 'max_users' => 1],
        );

        $activeUsers = User::query()
            ->where('business_id', $businessId)
            ->where('is_super_admin', false)
            ->where('is_active', true)
            ->count();

        if ($activeUsers >= $settings->max_users) {
            throw ValidationException::withMessages([
                'users' => 'Has alcanzado el límite de usuarios permitidos para tu plan.',
            ]);
        }
    }

    private function ensureAnotherActiveOwnerExists(int $businessId, int $excludedUserId): void
    {
        $hasAnotherOwner = User::query()
            ->where('business_id', $businessId)
            ->where('role', 'owner')
            ->where('is_active', true)
            ->whereKeyNot($excludedUserId)
            ->exists();

        if (! $hasAnotherOwner) {
            throw ValidationException::withMessages([
                'role' => 'Debe quedar al menos un propietario activo.',
            ]);
        }
    }

    private function roleOptions(): array
    {
        $labels = Permissions::roleLabels();

        return collect($this->assignableRoles())
            ->map(fn (string $key) => [
                'key' => $key,
                'name' => $labels[$key] ?? $key,
            ])
            ->values()
            ->all();
    }

    private function assignableRoles(): array
    {
        return array_values(array_diff(Permissions::assignableTenantRoles(), ['owner']));
    }

}
