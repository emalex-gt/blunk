<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_receipts', function (Blueprint $table) {
            $table->decimal('issued_previous_balance', 18, 2)->nullable();
            $table->decimal('issued_new_balance', 18, 2)->nullable();
            $table->json('issued_identity')->nullable();
        });

        Schema::table('credit_receipt_lines', function (Blueprint $table) {
            $table->string('issued_barcode')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('credit_receipt_lines', function (Blueprint $table) {
            $table->dropColumn('issued_barcode');
        });

        Schema::table('credit_receipts', function (Blueprint $table) {
            $table->dropColumn(['issued_previous_balance', 'issued_new_balance', 'issued_identity']);
        });
    }
};
