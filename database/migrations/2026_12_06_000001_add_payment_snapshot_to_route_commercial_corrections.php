<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('route_commercial_corrections', function (Blueprint $table) {
            $table->jsonb('financial_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('route_commercial_corrections')->whereNotNull('financial_snapshot')->exists()) {
            throw new \RuntimeException('No se puede eliminar la evidencia financiera de correcciones registradas.');
        }

        Schema::table('route_commercial_corrections', function (Blueprint $table) {
            $table->dropColumn('financial_snapshot');
        });
    }
};
