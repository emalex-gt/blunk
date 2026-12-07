<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const NAME = 'validate_route_post_conversion_collection_integrity';

    public function up(): void
    {
        Schema::table('route_post_conversion_collection_reversals', function (Blueprint $table) {
            $table->foreignId('applied_sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->decimal('amount_paid_before', 12, 2)->nullable();
            $table->decimal('amount_paid_after', 12, 2)->nullable();
        });
        $this->replaceValidator(true);
    }

    public function down(): void
    {
        if (DB::table('route_post_conversion_collection_reversals')->whereNotNull('applied_sale_id')->exists()) {
            throw new \RuntimeException('Existen reversas con evidencia de la venta comercial aplicada.');
        }
        $this->replaceValidator(false);
        Schema::table('route_post_conversion_collection_reversals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('applied_sale_id');
            $table->dropColumn(['amount_paid_before', 'amount_paid_after']);
        });
    }

    private function replaceValidator(bool $enable): void
    {
        $historical = 'EXISTS (SELECT 1 FROM route_commercial_corrections h WHERE h.entry_id = e.id AND h.superseded_sale_id = c.sale_id)';
        $start = 'SELECT * INTO replacement FROM route_post_conversion_collections WHERE sale_id = c.sale_id';
        $end = "IF EXISTS (SELECT 1 FROM route_cash_settlement_items i JOIN route_cash_settlements st ON st.id = i.route_cash_settlement_id";
        $extras = <<<SQL
IF r.applied_sale_id IS NOT NULL AND (r.amount_paid_before IS NULL OR r.amount_paid_after IS NULL
            OR r.amount_paid_after < 0 OR r.amount_paid_before - c.amount <> r.amount_paid_after
            OR NOT EXISTS (SELECT 1 FROM route_commercial_corrections ch WHERE ch.entry_id = e.id
                AND ch.business_id = r.business_id AND ch.branch_id = r.branch_id AND ch.replacement_sale_id = r.applied_sale_id)) THEN
            RAISE EXCEPTION 'Invalid commercial route collection reversal evidence';
        END IF;
        IF r.applied_sale_id IS NULL AND NOT {$historical} THEN
        {$start}
SQL;
        $pairs = [
            'OR e.sale_id <> c.sale_id OR e.pre_sale_id <> c.pre_sale_id THEN'
                => "OR (e.sale_id <> c.sale_id AND NOT {$historical}) OR e.pre_sale_id <> c.pre_sale_id THEN",
            $start => $extras,
            $end => "END IF;\n        {$end}",
        ];
        $function = self::NAME;
        $definition = DB::selectOne("SELECT pg_get_functiondef('{$function}()'::regprocedure) AS definition")->definition;
        foreach ($pairs as $old => $new) {
            $definition = str_replace($enable ? $old : $new, $enable ? $new : $old, $definition, $changed);
            if ($changed !== 1) {
                throw new \RuntimeException('La definición de integridad del cobro posterior no coincide.');
            }
        }
        DB::unprepared($definition);
    }
};
