<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'key' => Permissions::SALES_CANCEL_FEL_CONTINGENCY,
            'name' => 'Anular internamente ventas FEL en contingencia',
            'group' => 'Ventas',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Schema::table('tenant_fel_settings', function (Blueprint $table): void {
            $table->boolean('cancel_contingency_enabled')->default(false);
        });
        Schema::table('fel_cancellation_requests', function (Blueprint $table): void {
            $table->timestamp('commercial_reversed_at')->nullable();
            $table->unsignedBigInteger('commercial_reversed_by')->nullable();
            $table->unsignedBigInteger('commercial_branch_id')->nullable();
            $table->string('commercial_reversal_source', 20)->nullable();
            $table->text('commercial_reversal_reason')->nullable();
            $table->text('incident_sync_error')->nullable();
        });
        Schema::table('fel_incidents', function (Blueprint $table): void {
            $table->foreignId('fel_cancellation_request_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE fel_cancellation_requests ADD CONSTRAINT fel_cancellation_commercial_marker CHECK (
                (commercial_reversed_at IS NULL AND commercial_reversed_by IS NULL AND commercial_branch_id IS NULL
                    AND commercial_reversal_source IS NULL AND commercial_reversal_reason IS NULL)
                OR (commercial_reversed_at IS NOT NULL AND commercial_reversed_by IS NOT NULL AND commercial_branch_id IS NOT NULL
                    AND commercial_reversal_source IS NOT NULL AND commercial_reversal_source IN ('normal', 'contingency')
                    AND commercial_reversal_reason IS NOT NULL AND btrim(commercial_reversal_reason) <> '')
            )
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION preserve_fel_commercial_reversal() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.commercial_reversed_at IS NOT NULL AND
                    (NEW.commercial_reversed_at, NEW.commercial_reversed_by, NEW.commercial_branch_id, NEW.commercial_reversal_source, NEW.commercial_reversal_reason)
                    IS DISTINCT FROM
                    (OLD.commercial_reversed_at, OLD.commercial_reversed_by, OLD.commercial_branch_id, OLD.commercial_reversal_source, OLD.commercial_reversal_reason) THEN
                    RAISE EXCEPTION 'FEL commercial reversal evidence is immutable';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER fel_cancellation_commercial_reversal_preserve
                BEFORE UPDATE ON fel_cancellation_requests
                FOR EACH ROW EXECUTE FUNCTION preserve_fel_commercial_reversal();
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO fel_incidents (fel_cancellation_request_id, business_id, sale_id, internal_reference, type, severity,
                status, message, metadata, created_by, created_at, updated_at)
            SELECT id, business_id, sale_id, CONCAT('FEL-CANCEL-', id), 'fel_cancellation', 'warning',
                'open', 'Anulación fiscal pendiente de resolución.',
                jsonb_build_object('environment', environment, 'origin', 'historical_backfill'),
                requested_by, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM fel_cancellation_requests
            WHERE finalized_at IS NULL AND status IN ('rejected', 'unknown')
            ON CONFLICT (fel_cancellation_request_id) DO NOTHING
            SQL);
    }

    public function down(): void
    {
        if (DB::table('fel_cancellation_requests')->whereNotNull('commercial_reversed_at')->exists()
            || DB::table('fel_incidents')->whereNotNull('fel_cancellation_request_id')->exists()) {
            throw new \RuntimeException('Conserva las marcas e incidencias FEL. Desactiva la contingencia y corrige hacia adelante.');
        }

        DB::statement('DROP TRIGGER fel_cancellation_commercial_reversal_preserve ON fel_cancellation_requests');
        DB::statement('DROP FUNCTION preserve_fel_commercial_reversal()');
        DB::statement('ALTER TABLE fel_cancellation_requests DROP CONSTRAINT fel_cancellation_commercial_marker');
        Schema::table('fel_incidents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('fel_cancellation_request_id');
        });
        Schema::table('fel_cancellation_requests', function (Blueprint $table): void {
            $table->dropColumn(['commercial_reversed_at', 'commercial_reversed_by', 'commercial_branch_id', 'commercial_reversal_source', 'commercial_reversal_reason', 'incident_sync_error']);
        });
        Schema::table('tenant_fel_settings', fn (Blueprint $table) => $table->dropColumn('cancel_contingency_enabled'));
    }
};
