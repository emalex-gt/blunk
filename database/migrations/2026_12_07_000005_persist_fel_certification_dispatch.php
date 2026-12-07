<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_document_intents', function (Blueprint $table): void {
            $table->boolean('certification_send_ready')->default(false);
            $table->timestampTz('certification_dispatched_at')->nullable();
            $table->jsonb('certification_dispatch')->nullable();
            $table->jsonb('certification_dispatch_response')->nullable();
        });

        DB::unprepared(<<<'SQL'
ALTER TABLE fiscal_document_intents ADD CONSTRAINT fiscal_intents_dispatch_check CHECK (
    (certification_dispatched_at IS NULL AND certification_dispatch IS NULL AND certification_dispatch_response IS NULL)
    OR (certification_dispatched_at IS NOT NULL AND certification_dispatch IS NOT NULL
        AND certification_send_ready = false AND status <> 'pending')
);
CREATE OR REPLACE FUNCTION preserve_fel_certification_dispatch() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (NOT OLD.certification_send_ready AND NEW.certification_send_ready)
        OR (OLD.certification_dispatched_at IS NULL AND NEW.certification_dispatched_at IS NOT NULL
            AND (NOT OLD.certification_send_ready OR OLD.status <> 'pending'))
        OR (OLD.certification_dispatched_at IS NOT NULL AND
            (NEW.certification_dispatched_at, NEW.certification_dispatch, NEW.fiscal_payload,
             NEW.internal_reference, NEW.business_id, NEW.branch_id, NEW.country, NEW.provider,
             NEW.environment, NEW.document_type, NEW.operation_type, NEW.idempotency_key, NEW.operation_payload)
            IS DISTINCT FROM
            (OLD.certification_dispatched_at, OLD.certification_dispatch, OLD.fiscal_payload,
             OLD.internal_reference, OLD.business_id, OLD.branch_id, OLD.country, OLD.provider,
             OLD.environment, OLD.document_type, OLD.operation_type, OLD.idempotency_key, OLD.operation_payload))
        OR (OLD.certification_dispatch_response IS NOT NULL
            AND NEW.certification_dispatch_response IS DISTINCT FROM OLD.certification_dispatch_response)
    THEN
        RAISE EXCEPTION 'Cannot change the origin of a FEL certification dispatch';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER fiscal_intents_preserve_dispatch BEFORE UPDATE ON fiscal_document_intents
    FOR EACH ROW EXECUTE FUNCTION preserve_fel_certification_dispatch();
SQL);
    }

    public function down(): void
    {
        if (DB::table('fiscal_document_intents')->whereNotNull('certification_dispatched_at')->exists()) {
            throw new \RuntimeException('Existen envíos de certificación con evidencia persistida.');
        }
        DB::statement('DROP TRIGGER fiscal_intents_preserve_dispatch ON fiscal_document_intents');
        DB::statement('DROP FUNCTION preserve_fel_certification_dispatch()');
        DB::statement('ALTER TABLE fiscal_document_intents DROP CONSTRAINT fiscal_intents_dispatch_check');
        Schema::table('fiscal_document_intents', fn (Blueprint $table) => $table->dropColumn([
            'certification_send_ready', 'certification_dispatched_at', 'certification_dispatch', 'certification_dispatch_response',
        ]));
    }
};
