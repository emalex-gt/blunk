<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashRegisterSession;
use App\Models\ProductBranchStock;
use App\Models\SupplierPayableAccount;
use App\Models\SupplierPayableCharge;
use App\Models\SupplierPayableMovement;
use App\Models\SupplierPayment;
use App\Models\TenantModule;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Support\CashRegister;
use App\Support\CashRegisterClosingOperations;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

class SupplierPayablesTest extends SupplierPayablesTestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        parent::beforeRefreshingDatabase();
    }

    public function test_disabled_tenant_has_no_backfill_and_only_later_credit_purchases_create_one_charge(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $supplier = $this->supplier($business);
        $this->assertFalse((bool) $business->tenantSetting()->firstOrFail()->supplier_payables_enabled);
        $settingsUrl = route('super-admin.tenants.update', $business);
        $settings = [
            'name' => $business->name, 'country' => 'GT', 'is_active' => true,
            'max_users' => 10, 'receipt_format' => 'ticket', 'allow_receipts' => true,
            'enable_credit_sales' => true,
            'modules' => ['pos', 'purchases', 'credits', 'cash_register'],
        ];
        $admin = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($admin, 'admin');
        foreach (Permissions::supplierPayablesOperationalKeys() as $permission) {
            $this->assertTrue(Permissions::userHas($owner, $permission));
            $this->assertFalse(Permissions::userHas($admin, $permission));
        }
        $this->assertFalse(Permissions::userHas($owner, 'supplier_payables.configure'));
        $this->put($settingsUrl, $settings + ['supplier_payables_enabled' => true])->assertForbidden();
        // A previously granted configuration permission cannot restore the removed tenant endpoint.
        Permissions::assignDirectPermissions($owner, ['supplier_payables.configure']);
        $this->patch('/supplier-payables/settings', ['enabled' => true])->assertNotFound();
        $this->buy($supplier, $product, $branch, '100.00001', 'credit-before-module');
        $this->assertDatabaseCount('supplier_payable_charges', 0);
        $superAdmin = User::factory()->create(['is_super_admin' => true, 'is_active' => true, 'role' => 'super_admin']);
        $this->actingAs($superAdmin)->put($settingsUrl, $settings + ['supplier_payables_enabled' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($business->tenantSetting()->firstOrFail()->supplier_payables_enabled);
        $this->put($settingsUrl, $settings)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($business->tenantSetting()->firstOrFail()->supplier_payables_enabled);
        $this->actingAs($owner->fresh());
        $this->buy($supplier, $product, $branch, '25', 'cash-purchase-outside', 'cash');
        $credit = $this->buy($supplier, $product, $branch, '12.34567', 'credit-after-module', due: '2027-01-12');
        $this->buy($supplier, $product, $branch, '12.34567', 'credit-after-module', due: '2027-01-12');

        $charge = SupplierPayableCharge::query()->sole();
        $this->assertSame($credit->id, $charge->purchase_id);
        $this->assertSame('12.34567', $charge->outstanding);
        $this->assertSame('2027-01-12', $charge->due_date->toDateString());
        $this->assertNull($credit->cash_register_session_id);
        $this->assertSame('12.34567', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertDatabaseCount('purchases', 3);
        $this->assertDatabaseCount('supplier_payable_movements', 1);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_supplier_payments_apply_fifo_and_leave_other_suppliers_untouched(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->enablePayables();
        $firstSupplier = $this->supplier($business);
        $otherSupplier = $this->supplier($business, 'Proveedor B');
        $first = $this->buy($firstSupplier, $product, $branch, '50', 'fifo-first-purchase');
        $second = $this->buy($firstSupplier, $product, $branch, '30', 'fifo-second-purchase');
        $other = $this->buy($otherSupplier, $product, $branch, '70', 'fifo-other-provider');

        $this->supplierPay($firstSupplier, '60', 'fifo-payment-60')->assertSessionHasNoErrors();
        $this->supplierPay($firstSupplier, '60.00', 'fifo-payment-60')->assertSessionHasNoErrors();
        $this->supplierPay($firstSupplier, '61', 'fifo-payment-60')->assertSessionHasErrors('idempotency_key');
        $this->assertDatabaseCount('supplier_payments', 1);
        $this->assertDatabaseCount('supplier_payment_allocations', 2);
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $first->id, 'status' => 'paid', 'outstanding' => 0]);
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $second->id, 'status' => 'partial', 'outstanding' => 20]);
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $other->id, 'status' => 'pending', 'outstanding' => 70]);
        $this->supplierPay($firstSupplier, '20', 'fifo-final-payment', 'deposit')->assertSessionHasNoErrors();

        $this->assertSame('0.00000', SupplierPayableAccount::query()->where('supplier_id', $firstSupplier->id)->sole()->current_balance);
        $this->assertSame('70.00000', SupplierPayableAccount::query()->where('supplier_id', $otherSupplier->id)->sole()->current_balance);
        $this->assertDatabaseCount('cash_movements', 0);
        $payment = SupplierPayment::query()->firstOrFail();
        $this->get(route('supplier-payables.payments.print', $payment))->assertOk()->assertSee($firstSupplier->name);
        $this->get(route('supplier-payables.statement.print', $firstSupplier))->assertOk()->assertSee('Saldo contable global actual');
        $this->get(route('supplier-payables.charges.show', SupplierPayableCharge::query()->where('purchase_id', $first->id)->sole()))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('SupplierPayables/Purchase')->where('charge.purchase.items.0.product_name', $product->name));
    }

    public function test_advances_are_explicit_and_applied_once_to_later_purchases(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->enablePayables();
        $supplier = $this->supplier($business);
        $initial = $this->buy($supplier, $product, $branch, '80', 'initial-credit-purchase');
        $payOnly = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($payOnly, ['supplier_payables.pay']);
        $this->actingAs($payOnly)->supplierPay($supplier, '120', 'accidental-overpay')->assertSessionHasErrors('amount');
        $this->post(route('supplier-payables.payments.store', $supplier), [
            'idempotency_key' => 'advance-not-permitted', 'amount' => '120', 'payment_method' => 'transfer', 'kind' => 'advance',
        ])->assertForbidden();

        $this->actingAs($owner->fresh())->supplierPay($supplier, '120', 'explicit-supplier-advance', kind: 'advance')->assertSessionHasNoErrors();
        $payment = SupplierPayment::query()->sole();
        $this->assertSame('40.00000', $payment->advance_remaining);
        $this->assertSame('-40.00000', SupplierPayableAccount::query()->sole()->current_balance);
        $next = $this->buy($supplier, $product, $branch, '25', 'covered-by-advance-purchase');
        $last = $this->buy($supplier, $product, $branch, '20', 'partially-covered-purchase');
        $this->assertSame('0.00000', $payment->refresh()->advance_remaining);
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $next->id, 'status' => 'paid', 'outstanding' => 0]);
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $last->id, 'status' => 'partial', 'outstanding' => 5]);

        $this->post(route('supplier-payables.payments.cancel', $payment), [
            'reason' => 'Anticipo devuelto', 'idempotency_key' => 'cancel-explicit-advance',
        ])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $payment->refresh()->status);
        $this->assertSame('125.00000', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $initial->id, 'status' => 'pending', 'outstanding' => 80]);
        $this->assertSame(3, DB::table('supplier_payment_allocations')->whereNotNull('reversed_at')->count());
    }

    public function test_cash_payment_and_reversal_use_cash_once_and_purchase_cannot_be_cancelled_until_allocation_is_reversed(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->enablePayables();
        $supplier = $this->supplier($business);
        $purchase = $this->buy($supplier, $product, $branch, '60', 'purchase-before-cash-payment');
        $this->supplierPay($supplier, '20', 'cash-supplier-payment', 'cash')->assertSessionHasNoErrors();
        $payment = SupplierPayment::query()->sole();
        $session = CashRegisterSession::query()->sole();
        $this->assertSame(-20.0, CashRegister::expectedCash($session->id));
        $this->assertDatabaseHas('cash_movements', ['type' => 'supplier_payment', 'reference_id' => $payment->id, 'amount' => -20]);
        $this->assertSame(1, CashRegisterClosingOperations::forSession($session, 'cash', 'supplier_payment')['detail_total']);
        $this->post(route('purchases.cancel', $purchase), ['reason' => 'Compra incorrecta'])->assertSessionHasErrors('reason');
        $this->assertSame('completed', $purchase->refresh()->status);
        $this->assertSame('11.0000', ProductBranchStock::query()->sole()->stock);

        $cancel = ['reason' => 'Pago devuelto a caja', 'idempotency_key' => 'cash-supplier-payment-cancel'];
        $this->post(route('supplier-payables.payments.cancel', $payment), $cancel)->assertSessionHasNoErrors();
        $this->post(route('supplier-payables.payments.cancel', $payment), $cancel)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('cash_movements', ['type' => 'supplier_payment_cancel', 'reference_id' => $payment->id, 'amount' => 20]);
        $this->assertSame(0.0, CashRegister::expectedCash($session->id));
        $this->assertDatabaseCount('cash_movements', 2);
        $this->post(route('purchases.cancel', $purchase), ['reason' => 'Compra incorrecta'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $purchase->refresh()->status);
        $this->assertSame('cancelled', SupplierPayableCharge::query()->sole()->status);
        $this->assertSame('0.00000', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertDatabaseCount('cash_movements', 2);

        $session->update(['status' => 'closed', 'closed_at' => now()]);
        $this->buy($supplier, $product, $branch, '10', 'purchase-no-open-cash');
        $this->supplierPay($supplier, '10', 'cash-payment-no-session', 'cash')->assertSessionHasErrors('cash_register');
        $this->assertDatabaseCount('supplier_payments', 1);
    }

    public function test_signed_adjustments_and_compensation_leave_inventory_and_purchase_residual_unchanged(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->enablePayables();
        $supplier = $this->supplier($business);
        $this->buy($supplier, $product, $branch, '40', 'purchase-before-adjustment');
        $post = fn ($direction, $amount, $key) => $this->post(route('supplier-payables.adjustments.store', $supplier), [
            'direction' => $direction, 'amount' => $amount, 'reason' => 'Regularización documentada', 'idempotency_key' => $key,
        ]);
        $post('debit', '5.15001', 'adjust-provider-debit')->assertSessionHasNoErrors();
        $post('credit', '2.30002', 'adjust-provider-credit')->assertSessionHasNoErrors();
        $adjustment = SupplierPayableMovement::query()->latest('id')->firstOrFail();
        $this->assertSame('42.84999', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertSame('-2.30002', $adjustment->amount);
        $original = $adjustment->getAttributes();
        $url = route('supplier-payables.adjustments.reverse', $adjustment);
        $payload = ['reason' => 'Motivo de compensación', 'idempotency_key' => 'reverse-provider-adjustment'];
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHasNoErrors();

        $this->assertSame($original, $adjustment->refresh()->getAttributes());
        $this->assertSame('45.15001', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertDatabaseHas('supplier_payable_movements', ['reversal_of_id' => $adjustment->id, 'amount' => '2.30002']);
        $this->assertSame('40.00000', SupplierPayableCharge::query()->sole()->outstanding);
        $this->assertSame('11.0000', ProductBranchStock::query()->sole()->stock);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_non_cash_abono_reconciles_a_debit_adjustment_without_creating_an_advance(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->enablePayables();
        $supplier = $this->supplier($business);
        $this->buy($supplier, $product, $branch, '50.12345', 'purchase-before-debit-offset');
        $this->post(route('supplier-payables.adjustments.store', $supplier), [
            'direction' => 'debit', 'amount' => '1.23456', 'reason' => 'Ajuste fuera de compras', 'idempotency_key' => 'adjustment-offset',
        ])->assertSessionHasNoErrors();
        $this->supplierPay($supplier, '51.35801', 'precise-adjustment-offset')->assertSessionHasNoErrors();
        $payment = SupplierPayment::query()->sole();
        $this->assertSame('1.23456', $payment->unallocated_amount);
        $this->assertSame('0.00000', $payment->advance_amount);
        $this->assertSame('0.00000', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertSame('paid', SupplierPayableCharge::query()->sole()->status);
        $subsequent = $this->buy($supplier, $product, $branch, '10', 'not-covered-by-adjustment-offset');
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $subsequent->id, 'outstanding' => 10]);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_aging_csv_and_zero_balance_are_available_and_operations_respect_tenant_and_branch(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 18:00:00', 'UTC'));
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->enablePayables();
        $supplier = $this->supplier($business, '=Proveedor exportación');
        $zero = $this->supplier($business, 'Proveedor saldo cero');
        $this->buy($supplier, $product, $branch, '45', 'purchase-overdue', due: '2026-11-10');
        $this->buy($supplier, $product, $branch, '25', 'purchase-due-soon', due: '2026-12-01');
        $this->get(route('supplier-payables.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('SupplierPayables/Index'));
        $this->get(route('supplier-payables.statement', $zero))->assertOk()->assertInertia(fn (Assert $page) => $page->component('SupplierPayables/Statement'));
        $this->get(route('supplier-payables.reports.aging'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('SupplierPayables/Aging')->where('rows.data.0.days_1_30', '45.00000')->where('rows.data.0.not_due', '25.00000'));
        $csv = $this->get(route('supplier-payables.reports.aging.csv'))->assertOk();
        $this->assertStringContainsString("'=Proveedor exportación", $csv->streamedContent());
        $this->assertStringContainsString('70.00000,0,25.00000,45.00000,0,0', $csv->streamedContent());

        $this->supplierPay($supplier, '10', 'payment-before-branch-restriction')->assertSessionHasNoErrors();
        $payment = SupplierPayment::query()->sole();
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra', 'code' => 'AP-OTRA', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true]);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$otherBranch->id], $otherBranch->id);
        $this->actingAs($owner->fresh())->post(route('supplier-payables.payments.cancel', $payment), [
            'reason' => 'Pago de sucursal ajena', 'idempotency_key' => 'cancel-payment-wrong-branch',
        ])->assertForbidden();
        $this->get(route('supplier-payables.payments.print', $payment))->assertForbidden();
        $this->get(route('supplier-payables.statement', $supplier))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.current_balance', '60.00000')
                ->has('charges.data', 0)->has('payments.data', 0)->has('movements.data', 0));

        [$foreignBusiness, , $foreign] = $this->tenant();
        $this->enablePayables();
        $this->get(route('supplier-payables.statement', $supplier))->assertForbidden();
        $this->assertNotSame($foreignBusiness->id, $supplier->business_id);

        $reader = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($reader, ['supplier_payables.view']);
        app(BranchAccessService::class)->replaceAccess($reader, false, [$branch->id], $branch->id);
        $this->actingAs($reader->fresh())->get(route('supplier-payables.reports.aging'))->assertForbidden();
        $this->get(route('supplier-payables.statement.csv', $supplier))->assertForbidden();
        $this->get(route('supplier-payables.statement', $supplier))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('movements.data.0.balance_after', null));
    }

    public function test_supplier_navigation_filters_preserve_purchase_history_and_context(): void
    {
        [$business, $branch, , $product] = $this->tenant();
        $this->enablePayables();
        $supplier = $this->supplier($business, 'Proveedor con historial');
        $this->supplier($business, 'Proveedor sin coincidencia');
        $this->buy($supplier, $product, $branch, '20', 'documento-liquidado');
        $this->supplierPay($supplier, '20', 'abono-documento-liquidado')->assertSessionHasNoErrors();
        $openPurchase = $this->buy($supplier, $product, $branch, '40', 'documento-pendiente');

        $this->get(route('supplier-payables.index', ['search' => 'DOCUMENTO-LIQUIDADO']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 1)->where('accounts.data.0.id', $supplier->id));

        $statement = route('supplier-payables.statement', [
            'supplier' => $supplier, 'tab' => 'charges', 'charge_status' => 'all', 'charge_page' => 1,
        ], absolute: false);
        $this->get($statement)->assertOk()->assertInertia(fn (Assert $page) => $page->where('tab', 'charges')
            ->where('filters.charge_status', 'all')->has('charges.data', 2));
        $this->get(route('supplier-payables.statement', $supplier))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('charges.data', 1)->where('charges.data.0.status', 'pending'));

        $charge = SupplierPayableCharge::query()->where('purchase_id', $openPurchase->id)->sole();
        $this->get(route('supplier-payables.charges.show', ['charge' => $charge, 'return_to' => $statement]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('returnUrl', $statement));
        $this->get(route('supplier-payables.charges.show', ['charge' => $charge, 'return_to' => '/sales']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('returnUrl', null));

        $this->enablePayables(false);
        $this->get(route('supplier-payables.reports.aging'))->assertForbidden();
        $this->get(route('supplier-payables.reports.aging.csv'))->assertForbidden();
        $this->get(route('supplier-payables.statement', ['supplier' => $supplier, 'tab' => 'payments']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'payments')->has('payments.data', 1));
        $this->post(route('supplier-payables.payments.store', $supplier), [
            'amount' => '10.00', 'payment_method' => 'transfer', 'idempotency_key' => 'blocked-disabled-supplier-payment',
        ])->assertForbidden();
    }

    public function test_historical_import_data_is_readable_without_recreating_financial_or_operational_effects(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $supplier = $this->supplier($business);
        $legacy = $this->buy($supplier, $product, $branch, '48', 'historical-credit-purchase');
        $this->enablePayables();
        $before = $this->financialSnapshot();
        $account = DB::table('supplier_payable_accounts')->insertGetId([
            'supplier_id' => $supplier->id, 'business_id' => $business->id, 'current_balance' => '-12',
        ]);
        $common = [
            'supplier_id' => $supplier->id, 'business_id' => $business->id, 'branch_id' => $branch->id, 'account_id' => $account,
            'occurred_at' => '2022-10-01 18:00:00', 'import_source' => 'legacy-fixture',
        ];
        $charge = DB::table('supplier_payable_charges')->insertGetId($common + [
            'purchase_id' => $legacy->id, 'historical_id' => 'purchase-88', 'amount' => 48, 'outstanding' => 0, 'status' => 'paid',
        ]);
        $payment = DB::table('supplier_payments')->insertGetId(['branch_id' => null] + $common + [
            'historical_id' => 'payment-27', 'amount' => 60, 'method' => 'transfer', 'status' => 'completed',
            'advance_amount' => 12, 'advance_remaining' => 12,
        ]);
        DB::table('supplier_payment_allocations')->insert([
            'business_id' => $business->id, 'supplier_payment_id' => $payment, 'supplier_payable_charge_id' => $charge,
            'historical_id' => 'allocation-1', 'import_source' => 'legacy-fixture', 'occurred_at' => $common['occurred_at'], 'amount' => 48, 'kind' => 'payment',
        ]);
        DB::table('supplier_payable_movements')->insert([
            $common + ['purchase_id' => $legacy->id, 'supplier_payment_id' => null, 'historical_id' => 'move-01', 'type' => 'charge', 'amount' => 48, 'balance_after' => 48],
            ['branch_id' => null] + $common + ['purchase_id' => null, 'supplier_payment_id' => $payment, 'historical_id' => 'move-02', 'type' => 'payment', 'amount' => -60, 'balance_after' => -12],
        ]);

        $this->get(route('supplier-payables.statement', $supplier))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('payments.data', 1)->has('movements.data', 2));
        $this->get(route('supplier-payables.payments.print', $payment))->assertOk()->assertSee('Comprobante de abono histórico');
        $this->assertSame('-12.00000', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertNull(SupplierPayment::query()->sole()->created_by);
        $this->assertSame($before, $this->financialSnapshot());

        $newPurchase = $this->buy($supplier, $product, $branch, '8', 'purchase-after-historical-advance');
        $this->assertDatabaseHas('supplier_payable_charges', ['purchase_id' => $newPurchase->id, 'status' => 'paid']);
        $this->assertSame('-4.00000', SupplierPayableAccount::query()->sole()->current_balance);
        $this->assertSame('4.00000', SupplierPayment::query()->sole()->advance_remaining);
        $this->assertDatabaseCount('cash_movements', 0);
    }
}
