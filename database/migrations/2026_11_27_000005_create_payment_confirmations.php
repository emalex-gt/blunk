<?php

use App\Services\PaymentConfirmationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('payment_confirmations_enabled')->default(false);
            $table->json('payment_confirmation_methods')->nullable();
        });

        Schema::create('payment_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('operation_type', 24);
            $table->unsignedBigInteger('operation_id');
            $table->unsignedBigInteger('component_id')->default(0);
            $table->string('payment_method', 32);
            $table->decimal('amount', 18, 5);
            $table->string('currency', 3);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('document_number')->nullable();
            $table->string('reference')->nullable();
            $table->timestampTz('registered_at')->nullable();
            $table->date('registered_on')->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestampTz('confirmed_at')->nullable();
            $table->date('confirmed_on')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('import_source')->nullable();
            $table->string('historical_id')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestampsTz();
            $table->unique(['business_id', 'operation_type', 'operation_id', 'component_id'], 'payment_confirmations_operation_unique');
            $table->unique(['business_id', 'import_source', 'historical_id'], 'payment_confirmations_import_unique');
            $table->index(['business_id', 'branch_id', 'registered_at'], 'payment_confirmations_scope_index');
            $table->index(['business_id', 'branch_id', 'confirmed_at'], 'payment_confirmations_confirmed_index');
        });

        Schema::create('payment_confirmation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_confirmation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('occurred_at')->nullable();
            $table->date('occurred_on')->nullable();
            $table->text('reason')->nullable();
            $table->unique(['payment_confirmation_id', 'version'], 'payment_confirmation_events_version_unique');
        });

        foreach (PaymentConfirmationService::PERMISSIONS as $key => $label) {
            DB::table('permissions')->updateOrInsert(['key' => $key], [
                'name' => $label, 'group' => 'Control de pagos', 'is_system' => true, 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_confirmation_events');
        Schema::dropIfExists('payment_confirmations');
        Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn([
            'payment_confirmations_enabled', 'payment_confirmation_methods',
        ]));
    }
};
