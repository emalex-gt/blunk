<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_receipt_line_invoice', function (Blueprint $table) {
            $table->unsignedSmallInteger('commercial_contract_version')->nullable();
            $table->jsonb('definitive_commercial')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('credit_receipt_line_invoice', function (Blueprint $table) {
            $table->dropColumn(['commercial_contract_version', 'definitive_commercial']);
        });
    }
};
