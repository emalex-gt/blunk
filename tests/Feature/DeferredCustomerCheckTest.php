<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashRegisterSession;
use App\Models\Customer;
use App\Models\CustomerCreditPayment;
use App\Models\PaymentConfirmation;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\TenantModule;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\Metrics\FinanceOverviewMetricQuery;
use App\Support\AccountsReceivable;
use App\Support\CashRegisterClosingOperations;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

class DeferredCustomerCheckTest extends PaymentConfirmationTestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        parent::beforeRefreshingDatabase();
    }

    public function test_disabled_check_and_other_methods_remain_immediate_and_settings_are_prospective(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $sale = $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->pay($customer, 'check-before-switch', 'check');
        $historical = CustomerCreditPayment::query()->sole();
        $this->assertSame('completed', $historical->status);
        $this->assertFalse($historical->deferred_application);
        $this->assertSame('75.00', $sale->refresh()->credit_balance);

        $this->defer();
        $this->pay($customer, 'check-before-switch', 'check');
        $this->pay($customer, 'deposit-immediate', 'deposit');
        $this->pay($customer, 'transfer-immediate', 'transfer');
        $this->assertSame('25.00', $sale->refresh()->credit_balance);
        $this->assertDatabaseCount('customer_credit_payments', 3);
        $this->assertDatabaseCount('payment_confirmations', 0);

        $this->pay($customer, 'check-after-switch', 'check');
        $pending = CustomerCreditPayment::query()->latest('id')->firstOrFail();
        $this->defer(false);
        $this->assertSame('completed', $historical->refresh()->status);
        $this->assertSame('pending_application', $pending->refresh()->status);
        $this->updateControl(PaymentConfirmation::query()->sole(), 'confirm')->assertSessionHasNoErrors();
        $this->assertSame('paid', $sale->refresh()->payment_status);
    }

    public function test_pending_check_has_a_control_and_receipt_but_only_confirmation_posts_the_payment(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $sale = $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->defer();
        $this->pay($customer, 'received-check-pending', 'check');
        $payment = CustomerCreditPayment::query()->sole();
        $control = PaymentConfirmation::query()->sole();

        $this->assertSame('pending_application', $payment->status);
        $this->assertNull($payment->cash_register_session_id);
        $this->assertSame('pending', $control->status);
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
        $this->assertSame('100.00', AccountsReceivable::accountFor($customer)->current_balance);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseCount('customer_credit_payment_allocations', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $session = CashRegisterSession::query()->sole();
        $this->assertSame(0, CashRegisterClosingOperations::forSession($session, 'check', 'credit_payment')['detail_total']);

        foreach (['standard', 'notebook'] as $view) {
            $business->tenantSetting()->firstOrFail()->update(['credit_statement_view' => $view]);
            $this->get(route('credits.accounts.statement', $customer))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Credits/Statement')->where('statement_view', $view)->has('pendingChecks.data', 1)
                ->where('pendingChecks.data.0.id', $payment->id)->has('movements.data', 1));
        }
        $this->get(route('credits.payments.index', ['status' => 'pending_application']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Payments')->where('payments.data.0.status', 'pending_application'));
        $this->get(route('payment-confirmations.show', $control))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('PaymentConfirmations/Show')->where('record.financial_status', 'pending_application'));
        foreach (['ticket', 'document'] as $format) {
            $business->tenantSetting()->firstOrFail()->update(['receipt_format' => $format]);
            $this->get(route('credits.payments.print', $payment))->assertOk()->assertSee('Pendiente de aplicación')->assertDontSee('Nuevo saldo');
        }

        $this->updateControl($control, 'confirm')->assertSessionHasNoErrors();
        $this->updateControl($control, 'confirm', 0)->assertSessionHasNoErrors();
        $this->assertSame('completed', $payment->refresh()->status);
        $this->assertSame($owner->id, $payment->applied_by);
        $this->assertNotNull($payment->applied_at);
        $this->assertSame('partial', $sale->refresh()->payment_status);
        $this->assertSame('75.00', $sale->credit_balance);
        $this->assertDatabaseCount('customer_credit_payment_allocations', 1);
        $this->assertDatabaseCount('customer_account_movements', 2);
        $this->assertSame(1, CashRegisterClosingOperations::forSession($session->fresh(), 'check', 'credit_payment')['detail_total']);

        $this->updateControl($control, 'reverse', 1, 'Revisión administrativa')->assertSessionHasNoErrors();
        $this->updateControl($control, 'confirm', 2)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('customer_credit_payment_allocations', 1);
        $this->assertSame('75.00', AccountsReceivable::accountFor($customer)->current_balance);

        $this->post(route('credits.payments.cancel', $payment), [
            'idempotency_key' => 'stale-pending-cancellation', 'reason' => 'Pantalla anterior a la confirmación', 'pending_only' => true,
        ])->assertSessionHasErrors('payment');
        $this->assertSame('completed', $payment->refresh()->status);
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'cancel-check-applied'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $control->refresh()->status);
        $this->assertSame('100.00', $sale->refresh()->credit_balance);
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertDatabaseCount('customer_account_movements', 3);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_rejection_and_pending_cancellation_require_reason_and_never_post_finances(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $sale = $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->defer();
        $this->pay($customer, 'check-to-reject', 'check');
        $this->pay($customer, 'check-to-cancel', 'check');
        [$first, $second] = CustomerCreditPayment::query()->orderBy('id')->get()->all();
        [$reject, $cancel] = PaymentConfirmation::query()->orderBy('id')->get()->all();

        $this->updateControl($reject, 'reject')->assertSessionHasErrors('reason');
        $this->updateControl($reject, 'reject', 0, 'Cheque rechazado por el banco')->assertSessionHasNoErrors();
        $this->updateControl($reject, 'reject', 0, 'Cheque rechazado por el banco')->assertSessionHasNoErrors();
        $this->assertSame('rejected', $first->refresh()->status);
        $this->assertSame('Cheque rechazado por el banco', $reject->history()->sole()->reason);

        $this->post(route('credits.payments.cancel', $second), ['idempotency_key' => 'cancel-pending-check-invalid'])->assertSessionHasErrors('reason');
        $payload = ['idempotency_key' => 'cancel-pending-check-valid', 'reason' => 'Anulación solicitada', 'pending_only' => true];
        $this->post(route('credits.payments.cancel', $second), $payload)->assertSessionHasNoErrors();
        $this->post(route('credits.payments.cancel', $second), $payload)->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $second->refresh()->status);
        $this->assertSame('Anulación solicitada', $cancel->history()->sole()->reason);
        $this->updateControl($cancel, 'confirm', 1)->assertSessionHasErrors('confirmation');

        $this->assertSame('100.00', $sale->refresh()->credit_balance);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseCount('customer_credit_payment_allocations', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(0, CashRegisterClosingOperations::forSession(CashRegisterSession::query()->sole(), 'check')['detail_total']);
    }

    public function test_balance_changes_reject_full_application_individually_and_in_bulk(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $sale = $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->defer();
        $this->payAmount($customer, '75', 'large-check', 'check');
        $this->pay($customer, 'smaller-check', 'check');
        $this->payAmount($customer, '60', 'transfer-reduces-balance', 'transfer');
        [$large, $small] = PaymentConfirmation::query()->orderBy('id')->get()->all();

        $this->updateControl($large, 'confirm')->assertSessionHasErrors('amount');
        $this->post(route('payment-confirmations.bulk'), ['records' => [
            ['id' => $large->id, 'version' => 0], ['id' => $small->id, 'version' => 0],
        ]])->assertSessionHas('success', '1 confirmadas, 0 omitidas, 1 rechazadas.')->assertSessionHasErrors('confirmation');
        $this->assertSame('pending', $large->refresh()->status);
        $this->assertSame(0, $large->history()->count());
        $largePayment = CustomerCreditPayment::query()->findOrFail($large->operation_id);
        $this->assertSame('75.00', $largePayment->amount);
        $this->assertNull($largePayment->applied_at);
        $this->assertSame('pending_application', $largePayment->status);
        $this->assertSame('confirmed', $small->refresh()->status);
        $this->assertSame('15.00', $sale->refresh()->credit_balance);
    }

    public function test_check_sales_and_purchases_keep_their_current_financial_effects(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $this->defer(true, true);
        $this->post(route('sales.store'), [
            'idempotency_key' => 'ordinary-sale-by-check', 'document_type' => 'receipt',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'check', 'amount' => 100, 'reference' => 'CH-123']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('paid', Sale::query()->sole()->payment_status);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'stock' => '9.0000']);

        $this->purchase($product, $branch, 'check', 'ordinary-purchase-by-check');
        $this->assertSame('completed', Purchase::query()->sole()->status);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'stock' => '11.0000']);
        $this->assertDatabaseHas('payment_confirmations', ['operation_type' => 'sale', 'payment_method' => 'check', 'status' => 'pending']);
        $this->assertDatabaseHas('payment_confirmations', ['operation_type' => 'purchase', 'payment_method' => 'check', 'status' => 'pending']);
        $this->assertDatabaseCount('customer_credit_payments', 0);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_financial_collections_use_application_month_instead_of_receipt_month(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 18:00:00', 'UTC'));
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->defer();
        $this->pay($customer, 'check-crossing-months', 'check');
        $finance = new FinanceOverviewMetricQuery();
        $data = function () use ($finance, $business, $owner, $branch) {
            $context = new DashboardContext($business, $owner, $branch, true, [Permissions::CREDITS_PAYMENTS_VIEW], ['credits'], 'America/Guatemala');

            return $finance->resolve($context, $context->period('current'));
        };
        $this->assertSame('0.00', $data()['collections_month']['total']);
        $this->assertSame([], $data()['recent_collections']);

        $this->travelTo(Carbon::parse('2026-11-02 18:00:00', 'UTC'));
        $this->updateControl(PaymentConfirmation::query()->sole(), 'confirm')->assertSessionHasNoErrors();
        $current = $data();
        $this->assertSame('25.00', $current['collections_month']['total']);
        $this->assertSame('2026-11-02 12:00', $current['recent_collections'][0]['created_at']);
    }

    public function test_confirmation_and_cancellation_require_permission_and_respect_tenant_and_branch(): void
    {
        [$business, $branch, $owner, $product] = $this->tenant();
        $customer = $this->customer($business);
        $this->creditSale($business, $branch, $owner, $customer, $product);
        $this->defer();
        $this->pay($customer, 'scoped-check', 'check');
        $payment = CustomerCreditPayment::query()->sole();
        $control = PaymentConfirmation::query()->sole();

        $reader = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($reader, ['payment_confirmations.view']);
        $this->actingAs($reader)->patch(route('payment-confirmations.update', $control), ['action' => 'confirm', 'version' => 0])->assertForbidden();
        $this->patch(route('payment-confirmations.update', $control), ['action' => 'reject', 'version' => 0, 'reason' => 'No autorizado'])->assertForbidden();
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'no-cancel-permission'])->assertForbidden();

        [, , $outside] = $this->tenant();
        $this->actingAs($outside)->get(route('payment-confirmations.show', $control))->assertNotFound();
        $restricted = Branch::query()->create(['business_id' => $business->id, 'name' => 'Restringida', 'code' => 'REST', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $business->tenantSetting()->firstOrFail()->update(['use_branches' => true]);
        app(BranchAccessService::class)->replaceAccess($owner, false, [$restricted->id], $restricted->id);
        $this->actingAs($owner->fresh())->patch(route('payment-confirmations.update', $control), ['action' => 'confirm', 'version' => 0])->assertNotFound();
        $this->post(route('credits.payments.cancel', $payment), ['idempotency_key' => 'wrong-cancel-branch'])->assertForbidden();
        $this->assertSame('pending_application', $payment->refresh()->status);
    }

    private function defer(bool $enabled = true, bool $administrative = false): void
    {
        \App\Models\TenantSetting::query()->where('business_id', currentBusinessId())->firstOrFail()->update([
            'payment_confirmations_enabled' => $administrative,
            'defer_customer_check_payments' => $enabled,
            'payment_confirmation_methods' => $administrative ? ['sale' => ['check'], 'purchase' => ['check']] : [],
        ]);
    }

    private function payAmount(Customer $customer, string $amount, string $key, string $method): void
    {
        $this->post(route('credits.payments.store'), [
            'idempotency_key' => $key, 'customer_id' => $customer->id, 'amount' => $amount, 'payment_method' => $method,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function updateControl(PaymentConfirmation $record, string $action, int $version = 0, ?string $reason = null)
    {
        return $this->patch(route('payment-confirmations.update', $record), compact('action', 'version', 'reason'))->assertRedirect();
    }
}
