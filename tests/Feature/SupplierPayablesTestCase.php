<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Support\Permissions;
use Illuminate\Testing\TestResponse;

abstract class SupplierPayablesTestCase extends PaymentConfirmationTestCase
{
    protected function enablePayables(bool $enable = true): void
    {
        $this->patch(route('supplier-payables.settings.update'), ['enabled' => $enable])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    protected function grantPayables($user): void
    {
        Permissions::assignDirectPermissions($user, array_keys(Permissions::SUPPLIER_PAYABLES));
    }

    protected function supplier(Business $business, string $name = 'Proveedor A'): Supplier
    {
        return Supplier::query()->create(['business_id' => $business->id, 'name' => $name, 'is_active' => true]);
    }

    protected function buy(Supplier $supplier, Product $product, Branch $branch, string $cost, string $key, string $method = 'credit', ?string $due = null): Purchase
    {
        $this->post(route('purchases.store'), [
            'idempotency_key' => $key, 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'payment_method' => $method, 'supplier_invoice_number' => $key, 'due_date' => $due,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => $cost]],
        ])->assertRedirect(route('purchases.index'))->assertSessionHasNoErrors();

        return Purchase::query()->where('business_id', $supplier->business_id)->where('supplier_invoice_number', $key)->sole();
    }

    protected function supplierPay(Supplier $supplier, string $amount, string $key, string $method = 'transfer', string $kind = 'payment'): TestResponse
    {
        return $this->post(route('supplier-payables.payments.store', $supplier), [
            'idempotency_key' => $key, 'amount' => $amount, 'payment_method' => $method,
            'kind' => $kind, 'reference' => $key, 'notes' => 'Pago de prueba',
        ])->assertRedirect();
    }
}
