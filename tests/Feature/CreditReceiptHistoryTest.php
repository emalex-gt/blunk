<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CreditCustomerTransfer;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\Customer;
use App\Models\CustomerTaxLookup;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CreditReceiptHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Permissions::syncDefaults();
    }

    public function test_disabled_reservations_preserve_history_and_reprinting_for_the_owning_tenant(): void
    {
        [$business, $user, $branch] = $this->tenant();
        $customer = $this->customer($business, 'Cliente reserva', '57289085');
        $receipt = $this->receipt($customer, $branch, 1, 'invoiced');
        $this->line($receipt, 'invoiced', '0');
        $business->tenantSetting()->firstOrFail()->update(['enable_credit_reservations' => false]);

        $this->actingAs($user)->get(route('credits.customers.show', ['customer' => $customer, 'status' => 'all']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('features.enable_credit_reservations', false)
                ->where('receipts.data.0.id', $receipt->id));
        $this->get(route('credits.receipts.show', $receipt))->assertOk();
        $this->get(route('credits.receipts.print', $receipt))->assertOk()->assertSee('Producto crédito');
        $this->postJson(route('credits.receipts.store'))->assertUnprocessable()->assertJsonValidationErrors('document_type');

        [, $foreignUser] = $this->tenant();
        $this->actingAs($foreignUser)->get(route('credits.receipts.show', $receipt))->assertForbidden();
        $this->get(route('credits.receipts.print', $receipt))->assertForbidden();
    }

    public function test_index_finds_historical_only_customers_without_changing_the_default_pending_view(): void
    {
        [$business, $owner, $branch] = $this->tenant();
        $closed = $this->customer($business, 'Cliente histórico', '57289085');
        $open = $this->customer($business, 'Cliente operativo', '1234567');
        $this->receipt($closed, $branch, 1, 'invoiced');
        $this->receipt($open, $branch, 2, 'partially_invoiced', 12.50);
        $this->receipt($open, $branch, 3, 'invoiced');
        $this->receipt($open, $branch, 4, 'cancelled');

        $this->actingAs($owner)->get(route('credits.index'))->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Index')
            ->where('status', 'pending')
            ->has('customers.data', 1)
            ->where('customers.data.0.customer_id', $open->id));

        $this->get(route('credits.index', ['status' => 'invoiced', 'search' => $closed->doc_number]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.customer_id', $closed->id));

        $this->get(route('credits.index', ['status' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.customer_id', $open->id)
                ->where('customers.data.0.pending_total', '12.50'));
    }

    public function test_filtered_customer_history_keeps_pending_lines_and_totals_available(): void
    {
        [$business, $owner, $branch] = $this->tenant();
        $customer = $this->customer($business, 'Cliente mixto', '57289085');
        $pending = $this->receipt($customer, $branch, 1, 'partially_invoiced', 12.50);
        $pendingLine = $this->line($pending, 'partially_invoiced', '1.2500');
        $cancelled = $this->receipt($customer, $branch, 2, 'cancelled');
        $this->line($cancelled, 'cancelled', '0');
        $this->receipt($customer, $branch, 3, 'invoiced');

        $this->actingAs($owner)->get(route('credits.customers.show', [$customer, 'status' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Credits/Customer')
                ->where('pending_total', 12.5)
                ->has('pending_lines', 1)
                ->where('pending_lines.0.id', $pendingLine->id)
                ->has('receipts.data', 1)
                ->where('receipts.data.0.id', $cancelled->id)
                ->where('receipts.data.0.total', '25.00')
                ->where('receipts.data.0.pending_total', '0.00')
                ->missing('receipts.data.0.lines'));

        $this->get(route('credits.customers.show', [$customer, 'status' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending_total', 12.5)
                ->has('receipts.data', 3));
    }

    public function test_customer_history_paginates_receipts_with_the_selected_status(): void
    {
        [$business, $owner, $branch] = $this->tenant();
        $customer = $this->customer($business, 'Cliente histórico', '57289085');
        $first = $this->receipt($customer, $branch, 1, 'invoiced');

        for ($number = 2; $number <= 26; $number++) {
            $this->receipt($customer, $branch, $number, 'invoiced');
        }
        $this->receipt($customer, $branch, 27, 'pending', 25);

        $this->actingAs($owner)->get(route('credits.customers.show', [$customer, 'status' => 'invoiced']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pending_total', 25)
                ->has('receipts.data', 25)
                ->where('receipts.next_page_url', fn (string $url) => str_contains($url, 'status=invoiced')));

        $this->get(route('credits.customers.show', [$customer, 'status' => 'invoiced', 'page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('receipts.data', 1)
                ->where('receipts.data.0.id', $first->id)
                ->where('receipts.next_page_url', null));
    }

    public function test_historical_detail_shows_original_discounts_and_authorized_sales_once(): void
    {
        [$business, $owner, $branch] = $this->tenant();
        $customer = $this->customer($business, 'Cliente histórico', '57289085');
        $receipt = $this->receipt($customer, $branch, 1, 'invoiced');
        $first = $this->line($receipt, 'invoiced', '0');
        $second = $this->line($receipt, 'invoiced', '0');
        $reversed = $this->sale($branch, 320);
        $sale = $this->sale($branch, 321);
        $first->invoices()->create(['business_id' => $business->id, 'sale_id' => $sale->id, 'quantity' => 1, 'amount' => 10]);
        $second->invoices()->create(['business_id' => $business->id, 'sale_id' => $sale->id, 'quantity' => 1, 'amount' => 10]);
        $first->invoices()->create(['business_id' => $business->id, 'sale_id' => $reversed->id, 'quantity' => 1, 'amount' => 10, 'reversed_at' => now()]);

        $this->actingAs($owner)->get(route('credits.customers.show', [$customer, 'status' => 'invoiced']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('receipts.data', 1)
                ->has('pending_lines', 0)
                ->where('pending_total', 0));

        $this->get(route('credits.receipts.show', $receipt))->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Show')
            ->where('receipt.discount_amount', '5.00')
            ->where('receipt.lines.0.discount_amount', '2.50')
            ->where('can_print', true)
            ->has('related_sales.data', 2)
            ->where('related_sales.data.0.id', $sale->id)
            ->where('related_sales.data.0.display_number', 'V-321')
            ->where('related_sales.data.0.reversed', false)
            ->where('related_sales.data.1.id', $reversed->id)
            ->where('related_sales.data.1.reversed', true));

        $this->get(route('credits.receipts.print', $receipt))->assertOk()->assertSee('CR-1')
            ->assertViewHasAll(['previousPending' => null, 'newPending' => null])
            ->assertSee('—')->assertDontSee('Q 0.00');
        $this->get(route('sales.show', $sale))->assertOk();

        $viewer = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($viewer, [Permissions::CREDITS_VIEW]);

        $this->actingAs($viewer)->get(route('credits.receipts.show', $receipt))->assertInertia(fn (Assert $page) => $page
            ->where('can_print', false)
            ->where('related_sales', null));
        $this->get(route('credits.receipts.print', $receipt))->assertForbidden();
        $this->get(route('credits.customers.print-general', $customer))->assertForbidden();
        $this->get(route('sales.show', $sale))->assertForbidden();
    }

    public function test_history_is_scoped_to_tenant_and_active_branch_and_detail_requires_branch_access(): void
    {
        [$business, $owner, $branch] = $this->tenant(branches: true);
        [, , $foreignBranch] = $this->tenant();
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra', 'code' => 'OTRA', 'is_active' => true]);
        $customer = $this->customer($business, 'Cliente local', '57289085');
        $foreignCustomer = $this->customer($foreignBranch->business, 'Cliente externo', '1234567');
        $visible = $this->receipt($customer, $branch, 1, 'invoiced');
        $hidden = $this->receipt($customer, $otherBranch, 2, 'invoiced');
        $otherPending = $this->receipt($customer, $otherBranch, 3, 'pending', 25);
        $otherLine = $this->line($otherPending, 'pending', '2.5000');
        $foreign = $this->receipt($foreignCustomer, $foreignBranch, 1, 'invoiced');
        $line = $this->line($visible, 'invoiced', '0');
        $line->invoices()->create(['business_id' => $business->id, 'sale_id' => $this->sale($otherBranch, 456)->id, 'quantity' => 1, 'amount' => 10]);

        $this->actingAs($owner)->get(route('credits.index', ['status' => 'all']))->assertInertia(fn (Assert $page) => $page
            ->has('customers.data', 1)
            ->where('customers.data.0.customer_id', $customer->id)
            ->where('customers.data.0.receipts_count', 1));
        $this->get(route('credits.customers.show', [$customer, 'status' => 'all']))->assertInertia(fn (Assert $page) => $page
            ->has('receipts.data', 1)
            ->where('receipts.data.0.id', $visible->id)
            ->has('pending_lines', 0)
            ->where('pending_total', 0));
        $this->get(route('credits.receipts.show', $visible))->assertInertia(fn (Assert $page) => $page
            ->has('related_sales.data', 0));
        $this->get(route('credits.receipts.show', $hidden))->assertForbidden();
        $this->get(route('credits.receipts.print', $hidden))->assertForbidden();
        $this->get(route('credits.receipts.show', $foreign))->assertForbidden();
        $this->get(route('credits.receipts.print', $foreign))->assertForbidden();
        $this->get(route('credits.customers.show', $foreignCustomer))->assertForbidden();
        $this->withSession(['active_branch_id' => $otherBranch->id])
            ->get(route('credits.customers.print-general', $customer))->assertOk()
            ->assertSee('Saldo a la fecha: Q 0.00')->assertDontSee('CR-3')->assertDontSee('Otra');
        $this->get(route('credits.customers.print-general', $foreignCustomer))->assertForbidden();
        $this->from(route('credits.customers.show', $customer))
            ->post(route('credits.invoice-selection'), ['line_ids' => [$otherLine->id]])
            ->assertSessionHasErrors('line_ids');
        $this->delete(route('credits.lines.cancel', $otherLine), [
            'reason' => 'Corrección',
            'idempotency_key' => 'history-cancel-unauthorized',
        ])->assertForbidden();
    }

    public function test_general_receipt_reads_beyond_history_pagination_and_reports_inconsistent_headers(): void
    {
        [$business, $owner, $branch] = $this->tenant(branches: true);
        $customer = $this->customer($business, 'Cliente con muchos recibos', '57289085');
        foreach (range(1, 26) as $number) {
            $receipt = $this->receipt($customer, $branch, $number, 'pending', 25);
            $line = $this->line($receipt, 'pending', '2.5000');
            $line->update(['sku' => 'COD-'.$number, 'discount_amount' => 0, 'line_total' => 25]);
        }

        $this->actingAs($owner)->get(route('credits.customers.show', $customer))
            ->assertInertia(fn (Assert $page) => $page->has('receipts.data', 25)->where('pending_total', 650));
        $this->get(route('credits.customers.print-general', $customer))->assertOk()
            ->assertViewHas('lines', fn ($lines) => count($lines) === 26)
            ->assertSee('COD-1')->assertSee('COD-26')
            ->assertSee('Saldo a la fecha: Q 650.00');

        $receipt->update(['pending_total' => 28]);
        $this->get(route('credits.customers.print-general', $customer))->assertStatus(409)
            ->assertSee('CR-26')->assertDontSee('Saldo a la fecha')->assertDontSee('Descargar PDF');
        $this->assertSame('28.00', $receipt->fresh()->pending_total);
    }

    public function test_general_receipt_rejects_a_hidden_pending_quantity_even_when_the_header_balance_matches(): void
    {
        [$business, $owner, $branch] = $this->tenant(branches: true);
        $customer = $this->customer($business, 'Cliente con pendiente oculto', '57289085');
        $receipt = $this->receipt($customer, $branch, 1, 'partially_invoiced', 25);
        $visible = $this->line($receipt, 'pending', '2.5000');
        $visible->update(['discount_amount' => 0, 'line_total' => 25]);
        $this->line($receipt, 'invoiced', '0');
        $this->line($receipt, 'cancelled', '0');
        $url = route('credits.customers.print-general', $customer);

        $this->actingAs($owner)->get($url)->assertOk()
            ->assertViewHas('lines', fn (array $lines) => count($lines) === 1)
            ->assertSee('Saldo a la fecha: Q 25.00');

        // Of 2.5000 units, only 1.2500 have been invoiced, despite the stored zeroes.
        $hidden = $this->line($receipt, 'partially_invoiced', '0');
        $this->get($url)->assertStatus(409)
            ->assertSee('CR-1')->assertDontSee('Saldo a la fecha')->assertDontSee('Descargar PDF');
        $this->assertSame('25.00', $receipt->fresh()->pending_total);
        $this->assertSame('0.0000', $hidden->fresh()->qty_pending);
        $this->assertSame('0.00', $hidden->fresh()->pending_total);
    }

    public function test_historical_lines_cannot_be_invoiced_cancelled_or_transferred(): void
    {
        [$business, $owner, $branch] = $this->tenant();
        $customer = $this->customer($business, 'Cliente histórico', '57289085');
        $receipt = $this->receipt($customer, $branch, 1, 'invoiced');
        $line = $this->line($receipt, 'invoiced', '0');
        Http::fake();

        $this->actingAs($owner)->from(route('credits.customers.show', $customer))
            ->post(route('credits.invoice-selection'), ['line_ids' => [$line->id]])->assertSessionHasErrors('line_ids');
        $this->delete(route('credits.lines.cancel', $line), [
            'reason' => 'Corrección',
            'idempotency_key' => 'history-cancel-01',
        ])->assertSessionHasErrors('line');
        $this->post(route('credits.customers.transfer', $customer), [
            'to_customer_doc_number' => '1234567',
            'reason' => 'Corrección',
            'idempotency_key' => 'history-transfer-01',
        ])->assertSessionHasErrors('customer');

        Http::assertNothingSent();
        $this->assertSame($customer->id, $receipt->fresh()->customer_id);
        $this->assertSame('invoiced', $line->fresh()->status);
    }

    public function test_transfer_moves_only_pending_receipts_from_the_active_branch_and_replays_after_transfer(): void
    {
        [$business, $owner, $branch] = $this->tenant(branches: true);
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra', 'code' => 'OTRA', 'is_active' => true]);
        $customer = $this->customer($business, 'Cliente original', '57289085');
        $destination = $this->customer($business, 'Cliente destino', '1234567');
        $active = $this->receipt($customer, $branch, 1, 'partially_invoiced', 12.50);
        $line = $this->line($active, 'partially_invoiced', '1.2500');
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $line->product_id],
            ['stock' => 10],
        );
        $sale = $this->sale($branch, 321);
        $sale->update([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_number' => $customer->doc_number,
        ]);
        $allocation = $line->invoices()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'quantity' => '1.2500',
            'amount' => '12.50',
        ]);
        $closed = $this->receipt($customer, $branch, 2, 'invoiced');
        $other = $this->receipt($customer, $otherBranch, 3, 'pending', 25);
        $this->line($other, 'pending', '2.5000');
        $payload = [
            'to_customer_doc_number' => $destination->doc_number,
            'reason' => 'Corrección',
            'idempotency_key' => 'history-transfer-active-branch',
        ];
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id,
            'country' => 'GT',
            'doc_type' => 'NIT',
            'doc_number' => $customer->doc_number,
            'name' => $customer->name,
            'provider' => 'digifact',
            'raw_response' => ['NIT' => $customer->doc_number, 'NOMBRE' => $customer->name],
            'last_lookup_at' => now(),
        ]);
        Http::fake();
        $this->actingAs($owner)->post(route('credits.receipts.store'), [
            'idempotency_key' => 'history-transfer-with-original-snapshot',
            'customer' => $customer->only(['id', 'name', 'doc_type', 'doc_number']),
            'items' => [['product_id' => $line->product_id, 'quantity' => 1, 'unit_price' => '13.50']],
        ])->assertSessionHasNoErrors();
        $issued = CreditReceipt::query()->where('receipt_number', 4)->sole();
        $this->assertNotNull($customer->fresh()->tax_lookup_verified_at);
        $this->assertSame('12.50', $issued->issued_previous_balance);
        $this->assertSame('26.00', $issued->issued_new_balance);

        $this->actingAs($owner)->post(route('credits.customers.transfer', $customer), $payload)
            ->assertRedirect(route('credits.customers.show', $destination));
        $this->post(route('credits.customers.transfer', $customer), $payload)
            ->assertRedirect(route('credits.customers.show', $destination));

        $this->assertSame($destination->id, $active->fresh()->customer_id);
        $this->assertSame($customer->id, $closed->fresh()->customer_id);
        $this->assertSame($customer->id, $other->fresh()->customer_id);
        $transfer = CreditCustomerTransfer::query()->sole();
        $this->assertSame($customer->id, $transfer->from_customer_id);
        $this->assertSame($destination->id, $transfer->to_customer_id);
        $this->assertEqualsCanonicalizing([$active->id, $issued->id], $transfer->metadata['receipt_ids']);
        $this->assertSame($destination->id, $issued->fresh()->customer_id);
        $this->get(route('credits.receipts.show', $issued))->assertInertia(fn (Assert $page) => $page->missing('receipt.issued_identity'));
        $this->get(route('credits.receipts.print', $issued))->assertOk()
            ->assertSee('Cliente original')->assertDontSee('Cliente destino')
            ->assertSee('Q 12.50')->assertSee('Q 26.00');
        $this->assertSame($customer->id, $sale->fresh()->customer_id);
        $this->assertSame($customer->doc_number, $sale->fresh()->customer_doc_number);
        $this->assertSame($sale->id, $allocation->fresh()->sale_id);
        $this->assertSame($line->id, $allocation->fresh()->credit_receipt_line_id);
        Http::assertNothingSent();
    }

    private function tenant(bool $branches = false): array
    {
        $business = Business::query()->create([
            'name' => 'Créditos '.uniqid(),
            'slug' => 'credit-history-'.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);
        TenantSetting::query()->create(['business_id' => $business->id, 'use_branches' => $branches, 'enable_credit_reservations' => true]);
        foreach ($branches ? ['credits', 'pos', 'branches'] : ['credits', 'pos'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true]);
        }

        $branch = BranchInventory::defaultBranch($business->id);
        $user = User::factory()->create([
            'business_id' => $business->id,
            'current_branch_id' => $branch->id,
            'all_branches_access' => false,
            'is_active' => true,
        ]);
        Permissions::assignRole($user, 'owner');
        $user->branchAccesses()->create(['business_id' => $business->id, 'branch_id' => $branch->id]);

        return [$business, $user, $branch];
    }

    private function customer(Business $business, string $name, string $document): Customer
    {
        return Customer::query()->create([
            'business_id' => $business->id, 'name' => $name, 'doc_type' => 'NIT', 'doc_number' => $document, 'country' => 'GT',
        ]);
    }

    private function receipt(Customer $customer, Branch $branch, int $number, string $status, float $pending = 0): CreditReceipt
    {
        return CreditReceipt::query()->create([
            'business_id' => $branch->business_id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_type' => $customer->doc_type,
            'customer_doc_number' => $customer->doc_number,
            'receipt_number' => $number,
            'status' => $status,
            'subtotal' => 30,
            'discount_amount' => 5,
            'total' => 25,
            'pending_total' => $pending,
        ]);
    }

    private function line(CreditReceipt $receipt, string $status, string $pending): CreditReceiptLine
    {
        $product = Product::query()->create([
            'business_id' => $receipt->business_id,
            'name' => 'Producto crédito',
            'code' => 'HISTORY-'.uniqid(),
            'sale_price' => 10,
            'cost_price' => 5,
            'stock' => 10,
            'is_active' => true,
        ]);

        return $receipt->lines()->create([
            'business_id' => $receipt->business_id,
            'branch_id' => $receipt->branch_id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 2.5,
            'qty_invoiced' => $status === 'invoiced' ? 2.5 : ($status === 'partially_invoiced' ? 1.25 : 0),
            'qty_cancelled' => $status === 'cancelled' ? 2.5 : 0,
            'qty_reserved' => 0,
            'qty_pending' => $pending,
            'unit_price' => 10,
            'discount_amount' => 2.5,
            'line_total' => 22.5,
            'pending_total' => (float) $pending * 10,
            'status' => $status,
        ]);
    }

    private function sale(Branch $branch, int $number): Sale
    {
        return Sale::query()->create([
            'business_id' => $branch->business_id,
            'business_number' => $number,
            'branch_id' => $branch->id,
            'payment_method' => 'cash',
            'document_type' => 'invoice',
            'status' => 'completed',
            'total' => 20,
        ]);
    }
}
