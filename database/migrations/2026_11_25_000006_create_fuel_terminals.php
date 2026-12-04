<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fuel_terminals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->string('name', 80);
            $table->char('pairing_hash', 64)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->char('credential_hash', 64)->nullable()->unique();
            $table->timestamp('credential_expires_at')->nullable();
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'branch_id']);
            $table->unique(['id', 'business_id', 'branch_id'], 'fuel_terminals_id_scope_unique');
        });

        Schema::create('fuel_terminal_pumps', function (Blueprint $table): void {
            $table->foreignId('terminal_id');
            $table->foreignId('pump_id');
            $table->foreignId('business_id');
            $table->foreignId('branch_id');
            $table->primary(['terminal_id', 'pump_id']);
            $table->index('pump_id');
        });

        DB::statement('ALTER TABLE fuel_terminals
            ADD CONSTRAINT fuel_terminals_branch_scope_fk
                FOREIGN KEY (branch_id, business_id) REFERENCES branches (id, business_id)
                ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED,
            ADD CONSTRAINT fuel_terminals_pairing_expiry CHECK ((pairing_hash IS NULL) = (pairing_expires_at IS NULL)),
            ADD CONSTRAINT fuel_terminals_credential_expiry CHECK ((credential_hash IS NULL) = (credential_expires_at IS NULL)),
            ADD CONSTRAINT fuel_terminals_credential_state CHECK (
                (pairing_hash IS NULL OR credential_hash IS NULL)
                AND (revoked_at IS NULL OR (pairing_hash IS NULL AND credential_hash IS NULL))
            )');

        DB::statement('ALTER TABLE fuel_terminal_pumps
            ADD CONSTRAINT fuel_terminal_pumps_terminal_scope_fk
                FOREIGN KEY (terminal_id, business_id, branch_id) REFERENCES fuel_terminals (id, business_id, branch_id)
                ON DELETE CASCADE,
            ADD CONSTRAINT fuel_terminal_pumps_pump_scope_fk
                FOREIGN KEY (pump_id, business_id, branch_id) REFERENCES fuel_pumps (id, business_id, branch_id)
                ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED');
    }

    public function down(): void
    {
        Schema::dropIfExists('fuel_terminal_pumps');
        Schema::dropIfExists('fuel_terminals');
    }
};
