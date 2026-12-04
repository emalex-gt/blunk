<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            throw new \RuntimeException('La tabla permissions de Blunk todavía no existe.');
        }

        $key = Permissions::FUEL_MANAGE_TERMINALS;
        DB::table('permissions')->updateOrInsert(
            ['key' => $key],
            Permissions::catalog()[$key] + ['is_system' => true, 'updated_at' => now()],
        );
    }

    public function down(): void
    {
        // Preserve the permission and any explicit assignments.
    }
};
