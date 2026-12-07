<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORIGINS = [
        'route_post_conversion_collections_sale_captured_unique' => ['route_post_conversion_collections', 'sale_id'],
        'route_post_conversion_collections_entry_captured_unique' => ['route_post_conversion_collections', 'route_delivery_batch_pre_sale_id'],
        'route_delivery_collections_sale_captured_unique' => ['route_delivery_collections', 'sale_id'],
        'route_delivery_collections_external_captured_unique' => ['route_delivery_collections', 'route_external_delivery_reconciliation_item_id'],
        'route_delivery_collections_stop_captured_unique' => ['route_delivery_collections', 'route_delivery_stop_id'],
    ];

    public function up(): void
    {
        foreach (['route_post_conversion_collections', 'route_delivery_collections'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->boolean('is_complementary')->default(false));
        }
        $this->replaceIndexes(complements: true);
    }

    public function down(): void
    {
        foreach (['route_post_conversion_collections', 'route_delivery_collections'] as $name) {
            if (DB::table($name)->where('is_complementary', true)->exists()) {
                throw new \RuntimeException('No se puede retirar la trazabilidad de cobros complementarios registrados.');
            }
        }
        $this->replaceIndexes(complements: false);
        foreach (['route_post_conversion_collections', 'route_delivery_collections'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('is_complementary'));
        }
    }

    private function replaceIndexes(bool $complements): void
    {
        $filter = $complements ? ' AND NOT is_complementary' : '';
        foreach (self::ORIGINS as $index => [$table, $column]) {
            DB::statement("DROP INDEX {$index}");
            DB::statement("CREATE UNIQUE INDEX {$index} ON {$table} ({$column}) WHERE status = 'captured'{$filter}");
        }
    }
};
