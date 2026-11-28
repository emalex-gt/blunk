<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('manual_billing_adjustments')->whereNotNull('reversal_of_id')
            ->groupBy('reversal_of_id')->havingRaw('COUNT(*) > 1')->orderBy('reversal_of_id')->value('reversal_of_id');

        if ($duplicate !== null) {
            throw new \RuntimeException("El ajuste virtual #{$duplicate} tiene más de una compensación. Conciliar el historial antes de aplicar esta migración.");
        }

        Schema::table('manual_billing_adjustments', fn (Blueprint $table) => $table
            ->unique('reversal_of_id', 'manual_billing_adjustments_single_reversal'));
    }

    public function down(): void
    {
        Schema::table('manual_billing_adjustments', fn (Blueprint $table) => $table
            ->dropUnique('manual_billing_adjustments_single_reversal'));
    }
};
