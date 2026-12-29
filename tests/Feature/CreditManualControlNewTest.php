<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerCreditAccount;
use App\Models\CashRegisterSession;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditBalanceAdjustment;
use App\Models\CustomerCreditPayment;
use App\Models\TenantModule;
use App\Models\ManualBillingAdjustment;
use App\Models\ManualBillingControl;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ManualBillingControlService;
use App\Services\ManualBillingInventory;
use App\Services\BranchAccessService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\CheckoutPaymentMethods;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreditManualControlNewTest extends TestCase
{
    use RefreshDatabase;

    // Fail before RefreshDatabase can migrate anything except the dedicated test DB.
    public function beforeRefreshingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('blunk_test', \Illuminate\Support\Facades\DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Permissions::syncDefaults();
    }

    public static function countryPaymentMethods(): iterable
    {
        foreach (['GT', 'AR'] as $country) {
            foreach (CheckoutPaymentMethods::codesForCountry($country) as $method) {
                yield "$country/$method" => [$country, $method];
            }
        }
    }

    #[DataProvider('countryPaymentMethods')]
    public function test_payment_endpoint_accepts_country_methods(string $country, string $method): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $business->update(['country' => $country, 'currency' => $country === 'AR' ? 'ARS' : 'GTQ']);
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        if ($method === 'cash') {
            $this->openCash($business, $branch, $user);
        }

        $this->pay($customer, 25, $method)->assertRedirect()->assertSessionHasNoErrors();

        $payment = CustomerCreditPayment::query()->sole();
        $this->assertSame($method, $payment->payment_method);
        $this->assertSame('25.00', $payment->amount);
        $this->assertSame('BANK-123', $payment->reference);
        $this->assertSame($user->id, $payment->created_by);
        $this->assertSame('75.00', $payment->account->current_balance);
        $this->assertSame('75.00', $sale->refresh()->credit_balance);
        $this->assertDatabaseHas('customer_account_movements', ['payment_id' => $payment->id, 'type' => 'payment', 'amount' => 25, 'payment_method' => $method]);
        $this->assertDatabaseCount('cash_movements', $method === 'cash' ? 1 : 0);
        if ($method === 'cash') {
            $this->assertDatabaseHas('cash_movements', ['type' => 'credit_payment_cash', 'amount' => 25, 'reference_id' => $payment->id]);
        }
    }

    public function test_historical_transfer_remains_readable_and_new_alias_is_canonical_and_idempotent(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $this->chargedSale($business, $branch, $customer, $user);
        $historical = AccountsReceivable::recordPayment($customer, $branch->id, 10, 'bank_transfer', 'OLD', null, $user);
        $this->pay($customer, 20, 'bank_transfer', 'transfer-alias-01')->assertSessionHasNoErrors();
        $this->pay($customer, 20, 'transfer', 'transfer-alias-01')->assertSessionHasNoErrors();

        $this->assertSame('bank_transfer', $historical->refresh()->payment_method);
        $this->assertDatabaseCount('customer_credit_payments', 2);
        $this->assertSame('transfer', CustomerCreditPayment::query()->latest('id')->firstOrFail()->payment_method);
        $this->assertSame('70.00', $historical->account->current_balance);
        $this->get(route('credits.payments.print', $historical))->assertOk();
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_mercadopago_is_visible_and_can_be_cancelled_without_moving_cash(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $business->update(['country' => 'AR', 'currency' => 'ARS']);
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        $this->openCash($business, $branch, $user);

        $this->pay($customer, 25, 'mercadopago')->assertRedirect()->assertSessionHasNoErrors();
        $payment = CustomerCreditPayment::query()->sole();
        $this->assertSame('mercadopago', $payment->payment_method);
        $this->get(route('credits.payments.index', ['payment_method' => 'mercadopago']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Credits/Payments')
                ->has('payments.data', 1)->where('payments.data.0.id', $payment->id)
                ->where('payments.data.0.payment_method', 'mercadopago'));
        $this->get(route('credits.payments.print', $payment))->assertOk()->assertSee('MercadoPago');
        $this->assertDatabaseCount('cash_movements', 0);

        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'cancel-mercadopago'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $payment->refresh()->status);
        $this->assertSame('unpaid', $sale->refresh()->payment_status);
        $this->assertLedgerBalance($customer, '100.00');
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_mercadopago_is_rejected_outside_argentina(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        $this->pay($customer, 25, 'mercadopago')->assertSessionHasErrors('payment_method');
        $this->assertDatabaseCount('customer_credit_payments', 0);
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
    }

    public function test_credit_and_manual_billing_mutations_require_permissions(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        $this->chargedSale($business, $branch, $customer, $user);
        [$sale] = $this->manualSale($business, $branch, $customer);
        $control = app(ManualBillingControlService::class)->capture($sale);
        $this->actingAs(User::factory()->create([
            'business_id' => $business->id, 'current_branch_id' => $branch->id, 'is_active' => true,
        ]));

        $this->pay($customer, 25)->assertForbidden();
        $this->adjustCredit($customer, 'debit', 25)->assertForbidden();
        $this->post(route('manual-billing.resolve', $control), ['status' => 'confirmed'])->assertForbidden();
        $this->post(route('manual-billing.bulk'), ['ids' => [$control->id], 'status' => 'not_invoiced', 'reason' => 'Sin factura'])
            ->assertForbidden();
        $this->assertDatabaseCount('customer_credit_payments', 0);
        $this->assertDatabaseCount('customer_credit_balance_adjustments', 0);
        $this->assertSame('pending', $control->refresh()->status);
    }

    public function test_manual_controls_and_credit_payments_are_scoped_to_tenant_and_branch(): void
    {
        [$otherBusiness, $otherBranch, $otherUser, $otherCustomer] = $this->context(true);
        $this->chargedSale($otherBusiness, $otherBranch, $otherCustomer, $otherUser);
        $otherPayment = AccountsReceivable::recordPayment($otherCustomer, $otherBranch->id, 25, 'transfer', null, null, $otherUser);
        [$otherSale] = $this->manualSale($otherBusiness, $otherBranch, $otherCustomer);
        $service = app(ManualBillingControlService::class);
        $otherControl = $service->capture($otherSale);

        [$business, $branch, $user, $customer] = $this->context(true);
        $this->chargedSale($business, $branch, $customer, $user);
        $secondary = Branch::query()->create(['business_id' => $business->id, 'name' => 'Secundaria', 'code' => 'SEC', 'is_active' => true]);
        $secondaryPayment = AccountsReceivable::recordPayment($customer, $secondary->id, 25, 'transfer', null, null, $user);
        [$secondarySale] = $this->manualSale($business, $secondary, $customer);
        $secondaryControl = $service->capture($secondarySale);
        [$sale] = $this->manualSale($business, $branch, $customer);
        $control = $service->capture($sale);

        $this->pay($otherCustomer, 25)->assertNotFound();
        foreach ([$otherPayment, $secondaryPayment] as $payment) {
            $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'cancel-outside-branch'])->assertForbidden();
            $this->assertSame('completed', $payment->refresh()->status);
        }
        foreach ([$otherControl, $secondaryControl] as $outsideControl) {
            $this->post(route('manual-billing.resolve', $outsideControl), ['status' => 'confirmed'])->assertForbidden();
        }
        $this->post(route('manual-billing.bulk'), ['ids' => [$control->id, $secondaryControl->id, $otherControl->id], 'status' => 'confirmed'])
            ->assertRedirect()->assertSessionHas('success', '1 controles actualizados.');
        $this->assertSame('confirmed', $control->refresh()->status);
        $this->assertSame('pending', $secondaryControl->refresh()->status);
        $this->assertSame('pending', $otherControl->refresh()->status);
    }

    public function test_cash_without_open_register_is_rejected_without_financial_effects(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        $this->pay($customer, 25, 'cash')->assertSessionHasErrors('cash_register');
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
        $this->assertSame('100.00', AccountsReceivable::accountFor($customer)->current_balance);
        $this->assertDatabaseCount('customer_credit_payments', 0);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public static function adjustmentDirections(): array
    {
        return ['increase' => ['debit', '130.00', 'credit'], 'decrease' => ['credit', '70.00', 'debit']];
    }

    #[DataProvider('adjustmentDirections')]
    public function test_adjustment_reconciles_and_reversal_is_compensatory_and_cannot_repeat(string $direction, string $balance, string $reverseDirection): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        $this->adjustCredit($customer, $direction, 30)->assertSessionHasNoErrors();
        $original = CustomerCreditBalanceAdjustment::query()->sole();
        $movement = CustomerAccountMovement::query()->where('type', 'manual_adjustment')->sole();
        $this->assertSame($direction, $movement->direction);
        $this->assertSame('30.00', $movement->amount);
        $this->assertSame($balance, AccountsReceivable::accountFor($customer)->current_balance);
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
        $this->assertLedgerBalance($customer, $balance);
        $this->get(route('credits.accounts.statement', $customer))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Statement')->where('account.current_balance', $balance)->has('movements.data', 2));

        $this->post(route('credits.adjustments.reverse', $original), ['idempotency_key' => 'reverse-credit-01', 'reason' => 'Corrección de saldo'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $reverse = CustomerCreditBalanceAdjustment::query()->where('reversal_of_id', $original->id)->sole();
        $this->assertSame($reverseDirection, $reverse->direction);
        $this->assertSame('30.00', $reverse->amount);
        $this->assertNotNull($original->refresh()->reversed_at);
        $this->assertSame($user->id, $original->reversed_by);
        $this->assertSame($direction, $original->direction);
        $this->assertSame($movement->getAttributes(), $movement->fresh()->getAttributes());
        $this->assertDatabaseHas('customer_account_movements', ['type' => 'manual_adjustment_reversal', 'direction' => $reverseDirection, 'balance_after' => 100]);
        $this->assertLedgerBalance($customer, '100.00');

        $this->post(route('credits.adjustments.reverse', $original), ['idempotency_key' => 'reverse-credit-02', 'reason' => 'Segundo intento'])
            ->assertSessionHasErrors('adjustment');
        $this->assertDatabaseCount('customer_credit_balance_adjustments', 2);
        $this->assertDatabaseCount('customer_account_movements', 3);
        $this->assertSame('100.00', AccountsReceivable::accountFor($customer)->current_balance);
    }

    public function test_payment_after_debit_adjustment_retains_unallocated_amount_and_cancellation_restores_invoice(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        $this->adjustCredit($customer, 'debit', 30)->assertSessionHasNoErrors();
        $this->pay($customer, 120)->assertSessionHasNoErrors();
        $payment = CustomerCreditPayment::query()->sole();
        $this->assertSame('paid', $sale->refresh()->payment_status);
        $this->assertSame('0.00', $sale->credit_balance);
        $this->assertSame('120.00', $payment->amount);
        $this->assertEquals(100, $payment->allocations()->sum('amount'));
        // The unallocated 20 remains traceable as payment minus its allocations.
        $this->assertSame('20.00', bcsub($payment->amount, (string) $payment->allocations()->sum('amount'), 2));
        $this->assertDatabaseHas('customer_account_movements', ['payment_id' => $payment->id, 'amount' => 120, 'balance_after' => 10]);
        $this->assertLedgerBalance($customer, '10.00');
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'cancel-payment-01'])->assertSessionHasNoErrors();
        $this->assertSame('unpaid', $sale->refresh()->payment_status);
        $this->assertSame('100.00', $sale->credit_balance);
        $this->assertSame('0.00', $sale->amount_paid);
        $this->assertSame('cancelled', $payment->refresh()->status);
        $this->assertSame($user->id, $payment->cancelled_by);
        $this->assertEquals(100, $payment->allocations()->sum('amount'));
        $this->assertLedgerBalance($customer, '130.00');
    }

    public function test_payment_after_credit_adjustment_and_cancellation_restore_partial_invoice(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $sale = $this->chargedSale($business, $branch, $customer, $user);
        $this->openCash($business, $branch, $user);
        $this->pay($customer, 20, 'cash', 'first-cash-payment')->assertSessionHasNoErrors();
        $this->adjustCredit($customer, 'credit', 30)->assertSessionHasNoErrors();
        $this->pay($customer, 50, 'cash', 'second-cash-payment')->assertSessionHasNoErrors();
        $payment = CustomerCreditPayment::query()->latest('id')->firstOrFail();
        $this->assertSame('partial', $sale->refresh()->payment_status);
        $this->assertSame('30.00', $sale->credit_balance);
        $this->assertLedgerBalance($customer, '0.00');
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'cancel-cash-payment'])->assertSessionHasNoErrors();
        $this->assertSame('partial', $sale->refresh()->payment_status);
        $this->assertSame('20.00', $sale->amount_paid);
        $this->assertSame('80.00', $sale->credit_balance);
        $this->assertDatabaseHas('cash_movements', ['reference_id' => $payment->id, 'type' => 'credit_payment_cash_cancel', 'amount' => -50]);
        $this->assertLedgerBalance($customer, '50.00');
    }

    public function test_disabled_manual_module_does_not_capture_and_hides_index(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        [$sale] = $this->manualSale($business, $branch, $customer);
        $this->assertNull(app(ManualBillingControlService::class)->capture($sale));
        $this->assertDatabaseCount('manual_billing_controls', 0);
        $this->assertDatabaseCount('manual_billing_control_items', 0);
        $this->get(route('manual-billing.index'))->assertNotFound();
    }

    public function test_mixed_sale_snapshots_only_marked_products_and_preserves_original_classification(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        [$sale, $marked, $unmarked] = $this->manualSale($business, $branch, $customer);
        $control = app(ManualBillingControlService::class)->capture($sale);
        $snapshot = $control->snapshot;
        $this->assertSame([$marked->id], $control->items()->pluck('product_id')->all());
        $this->assertSame($marked->id, $snapshot['items'][0]['product_id']);
        $marked->update(['requires_manual_billing_control' => false, 'name' => 'Nombre cambiado']);
        $unmarked->update(['requires_manual_billing_control' => true]);
        $this->get(route('manual-billing.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('controls.data', 1)->where('controls.data.0.id', $control->id));
        $this->get(route('manual-billing.inventory', ['state' => 'pending']))->assertInertia(fn (Assert $page) => $page
            ->has('rows', 0));
        $csv = $this->get(route('manual-billing.inventory.export', ['state' => 'pending']))->streamedContent();
        $this->assertStringNotContainsString('Nombre cambiado', $csv);
        $this->assertSame($snapshot, $control->refresh()->snapshot);
        $this->assertSame([$marked->id], $control->items()->pluck('product_id')->all());
    }

    public function test_unmarked_sale_does_not_create_manual_control(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        [$sale, $marked] = $this->manualSale($business, $branch, $customer);
        $marked->update(['requires_manual_billing_control' => false]);
        $this->assertNull(app(ManualBillingControlService::class)->capture($sale));
        $this->assertDatabaseCount('manual_billing_controls', 0);
    }

    public function test_individual_and_bulk_confirmation_endpoints_are_idempotent(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        $controls = [];
        for ($i = 0; $i < 3; $i++) {
            [$sale] = $this->manualSale($business, $branch, $customer);
            $controls[] = app(ManualBillingControlService::class)->capture($sale);
        }
        $this->post(route('manual-billing.resolve', $controls[0]), ['status' => 'confirmed'])->assertRedirect()->assertSessionHasNoErrors();
        $original = $controls[0]->refresh()->getAttributes();
        $this->travel(1)->minutes();
        $this->post(route('manual-billing.resolve', $controls[0]), ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $payload = ['ids' => array_map(fn ($c) => $c->id, $controls), 'status' => 'confirmed'];
        $this->post(route('manual-billing.bulk'), $payload)->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', '2 controles actualizados.');
        $this->post(route('manual-billing.bulk'), $payload)->assertSessionHasNoErrors()->assertSessionHas('success', '0 controles actualizados.');
        foreach ($controls as $control) {
            $this->assertSame('confirmed', $control->refresh()->status);
            $this->assertSame($user->id, $control->resolved_by);
            $this->assertNotNull($control->resolved_at);
        }
        $this->assertSame($original, $controls[0]->refresh()->getAttributes());
        $this->assertDatabaseCount('manual_billing_controls', 3);
        $this->assertDatabaseCount('manual_billing_control_items', 3);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_not_invoiced_requires_reason_and_cannot_be_reclassified_after_resolution(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        [$sale] = $this->manualSale($business, $branch, $customer);
        $control = app(ManualBillingControlService::class)->capture($sale);
        $this->post(route('manual-billing.resolve', $control), ['status' => 'not_invoiced'])->assertSessionHasErrors('reason');
        $this->assertSame('pending', $control->refresh()->status);
        $this->assertNull($control->resolved_at);
        $this->post(route('manual-billing.resolve', $control), ['status' => 'not_invoiced', 'reason' => 'No requiere factura'])->assertSessionHasNoErrors();
        $this->post(route('manual-billing.resolve', $control), ['status' => 'confirmed'])->assertSessionHasErrors('control');
        $this->assertSame('not_invoiced', $control->refresh()->status);
        $this->assertSame('No requiere factura', $control->reason);
        $this->assertSame($user->id, $control->resolved_by);
    }

    public function test_manual_adjustment_and_compensation_endpoints_are_idempotent_and_preserve_physical_stock(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        [$sale, $product] = $this->manualSale($business, $branch, $customer);
        app(ManualBillingControlService::class)->capture($sale);
        $stock = ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => 7]);
        $this->openControlStock($branch, $product, $user, '8.0000');
        $this->get(route('manual-billing.inventory'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ManualBilling/Inventory')->where('rows.0.stock_control', '8.0000'));

        $payload = ['product_id' => $product->id, 'quantity' => '3', 'reason' => 'Regularización extraordinaria', 'idempotency_key' => 'manual-adjustment-01'];
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('manual-billing.adjust'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        }
        $adjustment = ManualBillingAdjustment::query()->sole();
        $this->assertEquals(3, $adjustment->quantity);
        $this->assertSame($user->id, $adjustment->created_by);
        $this->get(route('manual-billing.inventory'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ManualBilling/Inventory')->where('rows.0.adjustments_net', '3.0000')
            ->where('rows.0.stock_control', '11.0000')->where('rows.0.physical_stock', '7.0000'));
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('manual-billing.adjustments.reverse', $adjustment), ['reason' => 'Corrección extraordinaria', 'idempotency_key' => 'manual-compensation-01'])
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $compensation = ManualBillingAdjustment::query()->where('reversal_of_id', $adjustment->id)->sole();
        $this->assertEquals(-3, $compensation->quantity);
        $this->post(route('manual-billing.adjustments.reverse', $adjustment), ['reason' => 'Segundo intento', 'idempotency_key' => 'manual-compensation-02'])
            ->assertSessionHasErrors('adjustment');
        $this->post(route('manual-billing.adjustments.reverse', $adjustment), ['reason' => 'Motivo cambiado', 'idempotency_key' => 'manual-compensation-01'])
            ->assertSessionHasErrors('idempotency_key');
        $this->assertDatabaseCount('manual_billing_adjustments', 2);
        $this->assertEquals(0, ManualBillingAdjustment::query()->sum('quantity'));
        $this->assertSame('7.0000', $stock->refresh()->stock);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->get(route('manual-billing.inventory'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ManualBilling/Inventory')->has('rows', 1)
            ->where('rows.0.physical_stock', '7.0000')->where('rows.0.stock_control', '8.0000'));

        try {
            DB::transaction(fn () => ManualBillingAdjustment::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
                'quantity' => '-3', 'reason' => 'Inserción duplicada de prueba',
                'idempotency_key' => 'manual-compensation-direct', 'reversal_of_id' => $adjustment->id,
            ]));
            $this->fail('PostgreSQL permitió dos compensaciones del mismo ajuste.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', $exception->errorInfo[0]);
            $this->assertStringContainsString('manual_billing_adjustments_single_reversal', $exception->getMessage());
        }
    }

    public function test_virtual_adjustment_requires_a_nonzero_amount_and_matching_payload_and_can_stand_alone(): void
    {
        [$business, $branch, $user] = $this->context(true);
        $product = Product::query()->create(['business_id' => $business->id, 'name' => '=Ajuste aislado', 'sale_price' => 10, 'requires_manual_billing_control' => true]);
        $this->openControlStock($branch, $product, $user, '0.0000');
        $payload = ['product_id' => $product->id, 'quantity' => '-1.2500', 'reason' => 'Regularización', 'idempotency_key' => 'standalone-adjustment'];
        foreach (['0', '-0', '00.0000', '0.0', '-000.0000', '+0.00'] as $zero) {
            $this->post(route('manual-billing.adjust'), array_replace($payload, ['quantity' => $zero]))->assertSessionHasErrors('quantity');
        }
        $this->assertDatabaseCount('manual_billing_adjustments', 0);
        $this->post(route('manual-billing.adjust'), $payload)->assertSessionHasNoErrors();
        $this->post(route('manual-billing.adjust'), array_replace($payload, ['quantity' => '-1.25']))->assertSessionHasNoErrors();
        $this->post(route('manual-billing.adjust'), array_replace($payload, ['quantity' => '-1.50']))->assertSessionHasErrors('idempotency_key');
        $adjustment = ManualBillingAdjustment::query()->sole();
        $this->post(route('manual-billing.adjustments.reverse', $adjustment), ['reason' => 'Conflicto de clave', 'idempotency_key' => $payload['idempotency_key']])
            ->assertSessionHasErrors('idempotency_key');
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page->has('rows', 1)
            ->where('rows.0.product.id', $product->id)->where('rows.0.physical_stock', '0.0000')
            ->where('rows.0.stock_control', '-1.2500'));
        $this->assertDatabaseCount('manual_billing_controls', 0);
        $this->assertDatabaseCount('manual_billing_adjustments', 1);
        $csv = $this->get(route('manual-billing.inventory.export'))->assertDownload('inventario-control.csv')->streamedContent();
        $cells = str_getcsv(explode("\n", trim($csv))[1], escape: '');
        $this->assertSame(["'=Ajuste aislado", '0.0000', '0.0000', '-1.2500', '-1.2500'], [$cells[0], $cells[1], $cells[2], $cells[8], $cells[9]]);

        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Privada', 'code' => 'PRIV', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true]);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true]);
        app(BranchAccessService::class)->replaceAccess($user, false, [$otherBranch->id], $otherBranch->id);
        $this->actingAs($user->fresh())->post(route('manual-billing.adjustments.reverse', $adjustment), [
            'reason' => 'Sucursal no autorizada', 'idempotency_key' => 'outside-adjustment-branch',
        ])->assertForbidden();
        $this->assertDatabaseCount('manual_billing_adjustments', 1);
    }

    public function test_manual_billing_bulk_checks_the_reason_before_resolving_any_control(): void
    {
        [$business, $branch, , $customer] = $this->context(true);
        [$first] = $this->manualSale($business, $branch, $customer);
        [$second] = $this->manualSale($business, $branch, $customer);
        $service = app(ManualBillingControlService::class);
        $firstControl = $service->capture($first);
        $secondControl = $service->capture($second);
        $this->post(route('manual-billing.bulk'), [
            'ids' => [$firstControl->id, $secondControl->id], 'status' => 'not_invoiced', 'reason' => ' ',
        ])->assertSessionHasErrors('reason');
        $this->assertSame('pending', $firstControl->refresh()->status);
        $this->assertSame('pending', $secondControl->refresh()->status);
        $this->post(route('manual-billing.resolve', $firstControl), ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->post(route('manual-billing.bulk'), [
            'ids' => [$firstControl->id, $secondControl->id], 'status' => 'not_invoiced', 'reason' => 'Regularización',
        ])->assertSessionHas('success', '1 controles actualizados.')->assertSessionHas('warning');
        $this->assertSame('confirmed', $firstControl->refresh()->status);
        $this->assertSame('not_invoiced', $secondControl->refresh()->status);
    }

    public function test_manual_billing_csv_exports_the_full_filtered_branch_and_escapes_text(): void
    {
        [$business, $branch] = $this->context(true);
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra', 'code' => 'OTRA', 'is_active' => true]);
        $formula = " =HYPERLINK(\"https://example.test\",\"Cliente\")\nsegunda línea";
        for ($i = 1; $i <= 29; $i++) {
            $sale = Sale::query()->create([
                'business_id' => $business->id, 'branch_id' => $i === 29 ? $otherBranch->id : $branch->id,
                'business_number' => $i, 'customer_name' => $i === 1 ? $formula : "Cliente {$i}",
                'payment_method' => 'cash', 'document_type' => 'receipt', 'status' => 'completed', 'total' => 10,
            ]);
            ManualBillingControl::query()->create([
                'business_id' => $business->id, 'branch_id' => $sale->branch_id, 'sale_id' => $sale->id,
                'snapshot' => [], 'status' => $i === 28 ? 'confirmed' : 'pending',
            ]);
        }

        $this->get(route('manual-billing.index'))->assertInertia(fn (Assert $page) => $page->has('controls.data', 25));
        $content = $this->get(route('manual-billing.export', ['status' => 'pending', 'page' => 2]))
            ->assertOk()->assertDownload('controles-facturacion.csv')->streamedContent();
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        $this->assertCount(28, $rows);
        $this->assertSame(['Venta', 'Cliente', 'Estado'], $rows[0]);
        $this->assertSame(['V-1', "'".$formula, 'pending'], $rows[27]);
        $this->assertStringNotContainsString('Cliente 28', $content);
        $this->assertStringNotContainsString('Cliente 29', $content);

        $unprivileged = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        $this->actingAs($unprivileged)->get(route('manual-billing.export'))->assertForbidden();
    }

    public function test_manual_billing_filters_search_the_snapshot_and_remain_available_in_read_only_mode(): void
    {
        [$business, $branch, $user, $customer] = $this->context(true);
        [$sale, $product] = $this->manualSale($business, $branch, $customer);
        $sale->update(['business_number' => 100001]);
        $control = app(ManualBillingControlService::class)->capture($sale);
        $product->update(['name' => 'Nombre actual distinto']);
        [$otherSale] = $this->manualSale($business, $branch, $customer);
        $otherSale->update(['business_number' => 100002]);
        app(ManualBillingControlService::class)->capture($otherSale);

        $filters = [
            'customer' => $customer->doc_number, 'product' => 'Marcado', 'document' => 'V-'.$sale->business_number,
            'from' => today(tenantTimezone($business))->toDateString(), 'to' => today(tenantTimezone($business))->toDateString(), 'status' => 'pending',
        ];
        $this->get(route('manual-billing.index', $filters))->assertInertia(fn (Assert $page) => $page
            ->has('controls.data', 1)->where('controls.data.0.id', $control->id)
            ->where('controls.data.0.snapshot.items.0.product_name', 'Marcado')->where('filters.document', $filters['document']));
        $csv = $this->get(route('manual-billing.export', $filters + ['page' => 2]))
            ->assertDownload('controles-facturacion.csv')->streamedContent();
        $this->assertStringContainsString('V-'.$sale->business_number.',', $csv);
        $this->assertStringNotContainsString('V-'.$otherSale->business_number.',', $csv);

        $business->tenantSetting()->update(['manual_billing_control_enabled' => false]);
        $this->get(route('manual-billing.index', $filters))->assertInertia(fn (Assert $page) => $page
            ->where('features.manual_billing_control_enabled', false)
            ->where('features.manual_billing_readable', true)
            ->where('features.manual_billing_inventory_readable', true)
            ->has('controls.data', 1)->where('enabled', false)->where('canConfirm', false)->where('canSkip', false));
        $this->post(route('manual-billing.resolve', $control), ['status' => 'confirmed'])->assertNotFound();
        $this->assertSame('pending', $control->refresh()->status);
    }

    public function test_manual_billing_list_and_csv_share_the_exclusive_tenant_midnight_cutoff(): void
    {
        [$business, $branch, , $customer] = $this->context(true);
        $controls = [];
        // June 15 in Guatemala runs from June 15 06:00 UTC to June 16 06:00 UTC.
        foreach (['2026-06-15 05:59:59', '2026-06-15 06:00:00', '2026-06-16 05:59:59', '2026-06-16 06:00:00'] as $index => $utc) {
            [$sale] = $this->manualSale($business, $branch, $customer);
            $sale->update(['business_number' => 100101 + $index]);
            $control = app(ManualBillingControlService::class)->capture($sale);
            $control->forceFill(['created_at' => $utc])->save();
            $controls[] = $control;
        }

        $filters = ['from' => '2026-06-15', 'to' => '2026-06-15'];
        $this->get(route('manual-billing.index', $filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('controls.data', 2)->where('controls.data.0.id', $controls[2]->id)->where('controls.data.1.id', $controls[1]->id));
        $csv = $this->get(route('manual-billing.export', $filters))->assertDownload('controles-facturacion.csv')->streamedContent();
        $this->assertStringContainsString('V-100102,', $csv);
        $this->assertStringContainsString('V-100103,', $csv);
        $this->assertStringNotContainsString('V-100101,', $csv);
        $this->assertStringNotContainsString('V-100104,', $csv);
    }

    public function test_manual_inventory_selector_and_adjustment_history_are_independent_of_current_stock_rows(): void
    {
        [$business, $branch, $owner] = $this->context(true);
        [$foreignBusiness] = $this->context(true);
        $foreign = Product::query()->create(['business_id' => $foreignBusiness->id, 'name' => 'Selector 99 privado', 'requires_manual_billing_control' => true]);
        $unmarked = Product::query()->create(['business_id' => $business->id, 'name' => 'Selector 00 ajeno']);
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'OTRA', 'is_active' => true]);
        $otherProduct = Product::query()->create(['business_id' => $business->id, 'name' => 'Selector 98 privado', 'requires_manual_billing_control' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true]);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true, 'products_shared_across_branches' => false]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$branch->id], $branch->id);
        DB::table('product_branches')->insert(['business_id' => $business->id, 'branch_id' => $otherBranch->id, 'product_id' => $otherProduct->id, 'is_active' => true]);
        for ($i = 1; $i <= 16; $i++) {
            $candidate = Product::query()->create(['business_id' => $business->id, 'name' => sprintf('Selector %02d', $i), 'requires_manual_billing_control' => true]);
            DB::table('product_branches')->insert(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $candidate->id, 'is_active' => true]);
        }
        $this->actingAs($owner->fresh())->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->has('rows', 16)->where('rows.0.stock_control', null));
        $this->getJson(route('manual-billing.inventory.products', ['search' => 'Selector']))->assertOk()->assertJsonCount(0, 'data');
        $this->post(route('manual-billing.adjust'), [
            'product_id' => $candidate->id, 'quantity' => '1.1250', 'reason' => 'Sin apertura',
            'idempotency_key' => 'selector-no-apertura',
        ])->assertSessionHasErrors('product_id');
        $this->assertDatabaseCount('manual_billing_adjustments', 0);
        foreach (Product::query()->where('business_id', $business->id)->where('requires_manual_billing_control', true)
            ->where('id', '<>', $otherProduct->id)->get() as $eligible) {
            $this->openControlStock($branch, $eligible, $owner, '0.0000');
        }
        $this->getJson(route('manual-billing.inventory.products', ['search' => 'Selector']))->assertOk()->assertJsonCount(15, 'data');
        $this->getJson(route('manual-billing.inventory.products', ['search' => 'Selector', 'page' => 2]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $candidate->id);

        $payload = [
            'product_id' => $candidate->id, 'quantity' => '1.1250', 'reason' => 'Corrección de prueba', 'idempotency_key' => 'selector-ajuste-01',
        ];
        foreach ([$foreign, $unmarked, $otherProduct] as $ineligible) {
            $this->post(route('manual-billing.adjust'), array_replace($payload, ['product_id' => $ineligible->id]))->assertNotFound();
        }
        $this->post(route('manual-billing.adjust'), $payload)->assertSessionHasNoErrors();
        $candidate->update(['requires_manual_billing_control' => false]);

        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->has('rows', 15)->where('rows.0.opening_quantity', '0.0000'));
        $csv = $this->get(route('manual-billing.inventory.export'))->assertDownload('inventario-control.csv')->streamedContent();
        $this->assertStringContainsString('Selector 01', $csv);
        foreach (['Selector 16', 'Selector 00 ajeno', 'Selector 98 privado', 'Selector 99 privado'] as $name) {
            $this->assertStringNotContainsString($name, $csv);
        }
        foreach ([['search' => 'Selector 16'], ['state' => 'adjusted']] as $stockFilters) {
            $this->get(route('manual-billing.inventory', $stockFilters))->assertInertia(fn (Assert $page) => $page
                ->has('rows', 0));
            $csv = $this->get(route('manual-billing.inventory.export', $stockFilters))->streamedContent();
            $this->assertStringNotContainsString('Selector 16', $csv);
        }
        $this->getJson(route('manual-billing.inventory.products', ['search' => 'Selector 16']))->assertJsonCount(0, 'data');

        $filters = ['tab' => 'adjustments', 'search' => 'Selector 16'];
        $this->get(route('manual-billing.inventory', $filters))->assertInertia(fn (Assert $page) => $page
            ->has('rows', 0)->has('adjustments', 1)->where('pagination.total', 1)
            ->where('adjustments.0.product.id', $candidate->id)->where('adjustments.0.creator.id', $owner->id));
        $csv = $this->get(route('manual-billing.inventory.export', $filters))->assertDownload('ajustes-inventario-control.csv')->streamedContent();
        $this->assertStringContainsString('Selector 16', $csv);
        $this->assertStringContainsString('1.1250', $csv);
        $this->post(route('manual-billing.adjustments.reverse', ManualBillingAdjustment::query()->sole()), [
            'reason' => 'Reversión histórica', 'idempotency_key' => 'selector-reverse-01',
        ])->assertSessionHasNoErrors();
    }

    public function test_control_stock_uses_audited_opening_and_only_eligible_business_events(): void
    {
        [$business, $branch, $owner, $customer] = $this->context(true);
        [$sale, $product] = $this->manualSale($business, $branch, $customer);
        $service = app(ManualBillingControlService::class);
        $inventory = app(ManualBillingInventory::class);
        $control = $service->capture($sale);
        $nonInvoiced = $this->sale($business, $branch, $customer, 10);
        $nonInvoiced->items()->create($sale->items()
            ->where('product_id', $product->id)->sole()
            ->only([
                'business_id',
                'product_id',
                'product_name',
                'quantity',
                'unit_price',
                'unit_cost',
                'total',
                'total_cost',
                'profit_amount',
            ]));
        $nonInvoicedControl = $service->capture($nonInvoiced);
        $other = Branch::query()->create(['business_id' => $business->id, 'name' => 'Destino', 'code' => 'DEST', 'is_active' => true]);
        $this->openControlStock($branch, $product, $owner, '10.0000');
        $this->openControlStock($other, $product, $owner, '2.0000');

        $record = function (Branch $scope, string $type, string $quantity) use ($product, $owner): StockMovement {
            return StockMovement::query()->create([
                'business_id' => $scope->business_id, 'branch_id' => $scope->id, 'product_id' => $product->id,
                'type' => $type, 'quantity' => $quantity, 'created_by' => $owner->id,
            ]);
        };
        $record($branch, 'purchase', '50')->forceFill(['created_at' => now()->subDays(2)])->save();
        $record($branch, 'purchase', '4.25');
        $record($branch, 'purchase', '1.25');
        $record($branch, 'purchase_cancellation', '-1.25');
        $record($branch, 'transfer_out', '-2');
        $record($other, 'transfer_in', '2');
        $record($branch, 'adjustment', '9');
        $record($branch, 'adjustment', '-5');
        $record($branch, 'sale', '-1');
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.opening_quantity', '10.0000')->where('rows.0.purchases_net', '4.2500')
            ->where('rows.0.pending', '2.0000')->where('rows.0.stock_control', '12.2500'));
        $this->assertSame('4.0000', $inventory->rows($other)->whereKey($product->id)->sole()->stock_control);

        $this->post(route('manual-billing.resolve', $nonInvoicedControl), ['status' => 'not_invoiced', 'reason' => 'Documento interno'])
            ->assertSessionHasNoErrors();
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('manual-billing.resolve', $control), ['status' => 'confirmed'])->assertSessionHasNoErrors();
        }
        $sale->update(['status' => 'cancelled']);
        $service->cancel($sale);
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.stock_control', '11.2500')->where('rows.0.not_invoiced', '1.0000')
            ->where('rows.0.confirmed_out', '1.0000')->where('rows.0.confirmed_cancelled_sale', '1.0000'));

        $record($branch, 'transfer_cancellation_in', '2');
        $record($other, 'transfer_cancellation_out', '-2');
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.stock_control', '13.2500')->where('rows.0.transfers_net', '0.0000'));
        $csv = $this->get(route('manual-billing.inventory.export'))->assertDownload('inventario-control.csv')->streamedContent();
        $cells = str_getcsv(explode("\n", trim($csv))[1], escape: '');
        $this->assertSame(['Marcado', '13.2500', '1.0000'], [$cells[0], $cells[9], $cells[12]]);
        $this->assertSame('2.0000', $inventory->rows($other)->whereKey($product->id)->sole()->stock_control);
    }

    public function test_notebook_preserves_sale_details_balances_and_carry_forward_in_view_and_export(): void
    {
        [$business, $branch, $owner, $customer] = $this->context();
        $business->tenantSetting()->firstOrFail()->update(['credit_statement_view' => 'notebook']);
        $account = CustomerCreditAccount::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'current_balance' => 80,
        ]);
        [$sale, $product] = $this->manualSale($business, $branch, $customer);
        $sale->forceFill(['created_at' => '2026-07-02 18:00:00', 'total' => '80.00', 'payment_status' => 'paid'])->save();
        $sale->items()->where('product_id', $product->id)->sole()->update([
            'product_name' => 'Producto histórico', 'quantity' => '2.1250', 'unit_price' => '20.00',
            'line_discount_amount' => '2.00', 'total_after_discount' => '40.50',
        ]);
        $product->update(['name' => 'Producto actual']);

        $movement = function (string $date, array $values) use ($business, $branch, $customer, $account, $owner): void {
            CustomerAccountMovement::query()->create(array_replace([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
                'customer_credit_account_id' => $account->id, 'created_by' => $owner->id,
                'type' => 'manual_adjustment', 'direction' => 'debit', 'amount' => '1.00', 'balance_after' => '20.00',
            ], $values))->forceFill(['created_at' => $date])->save();
        };
        $movement('2026-07-01 18:00:00', ['balance_after' => '11.50']);
        $movement('2026-07-02 18:00:00', ['type' => 'charge', 'sale_id' => $sale->id, 'amount' => '80.00', 'balance_after' => '91.50']);
        for ($i = 1; $i <= 30; $i++) {
            $movement('2026-07-03 18:00:00', ['balance_after' => bcadd('91.50', (string) $i, 2)]);
        }
        $filters = ['customer' => $customer, 'date_from' => '2026-07-02', 'date_to' => '2026-07-03'];
        $this->get(route('credits.accounts.statement', $customer))->assertInertia(fn (Assert $page) => $page
            ->where('movements.total', 32)->where('notebook_rows.1.kind', 'heading')
            ->where('notebook_rows.2.quantity', '2.1250')->where('notebook_rows.3.kind', 'product')
            ->where('notebook_rows.4.kind', 'sale')->where('notebook_rows.4.balance', '91.50'));
        $this->get(route('credits.accounts.statement', $filters))->assertInertia(fn (Assert $page) => $page
            ->where('opening_balance', '11.50')->where('notebook_rows.0.kind', 'heading')
            ->where('notebook_rows.1.quantity', '2.1250')->where('notebook_rows.1.unit_price', '20.00')
            ->where('notebook_rows.1.total', '40.50')->where('notebook_rows.1.balance', null)
            ->where('notebook_rows.3.balance', '91.50')
            ->where('notebook_rows.3.description', format_sale_number($sale).' · Estado actual: Pagada'));
        $this->get(route('credits.accounts.statement', [...$filters, 'page' => 2]))->assertInertia(fn (Assert $page) => $page
            ->where('opening_balance', '120.50')->where('notebook_rows.0.balance', '121.50'));
        $csv = $this->get(route('credits.accounts.statement.csv', $filters))->assertDownload('cuaderno-de-creditos.csv')->streamedContent();
        $this->assertStringContainsString('Fecha,Cantidad,Descripción,Precio,Total,Saldo', $csv);
        $this->assertStringContainsString('2.1250,"Producto histórico · Descuento por línea: 2.00",20.00,40.50,', $csv);
        $this->assertStringContainsString('"Saldo de arrastre",,,11.50', $csv);
        $this->assertStringNotContainsString('Producto actual', $csv);
        $print = $this->get(route('credits.accounts.statement.print', [...$filters, 'page' => 2]))->assertOk()
            ->assertSee('saldo global acumulado')->assertSee($branch->name)->assertSee('Saldo de arrastre')
            ->assertSee('Producto histórico')->assertDontSee('Producto actual')->getContent();
        $this->assertSame(30, substr_count($print, 'Ajuste de saldo'));
        $this->assertStringContainsString('121.50', $print);
        [, , $otherOwner] = $this->context();
        $this->actingAs($otherOwner)->get(route('credits.accounts.statement.print', $filters))->assertForbidden();
    }

    public function test_notebook_groups_each_payment_with_one_signed_amount_and_one_historical_balance(): void
    {
        [$business, $branch, $user, $customer] = $this->context();
        $business->tenantSetting()->firstOrFail()->update([
            'credit_statement_view' => 'notebook', 'payment_confirmations_enabled' => true,
            'payment_confirmation_methods' => ['customer_payment' => ['transfer']],
        ]);
        $this->chargedSale($business, $branch, $customer, $user);
        $payment = AccountsReceivable::recordPayment($customer, $branch->id, 25, 'transfer', 'TR-001', 'Nota del abono', $user);
        $heading = 'Abono al crédito · '.format_credit_payment_number($payment);
        $description = 'Transferencia · Referencia: TR-001 · Nota del abono';
        $period = ['customer' => $customer, 'date_from' => now()->subDay()->toDateString(), 'date_to' => now()->addDay()->toDateString()];
        $this->get(route('credits.accounts.statement', $period))->assertInertia(fn (Assert $page) => $page
            ->where('notebook_rows.2.description', $heading)->where('notebook_rows.2.total', null)->where('notebook_rows.2.balance', null)
            ->where('notebook_rows.3.description', $description)->where('notebook_rows.3.total', '-25.00')->where('notebook_rows.3.balance', '75.00'));
        $this->get(route('credits.accounts.statement.print', $period))->assertOk()->assertSee($heading)->assertSee($description)
            ->assertSee('Ver abono')->assertSee('Confirmación: Pendiente')->assertDontSee('Abono · AB-');
        $csv = $this->get(route('credits.accounts.statement.csv', $period))->assertDownload('cuaderno-de-creditos.csv')->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), explode("\n", trim($csv)));
        $this->assertSame([$heading, '', '', ''], array_slice($rows[3], 2));
        $this->assertSame([$description.' · Confirmación: Pendiente', '', '-25.00', '75.00'], array_slice($rows[4], 2));
    }

    public function test_manual_inventory_web_openings_require_permission_and_register_an_explicit_zero_in_scope(): void
    {
        [$business, $branch, $owner] = $this->context(true);
        [$foreignBusiness] = $this->context(true);
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Ajena', 'code' => 'OPEN-WEB', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true, 'products_shared_across_branches' => false]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$branch->id], $branch->id);
        $product = Product::query()->create(['business_id' => $business->id, 'name' => 'Control web', 'requires_manual_billing_control' => true]);
        $unmarked = Product::query()->create(['business_id' => $business->id, 'name' => 'Sin control']);
        $foreign = Product::query()->create(['business_id' => $foreignBusiness->id, 'name' => 'Otro tenant', 'requires_manual_billing_control' => true]);
        $other = Product::query()->create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'requires_manual_billing_control' => true]);
        foreach ([[$product, $branch], [$unmarked, $branch], [$other, $otherBranch]] as [$item, $scope]) {
            DB::table('product_branches')->insert(['business_id' => $business->id, 'branch_id' => $scope->id, 'product_id' => $item->id, 'is_active' => true]);
        }
        $stock = ProductBranchStock::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => '7.0000']);
        $viewer = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($viewer, [Permissions::MANUAL_BILLING_VIEW, Permissions::MANUAL_BILLING_ADJUST]);
        app(BranchAccessService::class)->replaceAccess($viewer, false, [$branch->id], $branch->id);
        $url = route('manual-billing.inventory.open');
        $payload = ['product_id' => $product->id, 'quantity' => '0.0000', 'reason' => 'Control inicial sin existencias'];
        $this->actingAs($viewer->fresh())->postJson($url, $payload)->assertForbidden();
        $this->actingAs($owner->fresh())->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('canOpen', true)->where('rows.0.eligible_for_opening', true)->where('rows.0.opening_quantity', null));
        foreach ([$foreign, $other, $unmarked] as $ineligible) {
            $this->postJson($url, array_replace($payload, ['product_id' => $ineligible->id]))->assertUnprocessable()->assertJsonValidationErrors('product_id');
        }
        $this->postJson($url, array_replace($payload, ['quantity' => '0.00001']))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson($url, $payload + ['effective_at' => '2025-01-01'])->assertUnprocessable()->assertJsonValidationErrors('effective_at');
        $this->assertDatabaseCount('manual_billing_inventory_openings', 0);

        $this->freezeTime(function ($time) use ($url, $payload, $branch, $owner, $product): void {
            $this->postJson($url, $payload)->assertRedirect();
            $this->assertDatabaseHas('manual_billing_inventory_openings', [
                'branch_id' => $branch->id, 'product_id' => $product->id, 'created_by' => $owner->id,
                'effective_at' => $time->copy()->utc()->toDateTimeString(), 'quantity' => '0.0000',
            ]);
        });
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.eligible_for_opening', false)->where('rows.0.stock_control', '0.0000'));
        $this->getJson(route('manual-billing.inventory.products'))->assertJsonPath('data.0.id', $product->id);
        $this->assertSame('7.0000', $stock->fresh()->stock);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $business->tenantSetting()->firstOrFail()->update(['manual_billing_control_enabled' => false]);
        $this->postJson($url, $payload)->assertNotFound();
        $this->assertDatabaseCount('manual_billing_inventory_openings', 1);
    }

    public function test_manual_inventory_opening_command_validates_simulates_replays_and_keeps_history(): void
    {
        [$business, $branch, $owner] = $this->context(true);
        [$foreignBusiness] = $this->context(true);
        $otherBranch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Restringida', 'code' => 'OPEN-RESTRICT', 'is_active' => true]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$branch->id], $branch->id);
        $products = collect(['Primero', 'Segundo', 'Tercero', 'Cuarto'])->map(fn ($name) => Product::query()->create([
            'business_id' => $business->id, 'name' => $name, 'requires_manual_billing_control' => true,
        ]));
        $foreign = Product::query()->create(['business_id' => $foreignBusiness->id, 'name' => 'Privado', 'requires_manual_billing_control' => true]);
        $unmarked = Product::query()->create(['business_id' => $business->id, 'name' => 'Fuera del control']);
        $cutoff = '2026-01-01T10:00:00-06:00';
        $args = ['branch' => $branch->id, '--actor' => $owner->id, '--reason' => 'Conteo documentado de control'];
        $single = $args + ['product' => $products[0]->id, 'quantity' => '2.1250', 'effective-at' => $cutoff];
        $this->artisan('manual-billing:open-inventory', $single)->assertSuccessful();
        $this->artisan('manual-billing:open-inventory', $single)->assertSuccessful();
        $this->artisan('manual-billing:open-inventory', array_replace($single, ['quantity' => '2.12501']))->assertFailed();
        $this->artisan('manual-billing:open-inventory', array_replace($single, ['branch' => $otherBranch->id]))->assertFailed();
        $this->artisan('manual-billing:open-inventory', array_replace($single, ['effective-at' => '2026-01-01T10:00:00']))->assertFailed();
        $this->assertDatabaseHas('manual_billing_inventory_openings', [
            'product_id' => $products[0]->id, 'effective_at' => '2026-01-01 16:00:00', 'quantity' => '2.1250',
        ]);

        $file = tempnam(sys_get_temp_dir(), 'control-opening-');
        $batch = $args + ['--csv' => $file, '--cutoff' => $cutoff];
        try {
            $write = fn (string $rows) => file_put_contents($file, "product_id,quantity\n".$rows);
            foreach ([$foreign->id, $unmarked->id, $products[1]->id, 999999999] as $invalidId) {
                $write("{$products[1]->id},3\n{$invalidId},4\n");
                $this->artisan('manual-billing:open-inventory', $batch)->assertFailed();
                $this->assertDatabaseCount('manual_billing_inventory_openings', 1);
            }
            $write("{$products[1]->id},3\n{$products[2]->id},0.1250\n");
            $this->artisan('manual-billing:open-inventory', $batch + ['--dry-run' => true])->assertSuccessful();
            $this->assertDatabaseCount('manual_billing_inventory_openings', 1);
            $this->artisan('manual-billing:open-inventory', $batch)->assertSuccessful();
            $this->artisan('manual-billing:open-inventory', $batch)->assertSuccessful();
            $this->assertDatabaseCount('manual_billing_inventory_openings', 3);
            $write("{$products[3]->id},3\n{$products[2]->id},8\n");
            $this->artisan('manual-billing:open-inventory', $batch)->assertFailed();
            $this->assertDatabaseCount('manual_billing_inventory_openings', 3);
        } finally {
            unlink($file);
        }

        $business->tenantSetting()->firstOrFail()->update(['manual_billing_control_enabled' => false]);
        $this->assertDatabaseCount('manual_billing_controls', 0);
        $this->assertDatabaseCount('manual_billing_adjustments', 0);
        $this->actingAs($owner->fresh())->get(route('manual-billing.inventory', ['search' => 'Primero']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('enabled', false)->where('canAdjust', false)
                ->where('features.manual_billing_control_enabled', false)
                ->where('features.manual_billing_readable', false)
                ->where('features.manual_billing_inventory_readable', true)->where('rows.0.stock_control', '2.1250'));
        $this->get(route('manual-billing.inventory.export'))->assertDownload('inventario-control.csv');
        $this->getJson(route('manual-billing.inventory.products'))->assertNotFound();
    }

    public function test_control_inventory_reads_real_purchase_and_transfer_events_at_the_cutoff(): void
    {
        [$business, $branch, $owner, $customer] = $this->context(true);
        $cutoff = now()->startOfSecond();
        $this->travelTo($cutoff->copy()->subSecond());
        [$sale, $product] = $this->manualSale($business, $branch, $customer);
        $product->update(['allow_decimal_quantity' => true]);
        $control = app(ManualBillingControlService::class)->capture($sale);
        $to = Branch::query()->create(['business_id' => $business->id, 'name' => 'Destino', 'code' => 'REAL-TO', 'is_active' => true]);
        foreach (['purchases', 'inventory', 'branches'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true, 'enabled_at' => now()]);
        }
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true, 'products_shared_across_branches' => true]);
        app(BranchAccessService::class)->replaceAccess($owner, true, [], $branch->id);
        $this->actingAs($owner->fresh());
        $this->openControlStock($branch, $product, $owner, '10.0000');
        $this->openControlStock($to, $product, $owner, '2.0000');
        DB::table('manual_billing_inventory_openings')->where('product_id', $product->id)->update(['effective_at' => $cutoff]);
        $purchase = ['payment_method' => 'card', 'items' => [['product_id' => $product->id, 'quantity' => '3.2500', 'unit_cost' => 5]]];
        $this->post(route('purchases.store'), $purchase + ['idempotency_key' => 'control-purchase-before'])
            ->assertRedirect(route('purchases.index'))->assertSessionHasNoErrors();

        $this->travelTo($cutoff);
        $this->post(route('purchases.store'), $purchase + ['idempotency_key' => 'control-purchase-at'])
            ->assertRedirect(route('purchases.index'))->assertSessionHasNoErrors();
        $this->post(route('inventory.transfers.store'), [
            'idempotency_key' => 'control-transfer-at', 'from_branch_id' => $branch->id, 'to_branch_id' => $to->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1.1250']],
        ])->assertSessionHasNoErrors();
        $inventory = app(ManualBillingInventory::class);
        $this->assertSame('3.1250', $inventory->rows($to)->whereKey($product->id)->sole()->stock_control);
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.purchases_net', '3.2500')->where('rows.0.transfers_net', '-1.1250')
            ->where('rows.0.stock_control', '12.1250'));

        $this->travelTo($cutoff->copy()->addSecond());
        $this->post(route('manual-billing.resolve', $control), ['status' => 'confirmed'])->assertSessionHasNoErrors();
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.confirmed_out', '1.0000')->where('rows.0.stock_control', '11.1250'));

        $legacy = ManualBillingAdjustment::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
            'quantity' => '0.5000', 'reason' => 'Ajuste anterior al corte', 'created_by' => $owner->id,
            'idempotency_key' => 'control-check-old-adjustment',
        ]);
        $legacy->forceFill(['created_at' => $cutoff->copy()->subSecond()])->save();
        $this->post(route('manual-billing.adjustments.reverse', $legacy), [
            'reason' => 'Compensación posterior al corte', 'idempotency_key' => 'control-check-old-reverse',
        ])->assertSessionHasNoErrors();
        $this->get(route('manual-billing.inventory'))->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.adjustments_net', '-0.5000')->where('rows.0.stock_control', '10.6250'));
        $this->travelBack();
    }

    private function openControlStock(Branch $branch, Product $product, User $actor, string $quantity): void
    {
        DB::table('manual_billing_inventory_openings')->insert([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'product_id' => $product->id,
            'quantity' => $quantity, 'effective_at' => now()->subDay(), 'created_at' => now(),
            'reason' => 'Existencia inicial validada', 'created_by' => $actor->id,
        ]);
    }

    private function chargedSale(Business $business, Branch $branch, Customer $customer, User $user): Sale
    {
        $sale = $this->sale($business, $branch, $customer, 100);
        AccountsReceivable::createCharge($sale, $user->id);
        return $sale;
    }

    private function pay(Customer $customer, int $amount, string $method = 'transfer', string $key = 'test-credit-payment'): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('credits.payments.store'), ['customer_id' => $customer->id, 'amount' => (string) $amount, 'payment_method' => $method, 'reference' => 'BANK-123', 'idempotency_key' => $key]);
    }

    private function adjustCredit(Customer $customer, string $direction, int $amount): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('credits.accounts.adjustments.store', $customer), ['direction' => $direction, 'amount' => (string) $amount, 'reason' => 'Regularización histórica', 'idempotency_key' => 'test-credit-adjustment']);
    }

    private function assertLedgerBalance(Customer $customer, string $expected): void
    {
        $movements = CustomerAccountMovement::query()->where('customer_id', $customer->id)->get();
        $balance = '0.00';
        foreach ($movements as $movement) {
            $balance = $movement->direction === 'debit' ? bcadd($balance, $movement->amount, 2) : bcsub($balance, $movement->amount, 2);
        }
        $this->assertSame($expected, $balance);
        $this->assertSame($expected, AccountsReceivable::accountFor($customer)->current_balance);
    }

    private function openCash(Business $business, Branch $branch, User $user): void
    {
        CashRegisterSession::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'opened_by' => $user->id, 'status' => 'open', 'opening_amount' => 0, 'opened_at' => now()]);
    }

    private function manualSale(Business $business, Branch $branch, Customer $customer): array
    {
        $sale = $this->sale($business, $branch, $customer, 20);
        $products = [];
        foreach ([true, false] as $marked) {
            $product = Product::query()->create(['business_id' => $business->id, 'name' => $marked ? 'Marcado' : 'Normal', 'sale_price' => 10, 'cost_price' => 5, 'is_active' => true, 'requires_manual_billing_control' => $marked]);
            $sale->items()->create(['business_id' => $business->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_price' => 10, 'unit_cost' => 5, 'total_cost' => 5, 'profit_amount' => 5, 'total' => 10]);
            $products[] = $product;
        }
        return [$sale, ...$products];
    }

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
        TenantSetting::query()->create(['business_id' => $business->id, 'allow_receipts' => true, 'manual_billing_control_enabled' => $manual, 'enable_credit_sales' => true]);
        foreach (['credits', 'pos'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true, 'enabled_at' => now()]);
        }
        $branch = BranchInventory::defaultBranch($business->id);
        $user = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'role' => 'owner', 'is_active' => true]);
        Permissions::assignRole($user, 'owner');
        $this->actingAs($user);
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente', 'doc_type' => 'NIT', 'doc_number' => '1234567']);
        return [$business, $branch, $user, $customer];
    }

    private function sale(Business $business, Branch $branch, Customer $customer, int $total): Sale
    {
        return Sale::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => random_int(1, 99999), 'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_doc_number' => $customer->doc_number, 'total' => $total, 'payment_method' => 'credit', 'payment_status' => 'unpaid', 'credit_balance' => $total, 'is_credit_sale' => true, 'document_type' => 'receipt', 'status' => 'completed']);
    }
}
