<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('tenant_settings', 'manual_billing_control_enabled')) {
                $table->boolean('manual_billing_control_enabled')->default(false);
            }
        });
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'requires_manual_billing_control')) {
                $table->boolean('requires_manual_billing_control')->default(false);
            }
        });
        Schema::create('manual_billing_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->json('snapshot');
            $table->text('reason')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'sale_id']);
            $table->index(['business_id', 'branch_id', 'status']);
        });
        Schema::create('manual_billing_control_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manual_billing_control_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->cascadeOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->timestamps();
            $table->unique(['manual_billing_control_id', 'sale_item_id']);
            $table->index(['product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_billing_control_items');
        Schema::dropIfExists('manual_billing_controls');
        Schema::table('products', fn (Blueprint $table) => Schema::hasColumn('products', 'requires_manual_billing_control') ? $table->dropColumn('requires_manual_billing_control') : null);
        Schema::table('tenant_settings', fn (Blueprint $table) => Schema::hasColumn('tenant_settings', 'manual_billing_control_enabled') ? $table->dropColumn('manual_billing_control_enabled') : null);
    }
};
