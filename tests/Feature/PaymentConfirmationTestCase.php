<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashRegisterSession;
use App\Models\Customer;
use App\Models\CustomerTaxLookup;
use App\Models\PaymentConfirmation;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\PaymentConfirmationService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class PaymentConfirmationTestCase extends TestCase
{
    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Permissions::syncDefaults();
    }

    protected function transition(PaymentConfirmation $record, string $action, int $version, ?string $reason = null)
    {
        return $this->patch(route('payment-confirmations.update', $record), compact('action', 'version', 'reason'))->assertRedirect();
    }

    protected function tenant(): array
    {
        $business = Business::query()->create(['name' => 'Prueba', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
        TenantSetting::query()->create(['business_id' => $business->id, 'allow_receipts' => true, 'enable_credit_sales' => true]);
        foreach (['pos', 'purchases', 'credits', 'cash_register'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true, 'enabled_at' => now()]);
        }
        $branch = BranchInventory::defaultBranch($business->id);
        $user = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'is_active' => true, 'role' => 'owner']);
        Permissions::assignRole($user, 'owner');
        Permissions::assignDirectPermissions($user, array_keys(PaymentConfirmationService::PERMISSIONS));
        $this->actingAs($user);
        $product = Product::query()->create(['business_id' => $business->id, 'name' => 'Control', 'sale_price' => 100, 'cost_price' => 20, 'is_active' => true]);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => 10]);
        CashRegisterSession::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'opened_by' => $user->id, 'status' => 'open', 'opening_amount' => 0, 'opened_at' => now()]);

        return [$business, $branch, $user, $product];
    }

    protected function configure(array $methods): void
    {
        TenantSetting::query()->where('business_id', currentBusinessId())->firstOrFail()->update([
            'payment_confirmations_enabled' => true,
            'payment_confirmation_methods' => collect($methods)
                ->map(fn ($values) => array_map(PaymentConfirmationService::canonicalMethod(...), $values))->all(),
        ]);
    }

    protected function sell(Product $product, string $key): void
    {
        $this->post(route('sales.store'), [
            'idempotency_key' => $key, 'document_type' => 'receipt',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 30], ['method' => 'transfer', 'amount' => 70, 'reference' => 'TR-101']],
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    protected function purchase(Product $product, Branch $branch, string $method, string $key): void
    {
        $this->post(route('purchases.store'), [
            'idempotency_key' => $key, 'supplier_name' => 'Proveedor', 'branch_id' => $branch->id, 'payment_method' => $method,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 20]],
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    protected function customer(Business $business): Customer
    {
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id, 'country' => 'GT', 'doc_type' => 'NIT', 'doc_number' => '57289085',
            'name' => 'Cliente', 'provider' => 'digifact', 'raw_response' => ['NIT' => '57289085', 'NOMBRE' => 'Cliente'],
            'last_lookup_at' => now(),
        ]);

        return Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente', 'doc_type' => 'NIT', 'doc_number' => '57289085']);
    }

    protected function creditSale(Business $business, Branch $branch, User $user, Customer $customer, Product $product): Sale
    {
        $this->post(route('sales.store'), [
            'idempotency_key' => 'credit-sale-test', 'document_type' => 'receipt', 'payment_condition' => 'credit',
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'doc_type' => $customer->doc_type, 'doc_number' => $customer->doc_number],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Sale::query()->where('business_id', $business->id)->sole();
    }

    protected function pay(Customer $customer, string $key, string $method = 'transfer'): void
    {
        $this->post(route('credits.payments.store'), [
            'idempotency_key' => $key, 'customer_id' => $customer->id, 'amount' => '25',
            'payment_method' => $method, 'reference' => 'BANK-123',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    protected function financialSnapshot(): array
    {
        $tables = ['sales', 'purchases', 'products', 'customer_credit_payments', 'customer_credit_accounts', 'customer_account_movements',
            'customer_credit_payment_allocations', 'cash_register_sessions', 'cash_movements', 'stock_movements',
            'product_branch_stocks', 'fiscal_document_intents', 'electronic_documents'];
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    }
}
