<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CustomerCreditPayment;
use App\Models\PaymentConfirmation;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SupplierPayment;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Services\PaymentConfirmationService;
use App\Support\AccountsReceivable;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

class PaymentConfirmationTest extends PaymentConfirmationTestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        parent::beforeRefreshingDatabase();
    }

    public function test_disabled_sales_apply_normally_and_configuration_is_prospective_per_operation(): void
    {
        [$business, $branch, , $product] = $this->tenant();
        $this->sell($product, 'disabled-sale');
        $this->assertDatabaseCount('payment_confirmations', 0);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'stock' => 9]);

        $this->configure(['sale' => ['bank_transfer'], 'purchase' => ['card']]);
        $this->sell($product, 'disabled-sale');
        $this->assertDatabaseCount('payment_confirmations', 0);
        $this->sell($product, 'mixed-payments-sale');
        $this->sell($product, 'mixed-payments-sale');
        $record = PaymentConfirmation::query()->sole();
        $sale = Sale::query()->findOrFail($record->operation_id);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame($sale->payments()->where('method', 'transfer')->sole()->id, $record->component_id);
        $this->assertSame('transfer', $record->payment_method);
        $this->assertSame('70.00000', $record->amount);
        $this->assertSame('GTQ', $record->currency);
        $this->assertSame($branch->id, $record->branch_id);
        $this->assertSame($business->id, $record->business_id);

        $this->purchase($product, $branch, 'bank_transfer', 'excluded-purchase');
        $this->assertDatabaseCount('payment_confirmations', 1);
        $this->purchase($product, $branch, 'card', 'included-purchase');
        $purchase = Purchase::query()->latest('id')->firstOrFail();
        $this->assertDatabaseHas('payment_confirmations', [
            'operation_type' => 'purchase', 'operation_id' => $purchase->id, 'amount' => 40, 'payment_method' => 'card',
        ]);
        $this->get(route('payment-confirmations.index', ['operation_type' => 'purchase']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('PaymentConfirmations/Index')->has('records.data', 1)
                ->where('records.data.0.operation_id', $purchase->id));
        $this->get(route('payment-confirmations.export', ['operation_type' => 'purchase']))->assertOk()->assertDownload('confirmaciones.csv');
        $this->post(route('purchases.cancel', $purchase), ['reason' => 'Factura de compra anulada', 'idempotency_key' => 'cancel-purchase-test'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payment_confirmations', ['operation_type' => 'purchase', 'operation_id' => $purchase->id, 'status' => 'cancelled']);
    }

    public function test_open_quotation_creates_no_control_and_cancelled_sale_keeps_confirmation_history(): void
    {
        [, , , $product] = $this->tenant();
        $this->configure(['sale' => ['transfer']]);
        $this->post(route('quotations.store'), [
            'valid_until' => today()->addDay()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('quotations', 1);
        $this->assertDatabaseCount('payment_confirmations', 0);

        $this->sell($product, 'cancelled-pos-sale');
        $sale = Sale::query()->sole();
        $record = PaymentConfirmation::query()->sole();
        $this->transition($record, 'confirm', 0)->assertSessionHasNoErrors();
        $this->post(route('sales.cancel', $sale), ['reason' => 'Operación anulada', 'idempotency_key' => 'cancel-pos-admin-test'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $sale->refresh()->status);
        $this->assertSame('cancelled', $record->refresh()->status);
        $this->assertNotNull($record->confirmed_at);
        $this->assertSame(['confirmed', 'cancelled'], $record->history()->pluck('to_status')->all());
    }

    public function test_credit_transitions_never_reapply_finances_and_original_cancellation_is_terminal(): void
    {
        [$business, $branch, $user, $product] = $this->tenant();
        $this->configure(['customer_payment' => ['transfer'], 'sale' => ['cash']]);
        $customer = $this->customer($business);
        $sale = $this->creditSale($business, $branch, $user, $customer, $product);
        $this->assertDatabaseCount('payment_confirmations', 0);

        $this->pay($customer, 'legacy-transfer-test', 'bank_transfer');
        $this->pay($customer, 'legacy-transfer-test', 'transfer');
        $record = PaymentConfirmation::query()->sole();
        $this->assertSame($customer->id, $record->customer_id);
        $this->assertSame($user->id, $record->registered_by);
        $this->assertSame('BANK-123', $record->reference);
        $this->assertSame('75.00', $sale->refresh()->credit_balance);
        $financial = $this->financialSnapshot();

        $this->transition($record, 'observe', 0)->assertSessionHasErrors('reason');
        $this->transition($record, 'observe', 0, 'Referencia no coincide')->assertSessionHasNoErrors();
        $this->assertSame($financial, $this->financialSnapshot());
        $this->transition($record, 'confirm', 0)->assertSessionHasErrors('confirmation');
        $this->transition($record, 'reopen', 1, 'Revisar de nuevo')->assertSessionHasNoErrors();
        $this->assertSame($financial, $this->financialSnapshot());
        $this->transition($record, 'observe', 2, 'Revisión adicional')->assertSessionHasNoErrors();
        $this->transition($record, 'confirm', 3)->assertSessionHasNoErrors();
        $this->transition($record, 'confirm', 3)->assertSessionHasNoErrors();
        $this->assertSame($financial, $this->financialSnapshot());
        $this->transition($record, 'reverse', 4, 'Error de revisión')->assertSessionHasNoErrors();
        $this->assertSame($financial, $this->financialSnapshot());

        $payload = ['records' => [['id' => $record->id, 'version' => 5], ['id' => $record->id + 100, 'version' => 0]]];
        $this->post(route('payment-confirmations.bulk'), $payload)->assertSessionHas('success', '1 confirmadas, 0 omitidas, 1 rechazadas.');
        $this->post(route('payment-confirmations.bulk'), $payload)->assertSessionHas('success', '0 confirmadas, 1 omitidas, 1 rechazadas.');
        $this->assertSame($financial, $this->financialSnapshot());
        $this->assertSame(['observed', 'pending', 'observed', 'confirmed', 'pending', 'confirmed'], $record->history()->pluck('to_status')->all());
        $this->get(route('payment-confirmations.show', $record))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('PaymentConfirmations/Show')->has('history', 6)->where('record.confirmed_by', $user->id));

        $payment = CustomerCreditPayment::query()->sole();
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'cancel-original-payment'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $record->refresh()->status);
        $this->assertNotNull($record->confirmed_at);
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
        $this->transition($record, 'confirm', 7)->assertSessionHasErrors('confirmation');
        $this->assertSame('cancelled', $record->history()->reorder()->latest('version')->firstOrFail()->to_status);
    }

    public function test_supplier_check_is_applied_immediately_and_confirmations_remain_administrative(): void
    {
        [$business, $branch, $user, $product] = $this->tenant();
        TenantSetting::query()->where('business_id', $business->id)->update([
            'supplier_payables_enabled' => true,
            'defer_customer_check_payments' => true,
        ]);
        Permissions::assignDirectPermissions($user, [
            ...array_keys(PaymentConfirmationService::PERMISSIONS),
            'supplier_payables.view',
            'supplier_payables.pay',
            'supplier_payables.cancel',
        ]);
        $this->configure(['supplier_payment' => ['check']]);
        $this->purchase($product, $branch, 'credit', 'supplier-credit-purchase');
        $purchase = Purchase::query()->sole();
        $payload = [
            'idempotency_key' => 'supplier-payment-check',
            'amount' => '25.00',
            'payment_method' => 'check',
            'reference' => 'CH-101',
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post(route('supplier-payables.payments.store', $purchase->supplier_id), $payload)
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $payment = SupplierPayment::query()->sole();
        $record = PaymentConfirmation::query()->sole();
        $this->assertSame('completed', $payment->status);
        $this->assertDatabaseHas('supplier_payment_allocations', ['supplier_payment_id' => $payment->id, 'amount' => '25.00']);
        $this->assertDatabaseHas('payment_confirmations', [
            'id' => $record->id,
            'operation_type' => 'supplier_payment',
            'operation_id' => $payment->id,
            'supplier_id' => $purchase->supplier_id,
            'branch_id' => $branch->id,
            'registered_by' => $user->id,
            'payment_method' => 'check',
            'reference' => 'CH-101',
            'amount' => '25.00',
            'status' => 'pending',
        ]);
        $this->get(route('payment-confirmations.show', $record))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('PaymentConfirmations/Show')
            ->where('record.original_url', route('supplier-payables.statement', ['supplier' => $payment->supplier_id, 'tab' => 'payments']))
            ->where('record.financial_status', 'completed'));

        $financial = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson(), [
            'supplier_payable_accounts', 'supplier_payable_charges', 'supplier_payments',
            'supplier_payment_allocations', 'supplier_payable_movements', 'cash_movements',
        ]);
        $before = $financial();
        $show = route('payment-confirmations.show', $record);
        $return = route('supplier-payables.statement', ['supplier' => $payment->supplier_id, 'tab' => 'payments', 'payment_page' => 2], false);
        $this->get($show.'?'.http_build_query(['return_to' => $return]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('return_url', $return));
        $central = route('payment-confirmations.index', ['payment_method' => 'check', 'page' => 2], false);
        $confirmationContext = route('payment-confirmations.show', ['confirmation' => $record->id, 'return_to' => $central], false);
        $this->get(route('supplier-payables.statement', [
            'supplier' => $payment->supplier_id, 'tab' => 'payments', 'return_to' => $confirmationContext,
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('returnUrl', $confirmationContext));
        $this->get($confirmationContext)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('return_url', $central));
        $wrongSupplier = route('supplier-payables.statement', $payment->supplier_id + 1, false);
        $this->get($show.'?'.http_build_query(['return_to' => $wrongSupplier]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('return_url', null));
        $this->from('https://example.test')->patch(route('payment-confirmations.update', $record), [
            'action' => 'observe', 'version' => 0, 'reason' => 'Revisar el cheque', 'return_to' => '//example.test',
        ])->assertRedirect($show)->assertSessionHasNoErrors();
        $this->assertSame($before, $financial());
        $this->patch(route('payment-confirmations.update', $record), [
            'action' => 'confirm', 'version' => 1, 'return_to' => $return,
        ])->assertRedirect($return)->assertSessionHasNoErrors();
        $this->assertSame($before, $financial());
        $this->transition($record, 'reverse', 2, 'Corregir revisión')->assertSessionHasNoErrors();
        $this->assertSame($before, $financial());

        $this->post(route('supplier-payables.payments.cancel', $payment), [
            'idempotency_key' => 'supplier-payment-cancel', 'reason' => 'Cheque anulado',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $payment->refresh()->status);
        $this->assertSame('cancelled', $record->refresh()->status);
        $this->assertSame(['observed', 'confirmed', 'pending', 'cancelled'], $record->history()->pluck('to_status')->all());
        $this->assertDatabaseHas('payment_confirmation_events', [
            'payment_confirmation_id' => $record->id, 'to_status' => 'cancelled', 'reason' => 'Cheque anulado',
        ]);
        $this->transition($record, 'confirm', 4)->assertSessionHasErrors('confirmation');
    }

    public function test_permissions_and_bulk_scope_respect_tenant_and_branch(): void
    {
        [$outside, $outsideBranch, $outsideUser, $outsideProduct] = $this->tenant();
        $this->configure(['customer_payment' => ['transfer']]);
        $outsideCustomer = $this->customer($outside);
        $this->creditSale($outside, $outsideBranch, $outsideUser, $outsideCustomer, $outsideProduct);
        $this->pay($outsideCustomer, 'outside-tenant');
        $outsideRecord = PaymentConfirmation::query()->sole();

        [$business, $branch, $user, $product] = $this->tenant();
        $this->configure(['customer_payment' => ['transfer']]);
        $customer = $this->customer($business);
        $this->creditSale($business, $branch, $user, $customer, $product);
        $this->pay($customer, 'inside-branch');
        $record = PaymentConfirmation::query()->where('business_id', $business->id)->sole();
        $secondary = Branch::query()->create(['business_id' => $business->id, 'name' => 'Secundaria', 'code' => 'SEC', 'is_active' => true]);
        $payment = AccountsReceivable::recordPayment($customer, $secondary->id, 25, 'transfer', null, null, $user);
        $secondaryRecord = PaymentConfirmation::query()->where('business_id', $business->id)->where('operation_id', $payment->id)->sole();
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantSetting::query()->where('business_id', $business->id)->firstOrFail()->update(['use_branches' => true]);
        app(BranchAccessService::class)->replaceAccess($user, false, [$branch->id], $branch->id);

        $owner = User::factory()->create(['business_id' => $business->id, 'role' => 'owner', 'is_active' => true]);
        Permissions::assignRole($owner, 'owner');
        app(BranchAccessService::class)->replaceAccess($owner, false, [$branch->id], $branch->id);
        $this->actingAs($owner)->get(route('payment-confirmations.index'))->assertOk();
        $this->get('/payment-confirmations/settings')->assertNotFound();
        $reader = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($reader, ['payment_confirmations.view']);
        app(BranchAccessService::class)->replaceAccess($reader, false, [$branch->id], $branch->id);
        $this->actingAs($reader);
        $this->patch(route('payment-confirmations.update', $record), ['action' => 'confirm', 'version' => 0])->assertForbidden();

        $this->actingAs($user)->get(route('payment-confirmations.show', $outsideRecord))->assertNotFound();
        $this->get(route('payment-confirmations.show', $secondaryRecord))->assertNotFound();
        $this->post(route('payment-confirmations.bulk'), ['records' => collect([$record, $outsideRecord, $secondaryRecord])
            ->map(fn ($row) => ['id' => $row->id, 'version' => 0])->all()])
            ->assertSessionHas('success', '1 confirmadas, 0 omitidas, 2 rechazadas.');
        $this->assertSame('pending', $outsideRecord->refresh()->status);
        $this->assertSame('pending', $secondaryRecord->refresh()->status);
    }

    public function test_confirmation_menu_availability_uses_effective_settings_and_authorized_history(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $settings = TenantSetting::query()->where('business_id', $business->id)->sole();
        $assertAvailability = fn (bool $visible) => $this->get(route('payment-confirmations.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.payment_confirmations_readable', $visible));
        $assertAvailability(false);
        $this->postJson(route('payment-confirmations.bulk'), ['records' => [['id' => 1, 'version' => 0]]])->assertForbidden();
        $this->configure(['customer_payment' => ['mercadopago']]);
        $assertAvailability(false);
        $settings->refresh()->update(['payment_confirmations_enabled' => false, 'defer_customer_check_payments' => true]);
        $assertAvailability(true);

        $settings->update(['defer_customer_check_payments' => false]);
        $this->configure(['customer_payment' => ['transfer']]);
        $assertAvailability(true);
        $customer = $this->customer($business);
        $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->pay($customer, 'menu-history-credit');
        $record = PaymentConfirmation::query()->sole();
        $settings->refresh()->update(['payment_confirmations_enabled' => false]);
        $assertAvailability(true);
        $this->get(route('payment-confirmations.show', $record))->assertOk();
        $this->patch(route('payment-confirmations.update', $record), ['action' => 'confirm', 'version' => 0])->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $record->fresh()->status);
        $assertAvailability(true);

        $secondary = Branch::query()->create(['business_id' => $business->id, 'name' => 'Sin confirmaciones', 'code' => 'SIN-CONF', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $settings->update(['use_branches' => true]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$secondary->id], $secondary->id);
        $this->actingAs($owner->fresh());
        $assertAvailability(false);

        $cashier = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($cashier, 'cashier');
        app(BranchAccessService::class)->replaceAccess($cashier, false, [$branch->id], $branch->id);
        $this->actingAs($cashier->fresh())->get(route('payment-confirmations.index'))->assertForbidden();
    }

    public function test_existing_receivable_can_be_collected_and_reversed_with_credit_sales_disabled(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $sale = $this->creditSale($business, $branch, $owner, $customer, $product);
        $business->tenantSetting()->firstOrFail()->update(['enable_credit_sales' => false]);

        $this->get(route('credits.payments.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.enable_credit_sales', false)
                ->where('features.credit_collections_available', true)->has('payment_form'));
        $this->getJson(route('credits.payments.customers'))->assertOk()->assertJsonCount(1, 'customers')
            ->assertJsonPath('customers.0.id', $customer->id);
        $this->postJson(route('sales.store'), [
            'idempotency_key' => 'sale-after-credit-disable', 'document_type' => 'receipt', 'payment_condition' => 'credit',
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'doc_type' => $customer->doc_type, 'doc_number' => $customer->doc_number],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_condition');
        $this->assertDatabaseCount('sales', 1);
        $this->postJson(route('credits.accounts.adjustments.store', $customer))->assertForbidden();
        $this->pay($customer, 'collection-after-credit-disable');
        $this->assertSame('75.00', $sale->refresh()->credit_balance);
        $payment = CustomerCreditPayment::query()->sole();
        $this->get(route('credits.payments.print', $payment))->assertOk();
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'reverse-after-credit-disable'])
            ->assertSessionHasNoErrors();
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
    }

    public function test_confirmations_appear_before_the_management_group_headings_in_both_navigation_renderers(): void
    {
        $layout = file_get_contents(resource_path('js/Layouts/AuthenticatedLayout.tsx'));
        $standalone = "features.payment_confirmations_readable && can('payment_confirmations.view') ? { label: 'Confirmaciones'";
        $this->assertStringContainsString($standalone, $layout);
        $this->assertLessThan(strpos($layout, "group: 'Créditos de Clientes'"), strpos($layout, $standalone));
        $this->assertSame(2, substr_count($layout, 'items={managementItems}'));
        $this->assertSame(2, substr_count($layout, 'item.group !== items[index - 1]?.group'));
    }

    public function test_credit_presentation_settings_are_only_saved_by_super_admin_for_the_selected_tenant(): void
    {
        [$other] = $this->tenant();
        [$business, , $owner] = $this->tenant();
        Permissions::assignDirectPermissions($owner, ['payment_confirmations.configure']);
        $url = route('super-admin.tenants.update', $business);
        $payload = [
            'name' => $business->name, 'country' => 'GT', 'is_active' => true,
            'max_users' => 10, 'receipt_format' => 'ticket', 'allow_receipts' => true, 'modules' => ['pos', 'credits'],
            'payment_confirmations_enabled' => false, 'defer_customer_check_payments' => true,
            'payment_confirmation_methods' => ['customer_payment' => ['bank_transfer'], 'supplier_payment' => ['check']],
            'credit_statement_view' => 'notebook', 'credit_notebook_colors' => ['payment' => '#047857'],
        ];
        $this->put($url, $payload)->assertForbidden();
        $this->put('/payment-confirmations/settings', ['enabled' => true])->assertNotFound();
        $this->assertFalse((bool) $business->tenantSetting()->firstOrFail()->defer_customer_check_payments);

        $superAdmin = User::factory()->create(['is_super_admin' => true, 'is_active' => true, 'role' => 'super_admin']);
        $this->actingAs($superAdmin)->put($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $settings = $business->tenantSetting()->firstOrFail();
        $this->assertTrue($settings->defer_customer_check_payments);
        $this->assertFalse($settings->payment_confirmations_enabled);
        $this->assertSame(['transfer'], $settings->payment_confirmation_methods['customer_payment']);
        $this->assertSame(['check'], $settings->payment_confirmation_methods['supplier_payment']);
        $this->assertSame(['payment' => '#047857'], $settings->credit_notebook_colors);
        $this->assertFalse((bool) $other->tenantSetting()->firstOrFail()->defer_customer_check_payments);
        $this->assertNull($other->tenantSetting()->firstOrFail()->credit_notebook_colors);

        $this->from(route('super-admin.tenants.edit', $business))
            ->put($url, [...$payload, 'credit_notebook_colors' => ['payment' => 'url(externo)']])
            ->assertSessionHasErrors('credit_notebook_colors.payment');
        $this->assertSame(['payment' => '#047857'], $settings->fresh()->credit_notebook_colors);
        $this->put($url, [...$payload, 'credit_notebook_colors' => null])->assertSessionHasNoErrors();
        $this->assertNull($settings->fresh()->credit_notebook_colors);
    }

    public function test_historical_import_preserves_evidence_with_unknown_actor_without_financial_effects(): void
    {
        [$business, $branch, $user, $product] = $this->tenant();
        $customer = $this->customer($business);
        $this->creditSale($business, $branch, $user, $customer, $product);
        $this->pay($customer, 'historical-payment');
        $payment = CustomerCreditPayment::query()->sole();
        $before = $this->financialSnapshot();
        $id = DB::table('payment_confirmations')->insertGetId([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'operation_type' => 'customer_payment',
            'operation_id' => $payment->id, 'component_id' => 0, 'payment_method' => 'transfer', 'amount' => '25',
            'currency' => 'GTQ', 'customer_id' => $customer->id, 'status' => 'confirmed',
            'registered_at' => '2020-01-01T15:00:00Z', 'confirmed_at' => null, 'confirmed_on' => '2020-01-02',
            'import_source' => 'legacy', 'historical_id' => 'AB-99', 'notes' => 'Hora y usuario de confirmación desconocidos.',
        ]);
        $this->get(route('payment-confirmations.show', $id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('PaymentConfirmations/Show')->where('record.status', 'confirmed')->where('record.confirmed_by', null)
            ->where('record.confirmed_at', null)->where('record.confirmed_on', '2020-01-02')->where('record.historical_id', 'AB-99'));
        $this->assertSame($before, $this->financialSnapshot());
    }
}
