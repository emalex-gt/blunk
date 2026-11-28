<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('permissions')->insertOrIgnore(
            array_map(fn (string $key, string $name): array => [
                'key' => $key, 'name' => $name, 'group' => 'Cuentas por pagar',
                'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
            ], array_keys(Permissions::SUPPLIER_PAYABLES), array_values(Permissions::SUPPLIER_PAYABLES)),
        );
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('key', array_keys(Permissions::SUPPLIER_PAYABLES))->delete();
    }
};
