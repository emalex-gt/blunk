<?php

use App\Models\Permission;
use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = Permission::query()->whereIn('key', Permissions::supplierPayablesOperationalKeys())->pluck('id')->all();
        Role::query()->where('key', 'owner')->eachById(fn (Role $role) => $role->permissions()->syncWithoutDetaching($permissions));
    }

    public function down(): void
    {
        // An existing owner may already have received these permissions manually.
    }
};
