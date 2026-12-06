<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_commercial_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('pre_sale_id')->constrained('pre_sales')->restrictOnDelete();
            $table->foreignId('entry_id')->nullable()->constrained('route_delivery_batch_pre_sales')->restrictOnDelete();
            $table->foreignId('superseded_sale_id')->unique()->constrained('sales')->restrictOnDelete();
            $table->foreignId('replacement_sale_id')->unique()->constrained('sales')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->jsonb('stock_changes');
            $table->timestamps();
            $table->index(['pre_sale_id', 'id']);
        });
        DB::statement('ALTER TABLE route_commercial_corrections ADD CONSTRAINT route_correction_distinct_sales CHECK (superseded_sale_id <> replacement_sale_id)');
    }

    public function down(): void
    {
        if (DB::table('route_commercial_corrections')->exists()) {
            throw new \RuntimeException('No se puede eliminar la trazabilidad de correcciones comerciales registradas.');
        }

        Schema::dropIfExists('route_commercial_corrections');
    }
};
