<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_fel_settings', fn (Blueprint $table) => $table->string('issuer_name')->nullable());
        Schema::table('fiscal_document_intents', fn (Blueprint $table) => $table->jsonb('fiscal_identity_context')->nullable());
        Schema::table('electronic_documents', fn (Blueprint $table) => $table->jsonb('fiscal_identity')->nullable());
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION protect_certified_fiscal_identity() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.fiscal_identity IS NOT NULL AND NEW.fiscal_identity IS DISTINCT FROM OLD.fiscal_identity THEN
                    RAISE EXCEPTION 'Certified fiscal identity is immutable';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER protect_certified_fiscal_identity BEFORE UPDATE OF fiscal_identity ON electronic_documents
                FOR EACH ROW EXECUTE FUNCTION protect_certified_fiscal_identity();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER protect_certified_fiscal_identity ON electronic_documents; DROP FUNCTION protect_certified_fiscal_identity();');
        Schema::table('electronic_documents', fn (Blueprint $table) => $table->dropColumn('fiscal_identity'));
        Schema::table('fiscal_document_intents', fn (Blueprint $table) => $table->dropColumn('fiscal_identity_context'));
        Schema::table('tenant_fel_settings', fn (Blueprint $table) => $table->dropColumn('issuer_name'));
    }
};
