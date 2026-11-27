<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('tenant_settings', 'credit_statement_view')) {
                $table->string('credit_statement_view')->default('standard');
            }
        });

        Schema::create('customer_credit_balance_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_credit_account_id')->constrained('customer_credit_accounts')->cascadeOnDelete();
            $table->string('idempotency_key', 120);
            $table->string('direction');
            $table->decimal('amount', 12, 2);
            $table->text('reason');
            $table->foreignId('reversal_of_id')->nullable()->constrained('customer_credit_balance_adjustments')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credit_balance_adjustments');

        Schema::table('tenant_settings', function (Blueprint $table) {
            if (Schema::hasColumn('tenant_settings', 'credit_statement_view')) {
                $table->dropColumn('credit_statement_view');
            }
        });
    }
};
