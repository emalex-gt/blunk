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
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\ManualBillingControlService;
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
        $this->get(route('manual-billing.index'))->assertOk();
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
        $product = Product::query()->create(['business_id' => $business->id, 'name' => '=Ajuste aislado', 'sale_price' => 10]);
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
        $this->assertStringContainsString("\"'=Ajuste aislado\",0.0000,0.0000,-1.2500,-1.2500", $csv);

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
