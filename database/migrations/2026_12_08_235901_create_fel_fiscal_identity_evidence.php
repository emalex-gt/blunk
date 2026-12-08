<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fel_fiscal_identity_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('electronic_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->string('source');
            $table->string('xml_sha256', 64);
            $table->text('xml_base64');
            $table->jsonb('identity');
            $table->timestampTz('recorded_at');
            $table->unique(['electronic_document_id', 'xml_sha256'], 'fel_identity_evidence_document_digest_unique');
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION protect_fel_fiscal_identity_evidence() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Complementary FEL identity evidence is immutable';
            END;
            $$;
            CREATE TRIGGER protect_fel_fiscal_identity_evidence BEFORE UPDATE OR DELETE ON fel_fiscal_identity_evidence
                FOR EACH ROW EXECUTE FUNCTION protect_fel_fiscal_identity_evidence();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('fel_fiscal_identity_evidence');
        DB::unprepared('DROP FUNCTION protect_fel_fiscal_identity_evidence()');
    }
};
