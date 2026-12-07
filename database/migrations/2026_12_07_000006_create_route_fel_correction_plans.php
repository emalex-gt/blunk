<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_fel_correction_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('entry_id')->constrained('route_delivery_batch_pre_sales')->restrictOnDelete();
            $table->foreignId('sale_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('electronic_document_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('replacement_sale_id')->nullable()->unique()->constrained('sales')->restrictOnDelete();
            $table->foreignId('fiscal_document_intent_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 120);
            $table->string('fingerprint', 64);
            $table->text('reason');
            $table->jsonb('commercial_snapshot');
            $table->timestamps();
        });
        Schema::table('fel_cancellation_requests', function (Blueprint $table): void {
            $table->foreignId('route_fel_correction_plan_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE route_fel_correction_plans ADD CHECK ((replacement_sale_id IS NULL) = (fiscal_document_intent_id IS NULL));
CREATE OR REPLACE FUNCTION guard_route_fel_plan() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_TABLE_NAME = 'fel_cancellation_requests' THEN
        IF TG_OP = 'UPDATE' THEN
            IF NEW.route_fel_correction_plan_id IS DISTINCT FROM OLD.route_fel_correction_plan_id THEN
                RAISE EXCEPTION 'Cannot change FEL cancellation purpose';
            END IF;
            IF NEW.route_fel_correction_plan_id IS NOT NULL AND NEW.commercial_reversed_at IS NOT NULL THEN
                RAISE EXCEPTION 'The route fiscal correction owns its commercial effects';
            END IF;
            RETURN NEW;
        END IF;
        IF NEW.route_fel_correction_plan_id IS DISTINCT FROM (
            SELECT p.id FROM route_fel_correction_plans p
            WHERE p.electronic_document_id = NEW.electronic_document_id AND p.sale_id = NEW.sale_id AND p.business_id = NEW.business_id
        ) THEN RAISE EXCEPTION 'FEL cancellation does not match the route correction plan'; END IF;
    ELSIF TG_OP = 'INSERT' THEN
        IF NOT EXISTS (
            SELECT 1 FROM route_delivery_batch_pre_sales entry
            JOIN route_delivery_batches batch ON batch.id = entry.route_delivery_batch_id
            JOIN sales sale ON sale.id = entry.sale_id
            JOIN electronic_documents document ON document.id = NEW.electronic_document_id
            WHERE entry.id = NEW.entry_id AND sale.id = NEW.sale_id AND document.sale_id = sale.id
                AND batch.business_id = NEW.business_id AND sale.business_id = NEW.business_id
                AND document.business_id = NEW.business_id AND batch.branch_id = NEW.branch_id AND sale.branch_id = NEW.branch_id
        ) THEN RAISE EXCEPTION 'The route fiscal correction does not match the certified sale scope'; END IF;
    ELSIF TG_OP = 'UPDATE' THEN
        IF (to_jsonb(NEW) - ARRAY['replacement_sale_id','fiscal_document_intent_id','updated_at'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['replacement_sale_id','fiscal_document_intent_id','updated_at'])
            OR OLD.replacement_sale_id IS NOT NULL AND NEW IS DISTINCT FROM OLD
        THEN RAISE EXCEPTION 'Cannot change a stored route correction plan'; END IF;
        IF NEW.replacement_sale_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM route_commercial_corrections correction
            JOIN fiscal_document_intents intent ON intent.id = NEW.fiscal_document_intent_id
            WHERE correction.superseded_sale_id = NEW.sale_id AND correction.replacement_sale_id = NEW.replacement_sale_id
                AND correction.business_id = NEW.business_id AND correction.branch_id = NEW.branch_id
                AND correction.entry_id = NEW.entry_id AND intent.finalized_sale_id = NEW.replacement_sale_id
                AND intent.business_id = NEW.business_id AND intent.branch_id = NEW.branch_id
        ) THEN RAISE EXCEPTION 'The replacement sale and fiscal intent do not match the stored plan'; END IF;
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER route_fel_plan_preserve BEFORE INSERT OR UPDATE ON route_fel_correction_plans
    FOR EACH ROW EXECUTE FUNCTION guard_route_fel_plan();
CREATE TRIGGER route_fel_cancellation_purpose BEFORE INSERT OR UPDATE ON fel_cancellation_requests
    FOR EACH ROW EXECUTE FUNCTION guard_route_fel_plan();

CREATE OR REPLACE FUNCTION guard_route_fel_payment() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM sales s JOIN route_delivery_batch_pre_sales e ON e.sale_id = s.id
        WHERE s.id = NEW.sale_id AND s.document_type = 'invoice'
    ) AND NOT EXISTS (SELECT 1 FROM route_fel_correction_plans p WHERE p.sale_id = NEW.sale_id OR p.replacement_sale_id = NEW.sale_id) THEN
        RETURN NEW;
    END IF;
    PERFORM 1 FROM sales WHERE id = NEW.sale_id FOR UPDATE;
    IF EXISTS (
        SELECT 1 FROM route_fel_correction_plans p
        LEFT JOIN fiscal_document_intents i ON i.id = p.fiscal_document_intent_id
        WHERE (p.sale_id = NEW.sale_id OR p.replacement_sale_id = NEW.sale_id)
            AND (p.sale_id = NEW.sale_id OR i.status IS DISTINCT FROM 'finalized')
    ) THEN RAISE EXCEPTION 'Cannot apply a payment while the route fiscal correction is pending'; END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER route_fel_sale_payment BEFORE INSERT OR UPDATE OF sale_id ON sale_payments
    FOR EACH ROW EXECUTE FUNCTION guard_route_fel_payment();
CREATE TRIGGER route_fel_credit_allocation BEFORE INSERT OR UPDATE OF sale_id ON customer_credit_payment_allocations
    FOR EACH ROW EXECUTE FUNCTION guard_route_fel_payment();

CREATE OR REPLACE FUNCTION guard_route_fel_stock() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE reserved numeric;
BEGIN
    IF TG_OP = 'UPDATE' AND NEW.stock >= OLD.stock THEN RETURN NEW; END IF;
    SELECT COALESCE(SUM(quantity), 0) INTO reserved FROM stock_reservations
        WHERE business_id = OLD.business_id AND branch_id = OLD.branch_id AND product_id = OLD.product_id
            AND source_type = 'route_fel_correction' AND status = 'active';
    IF reserved > 0 AND (TG_OP = 'DELETE' OR NEW.stock < reserved) THEN
        RAISE EXCEPTION 'Stock is reserved for an active route fiscal correction';
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER route_fel_stock_floor BEFORE UPDATE OF stock OR DELETE ON product_branch_stocks
    FOR EACH ROW EXECUTE FUNCTION guard_route_fel_stock();
SQL);
    }

    public function down(): void
    {
        if (DB::table('route_fel_correction_plans')->exists()) {
            throw new \RuntimeException('Existen planes fiscales de rutas con evidencia persistida.');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER route_fel_stock_floor ON product_branch_stocks;
DROP TRIGGER route_fel_credit_allocation ON customer_credit_payment_allocations;
DROP TRIGGER route_fel_sale_payment ON sale_payments;
DROP TRIGGER route_fel_cancellation_purpose ON fel_cancellation_requests;
DROP TRIGGER route_fel_plan_preserve ON route_fel_correction_plans;
DROP FUNCTION guard_route_fel_stock();
DROP FUNCTION guard_route_fel_payment();
DROP FUNCTION guard_route_fel_plan();
SQL);
        Schema::table('fel_cancellation_requests', fn (Blueprint $table) => $table->dropConstrainedForeignId('route_fel_correction_plan_id'));
        Schema::drop('route_fel_correction_plans');
    }
};
