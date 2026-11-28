<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->boolean('supplier_payables_enabled')->default(false);
        });

        Schema::create('supplier_payable_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->decimal('current_balance', 18, 5)->default(0);
            $table->timestamps();
            $table->unique(['business_id', 'supplier_id'], 'supplier_payable_accounts_supplier_unique');
        });

        Schema::create('supplier_payable_charges', function (Blueprint $table) {
            $table->id();
            $this->supplierAccount($table);
            $table->foreignId('purchase_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 5);
            $table->decimal('outstanding', 18, 5);
            $table->string('status', 24);
            $table->date('due_date')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $this->event($table);
            $table->index(['account_id', 'status', 'occurred_at'], 'supplier_payable_charges_fifo');
            $table->index(['business_id', 'branch_id', 'status', 'due_date'], 'supplier_payable_charges_aging');
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $this->supplierAccount($table);
            $table->unsignedBigInteger('payment_number')->nullable();
            $table->decimal('amount', 18, 5);
            $table->decimal('unallocated_amount', 18, 5)->default(0);
            $table->decimal('advance_amount', 18, 5)->default(0);
            $table->decimal('advance_remaining', 18, 5)->default(0);
            $table->string('method', 32);
            $table->string('status', 24);
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->string('idempotency_key', 120)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->foreignId('cash_register_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cash_movement_id')->nullable()->unique()->constrained('cash_movements')->restrictOnDelete();
            $table->foreignId('reversal_cash_movement_id')->nullable()->unique()->constrained('cash_movements')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $this->event($table);
            $table->unique(['business_id', 'payment_number'], 'supplier_payments_number_unique');
            $table->unique(['business_id', 'idempotency_key'], 'supplier_payments_idempotency_unique');
            $table->index(['account_id', 'status', 'occurred_at'], 'supplier_payments_advance_fifo');
            $table->index(['business_id', 'branch_id', 'occurred_at'], 'supplier_payments_history');
        });

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_payment_id')->constrained('supplier_payments')->restrictOnDelete();
            $table->foreignId('supplier_payable_charge_id')->constrained('supplier_payable_charges', 'id', 'supplier_payment_allocations_charge_fk')->restrictOnDelete();
            $table->decimal('amount', 18, 5);
            $table->string('kind', 24);
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $this->event($table);
            $table->unique(['supplier_payment_id', 'supplier_payable_charge_id'], 'supplier_payment_allocations_charge_unique');
            $table->index(['supplier_payable_charge_id', 'reversed_at'], 'supplier_payment_allocations_charge_active');
        });

        Schema::create('supplier_payable_movements', function (Blueprint $table) {
            $table->id();
            $this->supplierAccount($table);
            $table->foreignId('purchase_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_payment_id')->nullable()->constrained('supplier_payments')->restrictOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('supplier_payable_movements')->restrictOnDelete();
            $table->string('type', 32);
            $table->decimal('amount', 18, 5);
            $table->decimal('balance_after', 18, 5);
            $table->text('reason')->nullable();
            $table->string('idempotency_key', 120)->nullable();
            $table->string('request_hash', 64)->nullable();
            $this->event($table);
            $table->unique(['business_id', 'idempotency_key'], 'supplier_payable_movements_idempotency_unique');
            $table->index(['account_id', 'occurred_at'], 'supplier_payable_movements_statement');
            $table->index(['business_id', 'branch_id', 'occurred_at'], 'supplier_payable_movements_history');
            $table->unique(['business_id', 'purchase_id', 'type'], 'supplier_payable_movements_purchase');
            $table->unique(['business_id', 'supplier_payment_id', 'type'], 'supplier_payable_movements_payment');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payable_movements');
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('supplier_payable_charges');
        Schema::dropIfExists('supplier_payable_accounts');

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('supplier_payables_enabled');
        });
    }

    private function supplierAccount(Blueprint $table): void
    {
        $table->foreignId('business_id')->constrained()->cascadeOnDelete();
        $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
        $table->foreignId('account_id')->constrained('supplier_payable_accounts')->restrictOnDelete();
        $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
    }

    private function event(Blueprint $table): void
    {
        $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamp('occurred_at');
        $table->jsonb('snapshot')->nullable();
        $table->string('import_source', 100)->nullable();
        $table->string('historical_id', 150)->nullable();
        $table->timestamps();
        $table->unique(['business_id', 'import_source', 'historical_id'], $table->getTable().'_historical_unique');
    }
};
