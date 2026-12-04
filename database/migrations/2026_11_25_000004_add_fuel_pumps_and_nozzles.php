<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing primary keys make these additive composite keys unique without a backfill.
        Schema::table('branches', function (Blueprint $table): void {
            $table->unique(['id', 'business_id'], 'fuel_branches_id_business_unique');
        });
        Schema::table('fuel_product_configs', function (Blueprint $table): void {
            $table->unique(['id', 'business_id', 'branch_id'], 'fuel_configs_id_scope_unique');
        });

        Schema::create('fuel_pumps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->unsignedSmallInteger('number');
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->boolean('supports_manual')->default(true);
            $table->boolean('supports_automatic')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'branch_id', 'number'], 'fuel_pumps_scope_number_unique');
            $table->unique(['id', 'business_id', 'branch_id'], 'fuel_pumps_id_scope_unique');
            $table->index(['business_id', 'branch_id', 'is_active'], 'fuel_pumps_scope_active');
        });

        Schema::create('fuel_pump_nozzles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('pump_id');
            $table->unsignedSmallInteger('number');
            $table->foreignId('fuel_product_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['pump_id', 'number'], 'fuel_nozzles_pump_number_unique');
            $table->unique(['id', 'pump_id', 'business_id', 'branch_id'], 'fuel_nozzles_id_pump_scope_unique');
            $table->index(['business_id', 'branch_id', 'pump_id', 'is_active'], 'fuel_nozzles_scope_active');
            $table->index('fuel_product_id', 'fuel_nozzles_config_idx');
        });

        Schema::table('fuel_dispenses', function (Blueprint $table): void {
            $table->foreignId('pump_id')->nullable();
            $table->foreignId('nozzle_id')->nullable();
            $table->index(['business_id', 'branch_id', 'pump_id', 'id'], 'fuel_dispenses_pump_cursor');
            $table->index('nozzle_id', 'fuel_dispenses_nozzle_idx');
        });

        // Check the final state after a tenant-wide cascade. Deleting a referenced
        // pump or nozzle by itself still fails, and history retains its original fuel.
        DB::statement('ALTER TABLE fuel_pumps ADD CONSTRAINT fuel_pumps_branch_scope_fk
            FOREIGN KEY (branch_id, business_id) REFERENCES branches (id, business_id)
            ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED');
        DB::statement('ALTER TABLE fuel_pump_nozzles
            ADD CONSTRAINT fuel_nozzles_pump_scope_fk
                FOREIGN KEY (pump_id, business_id, branch_id) REFERENCES fuel_pumps (id, business_id, branch_id)
                ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED,
            ADD CONSTRAINT fuel_nozzles_config_scope_fk
                FOREIGN KEY (fuel_product_id, business_id, branch_id) REFERENCES fuel_product_configs (id, business_id, branch_id)
                ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED');
        DB::statement('ALTER TABLE fuel_dispenses
            ADD CONSTRAINT fuel_dispenses_pump_scope_fk
                FOREIGN KEY (pump_id, business_id, branch_id) REFERENCES fuel_pumps (id, business_id, branch_id)
                ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED,
            ADD CONSTRAINT fuel_dispenses_nozzle_scope_fk
                FOREIGN KEY (nozzle_id, pump_id, business_id, branch_id) REFERENCES fuel_pump_nozzles (id, pump_id, business_id, branch_id)
                ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED,
            ADD CONSTRAINT fuel_dispenses_pump_nozzle_pair CHECK ((pump_id IS NULL) = (nozzle_id IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE fuel_dispenses
            DROP CONSTRAINT fuel_dispenses_pump_nozzle_pair,
            DROP CONSTRAINT fuel_dispenses_nozzle_scope_fk,
            DROP CONSTRAINT fuel_dispenses_pump_scope_fk');

        Schema::table('fuel_dispenses', function (Blueprint $table): void {
            $table->dropIndex('fuel_dispenses_nozzle_idx');
            $table->dropIndex('fuel_dispenses_pump_cursor');
            $table->dropColumn(['nozzle_id', 'pump_id']);
        });
        Schema::dropIfExists('fuel_pump_nozzles');
        Schema::dropIfExists('fuel_pumps');

        Schema::table('fuel_product_configs', function (Blueprint $table): void {
            $table->dropUnique('fuel_configs_id_scope_unique');
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropUnique('fuel_branches_id_business_unique');
        });
    }
};
