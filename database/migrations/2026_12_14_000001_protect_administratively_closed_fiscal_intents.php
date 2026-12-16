<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION protect_cancelled_no_dte_intent() RETURNS trigger AS $$
            BEGIN
                IF OLD.status = 'cancelled_no_dte' AND (
                    NEW.status IS DISTINCT FROM OLD.status
                    OR NEW.next_reconciliation_at IS NOT NULL
                    OR NEW.finalized_sale_id IS DISTINCT FROM OLD.finalized_sale_id
                    OR NEW.provider_response IS DISTINCT FROM OLD.provider_response
                    OR NEW.certified_at IS DISTINCT FROM OLD.certified_at
                    OR (NEW.last_reconciliation_result->'administrative_resolution')
                        IS DISTINCT FROM (OLD.last_reconciliation_result->'administrative_resolution')
                ) THEN
                    RAISE EXCEPTION 'A fiscal intent closed without DTE cannot be reactivated'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER fiscal_intents_protect_cancelled_no_dte
                BEFORE UPDATE ON fiscal_document_intents
                FOR EACH ROW EXECUTE FUNCTION protect_cancelled_no_dte_intent();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER fiscal_intents_protect_cancelled_no_dte ON fiscal_document_intents;
            DROP FUNCTION protect_cancelled_no_dte_intent();
            SQL);
    }
};
