<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('defer_customer_check_payments')->default(false);
        });
        Schema::table('customer_credit_payments', function (Blueprint $table) {
            $table->boolean('deferred_application')->default(false);
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->index(['business_id', 'branch_id', 'status', 'applied_at'], 'credit_payments_application_index');
        });
    }

    public function down(): void
    {
        Schema::table('customer_credit_payments', function (Blueprint $table) {
            $table->dropIndex('credit_payments_application_index');
            $table->dropConstrainedForeignId('applied_by');
            $table->dropColumn(['deferred_application', 'applied_at', 'cancellation_reason']);
        });
        Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn('defer_customer_check_payments'));
    }
};
