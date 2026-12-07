<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_refunds', function (Blueprint $table) {
            $table->foreignId('route_commercial_correction_id')->nullable()->constrained('route_commercial_corrections')->restrictOnDelete();
            $table->string('refund_source', 20)->nullable();
            $table->text('reason')->nullable();
            $table->text('evidence')->nullable();
        });
        DB::statement('ALTER TABLE sale_refunds ALTER COLUMN route_operation_return_id DROP NOT NULL, ALTER COLUMN cash_register_session_id DROP NOT NULL, DROP CONSTRAINT sale_refunds_payment_unique');
        DB::statement('CREATE UNIQUE INDEX sale_refunds_legacy_payment_unique ON sale_refunds (sale_payment_id) WHERE route_operation_return_id IS NOT NULL');
        DB::statement('CREATE INDEX sale_refunds_source_payment ON sale_refunds (sale_payment_id, refund_source)');
        DB::statement(<<<'SQL'
ALTER TABLE sale_refunds ADD CONSTRAINT sale_refunds_route_origin_check CHECK (
    (route_operation_return_id IS NOT NULL AND route_commercial_correction_id IS NULL AND refund_source IS NULL AND cash_register_session_id IS NOT NULL)
    OR (route_operation_return_id IS NULL AND route_commercial_correction_id IS NOT NULL
        AND reason IS NOT NULL AND btrim(reason) <> '' AND evidence IS NOT NULL AND btrim(evidence) <> ''
        AND refund_source IS NOT NULL
        AND ((refund_source = 'custody' AND cash_register_session_id IS NULL AND cash_movement_id IS NULL)
            OR (refund_source = 'branch_cash' AND cash_register_session_id IS NOT NULL)))
)
SQL);
        $this->legacyFunction(partial: true);
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION validate_partial_route_cash_refund() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE r sale_refunds%ROWTYPE; p sale_payments%ROWTYPE; c route_commercial_corrections%ROWTYPE;
BEGIN
    SELECT * INTO r FROM sale_refunds WHERE id = NEW.id;
    IF NOT FOUND OR r.route_commercial_correction_id IS NULL THEN RETURN NULL; END IF;
    SELECT * INTO p FROM sale_payments WHERE id = r.sale_payment_id;
    SELECT * INTO c FROM route_commercial_corrections WHERE id = r.route_commercial_correction_id;
    IF p.business_id <> r.business_id OR c.business_id <> r.business_id OR c.branch_id <> r.branch_id
        OR c.replacement_sale_id <> r.sale_id OR p.status <> 'captured' OR p.method <> 'cash'
        OR NOT EXISTS (SELECT 1 FROM route_commercial_corrections h WHERE h.pre_sale_id = c.pre_sale_id
            AND h.business_id = c.business_id AND h.branch_id = c.branch_id
            AND (h.superseded_sale_id = p.sale_id OR h.replacement_sale_id = p.sale_id))
        OR (SELECT COALESCE(SUM(amount), 0) FROM sale_refunds WHERE sale_payment_id = p.id AND status = 'confirmed') > p.amount
        OR (r.refund_source = 'branch_cash' AND NOT EXISTS (
            SELECT 1 FROM cash_movements m WHERE m.id = r.cash_movement_id AND m.type = 'sale_refund_cash'
                AND m.business_id = r.business_id AND m.branch_id = r.branch_id AND m.cash_register_session_id = r.cash_register_session_id
                AND m.amount = -r.amount AND m.reference_type = 'sale_refund' AND m.reference_id = r.id
        )) THEN RAISE EXCEPTION 'Partial route cash refund integrity mismatch'; END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER sale_refunds_partial_integrity AFTER INSERT OR UPDATE ON sale_refunds
    DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION validate_partial_route_cash_refund();
SQL);
    }

    public function down(): void
    {
        if (DB::table('sale_refunds')->whereNotNull('route_commercial_correction_id')->exists()) {
            throw new \RuntimeException('No se puede retirar la evidencia de devoluciones parciales registradas.');
        }
        DB::statement('DROP TRIGGER sale_refunds_partial_integrity ON sale_refunds');
        DB::statement('DROP FUNCTION validate_partial_route_cash_refund()');
        DB::statement('DROP INDEX sale_refunds_legacy_payment_unique');
        DB::statement('DROP INDEX sale_refunds_source_payment');
        DB::statement('ALTER TABLE sale_refunds DROP CONSTRAINT sale_refunds_route_origin_check, ALTER COLUMN route_operation_return_id SET NOT NULL, ALTER COLUMN cash_register_session_id SET NOT NULL, ADD CONSTRAINT sale_refunds_payment_unique UNIQUE (sale_payment_id)');
        $this->legacyFunction(partial: false);
        Schema::table('sale_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('route_commercial_correction_id');
            $table->dropColumn(['refund_source', 'reason', 'evidence']);
        });
    }

    private function legacyFunction(bool $partial): void
    {
        $row = DB::selectOne("SELECT pg_get_functiondef('validate_sale_refund_integrity()'::regprocedure) AS definition");
        $old = $partial ? 'SELECT * FROM sale_refunds LOOP' : 'SELECT * FROM sale_refunds WHERE route_operation_return_id IS NOT NULL LOOP';
        $new = $partial ? 'SELECT * FROM sale_refunds WHERE route_operation_return_id IS NOT NULL LOOP' : 'SELECT * FROM sale_refunds LOOP';
        $definition = str_replace($old, $new, $row->definition, $changes);
        if ($changes !== 1) {
            throw new \RuntimeException('La definición de integridad de devoluciones históricas no coincide.');
        }
        DB::unprepared($definition);
    }
};
