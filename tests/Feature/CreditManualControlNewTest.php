<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerCreditAccount;
use App\Models\ManualBillingAdjustment;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ManualBillingControlService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreditManualControlNewTest extends TestCase
{
    use RefreshDatabase;

    public function test_fifo_payment_marks_sales_partial_then_paid_without_cash_movement(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $account = CustomerCreditAccount::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'current_balance' => 150]);
        $first = $this->sale($business, $branch, $customer, 100);
        $second = $this->sale($business, $branch, $customer, 50);
        AccountsReceivable::recordPayment($customer, $branch->id, 120, 'transfer', 'REF', null, $user);
        $this->assertSame('paid', $first->refresh()->payment_status);
        $this->assertSame('partial', $second->refresh()->payment_status);
        $this->assertSame('30.00', $second->credit_balance);
        $this->assertSame('30.00', $account->refresh()->current_balance);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_manual_billing_snapshot_is_idempotent_and_adjustments_do_not_touch_stock(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        $product = Product::query()->create(['business_id' => $business->id, 'name' => 'Control', 'sale_price' => 10, 'cost_price' => 5, 'is_active' => true, 'requires_manual_billing_control' => true]);
        ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => 7]);
        $sale = $this->sale($business, $branch, $customer, 10);
        $item = $sale->items()->create(['business_id' => $business->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 2, 'unit_price' => 5, 'unit_cost' => 5, 'total_cost' => 10, 'profit_amount' => 0, 'total' => 10]);
        $service = app(ManualBillingControlService::class);
        $control = $service->capture($sale); $service->capture($sale);
        $this->assertNotNull($control);
        $this->assertDatabaseCount('manual_billing_controls', 1);
        $this->assertDatabaseCount('manual_billing_control_items', 1);
        ManualBillingAdjustment::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'idempotency_key' => 'manual-control-1', 'quantity' => 3, 'reason' => 'Regularización', 'created_by' => $user->id]);
        $this->assertSame('7.0000', ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame($item->id, $control->items()->firstOrFail()->sale_item_id);
    }

    private function context(bool $manual = false): array
    {
        $business = Business::query()->create(['name' => 'Prueba', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
        TenantSetting::query()->create(['business_id' => $business->id, 'allow_receipts' => true, 'manual_billing_control_enabled' => $manual]);
        $branch = BranchInventory::defaultBranch($business->id);
        $user = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id]);
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente', 'doc_type' => 'NIT', 'doc_number' => '1234567']);
        return [$business, $branch, $user, $customer];
    }

    private function sale(Business $business, Branch $branch, Customer $customer, int $total): Sale
    {
        return Sale::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => random_int(1, 99999), 'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_doc_number' => $customer->doc_number, 'total' => $total, 'payment_method' => 'credit', 'payment_status' => 'unpaid', 'credit_balance' => $total, 'is_credit_sale' => true, 'document_type' => 'receipt', 'status' => 'completed']);
    }
}
