<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fel_cancellation_requests', function (Blueprint $table): void {
            $table->jsonb('recovery_confirmation')->nullable();
        });
        Schema::table('electronic_documents', fn (Blueprint $table) => $table->jsonb('cancellation_reconciliation')->nullable());
        Schema::create('fel_cancellation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fel_cancellation_request_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('kind', 32);
            $table->jsonb('data');
            $table->text('document')->nullable();
            $table->timestamp('created_at');
            $table->index(['fel_cancellation_request_id', 'kind', 'id'], 'fel_cancel_events_request_kind_id');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_fel_cancellation_event_update() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'FEL cancellation audit events are append-only';
                END;
                $$;
                CREATE TRIGGER fel_cancellation_events_append_only
                    BEFORE UPDATE OR DELETE ON fel_cancellation_events
                    FOR EACH ROW EXECUTE FUNCTION prevent_fel_cancellation_event_update();

                CREATE OR REPLACE FUNCTION preserve_fel_cancellation_origin() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'FEL cancellation requests are retained';
                    END IF;
                    IF (OLD.request_payload IS NOT NULL AND NEW.request_payload IS DISTINCT FROM OLD.request_payload)
                        OR (OLD.response_payload IS NOT NULL AND NEW.response_payload IS DISTINCT FROM OLD.response_payload) THEN
                        RAISE EXCEPTION 'Original FEL cancellation payloads are immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER fel_cancellation_requests_preserve_origin
                    BEFORE UPDATE OR DELETE ON fel_cancellation_requests
                    FOR EACH ROW EXECUTE FUNCTION preserve_fel_cancellation_origin();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fel_cancellation_events');
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS fel_cancellation_requests_preserve_origin ON fel_cancellation_requests');
            DB::statement('DROP FUNCTION IF EXISTS preserve_fel_cancellation_origin()');
            DB::statement('DROP FUNCTION IF EXISTS prevent_fel_cancellation_event_update()');
        }
        Schema::table('fel_cancellation_requests', fn (Blueprint $table) => $table->dropColumn('recovery_confirmation'));
        Schema::table('electronic_documents', fn (Blueprint $table) => $table->dropColumn('cancellation_reconciliation'));
    }
};
