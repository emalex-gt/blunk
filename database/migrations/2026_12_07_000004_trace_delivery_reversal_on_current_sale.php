<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('route_delivery_collection_reversals', function (Blueprint $table) {
            $table->foreignId('applied_sale_id')->nullable()->constrained('sales')->restrictOnDelete();
            $table->decimal('amount_paid_before', 12, 2)->nullable();
            $table->decimal('amount_paid_after', 12, 2)->nullable();
        });
        $this->replaceValidator(true);
    }

    public function down(): void
    {
        if (DB::table('route_delivery_collection_reversals')->whereNotNull('applied_sale_id')->exists()) {
            throw new \RuntimeException('Existen reversas que se aplicaron sobre la venta comercial vigente.');
        }
        $this->replaceValidator(false);
        Schema::table('route_delivery_collection_reversals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('applied_sale_id');
            $table->dropColumn(['amount_paid_before', 'amount_paid_after']);
        });
    }

    private function replaceValidator(bool $enable): void
    {
        $lookup = "SELECT other.id INTO captured_collection_id FROM route_delivery_collections other WHERE other.sale_id = c.sale_id AND other.status = 'captured' ORDER BY other.id LIMIT 1;";
        $priorReplacement = <<<'SQL'
SELECT other.id INTO captured_collection_id FROM route_delivery_collections other
        WHERE other.sale_id = c.sale_id AND (other.status = 'captured' OR EXISTS (
            SELECT 1 FROM route_delivery_collection_reversals historical_replacement
            WHERE historical_replacement.route_delivery_collection_id = other.id AND historical_replacement.applied_sale_id IS NOT NULL
        )) ORDER BY other.id LIMIT 1;
SQL;
        $cashGuard = "IF EXISTS (SELECT 1 FROM route_cash_settlement_items item JOIN route_cash_settlements settlement";
        $caseGuard = 'IF r.route_pending_collection_case_id IS NULL THEN';
        $cashCorrection = "IF r.cash_correction_type = 'none'";
        $evidence = <<<'SQL'
IF r.applied_sale_id IS NOT NULL THEN
            IF p.sale_id <> c.sale_id OR r.amount_paid_before IS NULL OR r.amount_paid_after IS NULL OR r.amount_paid_after < 0
                OR r.amount_paid_before - c.amount <> r.amount_paid_after
                OR NOT EXISTS (
                    SELECT 1 FROM route_commercial_corrections applied
                    JOIN route_commercial_corrections source ON source.entry_id = applied.entry_id
                        AND source.business_id = applied.business_id AND source.branch_id = applied.branch_id
                        AND source.pre_sale_id = applied.pre_sale_id
                    WHERE applied.replacement_sale_id = r.applied_sale_id AND applied.business_id = r.business_id
                        AND applied.branch_id = r.branch_id AND applied.pre_sale_id = c.pre_sale_id
                        AND source.id <= applied.id AND c.sale_id IN (source.superseded_sale_id, source.replacement_sale_id)
                ) THEN RAISE EXCEPTION 'Invalid commercial delivery reversal evidence'; END IF;
        ELSE
SQL;
        $preservedCase = <<<'SQL'
IF r.applied_sale_id IS NOT NULL AND r.route_pending_collection_case_id IS NOT NULL THEN
            IF NOT EXISTS (
                SELECT 1 FROM route_pending_collection_cases history WHERE history.id = r.route_pending_collection_case_id
                    AND history.status = 'resolved' AND history.business_id = r.business_id AND history.branch_id = r.branch_id
                    AND history.pre_sale_id = c.pre_sale_id AND history.sale_id = c.sale_id
                    AND history.resolution_route_delivery_collection_id = c.id
                    AND history.resolved_by = r.previous_case_resolved_by AND history.resolved_at = r.previous_case_resolved_at
            ) THEN RAISE EXCEPTION 'Commercial delivery reversal must preserve the historically resolved case'; END IF;
        ELSE
SQL;
        $pairs = [
            $lookup => "$evidence\n        $priorReplacement",
            "AND replacement_payment.status = 'captured';" => <<<'SQL'
AND (replacement_payment.status = 'captured' OR EXISTS (
                SELECT 1 FROM route_delivery_collection_reversals historical_replacement
                WHERE historical_replacement.sale_payment_id = replacement_payment.id AND historical_replacement.applied_sale_id IS NOT NULL
            ));
SQL,
            $cashGuard => "END IF;\n        $cashGuard",
            $caseGuard => "$preservedCase\n        $caseGuard",
            $cashCorrection => "END IF;\n        $cashCorrection",
        ];
        $definition = DB::selectOne("SELECT pg_get_functiondef('validate_route_delivery_collection_reversal_integrity()'::regprocedure) AS definition")->definition;
        foreach ($pairs as $old => $new) {
            $definition = str_replace($enable ? $old : $new, $enable ? $new : $old, $definition, $changed);
            if ($changed !== 1) {
                throw new \RuntimeException('La definición de integridad de la reversa de entrega no coincide.');
            }
        }
        DB::unprepared($definition);
    }
};
