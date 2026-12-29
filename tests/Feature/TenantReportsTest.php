<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Branch;
use App\Models\BranchProductPrice;
use App\Models\CashExpense;
use App\Models\CashExpenseCategory;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\HistoricalProductPurchaseCost;
use App\Models\CreditReceipt;
use App\Models\CreditReceiptLine;
use App\Models\Customer;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditPayment;
use App\Models\ElectronicDocument;
use App\Models\PaymentConfirmation;
use App\Models\PreSale;
use App\Models\PreSaleItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\ProductPrice;
use App\Models\StockReservation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\RouteCommercialCorrection;
use App\Models\RouteCashSettlement;
use App\Models\RoutePreSaleCollection;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleRefund;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Services\PaymentConfirmationService;
use App\Services\Routes\RouteCashSettlementService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use App\Support\Reports\BranchReportScope;
use App\Support\Reports\ReportDateRange;
use App\Support\Reports\SalesProfitReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->withoutVite();
        Permissions::syncDefaults();
    }

    public function test_expense_report_uses_local_dates_and_totals_only_active_expenses(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        $category = CashExpenseCategory::create(['business_id' => $business->id, 'name' => 'Transporte']);
        $session = CashRegisterSession::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'opened_by' => $user->id,
            'status' => 'open', 'opening_amount' => 0, 'expected_cash' => 0, 'opened_at' => now(),
        ]);
        foreach ([
            [$main->id, 'active', '=Gasto', '16.25', '2026-06-01 06:00:00'],
            [$main->id, 'cancelled', 'Anulado', '18.50', '2026-06-01 08:00:00'],
            [$main->id, 'active', 'Fuera del día', '99', '2026-06-01 05:59:59'],
        ] as [$branch, $status, $description, $amount, $at]) {
            $expense = CashExpense::create([
                'business_id' => $business->id, 'branch_id' => $branch, 'description' => $description,
                'cash_expense_category_id' => $category->id, 'category' => $category->name,
                'cash_register_session_id' => $session->id, 'created_by' => $user->id, 'status' => $status, 'amount' => $amount,
            ]);
            $expense->forceFill(['created_at' => $at])->save();
            DB::table('cash_movements')->insert([
                'business_id' => $business->id, 'branch_id' => $branch, 'cash_register_session_id' => $session->id,
                'reference_type' => 'cash_expense', 'reference_id' => $expense->id,
                'type' => 'expense', 'amount' => '-'.$amount, 'created_at' => $at,
            ]);
        }
        $filters = ['date_from' => '2026-06-01', 'date_to' => '2026-06-01', 'branch_id' => $main->id,
            'category_id' => $category->id, 'session_id' => $session->id, 'operator' => $user->name];
        $this->actingAs($user)->get(route('reports.expenses', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
                ->where('rows.data.0.status', 'Anulado')->where('rows.data.1.date', '2026-06-01 00:00')
                ->where('summary.0.value', '16.25 GTQ')->where('summary.1.label', 'Transporte · GTQ'));
        $export = $this->get(route('reports.export', ['report' => 'expenses', 'format' => 'csv', 'page' => 2] + $filters));
        $export->assertOk();
        $csv = $export->streamedContent();
        $this->assertStringContainsString("'=Gasto", $csv);
        $this->assertStringContainsString('16.25 GTQ', $csv);
        $this->assertStringNotContainsString('Fuera del día', $csv);
        $this->get(route('reports.expenses', $filters + ['status' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
                ->where('summary.0.value', '0.00 GTQ')->where('summary.2.value', '18.50 GTQ'));
    }

    public function test_confirmation_report_separates_unique_documents_and_reconfirmation_events(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        $this->enableConfirmationReport($business);
        foreach ([[10, 'GTQ', $main], [11, 'GTQ', $main], [12, 'USD', $main], [13, 'GTQ', $other]] as [$component, $currency, $branch]) {
            $confirmation = PaymentConfirmation::create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'operation_type' => 'sale',
                'operation_id' => 77, 'component_id' => $component, 'document_number' => '00077',
                'payment_method' => 'check', 'currency' => $currency, 'amount' => '10.50',
                'registered_at' => '2026-06-01 15:00:00', 'status' => 'confirmed',
            ]);
            foreach ([1 => 'confirmed', 2 => 'pending', 3 => 'confirmed'] as $version => $status) {
                $confirmation->history()->create(['version' => $version, 'to_status' => $status, 'occurred_on' => '2026-06-02']);
            }
        }
        $filters = ['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'branch_id' => $main->id];
        $this->actingAs($user)->get(route('reports.confirmations', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3)
                ->where('summary.0.value', 1)->where('summary.1.value', 6)
                ->where('summary.2.value', '21.00000 GTQ')->where('summary.3.value', '10.50000 USD'));
        $eventFilters = ['date_from' => '2026-06-02', 'date_to' => '2026-06-02', 'date_basis' => 'confirmed'] + $filters;
        $this->get(route('reports.confirmations', $eventFilters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3)
                ->where('rows.data.0.period_event', '2026-06-02')->where('summary.0.value', 1)->where('summary.1.value', 6));
        $csv = $this->get(route('reports.export', ['report' => 'confirmations', 'format' => 'csv'] + $eventFilters))
            ->assertOk()->streamedContent();
        $this->assertSame(3, substr_count($csv, ',00077,'));
        $this->getJson(route('reports.export', ['report' => 'confirmations', 'format' => 'csv',
            'date_from' => '2026-01-31', 'date_to' => '2026-05-01']))->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from', 'date_to']);
    }

    public function test_confirmation_report_keeps_the_original_payment_and_identifies_an_unapplied_check(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $this->travelTo(now(tenantTimezone($business))->setDate(2026, 6, 15)->setTime(12, 0));
        $this->enableConfirmationReport($business);
        $customer = $this->customer($business);
        $product = $this->product($business, $main);
        $sale = $this->sale($business, $main, $user, $product, total: 40, method: 'transfer', customer: $customer);
        $salePayment = $sale->payments()->sole();
        $control = app(PaymentConfirmationService::class);
        $control->salePayment($salePayment);
        $sale->update(['status' => 'cancelled']);
        $replacement = $sale->replicate(['business_number']);
        $replacement->fill(['business_number' => 1024, 'status' => 'completed'])->save();
        $preSale = PreSale::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'seller_id' => $user->id, 'status' => 'draft', 'subtotal' => 40, 'discount_total' => 0, 'total' => 40,
        ]);
        RouteCommercialCorrection::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'pre_sale_id' => $preSale->id,
            'superseded_sale_id' => $sale->id, 'replacement_sale_id' => $replacement->id, 'created_by' => $user->id,
            'reason' => 'Ajuste', 'stock_changes' => [], 'financial_snapshot' => ['payment_ids' => [$salePayment->id]],
        ]);
        $account = CustomerCreditAccount::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
        ]);
        $check = CustomerCreditPayment::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'customer_credit_account_id' => $account->id, 'payment_number' => 80, 'payment_method' => 'check',
            'amount' => 50, 'deferred_application' => true, 'status' => CustomerCreditPayment::PENDING_APPLICATION,
        ]);
        $control->creditPayment($check);
        $this->actingAs($user)->get(route('reports.confirmations'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.date_from', '2026-06-01')->where('filters.date_to', '2026-06-15')
                ->where('rows.total', 2)->where('rows.data.0.financial_status', 'Pendiente de aplicación')
                ->where('rows.data.0.status', 'Pendiente')->where('rows.data.1.document', (string) $sale->business_number)
                ->where('summary.2.value', '90.00000 GTQ'));
        foreach (['csv', 'excel', 'pdf'] as $format) {
            $export = $this->get(route('reports.export', ['report' => 'confirmations', 'format' => $format]));
            $export->assertOk()->assertDownload();
            if ($format === 'csv') {
                $csv = $export->streamedContent();
                $this->assertStringContainsString('Pendiente de aplicación', $csv);
                $this->assertStringContainsString('90.00000 GTQ', $csv);
                $this->assertStringNotContainsString('1024', $csv);
            }
        }
    }

    public function test_administrative_reports_require_permissions_and_limit_branches_and_tenants(): void
    {
        [$business, $owner, $main, $other] = $this->tenant('owner');
        $this->enableConfirmationReport($business);
        [$foreignBusiness, , $foreignBranch] = $this->tenant('owner');
        $user = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $main->id, 'role' => 'cashier']);
        app(BranchAccessService::class)->replaceAccess($user, false, [$main->id], $main->id);
        $this->actingAs($user->refresh());
        foreach (['expenses', 'confirmations'] as $report) {
            $this->get(route('reports.'.$report))->assertForbidden();
        }
        Permissions::assignDirectPermissions($user, [Permissions::REPORTS_EXPENSES_VIEW, Permissions::REPORTS_CONFIRMATIONS_VIEW]);
        $this->actingAs($user->refresh());
        $date = now(tenantTimezone($business))->startOfDay()->addHours(12)->utc();
        foreach ([[$business, $main], [$business, $other], [$foreignBusiness, $foreignBranch]] as $i => [$tenant, $branch]) {
            PaymentConfirmation::create([
                'business_id' => $tenant->id, 'branch_id' => $branch->id, 'operation_type' => 'purchase',
                'operation_id' => $i + 1, 'payment_method' => 'check', 'currency' => 'GTQ', 'amount' => 20,
                'registered_at' => $date,
            ]);
            CashExpense::create(['business_id' => $tenant->id, 'branch_id' => $branch->id,
                'description' => 'Gasto '.$i, 'amount' => 10])->forceFill(['created_at' => $date])->save();
        }
        foreach (['expenses', 'confirmations'] as $report) {
            $this->get(route('reports.'.$report))->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
            $this->get(route('reports.'.$report, ['branch_id' => $other->id]))->assertForbidden();
            $this->get(route('reports.'.$report, ['branch_id' => $foreignBranch->id]))->assertForbidden();
            $this->get(route('reports.export', ['report' => $report, 'format' => 'csv']))->assertForbidden();
        }
    }

    public function test_confirmation_report_requires_switch_module_and_permissions_for_page_and_export(): void
    {
        [$enabled, $enabledOwner] = $this->tenant('owner');
        [$disabled, $disabledOwner] = $this->tenant('owner');
        $this->enableConfirmationReport($enabled);
        $this->enableConfirmationReport($disabled);
        TenantSetting::query()->where('business_id', $disabled->id)->update(['payment_confirmations_enabled' => false]);

        $report = route('reports.confirmations');
        $csv = route('reports.export', ['report' => 'confirmations', 'format' => 'csv']);
        foreach ([[$disabled, $disabledOwner, false], [$enabled, $enabledOwner, true]] as [$business, $owner, $active]) {
            $user = User::factory()->create(['business_id' => $business->id, 'role' => 'cashier', 'is_active' => true]);
            $this->actingAs($user)->get($report)->assertForbidden();
            $this->get($csv)->assertForbidden();
            Permissions::assignDirectPermissions($user, [Permissions::REPORTS_CONFIRMATIONS_VIEW, Permissions::REPORTS_EXPORT]);
            $this->actingAs($user->fresh())->get($report)->assertStatus($active ? 200 : 403);
            $this->get($csv)->assertStatus($active ? 200 : 403);
            $this->actingAs($owner)->get(route('dashboard'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('features.payment_confirmations_report_enabled', $active));
            $this->get($report)->assertStatus($active ? 200 : 403);
        }

        TenantModule::query()->where('business_id', $enabled->id)->where('module', 'pos')->update(['is_enabled' => false]);
        $this->get($report)->assertForbidden();
        $this->get($csv)->assertForbidden();
        TenantModule::query()->where('business_id', $enabled->id)->where('module', 'pos')->update(['is_enabled' => true]);
        TenantModule::query()->where('business_id', $enabled->id)->where('module', 'reports')->update(['is_enabled' => false]);
        $this->get($report)->assertForbidden();
        $this->get($csv)->assertForbidden();
    }

    public function test_report_date_range_over_three_months_is_rejected(): void
    {
        [$business, $user] = $this->tenant();

        $this->actingAs($user)
            ->from(route('reports.profit'))
            ->get(route('reports.profit', [
                'date_from' => '2026-01-01',
                'date_to' => '2026-05-01',
            ]))
            ->assertRedirect(route('reports.profit'))
            ->assertSessionHasErrors([
                'date_from' => 'El rango máximo permitido es de 3 meses.',
            ]);
    }

    public function test_general_reports_accept_the_exact_calendar_limit_at_month_end(): void
    {
        [, $user] = $this->tenant();
        $this->actingAs($user);

        foreach ([
            ['2026-01-10', '2026-03-10'],
            ['2026-01-01', '2026-04-01'],
            ['2026-01-31', '2026-04-30'],
            ['2023-11-30', '2024-02-29'],
        ] as [$from, $to]) {
            $this->get(route('reports.sales', ['date_from' => $from, 'date_to' => $to]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.date_from', $from)->where('filters.date_to', $to));
        }

        foreach ([
            ['2026-01-31', '2026-05-01', 'date_to'],
            ['2026-05-01', '2026-04-30', 'date_to'],
            ['2026-02-30', '2026-03-10', 'date_from'],
            ['yesterday', '2026-03-10', 'date_from'],
        ] as [$from, $to, $field]) {
            $this->getJson(route('reports.profit', ['date_from' => $from, 'date_to' => $to]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->getJson(route('reports.daily', ['date' => '2026-02-30']))
            ->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_general_report_exports_share_calendar_validation_and_safe_defaults(): void
    {
        [$business, $user] = $this->tenant();
        $this->actingAs($user);
        $this->travelTo(now(tenantTimezone($business))->setDate(2026, 4, 30)->setTime(12, 0));
        try {
            foreach (['excel', 'csv', 'pdf'] as $format) {
                $export = fn (array $filters) => route('reports.export', ['report' => 'sales', 'format' => $format] + $filters);
                $this->getJson($export(['date_from' => '2026-01-31', 'date_to' => '2026-05-01']))
                    ->assertUnprocessable()->assertJsonValidationErrors('date_to');
                $this->getJson($export(['date_from' => '2026-01-31', 'date_to' => '2026-02-30']))
                    ->assertUnprocessable()->assertJsonValidationErrors('date_to');
                $this->get($export(['date_from' => '2026-01-31', 'date_to' => '2026-04-30']))
                    ->assertOk()->assertDownload('sales.'.($format === 'excel' ? 'xlsx' : $format));
            }

            $csv = $this->get(route('reports.export', ['report' => 'sales', 'format' => 'csv']))
                ->assertOk()->assertDownload('sales.csv');
            $this->assertStringContainsString('date_from: 2026-04-30 | date_to: 2026-04-30', $csv->streamedContent());
        } finally {
            $this->travelBack();
        }
    }

    public function test_inventory_adjustments_report_uses_manual_movements_and_current_branch_stock(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $adjusted = $this->product($business, $main, 'Ajuste principal', stock: 100);
        $adjusted->update(['allow_decimal_quantity' => true]);
        $offset = $this->product($business, $main, 'Compensado', stock: 50);
        $unadjusted = $this->product($business, $main, 'Sin ajustes', stock: 20);
        $date = now()->subDays(2);
        $record = function (Product $product, Branch $branch, string $type, string $quantity, ?string $previous = null, ?string $new = null, $at = null) use ($business, $user, $date) {
            $movement = StockMovement::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
                'type' => $type, 'quantity' => $quantity, 'previous_stock' => $previous, 'new_stock' => $new,
                'note' => 'Conteo de prueba', 'created_by' => $user->id,
            ]);
            DB::table('stock_movements')->where('id', $movement->id)->update(['created_at' => $at ?? $date]);
        };
        $record($adjusted, $main, 'entry', '25.125', '60', '85.125');
        $record($adjusted, $main, 'remove', '-5.125', '85.125', '80');
        $record($adjusted, $main, 'purchase', '100');
        $record($adjusted, $main, 'sale', '-40');
        $record($adjusted, $main, 'transfer_in', '100');
        $record($adjusted, $main, 'manual', '999', null, null, now()->subMonthsNoOverflow(4));
        $record($adjusted, $other, 'entry', '200');
        $record($offset, $main, 'manual', '10');
        $record($offset, $main, 'adjustment', '-10');
        $record($unadjusted, $main, 'purchase', '20');
        $record($unadjusted, $main, 'adjustment', '0');
        $record($unadjusted, $other, 'exit', '-2');
        ProductBranchStock::query()->updateOrCreate([
            'business_id' => $business->id, 'branch_id' => $other->id, 'product_id' => $adjusted->id,
        ], ['stock' => 500]);

        $this->actingAs($user)->get(route('reports.inventory-adjustments'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('branch.id', $main->id)
                ->where('filters.date_from', now(tenantTimezone($business))->subMonthNoOverflow()->toDateString())
                ->where('filters.date_to', now(tenantTimezone($business))->toDateString())
                ->where('rows.total', 2)
                ->where('rows.data.0.product', 'Ajuste principal')
                ->where('rows.data.0.added', '25.125')
                ->where('rows.data.0.removed', '5.125')
                ->where('rows.data.0.current_stock', '100')
                ->where('rows.data.0.stock_without_adjustments', '80')
                ->where('rows.data.0.adjustment_count', 2)
                ->where('rows.data.1.stock_without_adjustments', '50')
                ->where('rows.data.1.adjustment_count', 2));

        $this->get(route('reports.inventory-adjustments', ['product_search' => $unadjusted->code]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 0)
                ->where('emptyMessage', 'Existen productos coincidentes con tu búsqueda, pero no tienen ajustes de inventario registrados en el período seleccionado.'));
        $this->get(route('reports.inventory-adjustments', ['product_search' => 'NO-EXISTE-XYZ']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 0)
                ->where('emptyMessage', 'No se encontraron productos que coincidan con tu búsqueda y los filtros seleccionados.'));

        $this->get(route('reports.inventory-adjustments-detail', ['product_id' => $adjusted->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 2)
                ->where('rows.data.0.removed', '5.125')
                ->where('rows.data.0.previous_stock', '85.125')
                ->where('rows.data.0.new_stock', '80')
                ->where('rows.data.0.user', $user->name)
                ->where('rows.data.0.note', 'Conteo de prueba')
                ->where('summary.0.value', '25.125')
                ->where('summary.1.value', '5.125'));

        $this->get(route('reports.inventory-adjustments-detail', ['product_id' => $offset->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('rows.total', 2)
                ->where('rows.data.0.previous_stock', null)
                ->where('rows.data.0.new_stock', null));

        $this->from(route('reports.inventory-adjustments'))->get(route('reports.inventory-adjustments', [
            'date_from' => '2026-01-01', 'date_to' => '2026-05-01',
        ]))->assertRedirect(route('reports.inventory-adjustments'))->assertSessionHasErrors('date_from');

        [$foreignBusiness, $foreignUser, $foreignBranch] = $this->tenant();
        $foreign = $this->product($foreignBusiness, $foreignBranch, 'Producto ajeno');
        $this->get(route('reports.inventory-adjustments-detail', ['product_id' => $foreign->id]))->assertNotFound();
        [$deniedBusiness, $deniedUser] = $this->tenant('cashier');
        $this->actingAs($deniedUser)->get(route('reports.inventory-adjustments'))->assertForbidden();
    }

    public function test_inventory_report_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, stock: 5);

        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $other->id, 'product_id' => $product->id],
            ['stock' => 20],
        );

        $this->actingAs($user)
            ->get(route('reports.inventory'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.stock', '5')
                ->where('rows.data.0.available', '5')
                ->where('branch.id', $main->id));
    }

    public function test_products_without_cost_is_financially_authorized_and_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $withoutCost = $this->product($business, $main, 'Sin costo', stock: 4);
        $withoutCost->update(['cost_price' => 0]);
        $withCost = $this->product($business, $main, 'Con costo', stock: 4);
        $otherTenant = Business::query()->create(['name' => 'Otro', 'currency' => 'GTQ', 'country' => 'GT', 'is_active' => true]);
        Product::query()->create(['business_id' => $otherTenant->id, 'name' => 'Ajeno', 'cost_price' => 0, 'sale_price' => 10, 'stock' => 9, 'min_stock' => 0, 'is_active' => true]);

        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $other->id, 'product_id' => $withoutCost->id],
            ['stock' => 99],
        );

        $this->actingAs($user)
            ->get(route('reports.products-without-cost'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.product', 'Sin costo')
                ->where('rows.data.0.physical_stock', '4')
                ->where('rows.data.0.status', 'Costo cero'));

        $this->assertNotSame($withoutCost->id, $withCost->id);
    }

    public function test_anomalous_prices_use_decimal_classification_and_branch_price(): void
    {
        [$business, $user, $main] = $this->tenant();
        TenantSetting::query()->where('business_id', $business->id)->update(['pricing_scope' => 'branch']);
        $product = $this->product($business, $main, 'Margen mínimo', stock: 1, salePrice: 110);
        $product->update(['cost_price' => '100.00000']);
        $priceType = PriceType::query()->where('business_id', $business->id)->where('is_default', true)->firstOrFail();
        BranchProductPrice::query()->create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'product_id' => $product->id,
            'price_type_id' => $priceType->id, 'price' => '110.00', 'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('reports.anomalous-prices', ['classification' => 'diferencia_minima', 'price_type_id' => $priceType->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.product', 'Margen mínimo')
                ->where('rows.data.0.classification', 'Diferencia mínima')
                ->where(
                    'rows.data.0.markup_percent',
                    fn ($value) => bccomp((string) $value, '10', 5) === 0,
                ));
    }

    public function test_low_stock_without_stock_filter_uses_physical_stock_not_reservations(): void
    {
        [$business, $user, $main] = $this->tenant();
        $negative = $this->product($business, $main, 'Negativo', stock: -2);
        $positive = $this->product($business, $main, 'Positivo', stock: 5);

        $this->actingAs($user)
            ->get(route('reports.low-stock', ['stock_filter' => 'out_of_stock']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.product', 'Negativo')
                ->where('rows.data.0.physical_stock', '-2'));

        $this->assertNotSame($negative->id, $positive->id);
    }

    public function test_cost_and_anomalous_price_reports_export_through_generic_exporter(): void
    {
        [$business, $user, $main] = $this->tenant();
        $product = $this->product($business, $main, 'Exportable', stock: 1);
        $product->update(['cost_price' => 0]);

        $this->actingAs($user)
            ->get(route('reports.export', ['report' => 'products-without-cost', 'format' => 'excel']))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('reports.export', ['report' => 'anomalous-prices', 'format' => 'pdf']))
            ->assertOk();
    }

    public function test_inventory_report_includes_reserved_breakdown_and_available_stock(): void
    {
        [$business, $user, $main] = $this->tenant();
        $product = $this->product($business, $main, stock: 10);
        $preSale = PreSale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'customer_id' => $this->customer($business)->id,
            'seller_id' => $user->id,
            'status' => 'draft',
            'subtotal' => 400,
            'discount_total' => 0,
            'total' => 400,
        ]);
        $preSaleItem = PreSaleItem::query()->create([
            'business_id' => $business->id,
            'pre_sale_id' => $preSale->id,
            'product_id' => $product->id,
            'quantity' => 4,
            'unit_price' => 100,
            'discount' => 0,
            'total' => 400,
        ]);
        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'product_id' => $product->id,
            'source_type' => 'pre_sale',
            'source_id' => $preSale->id,
            'source_item_id' => $preSaleItem->id,
            'quantity' => 4,
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        TenantModule::query()->create([
            'business_id' => $business->id,
            'module' => 'credits',
            'is_enabled' => true,
            'enabled_at' => now(),
        ]);
        TenantSetting::query()->where('business_id', $business->id)->update([
            'enable_credit_reservations' => true,
            'reserve_stock_on_credit_reservations' => true,
        ]);
        $this->creditReservation($business, $main, $product, 1);

        $this->actingAs($user)
            ->get(route('reports.inventory'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.physical_stock', '10')
                ->where('rows.data.0.reserved_pre_sales', '4')
                ->where('rows.data.0.reserved_credit_reservations', '1')
                ->where('rows.data.0.reserved_total', '5')
                ->where('rows.data.0.available', '5'));
    }

    public function test_stock_history_preserves_decimal_stock_and_active_branch_reservations(): void
    {
        [$business, $user, $main, $other] = $this->tenant(role: 'owner');
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'inventory', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'credits', 'is_enabled' => true, 'enabled_at' => now()]);
        TenantSetting::query()->where('business_id', $business->id)->update([
            'enable_credit_reservations' => true,
            'reserve_stock_on_credit_reservations' => true,
        ]);

        $product = $this->product($business, $main, 'Kardex decimal', stock: 12);
        $product->update(['allow_decimal_quantity' => true]);
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $main->id, 'product_id' => $product->id],
            ['stock' => '12.5000'],
        );

        $customer = $this->customer($business, 'Cliente preventa decimal');
        $preSale = PreSale::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'customer_id' => $customer->id,
            'seller_id' => $user->id,
            'status' => 'draft',
            'subtotal' => 150,
            'discount_total' => 0,
            'total' => 150,
        ]);
        $preSaleItem = PreSaleItem::query()->create([
            'business_id' => $business->id,
            'pre_sale_id' => $preSale->id,
            'product_id' => $product->id,
            'quantity' => '1.5000',
            'unit_price' => 100,
            'discount' => 0,
            'total' => 150,
        ]);
        StockReservation::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'product_id' => $product->id,
            'source_type' => 'pre_sale',
            'source_id' => $preSale->id,
            'source_item_id' => $preSaleItem->id,
            'quantity' => '1.5000',
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $this->creditReservation($business, $main, $product, 4);

        StockMovement::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'product_id' => $product->id,
            'type' => 'purchase',
            'quantity' => '12.5000',
            'previous_stock' => '0.0000',
            'new_stock' => '12.5000',
            'note' => 'Movimiento sucursal activa',
            'created_by' => $user->id,
        ]);
        StockMovement::query()->create([
            'business_id' => $business->id,
            'branch_id' => $other->id,
            'product_id' => $product->id,
            'type' => 'purchase',
            'quantity' => '9.0000',
            'previous_stock' => '0.0000',
            'new_stock' => '9.0000',
            'note' => 'Movimiento otra sucursal',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('products.stock-history', $product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/StockHistory')
                ->where('product.stock', '12.5')
                ->where('product.reserved_stock', '5.5')
                ->where('product.available_stock', '7')
                ->where('product.branch.id', $main->id)
                ->where('movements.data.0.note', 'Movimiento sucursal activa'));

        $this->actingAs($user)
            ->getJson(route('inventory.products.reservations', $product))
            ->assertOk()
            ->assertJsonPath('physical_stock', '12.5')
            ->assertJsonPath('reserved_pre_sales', '1.5')
            ->assertJsonPath('reserved_credit_reservations', '4')
            ->assertJsonPath('reserved_total', '5.5')
            ->assertJsonPath('available_stock', '7')
            ->assertJsonPath('pre_sale_reservations.0.quantity', '1.5')
            ->assertJsonPath('credit_reservations.0.quantity', '4');

        $foreignBusiness = Business::query()->create(['name' => 'Tenant ajeno', 'currency' => 'GTQ', 'country' => 'GT', 'is_active' => true]);
        $foreignProduct = Product::query()->create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Producto ajeno',
            'cost_price' => 10,
            'sale_price' => 20,
            'stock' => 1,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($user)->get(route('products.stock-history', $foreignProduct))->assertForbidden();
    }

    public function test_stock_history_cutoff_uses_local_midnight_orders_before_pagination_and_requires_a_recorded_balance(): void
    {
        [$business, $user, $main, $other] = $this->tenant(role: 'owner');
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'inventory', 'is_enabled' => true]);
        $product = $this->product($business, $main, 'Producto al corte', stock: 99);
        $anotherProduct = $this->product($business, $main, 'Producto distinto');
        $move = function (Product $scope, Branch $branch, string $at, ?string $stock) use ($business) {
            $movement = StockMovement::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $scope->id,
                'type' => 'entry', 'quantity' => '1', 'new_stock' => $stock,
            ]);
            DB::table('stock_movements')->where('id', $movement->id)->update(['created_at' => $at]);

            return $movement->id;
        };

        // June 15 in Guatemala ends immediately before June 16 at 06:00 UTC.
        $previous = $move($product, $main, '2026-06-14 05:59:59', null);
        $first = $move($product, $main, '2026-06-15 05:59:59', '5');
        for ($row = 0; $row < 24; $row++) {
            $move($product, $main, '2026-06-15 12:00:00', '6');
        }
        $tie = $move($product, $main, '2026-06-16 05:59:59', '7');
        $newest = $move($product, $main, '2026-06-16 05:59:59', '8.125');
        $afterCutoff = $move($product, $main, '2026-06-16 06:00:00', '9');
        $move($product, $other, '2026-06-16 05:59:59', '20');
        $move($anotherProduct, $main, '2026-06-16 05:59:59', '21');

        $url = route('products.stock-history', $product);
        $this->actingAs($user)->get($url.'?cutoff_date=2026-06-15')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Products/StockHistory')
                ->where('timezone', 'America/Guatemala')->where('cutoff_date', '2026-06-15')
                ->where('product.stock', null)->where('cutoff_stock', '8.125')
                ->where('movements.total', 28)->has('movements.data', 25)
                ->where('movements.data.0.id', $newest)->where('movements.data.1.id', $tie)
                ->where('movements.next_page_url', fn ($link) => str_contains($link, 'cutoff_date=2026-06-15')));
        $this->get($url.'?cutoff_date=2026-06-15&page=2')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cutoff_stock', '8.125')->has('movements.data', 3)
                ->where('movements.data.1.id', $first)->where('movements.data.2.id', $previous));
        $this->get($url.'?cutoff_date=2026-06-14')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cutoff_stock', '5')->where('movements.data.0.id', $first));
        $this->get($url.'?cutoff_date=2026-06-13')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cutoff_stock', null)->where('movements.data.0.id', $previous)
                ->where('movements.data.0.previous_stock', null)->where('movements.data.0.new_stock', null));
        $this->get($url.'?cutoff_date=2026-06-17')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cutoff_stock', '9')->where('movements.data.0.id', $afterCutoff));
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('cutoff_date', null)->where('product.stock', '99')->where('movements.data.0.id', $afterCutoff));
        $this->from($url)->get($url.'?cutoff_date=2026-02-30')->assertRedirect($url)
            ->assertSessionHasErrors('cutoff_date');

        $foreign = Business::query()->create(['name' => 'Tenant ajeno del corte', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
        $foreignProduct = Product::query()->create(['business_id' => $foreign->id, 'name' => 'Kardex ajeno', 'sale_price' => 10, 'cost_price' => 5, 'is_active' => true]);
        $this->get(route('products.stock-history', ['product' => $foreignProduct, 'cutoff_date' => '2026-06-15']))->assertForbidden();
        $viewer = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($viewer, [Permissions::CREDITS_VIEW]);
        $this->actingAs($viewer)->get($url.'?cutoff_date=2026-06-15')->assertForbidden();
    }

    public function test_stock_history_keeps_integer_product_quantities_working(): void
    {
        [$business, $user, $main] = $this->tenant(role: 'owner');
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'inventory', 'is_enabled' => true, 'enabled_at' => now()]);
        $product = $this->product($business, $main, 'Kardex entero', stock: 8);

        $this->actingAs($user)
            ->get(route('products.stock-history', $product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Products/StockHistory')
                ->where('product.stock', '8')
                ->where('product.reserved_stock', '0')
                ->where('product.available_stock', '8'));
    }

    public function test_daily_report_cash_summary_uses_branch_cash_movements(): void
    {
        [$business, $user, $main] = $this->tenant();
        $localDay = now(tenantTimezone($business))->setDate(2026, 6, 15)->setTime(12, 0);
        $utcTimestamp = $localDay->copy()->utc()->toDateTimeString();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $session = CashRegisterSession::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'opening_amount' => 50,
            'expected_cash' => 0,
            'opened_at' => $utcTimestamp,
        ]);
        $sale = $this->sale($business, $main, $user, $product, total: 100, method: 'cash', createdAt: $utcTimestamp);
        $purchase = Purchase::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'status' => 'completed',
            'total' => 30,
            'payment_method' => 'cash',
            'paid_from_cash' => true,
            'cash_register_session_id' => $session->id,
            'created_by' => $user->id,
        ]);
        $purchase->forceFill(['created_at' => $utcTimestamp, 'updated_at' => $utcTimestamp])->save();
        $expense = CashExpense::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'cash_register_session_id' => $session->id,
            'description' => 'Gasto',
            'amount' => 10,
            'created_by' => $user->id,
        ]);
        $expense->forceFill(['created_at' => $utcTimestamp, 'updated_at' => $utcTimestamp])->save();
        $openingAt = $localDay->copy()->subDay()->utc()->toDateTimeString();
        $session->update(['opened_at' => $openingAt]);
        foreach ([
            ['opening', 50, null, null, $openingAt],
            ['sale_cash', 100, 'sale', $sale->id, $utcTimestamp],
            ['purchase_cash', -30, 'purchase', $purchase->id, $utcTimestamp],
            ['expense', -10, 'cash_expense', $expense->id, $utcTimestamp],
            ['expense_cancel', 10, 'cash_expense', $expense->id, $utcTimestamp],
        ] as [$type, $amount, $source, $sourceId, $at]) {
            CashMovement::create(['business_id' => $business->id, 'branch_id' => $main->id,
                'cash_register_session_id' => $session->id, 'type' => $type, 'amount' => $amount,
                'reference_type' => $source, 'reference_id' => $sourceId])->forceFill(['created_at' => $at])->save();
        }

        $this->actingAs($user)
            ->get(route('reports.daily', ['date' => $localDay->toDateString(), 'payment_method' => 'cash']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 5)
                ->where('summary.0.value', 100)
                ->where('summary.1.value', 110)
                ->where('summary.2.value', 40)
                ->where('summary.3.value', 70)
                ->where('summary.4.value', 50)
                ->where('summary.5.value', 120));
    }

    public function test_daily_report_non_cash_ignores_cash_only_movements(): void
    {
        [$business, $user, $main] = $this->tenant();
        $localDay = now(tenantTimezone($business))->setDate(2026, 6, 15)->setTime(12, 0);
        $utcTimestamp = $localDay->copy()->utc()->toDateTimeString();
        $product = $this->product($business, $main, stock: 10, salePrice: 80);
        $this->sale($business, $main, $user, $product, total: 80, method: 'card', createdAt: $utcTimestamp);

        $this->actingAs($user)
            ->get(route('reports.daily', ['date' => $localDay->toDateString(), 'payment_method' => 'card']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('summary.0.value', 80)
                ->where('rows.total', 1)
                ->where('summary.1.hidden', true)
                ->where('summary.4.value', null));
    }

    public function test_profit_overview_reconciles_partial_coverage_and_filters_only_the_detail(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $at = '2026-06-15 18:00:00';
        $this->sale($business, $main, $user, $product, total: 3307974.61, unitCost: 2754422.44, createdAt: $at);
        $unknown = $this->sale($business, $main, $user, $product, total: 100000, unitCost: 0, createdAt: $at);
        $this->sale($business, $main, $user, $product, total: 500, status: 'cancelled', createdAt: $at);
        $this->sale($business, $other, $user, $product, total: 900, createdAt: $at);
        [$foreign, $foreignUser, $foreignBranch] = $this->tenant();
        $this->sale($foreign, $foreignBranch, $foreignUser, $this->product($foreign, $foreignBranch), total: 600, createdAt: $at);
        CashExpense::create(['business_id' => $business->id, 'branch_id' => $main->id, 'description' => 'Gasto',
            'status' => 'active', 'amount' => 242467.55])->forceFill(['created_at' => $at])->save();
        $filters = ['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'branch_id' => $main->id];
        $this->actingAs($user)->get(route('reports.profit', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
                ->where('profitOverview.revenue', 3407974.61)->where('profitOverview.cost', 2754422.44)
                ->where('profitOverview.profit', 553552.17)->where('profitOverview.margin', 16.73)
                ->where('profitOverview.amountCoverage', 97.07)->where('profitOverview.salesCoverage', 50)
                ->where('profitOverview.costedLines', 1)->where('profitOverview.lines', 2)
                ->where('profitOverview.result', null)->where('summary.9.value', 'No determinado')
                ->where('profitOverview.partialResult', 311084.62)
                ->where('profitOverview.distribution', [2754422.44, 242467.55, 311084.62, 100000]));
        $this->get(route('reports.profit', ['group_by' => 'day'] + $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.0.count', 2)
                ->where('rows.data.0.unsupported', 100000)->where('rows.data.0.profit', 553552.17));
        $detail = ['coverage' => 'incomplete'] + $filters;
        $this->get(route('reports.profit', $detail))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
                ->where('rows.data.0.number', (string) $unknown->business_number)
                ->where('rows.data.0.cost', null)->where('profitOverview.sales', 2));
        $csv = $this->get(route('reports.export', ['report' => 'profit', 'format' => 'csv'] + $detail))->assertOk()->streamedContent();
        $this->assertStringContainsString('Costo histórico insuficiente', $csv);
        $this->assertStringContainsString('311084.62', $csv);
        $this->assertStringContainsString('No determinado', $csv);
        $this->assertStringNotContainsString('Importes registrados y costo histórico', $csv);
        $this->getJson(route('reports.export', ['report' => 'profit', 'format' => 'csv', 'date_from' => '2026-01-01', 'date_to' => '2026-04-02']))
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_profit_overview_distinguishes_zero_missing_cost_losses_and_unallocated_refunds(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $this->actingAs($user);
        $day = fn (string $date) => route('reports.profit', ['date_from' => $date, 'date_to' => $date]);
        $this->sale($business, $main, $user, $product, total: 100, unitCost: 0, createdAt: '2026-06-01 18:00:00');
        $this->get($day('2026-06-01'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('profitOverview.cost', null)->where('profitOverview.profit', null)->where('profitOverview.margin', null)
            ->where('profitOverview.partialResult', null)->where('profitOverview.distribution', null));
        $this->sale($business, $main, $user, $product, total: 50, unitCost: 50, createdAt: '2026-06-02 18:00:00');
        $this->get($day('2026-06-02'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('profitOverview.profit', 0)->where('profitOverview.margin', 0)->where('profitOverview.result', 0)
            ->where('profitOverview.distribution', [50, 0, 0, 0]));
        $this->sale($business, $main, $user, $product, total: 100, unitCost: 80, createdAt: '2026-06-03 18:00:00');
        CashExpense::create(['business_id' => $business->id, 'branch_id' => $main->id, 'description' => 'Gasto',
            'status' => 'active', 'amount' => 30])->forceFill(['created_at' => '2026-06-03 18:00:00'])->save();
        $this->get($day('2026-06-03'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('profitOverview.profit', 20)->where('profitOverview.result', -10)->where('profitOverview.distribution', null));
        $sale = $this->sale($business, $main, $user, $product, total: 100, unitCost: 110, createdAt: '2026-06-04 18:00:00');
        $this->get($day('2026-06-04'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('profitOverview.profit', -10)->where('profitOverview.margin', -10)->where('profitOverview.distribution', null));
        // A full cash refund cancels its sale. A route correction refund has an allocation.
        // Exercise the report's defensive case at the read boundary, without inventing a financial origin.
        $range = ReportDateRange::fromRequest(request(), $business, '2026-06-04', '2026-06-04');
        $report = new SalesProfitReport(new BranchReportScope($business->id, $main), $range, $business->currency);
        $facts = DB::query()->fromSub($report->facts()->where('id', $sale->id)
            ->select(['total', 'historical_cost', 'currency', 'lines', 'costed_lines'])
            ->selectRaw('false as verified, 10.00::numeric as unallocated_refunds'), 'reported_refund');
        $overview = $report->overview($report->totals($facts), '0.00');
        $this->assertSame(100.0, $overview['revenue']);
        $this->assertSame(10.0, $overview['refunds']);
        $this->assertSame(0, $overview['verified']);
        $this->assertNull($overview['profit']);
        $this->assertNull($overview['distribution']);
        $this->assertSame('Devolución sin desglose de ingreso y costo', $report->basis($facts->first()));
    }

    public function test_profit_overview_keeps_different_currencies_separate(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $this->sale($business, $main, $user, $product, total: 100, createdAt: '2026-06-01 18:00:00');
        $sale = $this->sale($business, $main, $user, $product, total: 60, createdAt: '2026-06-02 19:00:00');
        $doc = ElectronicDocument::create(['business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
            'environment' => 'testing', 'document_type' => 'FACT', 'status' => 'certified',
            'request_payload' => ['Header' => ['Currency' => 'USD']]]);
        $sale->update(['electronic_document_id' => $doc->id]);
        $filters = ['date_from' => '2026-06-01', 'date_to' => '2026-06-30'];
        $this->actingAs($user)->get(route('reports.profit', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('profitOverview.currency', null)
                ->where('profitOverview.revenue', null)->where('profitOverview.result', null)
                ->where('profitOverview.distribution', null)->where('rows.data.0.currency', 'USD')
                ->where('rows.total', 2)->where('rows.data.0.total', 60)->where('rows.data.0.cost', null)
                ->where('rows.data.0.profit', null)->where('rows.data.0.margin', null)
                ->where('rows.data.0.basis', 'Moneda fiscal distinta de la del negocio')
                ->where('rows.data.1.currency', 'GTQ'));
        $this->get(route('reports.profit', ['group_by' => 'month'] + $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.0.total', null)->where('rows.data.0.profit', null));
        $this->get(route('reports.profit', ['coverage' => 'incomplete'] + $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.currency', 'USD')
                ->where('profitOverview.sales', 2)->where('profitOverview.verified', 1));
        $this->get(route('reports.profit', ['date_from' => '2026-06-02', 'date_to' => '2026-06-02', 'group_by' => 'day']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('profitOverview.currency', 'USD')
                ->where('profitOverview.profit', null)->where('profitOverview.result', null)
                ->where('rows.data.0.currency', 'USD')->where('rows.data.0.profit', null));
    }

    public function test_profit_report_uses_stored_sale_line_cost_snapshot(): void
    {
        [$business, $user, $main] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 200);
        $this->sale($business, $main, $user, $product, total: 200, unitCost: 123, profit: 77);
        $this->sale($business, $main, $user, $product, total: 71, unitCost: 0);
        $product->update(['cost_price' => 999]);

        $this->actingAs($user)
            ->get(route('reports.profit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('summary.1.value', 123)
                ->where('summary.2.value', 77)
                ->where('rows.data.0.cost', null)
                ->where('rows.data.0.profit', null)
                ->where('rows.data.1.cost', 123)
                ->where('rows.data.1.profit', 77));
    }

    public function test_daily_report_separates_mixed_sales_credit_and_custody_from_later_cash(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $customer = $this->customer($business);
        $product = $this->product($business, $main);
        $at = '2026-06-15 18:00:00';
        $sale = $this->sale($business, $main, $user, $product, total: 100, createdAt: $at);
        $sale->payments()->update(['amount' => 40]);
        $sale->payments()->create(['business_id' => $business->id, 'method' => 'card', 'amount' => 60]);
        $creditSale = $this->sale($business, $main, $user, $product, total: 80, method: 'credit', customer: $customer, createdAt: $at);
        $creditSale->update(['is_credit_sale' => true]);
        $account = CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id]);
        foreach (['completed' => 'transfer', CustomerCreditPayment::PENDING_APPLICATION => 'check'] as $status => $method) {
            $payment = CustomerCreditPayment::create([
                'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
                'customer_credit_account_id' => $account->id, 'payment_method' => $method, 'amount' => 25,
                'deferred_application' => $method === 'check', 'status' => $status,
            ]);
            $payment->forceFill(['created_at' => '2026-06-16 16:00:00'])->save();
            if ($method === 'check') {
                app(PaymentConfirmationService::class)->creditPayment($payment->fresh());
            }
        }
        $preSale = PreSale::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'seller_id' => $user->id, 'status' => 'draft', 'subtotal' => 45, 'discount_total' => 0, 'total' => 45,
        ]);
        $collection = RoutePreSaleCollection::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'pre_sale_id' => $preSale->id,
            'collected_by' => $user->id, 'recorded_by' => $user->id, 'amount' => 45, 'payment_method' => 'cash',
            'collected_at' => $at, 'status' => 'captured', 'custody_status' => 'held_by_collector',
        ]);
        CashMovement::create(['business_id' => $business->id, 'branch_id' => $main->id,
            'type' => 'sale_cash', 'amount' => 40, 'reference_type' => 'sale', 'reference_id' => $sale->id])
            ->forceFill(['created_at' => $at])->save();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-06-16 17:00:00', 'UTC'));
        CashRegisterSession::create(['business_id' => $business->id, 'branch_id' => $main->id, 'opened_by' => $user->id,
            'status' => 'open', 'opening_amount' => 0, 'opened_at' => now()]);
        $settlement = RouteCashSettlement::create(['business_id' => $business->id, 'branch_id' => $main->id,
            'collector_user_id' => $user->id, 'recorded_by' => $user->id, 'expected_amount' => 45, 'status' => 'draft']);
        $settlement->items()->create(['route_pre_sale_collection_id' => $collection->id, 'amount_snapshot' => 45, 'is_active' => true]);
        app(RouteCashSettlementService::class)->confirm($settlement, $user, $user->id, 45, null, 'rep-b-settlement');
        $this->travelBack();
        $this->actingAs($user)->get(route('reports.daily', ['date' => '2026-06-15']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 4)
                ->where('summary.0.value', 180)->where('summary.3.value', 40)
                ->where('summary.4.value', null)->where('summary.5.value', null)
                ->where('summary.6.value', 80)->where('summary.7.value', 45));
        $this->get(route('reports.daily', ['date' => '2026-06-15', 'payment_method' => 'card']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
                ->where('rows.data.0.total', 60)->where('summary.0.value', 60));
        $dayTwo = ['date_from' => '2026-06-16', 'date_to' => '2026-06-16'];
        $this->get(route('reports.daily', $dayTwo))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
                ->where('summary.0.value', 0)->where('summary.3.value', 45)->where('summary.7.value', 25));
        $csv = $this->get(route('reports.export', ['report' => 'daily', 'format' => 'csv', 'page' => 2] + $dayTwo))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('route_cash_settlement', $csv);
        $this->assertStringContainsString('Abono de cliente', $csv);
        $this->assertStringNotContainsString('Cheque', $csv);
        $this->get(route('reports.profit', $dayTwo))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0)->where('summary.0.value', 0));
    }

    public function test_profit_and_daily_preserve_replaced_sale_date_costs_and_cash_refund(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        $customer = $this->customer($business);
        $product = $this->product($business, $main);
        $sale = $this->sale($business, $main, $user, $product, total: 90, customer: $customer, createdAt: '2026-06-01 05:45:00');
        $payment = $sale->payments()->sole();
        $replacement = $this->sale($business, $main, $user, $product, total: 70, unitCost: 42, customer: $customer, createdAt: '2026-06-03 15:00:00');
        $replacement->payments()->delete();
        $replacement->update(['subtotal_before_discount' => 100, 'discount_amount' => 30]);
        $replacement->items()->update(['total_before_discount' => 100, 'total_after_discount' => 70, 'discount_amount' => 30]);
        $sale->update(['status' => 'cancelled']);
        $preSale = PreSale::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'seller_id' => $user->id, 'status' => 'draft', 'subtotal' => 90, 'discount_total' => 0, 'total' => 90,
        ]);
        $correction = RouteCommercialCorrection::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'pre_sale_id' => $preSale->id,
            'superseded_sale_id' => $sale->id, 'replacement_sale_id' => $replacement->id, 'created_by' => $user->id,
            'reason' => 'Ajuste', 'stock_changes' => [], 'financial_snapshot' => ['payment_ids' => [$payment->id]],
        ]);
        $session = CashRegisterSession::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'opened_by' => $user->id,
            'status' => 'open', 'opening_amount' => 45, 'opened_at' => '2026-06-03 15:00:00',
        ]);
        $refund = SaleRefund::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'sale_id' => $replacement->id, 'sale_payment_id' => $payment->id,
            'route_commercial_correction_id' => $correction->id, 'status' => 'confirmed', 'amount' => 20,
            'original_payment_method' => 'cash', 'refund_method' => 'cash', 'refund_source' => 'branch_cash',
            'reason' => 'Devolución parcial', 'evidence' => 'Recibo de devolución', 'cash_register_session_id' => $session->id,
            'refunded_at' => '2026-06-03 16:00:00', 'refunded_by' => $user->id, 'idempotency_key' => 'rep-b-refund',
        ]);
        $outflow = CashMovement::create(['business_id' => $business->id, 'branch_id' => $main->id,
            'type' => 'sale_refund_cash', 'amount' => -20, 'reference_type' => 'sale_refund', 'reference_id' => $refund->id,
            'cash_register_session_id' => $session->id]);
        $outflow->forceFill(['created_at' => '2026-06-03 16:00:00'])->save();
        $refund->update(['cash_movement_id' => $outflow->id]);
        $filters = ['date_from' => '2026-05-31', 'date_to' => '2026-06-03'];
        foreach (['active' => 8, 'cancelled' => 99] as $status => $amount) {
            CashExpense::create(['business_id' => $business->id, 'branch_id' => $main->id, 'description' => 'Gasolina',
                'status' => $status, 'amount' => $amount])->forceFill(['created_at' => '2026-06-02 18:00:00'])->save();
        }
        $this->actingAs($user)->get(route('reports.profit', ['group_by' => 'month'] + $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
                ->where('rows.data.0.date', '2026-05-01')->where('rows.data.0.count', 1)
                ->where('rows.data.0.total', 70)->where('rows.data.0.cost', 42)->where('rows.data.0.profit', 28)
                ->where('rows.data.0.margin', 40)->where('summary.8.value', 8)->where('summary.9.value', 20)
                ->where('profitOverview.distribution', [42, 8, 20, 0])->where('profitOverview.amountCoverage', 100));
        $this->get(route('reports.daily', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
                ->where('rows.data.1.date', '2026-05-31 23:45')->where('rows.data.1.payment_method', 'Efectivo: 90.00')
                ->where('summary.0.value', 70)->where('summary.2.value', 20));
        $export = ['report' => 'profit', 'group_by' => 'month'] + $filters;
        $csv = $this->get(route('reports.export', ['format' => 'csv'] + $export))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-05-01,1,70,42,28,40,0,GTQ', $csv);
        foreach (['excel', 'pdf'] as $format) {
            $this->get(route('reports.export', ['format' => $format] + $export))->assertOk()->assertDownload();
        }
        $this->getJson(route('reports.daily', ['date_from' => '2026-01-31', 'date_to' => '2026-04-30']))->assertOk();
        $this->getJson(route('reports.export', ['report' => 'daily', 'format' => 'csv', 'date_from' => '2026-01-31', 'date_to' => '2026-05-01']))
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
        app(BranchAccessService::class)->replaceAccess($user, false, [$main->id], $main->id);
        $this->actingAs($user->refresh())->get(route('reports.profit', ['branch_id' => $other->id] + $filters))->assertForbidden();
    }

    public function test_warehouse_money_uses_active_branch_stock_and_default_price(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, stock: 4, salePrice: 25);
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $other->id, 'product_id' => $product->id],
            ['stock' => 99],
        );

        $this->actingAs($user)
            ->get(route('reports.warehouse-money'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.stock', '4')
                ->where('rows.data.0.sale_price', 25)
                ->where('rows.data.0.total_sale', 100));
    }

    public function test_sales_by_seller_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash');
        $this->sale($business, $other, $user, $product, total: 500, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.sales-by-seller'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.total', '100.00'));
    }

    public function test_sales_detailed_report_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $productA = $this->product($business, $main, name: 'Branch A product', stock: 10, salePrice: 100);
        $productB = $this->product($business, $other, name: 'Branch B product', stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $productA, total: 100, method: 'cash');
        $this->sale($business, $other, $user, $productB, total: 100, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.sales-detailed'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.product', 'Branch A product')
                ->where('rows.total', 1));
    }

    public function test_sales_by_date_is_branch_scoped_and_rejects_large_range(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash');
        $this->sale($business, $other, $user, $product, total: 500, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.sales-by-date'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.sales_count', 1)
                ->where('rows.data.0.total', '100.00'));

        $this->actingAs($user)
            ->from(route('reports.sales-by-date'))
            ->get(route('reports.sales-by-date', [
                'date_from' => '2026-01-01',
                'date_to' => '2026-05-01',
            ]))
            ->assertRedirect(route('reports.sales-by-date'))
            ->assertSessionHasErrors([
                'date_from' => 'El rango máximo permitido es de 3 meses.',
            ]);
    }

    public function test_products_sold_detailed_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $productA = $this->product($business, $main, name: 'Detalle A', stock: 10, salePrice: 100);
        $productB = $this->product($business, $other, name: 'Detalle B', stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $productA, total: 100, method: 'cash');
        $this->sale($business, $other, $user, $productB, total: 100, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.products-sold-detailed'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.product', 'Detalle A')
                ->where('rows.total', 1));
    }

    public function test_products_sold_summary_is_branch_scoped_and_groups_products(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, name: 'Resumen A', stock: 10, salePrice: 100);
        $otherProduct = $this->product($business, $other, name: 'Resumen B', stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash');
        $this->sale($business, $main, $user, $product, total: 150, method: 'cash');
        $this->sale($business, $other, $user, $otherProduct, total: 900, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.products-sold-summary'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.product', 'Resumen A')
                ->where('rows.data.0.quantity', '2')
                ->where('rows.data.0.total', '250.00')
                ->where('rows.total', 1));
    }

    public function test_pareto_excludes_unidentified_sales_and_uses_stable_ranks_and_ceilings(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $url = route('reports.pareto');
        $this->actingAs($user)->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0)->where('summary.0.value', 0)
                ->where('summary.5.value', null));
        $first = Customer::create(['business_id' => $business->id, 'name' => 'Cliente A']);
        $second = Customer::create(['business_id' => $business->id, 'name' => 'Cliente B']);
        $firstSale = $this->sale($business, $main, $user, $product, total: 0, customer: $first);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('summary.5.value', null)->where('chart', null));
        $firstSale->update(['total' => 70]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('summary.3.value', 1)->where('summary.4.value', 70)->where('summary.5.value', 100)
            ->where('summary.6.value', 1));
        $this->sale($business, $main, $user, $product, total: 70, customer: $second);
        $this->sale($business, $main, $user, $product, total: 100, status: 'cancelled', customer: $second);
        $this->sale($business, $main, $user, $product, total: 25, customer: Customer::getOrCreateGenericFinalConsumer($business));
        $anonymous = $this->sale($business, $main, $user, $product, total: 5);
        $anonymous->update(['customer_name' => 'Sin ficha']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
            ->where('summary.1.value', 140)->where('summary.2.value', 25)->where('summary.7.value', 5)
            ->where('summary.3.value', 1)->where('summary.5.value', 50)->where('summary.6.value', 2)
            ->where('rows.data.0.customer', 'Cliente A')->where('rows.data.0.customer_url', null)
            ->where('rows.data.1.accumulated', 100));
        foreach ([20, 10, 5, 5] as $i => $amount) {
            $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente adicional '.$i]);
            $this->sale($business, $main, $user, $product, total: $amount, customer: $customer);
        }
        TenantModule::create(['business_id' => $business->id, 'module' => 'customers', 'is_enabled' => true, 'enabled_at' => now()]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.total', 6)
            ->where('summary.3.value', 2)->where('summary.4.value', 140)->where('summary.5.value', 77.78)
            ->where('summary.6.value', 3)->where('chart.points.6.value', 100)
            ->where('rows.data.0.customer_url', route('customers.edit', $first)));
        $firstSale->update(['total' => -5]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('summary.5.value', null)
            ->where('rows.data.0.accumulated', null)->where('chart', null));
    }

    public function test_customer_new_report_uses_first_valid_chronological_purchase_in_branch(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $new = Customer::create(['business_id' => $business->id, 'name' => 'Primera registrada']);
        $returning = Customer::create(['business_id' => $business->id, 'name' => 'Compra anterior']);
        $this->sale($business, $main, $user, $product, total: 99, status: 'cancelled', customer: $new, createdAt: '2025-01-01 15:00:00');
        $this->sale($business, $main, $user, $product, total: 40, customer: $new, createdAt: '2026-06-11 15:00:00');
        $earliest = $this->sale($business, $main, $user, $product, total: 20, customer: $new, createdAt: '2026-06-01 06:00:00');
        $this->sale($business, $main, $user, $product, total: 10, customer: $new, createdAt: '2026-06-01 06:00:00');
        $this->sale($business, $other, $user, $this->product($business, $other), total: 11, customer: $new, createdAt: '2024-01-01 15:00:00');
        $this->sale($business, $main, $user, $product, total: 15, customer: $returning, createdAt: '2025-01-01 15:00:00');
        $this->sale($business, $main, $user, $product, total: 30, customer: $returning, createdAt: '2026-06-05 15:00:00');
        $this->sale($business, $main, $user, $product, total: 400, createdAt: '2026-06-06 15:00:00');
        $this->sale($business, $main, $user, $product, total: 500, customer: Customer::getOrCreateGenericFinalConsumer($business),
            createdAt: '2026-06-06 15:00:00');
        $filters = ['date_from' => '2026-06-01', 'date_to' => '2026-06-30'];
        $this->actingAs($user)->get(route('reports.customers-new', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
                ->where('rows.data.0.customer', 'Primera registrada')->where('rows.data.0.first_purchase', '2026-06-01')
                ->where('rows.data.0.first_sale_id', $earliest->id)->where('rows.data.0.purchases', 3)
                ->where('rows.data.0.total', 70)->where('rows.data.0.coverage', 'Primera compra registrada')
                ->where('summary.1.value', null)->where('summary.2.value', 50)->where('summary.3.value', 70));
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-06-30 04:00:00', 'UTC'));
        $this->get(route('reports.customers-new'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.date_from', '2026-06-01')->where('filters.date_to', '2026-06-29'));
        $this->travelBack();
        $this->getJson(route('reports.export', ['report' => 'customers-new', 'format' => 'csv', 'date_from' => '2026-01-31', 'date_to' => '2026-05-01']))
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
    }

    public function test_global_sales_compares_equal_days_and_distinguishes_unobserved_months(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-03-11 04:00:00', 'UTC'));
        foreach ([
            ['2024-03-04 18:00:00', 40], ['2024-04-04 18:00:00', 12],
            ['2025-03-10 18:00:00', 60], ['2025-03-11 06:00:00', 300],
            ['2026-03-10 18:00:00', 90],
        ] as [$at, $amount]) {
            $this->sale($business, $main, $user, $product, total: $amount, createdAt: $at);
        }
        $usd = $this->sale($business, $main, $user, $product, total: 10, createdAt: '2025-03-04 18:00:00');
        $doc = ElectronicDocument::create(['business_id' => $business->id, 'sale_id' => $usd->id, 'provider' => 'digifact',
            'environment' => 'testing', 'document_type' => 'FACT', 'status' => 'certified', 'request_payload' => ['Header' => ['Currency' => 'USD']]]);
        $usd->update(['electronic_document_id' => $doc->id]);
        $this->actingAs($user)->get(route('reports.sales-global'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 14)
                ->where('rows.data.0.current', null)->where('rows.data.0.current_status', 'Sin cobertura acreditada')
                ->where('rows.data.2.current', '90.00')->where('rows.data.2.prior', '60.00')->where('rows.data.2.older', '40.00')
                ->where('rows.data.2.delta_current', '30.00')->where('rows.data.2.pct_current', '50.00')
                ->where('rows.data.3.current_status', 'Futuro')->where('rows.data.12.prior', '360.00')->where('rows.data.13.prior', '60.00')
                ->has('chart.points', 12)->where('chart.points.2.prior', 60));
        $this->get(route('reports.sales-global', ['currency' => 'USD']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.2.prior', '10.00')
                ->where('rows.data.2.current', '0.00')->where('rows.data.2.current_status', 'Sin ventas registradas para el filtro')
                ->where('rows.data.2.delta_prior', '10.00')->where('rows.data.2.pct_prior', null));
        $this->get(route('reports.sales-global', ['metric' => 'count']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.2.prior', '1')->where('rows.data.12.prior', '2'));
        $this->getJson(route('reports.sales-global', ['date_from' => '2022-01-01']))->assertUnprocessable();
        $this->getJson(route('reports.products-sold-summary', ['date_from' => '2024-01-01', 'date_to' => '2026-03-10']))
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
        $this->travelBack();
    }

    public function test_global_sales_uses_declared_quintals_without_mixing_unknown_or_other_measures(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-05-15 18:00:00', 'UTC'));
        foreach ([
            ['Producto A', 'QUINTALES', '1.2345', 50], ['Producto B', 'KGM', '30.1250', 60], ['Producto C', 'UNI', '6.0000', 20],
        ] as [$name, $unit, $quantity, $amount]) {
            $product = $this->product($business, $main, name: $name);
            $sale = $this->sale($business, $main, $user, $product, total: $amount, createdAt: '2026-04-15 18:00:00');
            $sale->items()->update(['quantity' => $quantity]);
            $doc = ElectronicDocument::create(['business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
                'environment' => 'testing', 'document_type' => 'FACT', 'status' => 'certified',
                'request_payload' => ['Header' => ['Currency' => 'GTQ'], 'Items' => [
                    ['Description' => $name, 'Qty' => $quantity, 'Totals' => ['TotalItem' => $amount], 'UnitOfMeasure' => $unit],
                ]]]);
            $sale->update(['electronic_document_id' => $doc->id]);
        }
        $filters = ['metric' => 'quantity', 'measure' => 'QUINTAL'];
        $this->actingAs($user)->get(route('reports.sales-global', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.3.current', '1.2345')
                ->where('rows.data.3.current_status', 'Medida sin cobertura completa')
                ->where('summary.1.value', 1)->where('chart.points.3.current', 1.2345)
                ->where('reportFields.measure.options.QUINTAL', 'Quintales declarados'));
        $csv = $this->get(route('reports.export', ['report' => 'sales-global', 'format' => 'csv'] + $filters))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('1.2345', $csv);
        $this->assertStringNotContainsString('30.125', $csv);
        foreach (['excel', 'pdf'] as $format) {
            $this->get(route('reports.export', ['report' => 'sales-global', 'format' => $format] + $filters))->assertOk()->assertDownload();
        }
        app(BranchAccessService::class)->replaceAccess($user, false, [$main->id], $main->id);
        $this->actingAs($user->refresh())->get(route('reports.sales-global', ['branch_id' => $other->id]))->assertForbidden();
        $this->travelBack();
    }

    public function test_global_sales_preserves_corrected_date_and_protects_totals_and_exports(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        [$foreignBusiness, $foreignUser, $foreignBranch] = $this->tenant('owner');
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente de ruta']);
        $product = $this->product($business, $main);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-03-10 18:00:00', 'UTC'));
        $original = $this->sale($business, $main, $user, $product, total: 140, status: 'cancelled',
            customer: $customer, createdAt: '2025-01-01 05:30:00');
        $replacement = $this->sale($business, $main, $user, $product, total: 100,
            customer: $customer, createdAt: '2026-02-01 16:00:00');
        $preSale = PreSale::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'seller_id' => $user->id, 'status' => 'draft', 'subtotal' => 140, 'discount_total' => 0, 'total' => 140,
        ]);
        $correction = RouteCommercialCorrection::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'pre_sale_id' => $preSale->id,
            'superseded_sale_id' => $original->id, 'replacement_sale_id' => $replacement->id, 'created_by' => $user->id,
            'reason' => 'Ajuste', 'stock_changes' => [],
        ]);
        SaleRefund::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'sale_id' => $replacement->id,
            'sale_payment_id' => $original->payments()->sole()->id, 'route_commercial_correction_id' => $correction->id,
            'status' => 'confirmed', 'amount' => 40, 'original_payment_method' => 'cash', 'refund_method' => 'cash',
            'refund_source' => 'custody', 'reason' => 'Excedente', 'evidence' => 'Recibo de devolución',
            'refunded_at' => '2026-02-02 20:00:00', 'refunded_by' => $user->id, 'idempotency_key' => 'rep-e-refund',
        ]);
        $account = CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id]);
        CustomerCreditPayment::create(['business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'customer_credit_account_id' => $account->id, 'payment_method' => 'transfer', 'amount' => 50, 'status' => 'completed']);
        $this->sale($business, $main, $user, $product, total: 900, status: 'cancelled', createdAt: '2026-02-04 18:00:00');
        $this->sale($foreignBusiness, $foreignBranch, $foreignUser, $this->product($foreignBusiness, $foreignBranch),
            total: 600, createdAt: '2025-01-01 05:30:00');
        $this->actingAs($user)->get(route('reports.sales-global'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.11.older', '100.00')
                ->where('rows.data.1.current', null)->where('rows.data.12.older', '100.00')->where('summary.3.value', '0')
                ->where('rows.data.13.older', null)->where('chart.points.11.older', 100));
        $viewer = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $main->id, 'role' => 'cashier']);
        Permissions::assignDirectPermissions($viewer, [Permissions::REPORTS_SALES_VIEW, Permissions::REPORTS_EXPORT]);
        $this->actingAs($viewer->refresh())->get(route('reports.sales-global'))->assertForbidden();
        $this->get(route('reports.export', ['report' => 'sales-global', 'format' => 'csv']))->assertForbidden();
        $this->travelBack();
    }

    public function test_customer_departures_uses_strict_local_cutoff_and_unbounded_purchase_history(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $product = $this->product($business, $main);
        foreach ([
            ['Cinco compras', 5, '2026-05-01 05:45:00'],
            ['Sesenta días', 6, '2026-05-01 06:00:00'],
            ['Sesenta y un días', 6, '2026-05-01 05:45:00'],
        ] as [$name, $purchases, $at]) {
            $customer = Customer::create(['business_id' => $business->id, 'name' => $name]);
            for ($i = 1; $i < $purchases; $i++) {
                $this->sale($business, $main, $user, $product, total: 10, customer: $customer, createdAt: '2024-01-01 15:00:00');
            }
            $this->sale($business, $main, $user, $product, total: 10, customer: $customer, createdAt: $at);
            $this->sale($business, $main, $user, $product, total: 500, customer: $customer, createdAt: '2026-07-01 06:00:00');
        }
        $this->actingAs($user)->get(route('reports.customers-departures', ['date' => '2026-06-30']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
                ->where('rows.data.0.customer', 'Sesenta y un días')->where('rows.data.0.last_purchase', '2026-04-30')
                ->where('rows.data.0.purchases', 6)->where('rows.data.0.days', 61)->where('rows.data.0.total', '60.00 GTQ'));
        $this->get(route('reports.customers-departures', ['date' => '2026-06-30', 'min_purchases' => 4, 'min_days' => 59]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 3));
        $this->getJson(route('reports.customers-departures', ['date' => '2026-06-31', 'min_purchases' => -1]))
            ->assertUnprocessable()->assertJsonValidationErrors('min_purchases');
    }

    public function test_customer_consistency_index_is_stable_and_uses_five_decimals_in_exports(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        $product = $this->product($business, $main);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente histórico']);
        $sameDay = Customer::create(['business_id' => $business->id, 'name' => 'Compra del corte']);
        $this->sale($business, $main, $user, $product, total: 1, customer: $customer, createdAt: '2024-01-01 15:00:00');
        foreach ([['2026-05-01 05:45:00', 82.50, $customer], ['2026-05-02 15:00:00', 120, $customer],
            ['2026-05-03 15:00:00', 25, $sameDay], ['2026-05-04 15:00:00', 500, $customer]] as [$at, $total, $buyer]) {
            $this->sale($business, $main, $user, $product, total: $total, customer: $buyer, createdAt: $at);
        }
        $filters = ['date_from' => '2026-04-30', 'date_to' => '2026-05-03'];
        $this->actingAs($user);
        foreach (['2026-06-20', '2027-01-20'] as $today) {
            $this->travelTo(\Illuminate\Support\Carbon::parse($today, 'UTC'));
            $this->get(route('reports.customer-consistency', $filters))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
                    ->where('rows.data.0.last_purchase', '2026-05-02')->where('rows.data.0.days', 3)
                    ->where('rows.data.0.index', '45.00000')->where('rows.data.0.average', 101.25)
                    ->where('rows.data.1.days', 0)->where('rows.data.1.index', null));
        }
        $this->travelBack();
        $csv = $this->get(route('reports.export', ['report' => 'customer-consistency', 'format' => 'csv', 'page' => 2] + $filters))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('45.00000', $csv);
        $this->assertStringContainsString('No determinado', $csv);
    }

    public function test_customer_activity_respects_corrections_currency_and_expedient_permissions(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        [$foreignBusiness, $foreignUser, $foreign] = $this->tenant('owner');
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente corregido']);
        $product = $this->product($business, $main);
        $original = $this->sale($business, $main, $user, $product, total: 99, status: 'cancelled',
            customer: $customer, createdAt: '2026-03-02 16:00:00');
        $replacement = $this->sale($business, $main, $user, $product, total: 60,
            customer: $customer, createdAt: '2026-06-02 16:00:00');
        $preSale = PreSale::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'seller_id' => $user->id, 'status' => 'draft', 'subtotal' => 99, 'discount_total' => 0, 'total' => 99,
        ]);
        RouteCommercialCorrection::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'pre_sale_id' => $preSale->id,
            'superseded_sale_id' => $original->id, 'replacement_sale_id' => $replacement->id, 'created_by' => $user->id,
            'reason' => 'Ajuste', 'stock_changes' => [],
        ]);
        $sale = $this->sale($business, $main, $user, $product, total: 18,
            customer: $customer, createdAt: '2026-06-05 16:00:00');
        $certificate = ElectronicDocument::create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
            'environment' => 'testing', 'document_type' => 'FACT', 'status' => 'certified',
            'request_payload' => ['Header' => ['Currency' => 'USD']],
        ]);
        $sale->update(['electronic_document_id' => $certificate->id]);
        $account = CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id]);
        CustomerCreditPayment::create(['business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'customer_credit_account_id' => $account->id, 'payment_method' => 'transfer', 'amount' => 100, 'status' => 'completed'])
            ->forceFill(['created_at' => '2026-06-04 16:00:00'])->save();
        $foreignCustomer = Customer::create(['business_id' => $foreignBusiness->id, 'name' => 'Comprador ajeno']);
        $this->sale($foreignBusiness, $foreign, $foreignUser, $this->product($foreignBusiness, $foreign), total: 900,
            customer: $foreignCustomer, createdAt: '2026-06-04 16:00:00');
        TenantModule::create(['business_id' => $business->id, 'module' => 'customers', 'is_enabled' => true, 'enabled_at' => now()]);
        $viewer = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $main->id, 'role' => 'cashier']);
        app(BranchAccessService::class)->replaceAccess($viewer, false, [$main->id], $main->id);
        $filters = ['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'currency' => 'USD'];
        $this->actingAs($viewer)->get(route('reports.customers-new', $filters))->assertForbidden();
        Permissions::assignDirectPermissions($viewer, [Permissions::REPORTS_SALES_BY_CUSTOMER_VIEW]);
        $this->actingAs($viewer->refresh())->get(route('reports.customer-consistency', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.customer_url', null)
                ->where('rows.data.0.purchases', 1)->where('rows.data.0.total', 18)->where('rows.data.0.observed_age', 120));
        $this->get(route('reports.customers-new', ['branch_id' => $other->id] + $filters))->assertForbidden();
        $this->get(route('reports.export', ['report' => 'customers-new', 'format' => 'csv'] + $filters))->assertForbidden();
        $this->actingAs($user)->get(route('reports.customers-new', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0)->where('summary.4.value', 1));
        $cutoff = ['date' => '2026-06-30', 'min_purchases' => 0, 'min_days' => 0];
        $this->get(route('reports.customers-departures', $cutoff))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.customer_url', route('customers.edit', $customer))
                ->where('rows.data.0.purchases', 2)->where('rows.data.0.total', '60.00 GTQ · 18.00 USD'));
        foreach (['excel', 'pdf', 'csv'] as $format) {
            $this->get(route('reports.export', ['report' => 'customers-departures', 'format' => $format] + $cutoff))
                ->assertOk()->assertDownload();
        }
    }

    public function test_product_analysis_ranks_only_verified_homogeneous_quantities(): void
    {
        [$business, $user, $main] = $this->tenant('owner');
        foreach ([
            ['Producto A', 'KGM', '2.1250', 60], ['Producto B', 'LTR', '15.4321', 30],
            ['Producto C', 'UNI', '4.5000', 40], ['Producto D', 'KGM', '1.0001', 110],
        ] as [$name, $unit, $quantity, $amount]) {
            $product = $this->product($business, $main, name: $name);
            $sale = $this->sale($business, $main, $user, $product, total: $amount);
            $sale->items()->update(['quantity' => $quantity, 'total_after_discount' => $amount, 'discount_amount' => 5]);
            $doc = ElectronicDocument::create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
                'environment' => 'testing', 'document_type' => 'FACT', 'status' => 'certified',
                'request_payload' => ['Header' => ['Currency' => 'GTQ'], 'Items' => [
                    ['Description' => $name, 'Qty' => $quantity, 'Totals' => ['TotalItem' => $amount], 'UnitOfMeasure' => $unit],
                ]],
            ]);
            $sale->update(['electronic_document_id' => $doc->id]);
        }
        $this->actingAs($user)->get(route('reports.products-sold-summary'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 4)
                ->where('rows.data.0.product', 'Producto D')->where('summary.0.value', 4)->where('summary.1.value', '240.00')
                ->where('chart.points.0.name', 'Producto D'));
        $filters = ['rank_by' => 'quantity', 'measure' => 'KGM'];
        $this->get(route('reports.products-sold-summary', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 2)
                ->where('rows.data.0.product', 'Producto A')->where('rows.data.0.quantity', '2.125')
                ->where('summary.1.value', '170.00')->where('chart.points.0.name', 'Producto A'));
        $csv = $this->get(route('reports.export', ['report' => 'products-sold-summary', 'format' => 'csv'] + $filters))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('2.125', $csv);
        $this->assertStringNotContainsString('Producto B', $csv);
        $this->getJson(route('reports.products-sold-summary', ['rank_by' => 'quantity']))
            ->assertUnprocessable()->assertJsonValidationErrors('measure');
    }

    public function test_commercial_analyses_preserve_corrected_sales_and_isolate_currency_and_scope(): void
    {
        [$business, $user, $main, $other] = $this->tenant('owner');
        [$otherBusiness, $otherUser, $foreign] = $this->tenant('owner');
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Cliente identificado']);
        $product = $this->product($business, $main, name: 'Producto corregido');
        $original = $this->sale($business, $main, $user, $product, total: 90, customer: $customer, createdAt: '2026-06-01 05:45:00');
        $original->update(['status' => 'cancelled']);
        $replacement = $this->sale($business, $main, $user, $product, total: 70, customer: $customer, createdAt: '2026-06-02 18:00:00');
        $replacement->items()->update(['quantity' => '0.7501', 'total_after_discount' => 70, 'discount_amount' => 20]);
        $preSale = PreSale::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'seller_id' => $user->id, 'status' => 'draft', 'subtotal' => 90, 'discount_total' => 0, 'total' => 90,
        ]);
        $correction = RouteCommercialCorrection::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'pre_sale_id' => $preSale->id,
            'superseded_sale_id' => $original->id, 'replacement_sale_id' => $replacement->id, 'created_by' => $user->id,
            'reason' => 'Ajuste', 'stock_changes' => [],
        ]);
        SaleRefund::create([
            'business_id' => $business->id, 'branch_id' => $main->id, 'sale_id' => $replacement->id,
            'sale_payment_id' => $original->payments()->sole()->id, 'route_commercial_correction_id' => $correction->id,
            'status' => 'confirmed', 'amount' => 20, 'original_payment_method' => 'cash', 'refund_method' => 'cash',
            'refund_source' => 'custody', 'reason' => 'Excedente', 'evidence' => 'Comprobante devolución',
            'refunded_at' => '2026-06-02 20:00:00', 'refunded_by' => $user->id, 'idempotency_key' => 'rep-c-refund',
        ]);
        $at = '2026-06-01 03:00:00';
        $dollarSale = $this->sale($business, $main, $user, $product, total: 12, customer: $customer, createdAt: $at);
        $doc = ElectronicDocument::create([
            'business_id' => $business->id, 'sale_id' => $dollarSale->id, 'provider' => 'digifact',
            'environment' => 'testing', 'document_type' => 'FACT', 'status' => 'certified',
            'request_payload' => ['Header' => ['Currency' => 'USD']],
        ]);
        $dollarSale->update(['electronic_document_id' => $doc->id]);
        $account = CustomerCreditAccount::create(['business_id' => $business->id, 'customer_id' => $customer->id]);
        CustomerCreditPayment::create(['business_id' => $business->id, 'branch_id' => $main->id, 'customer_id' => $customer->id,
            'customer_credit_account_id' => $account->id, 'payment_method' => 'transfer', 'amount' => 99, 'status' => 'completed'])
            ->forceFill(['created_at' => $at])->save();
        $this->sale($business, $other, $user, $this->product($business, $other), total: 500, customer: $customer, createdAt: $at);
        $this->sale($otherBusiness, $foreign, $otherUser, $this->product($otherBusiness, $foreign), total: 900, createdAt: $at);
        $filters = ['date_from' => '2026-05-31', 'date_to' => '2026-05-31'];
        $this->actingAs($user)->get(route('reports.pareto', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('summary.1.value', 70));
        $this->get(route('reports.pareto', ['currency' => 'USD'] + $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('summary.1.value', 12));
        $this->get(route('reports.products-sold-summary', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.quantity', '0.7501')
                ->where('summary.1.value', '70.00')->where('summary.3.value', '0'));
        $this->get(route('reports.products-sold-summary', array_replace($filters, ['date_to' => '2026-06-02'])))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('summary.1.value', '70.00')
                ->where('summary.3.value', '0'));
        foreach (['excel', 'pdf', 'csv'] as $format) {
            foreach (['pareto', 'products-sold-summary'] as $report) {
                $this->get(route('reports.export', ['report' => $report, 'format' => $format, 'page' => 2] + $filters))
                    ->assertOk()->assertDownload();
            }
        }
        $this->getJson(route('reports.pareto', ['date_from' => '2026-01-31', 'date_to' => '2026-05-01']))
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
        app(BranchAccessService::class)->replaceAccess($user, false, [$main->id], $main->id);
        $this->actingAs($user->refresh())->get(route('reports.pareto', ['branch_id' => $other->id] + $filters))->assertForbidden();
        $this->get(route('reports.products-sold-summary', ['branch_id' => $foreign->id] + $filters))->assertForbidden();
    }

    public function test_sales_by_customer_searches_by_name_and_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente Reporte',
            'doc_type' => 'NIT',
            'doc_number' => '1234567',
        ]);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash', customer: $customer);
        $this->sale($business, $other, $user, $product, total: 500, method: 'cash', customer: $customer);

        $this->actingAs($user)
            ->get(route('reports.sales-by-customer', ['customer_search' => 'Reporte']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.customer', 'Cliente Reporte')
                ->where('rows.data.0.total', 100)
                ->where('rows.total', 1));
    }

    public function test_sales_by_customer_searches_by_nit(): void
    {
        [$business, $user, $main] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente NIT',
            'doc_type' => 'NIT',
            'doc_number' => '7654321',
        ]);
        $this->sale($business, $main, $user, $product, total: 120, method: 'cash', customer: $customer);

        $this->actingAs($user)
            ->get(route('reports.sales-by-customer', ['customer_search' => '7654']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.data.0.customer', 'Cliente NIT')
                ->where('rows.data.0.total', 120));
    }

    public function test_sales_report_defaults_to_today(): void
    {
        [$business, $user, $main] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash', createdAt: now()->subDay()->toDateTimeString());
        $this->sale($business, $main, $user, $product, total: 200, method: 'card');

        $this->actingAs($user)
            ->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 1)
                ->where('rows.data.0.total', 200));
    }

    public function test_sales_report_exposes_rows_without_protected_summary_until_summary_permission_is_granted(): void
    {
        [$business, $user, $branch] = $this->tenant();
        $user->roles()->detach();
        Permissions::assignDirectPermissions($user, [Permissions::REPORTS_SALES_VIEW]);
        $product = $this->product($business, $branch, stock: 2, salePrice: 150);
        $this->sale($business, $branch, $user, $product, total: 150, method: 'card');

        $this->actingAs($user)
            ->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 1)
                ->where('rows.data.0.total', 150)
                ->where('summary', []));

        Permissions::assignDirectPermissions($user, [
            Permissions::REPORTS_SALES_VIEW,
            Permissions::REPORTS_EXPORT,
        ]);
        $exportRequest = \Illuminate\Http\Request::create(route('reports.sales.export.excel'), 'GET');
        $exportRequest->setUserResolver(fn () => $user);
        $method = new \ReflectionMethod(\App\Http\Controllers\ReportController::class, 'reportExportPayload');
        $payload = $method->invoke(app(\App\Http\Controllers\ReportController::class), $exportRequest, 'sales');

        $this->assertCount(1, $payload['rows']);
        $this->assertSame([], $payload['summary']);

        Permissions::assignDirectPermissions($user, [
            Permissions::REPORTS_SALES_VIEW,
            Permissions::REPORTS_SALES_SUMMARY_VIEW,
        ]);

        $this->actingAs($user)
            ->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('summary', 10)
                ->where('summary.0.value', 1)
                ->where('summary.1.value', 150)
                ->where('summary.5.label', 'Total depósito')
                ->where('summary.5.value', 0));
    }

    public function test_sales_report_is_branch_scoped_and_rejects_large_range(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash');
        $this->sale($business, $other, $user, $product, total: 500, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 1)
                ->where('rows.data.0.total', 100));

        $this->actingAs($user)
            ->from(route('reports.sales'))
            ->get(route('reports.sales', [
                'date_from' => '2026-01-01',
                'date_to' => '2026-05-01',
            ]))
            ->assertRedirect(route('reports.sales'))
            ->assertSessionHasErrors([
                'date_from' => 'El rango máximo permitido es de 3 meses.',
            ]);
    }

    public function test_low_stock_report_shows_products_at_or_below_minimum_and_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $low = $this->product($business, $main, name: 'Producto bajo', stock: 2, salePrice: 100);
        $low->update(['min_stock' => 3]);
        $otherOnly = $this->product($business, $other, name: 'Producto otra sucursal', stock: 1, salePrice: 100);
        $otherOnly->update(['min_stock' => 3]);
        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $main->id, 'product_id' => $otherOnly->id],
            ['stock' => 10],
        );

        $this->actingAs($user)
            ->get(route('reports.low-stock'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 1)
                ->where('rows.data.0.product', 'Producto bajo')
                ->where('rows.data.0.available', '2')
                ->where('rows.data.0.minimum', '3'));
    }

    public function test_top_products_report_groups_products_and_is_branch_scoped(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        $product = $this->product($business, $main, name: 'Top A', stock: 10, salePrice: 100);
        $otherProduct = $this->product($business, $other, name: 'Top B', stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, method: 'cash');
        $this->sale($business, $main, $user, $product, total: 150, method: 'card');
        $this->sale($business, $other, $user, $otherProduct, total: 900, method: 'cash');

        $this->actingAs($user)
            ->get(route('reports.top-products'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 1)
                ->where('rows.data.0.product', 'Top A')
                ->where('rows.data.0.quantity', '2')
                ->where('rows.data.0.total', 250)
                ->where('rows.data.0.cost', 100)
                ->where('rows.data.0.profit', 150)
                ->where('rows.data.0.margin', 60));
    }

    public function test_products_without_sales_reports_positive_branch_stock_by_oldest_entry_and_excludes_effective_sales(): void
    {
        [$business, $user, $main, $other] = $this->tenant();
        [$foreignBusiness, , $foreignMain] = $this->tenant();
        $oldest = $this->product($business, $main, name: 'Sin ventas antiguo', stock: 4, salePrice: 100);
        $recent = $this->product($business, $main, name: 'Sin ventas reciente', stock: 3, salePrice: 100);
        $withoutEntry = $this->product($business, $main, name: 'Sin entrada registrada', stock: 2, salePrice: 100);
        $sold = $this->product($business, $main, name: 'Con venta efectiva', stock: 5, salePrice: 100);
        $cancelled = $this->product($business, $main, name: 'Venta anulada', stock: 6, salePrice: 100);
        $otherBranch = $this->product($business, $other, name: 'Solo otra sucursal', stock: 7, salePrice: 100);
        $foreign = $this->product($foreignBusiness, $foreignMain, name: 'Otro tenant', stock: 8, salePrice: 100);

        $this->stockEntry($business, $main, $oldest, '2026-01-10 12:00:00');
        $this->stockEntry($business, $main, $recent, '2026-01-20 12:00:00', 'transfer_in');
        $this->stockEntry($business, $main, $sold, '2026-01-05 12:00:00');
        $this->stockEntry($business, $main, $cancelled, '2026-01-06 12:00:00');
        $this->stockEntry($business, $other, $otherBranch, '2025-12-01 12:00:00');
        $this->stockEntry($foreignBusiness, $foreignMain, $foreign, '2025-11-01 12:00:00');
        $this->sale($business, $main, $user, $sold, total: 100, createdAt: '2026-02-01 12:00:00');
        $this->sale($business, $main, $user, $cancelled, total: 100, createdAt: '2026-02-02 12:00:00', status: 'cancelled');

        $this->actingAs($user)
            ->get(route('reports.products-without-sales', [
                'date_from' => '2026-02-01',
                'date_to' => '2026-02-28',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 4)
                ->where('rows.data.0.product', 'Venta anulada')
                ->where('rows.data.1.product', 'Sin ventas antiguo')
                ->where('rows.data.2.product', 'Sin ventas reciente')
                ->where('rows.data.3.product', 'Sin entrada registrada')
                ->where('rows.data.3.first_entry_at', 'Sin registro')
                ->where('rows.data.3.days_since_first_entry', 'Sin registro')
                ->where('notice', 'Ordenado por la primera entrada de inventario registrada, de la más antigua a la más reciente. Esta fecha no representa necesariamente la antigüedad exacta de las existencias actuales.')
            );
    }

    public function test_top_products_uses_historical_costs_excludes_cancelled_sales_and_marks_incomplete_costs(): void
    {
        [$business, $user, $main] = $this->tenant();
        $profitable = $this->product($business, $main, name: 'Histórico completo', stock: 10, salePrice: 100);
        $incomplete = $this->product($business, $main, name: 'Histórico incompleto', stock: 10, salePrice: 100);
        $highestRevenue = $this->product($business, $main, name: 'Mayor importe', stock: 10, salePrice: 100);

        $this->sale($business, $main, $user, $profitable, total: 100, unitCost: 30, profit: 70);
        $this->sale($business, $main, $user, $profitable, total: 200, unitCost: 120, profit: 80);
        $this->sale($business, $main, $user, $profitable, total: 999, unitCost: 1, profit: 998, status: 'cancelled');
        $incompleteSale = $this->sale($business, $main, $user, $incomplete, total: 50, unitCost: 10, profit: 40);
        $this->sale($business, $main, $user, $highestRevenue, total: 500, unitCost: 480, profit: 20);
        SaleItem::query()->where('sale_id', $incompleteSale->id)->update([
            'total_cost' => null,
            'profit_amount' => null,
        ]);

        $this->actingAs($user)
            ->get(route('reports.top-products', ['sort_by' => 'profit']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('filters.sort_by', 'profit')
                ->where('rows.total', 3)
                ->where('rows.data.0.product', 'Histórico completo')
                ->where('rows.data.0.quantity', '2')
                ->where('rows.data.0.total', 300)
                ->where('rows.data.0.cost', 150)
                ->where('rows.data.0.profit', 150)
                ->where('rows.data.0.margin', 50)
                ->where('rows.data.2.product', 'Histórico incompleto')
                ->where('rows.data.2.cost', null)
                ->where('rows.data.2.profit', null)
                ->where('rows.data.2.margin', null)
                ->where('rows.data.2.financial_status', 'Información de costo histórico incompleta')
                ->where('summary.1.value', 850)
                ->where('summary.2.value', 'Información de costo histórico incompleta')
                ->where('summary.3.value', 'Información de costo histórico incompleta')
                ->where('summary.4.value', 'Información de costo histórico incompleta')
                ->where('summary.5.value', 1));

        $this->actingAs($user)
            ->get(route('reports.top-products', ['sort_by' => 'total']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.sort_by', 'total')
                ->where('rows.data.0.product', 'Mayor importe'));
    }

    public function test_top_products_hides_financial_data_and_profit_sort_without_profit_permission(): void
    {
        [$business, $user, $main] = $this->tenant('cashier');
        Permissions::assignDirectPermissions($user, [Permissions::REPORTS_TOP_PRODUCTS_VIEW]);
        $product = $this->product($business, $main, name: 'Producto restringido', stock: 10, salePrice: 100);
        $this->sale($business, $main, $user, $product, total: 100, unitCost: 40, profit: 60);

        $this->actingAs($user)
            ->get(route('reports.top-products', ['sort_by' => 'profit']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('filters.sort_by', 'quantity')
                ->missing('rows.data.0.cost')
                ->missing('rows.data.0.profit')
                ->missing('rows.data.0.margin')
                ->missing('rows.data.0.financial_status')
                ->where('sortOptions', [
                    ['value' => 'quantity', 'label' => 'Cantidad vendida'],
                    ['value' => 'total', 'label' => 'Importe vendido'],
                ]));
    }

    public function test_operational_report_exports_are_available_with_export_permission(): void
    {
        [$business, $user] = $this->tenant();

        $this->actingAs($user)
            ->get(route('reports.sales.export.excel'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('reports.sales.export.pdf'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('reports.low-stock.export.excel'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('reports.top-products.export.excel'))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('reports.export', ['report' => 'products-without-sales', 'format' => 'excel']))
            ->assertOk();
    }

    public function test_report_export_requires_export_and_view_permissions(): void
    {
        [$business, $cashier] = $this->tenant(role: 'cashier');

        $this->actingAs($cashier)
            ->get(route('reports.export', ['report' => 'sales', 'format' => 'excel']))
            ->assertForbidden();
    }

    public function test_report_export_respects_three_month_limit(): void
    {
        [$business, $user] = $this->tenant();

        $this->actingAs($user)
            ->from(route('reports.sales'))
            ->get(route('reports.export', [
                'report' => 'sales',
                'format' => 'excel',
                'date_from' => '2026-01-01',
                'date_to' => '2026-05-01',
            ]))
            ->assertRedirect(route('reports.sales'))
            ->assertSessionHasErrors([
                'date_from' => 'El rango máximo permitido es de 3 meses.',
            ]);
    }

    public function test_purchase_cost_history_report_combines_sources_filters_without_a_three_month_limit_and_exports(): void
    {
        [$business, $user, $main] = $this->tenant();
        $product = $this->product($business, $main, name: 'Martillo histórico');
        $supplier = Supplier::query()->create(['business_id' => $business->id, 'name' => 'Proveedor histórico']);
        HistoricalProductPurchaseCost::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'acquired_at' => '2020-01-01 08:00:00',
            'quantity' => 2,
            'unit_cost' => 10,
            'source_system' => 'ferrymas',
            'source_record_id' => 'report-history-1',
            'imported_at' => now(),
        ]);
        $purchase = Purchase::query()->create([
            'business_id' => $business->id,
            'branch_id' => $main->id,
            'supplier_id' => $supplier->id,
            'purchase_number' => 'P-REPORT',
            'status' => 'completed',
            'total' => 12,
        ]);
        $purchase->forceFill(['created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00'])->save();
        PurchaseItem::query()->create([
            'business_id' => $business->id,
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_cost' => 12,
            'previous_cost' => 10,
            'new_average_cost' => 12,
            'total' => 12,
        ]);

        $this->actingAs($user)
            ->get(route('reports.purchase-cost-history', [
                'date_from' => '2020-01-01',
                'date_to' => '2026-01-01',
                'product_id' => $product->id,
                'supplier_id' => $supplier->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Generic')
                ->where('rows.total', 2)
                ->where('rows.data.0.source', 'Blunk')
                ->where('rows.data.1.source', 'Ferrymas')
                ->where('maxRangeLabel', 'Historial completo; rango de fechas opcional.'));

        $this->actingAs($user)
            ->get(route('reports.export', [
                'report' => 'purchase-cost-history',
                'format' => 'excel',
                'product_id' => $product->id,
                'supplier_id' => $supplier->id,
            ]))
            ->assertOk();
    }

    public function test_report_permission_is_required(): void
    {
        [$business, $user] = $this->tenant(role: 'cashier');

        $this->actingAs($user)
            ->get(route('reports.profit'))
            ->assertForbidden();
    }

    public function test_user_with_report_permission_can_access_report(): void
    {
        [$business, $user] = $this->tenant();

        $this->actingAs($user)
            ->get(route('reports.profit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Reports/Generic'));
    }

    public function test_purchase_cost_history_permission_is_required(): void
    {
        [, $user] = $this->tenant(role: 'cashier');

        $this->actingAs($user)
            ->get(route('reports.purchase-cost-history'))
            ->assertForbidden();
    }

    private function enableConfirmationReport(Business $business): void
    {
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'pos', 'is_enabled' => true]);
        TenantSetting::query()->where('business_id', $business->id)->firstOrFail()->update([
            'payment_confirmations_enabled' => true,
            'payment_confirmation_methods' => ['sale' => ['check', 'transfer']],
        ]);
    }

    private function tenant(string $role = 'reports'): array
    {
        $business = Business::query()->create([
            'name' => 'Tenant reportes',
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);

        TenantSetting::query()->create([
            'business_id' => $business->id,
            'use_product_images' => false,
            'use_branches' => true,
            'products_shared_across_branches' => true,
            'pricing_scope' => 'global',
            'allow_receipts' => true,
            'allow_invoices' => false,
        ]);

        TenantModule::query()->create([
            'business_id' => $business->id,
            'module' => 'reports',
            'is_enabled' => true,
            'enabled_at' => now(),
        ]);

        $main = BranchInventory::defaultBranch($business->id);
        $other = Branch::query()->create([
            'business_id' => $business->id,
            'name' => 'Sucursal B',
            'code' => 'B',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => $role,
            'is_active' => true,
            'is_super_admin' => false,
            'current_branch_id' => $main->id,
        ]);
        Permissions::assignRole($user, $role);

        return [$business, $user, $main, $other];
    }

    private function product(Business $business, Branch $branch, string $name = 'Producto reporte', int $stock = 10, float $salePrice = 100): Product
    {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'code' => 'SKU-'.uniqid(),
            'cost_price' => $salePrice / 2,
            'sale_price' => $salePrice,
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
        ]);

        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['stock' => $stock],
        );

        $priceType = PriceType::query()->updateOrCreate(
            ['business_id' => $business->id, 'name' => 'General'],
            ['is_default' => true, 'is_active' => true],
        );

        ProductPrice::query()->updateOrCreate(
            ['business_id' => $business->id, 'product_id' => $product->id, 'price_type_id' => $priceType->id],
            ['price' => $salePrice, 'is_active' => true],
        );

        return $product;
    }

    private function customer(Business $business, string $name = 'Cliente reporte'): Customer
    {
        return Customer::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'doc_type' => 'NIT',
            'doc_number' => (string) random_int(1000000, 9999999),
            'country' => 'GT',
        ]);
    }

    private function creditReservation(Business $business, Branch $branch, Product $product, int $quantity): CreditReceiptLine
    {
        $customer = $this->customer($business, 'Cliente crédito '.uniqid());

        $receipt = CreditReceipt::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_doc_type' => $customer->doc_type,
            'customer_doc_number' => $customer->doc_number,
            'receipt_number' => random_int(1000, 9999),
            'status' => 'pending',
            'subtotal' => $quantity * 100,
            'discount_amount' => 0,
            'total' => $quantity * 100,
            'pending_total' => $quantity * 100,
        ]);

        return CreditReceiptLine::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'credit_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->code,
            'quantity' => $quantity,
            'qty_reserved' => $quantity,
            'qty_invoiced' => 0,
            'qty_cancelled' => 0,
            'qty_pending' => $quantity,
            'unit_price' => 100,
            'discount_amount' => 0,
            'line_total' => $quantity * 100,
            'pending_total' => $quantity * 100,
            'status' => 'pending',
        ]);
    }

    private function sale(
        Business $business,
        Branch $branch,
        User $user,
        Product $product,
        float $total,
        string $method = 'cash',
        float $unitCost = 50,
        ?float $profit = null,
        ?Customer $customer = null,
        ?string $createdAt = null,
        string $documentType = 'receipt',
        string $status = 'completed',
    ): Sale {
        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'business_number' => Sale::query()->where('business_id', $business->id)->max('business_number') + 1,
            'branch_id' => $branch->id,
            'customer_id' => $customer?->id,
            'customer_name' => $customer?->name ?? 'Consumidor Final',
            'customer_doc_type' => $customer?->doc_type ?? 'CF',
            'customer_doc_number' => $customer?->doc_number ?? 'CF',
            'subtotal_before_discount' => $total,
            'discount_amount' => 0,
            'total' => $total,
            'payment_method' => $method,
            'document_type' => $documentType,
            'status' => $status,
            'created_by' => $user->id,
        ]);
        $sale->forceFill([
            'created_at' => $createdAt ?? now(),
            'updated_at' => $createdAt ?? now(),
        ])->save();

        $profit ??= $total - $unitCost;

        SaleItem::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => $total,
            'unit_cost' => $unitCost,
            'total_cost' => $unitCost,
            'profit_amount' => $profit,
            'total' => $total,
        ]);

        SalePayment::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'method' => $method,
            'amount' => $total,
        ]);

        return $sale;
    }

    private function stockEntry(Business $business, Branch $branch, Product $product, string $createdAt, string $type = 'purchase'): void
    {
        $movement = StockMovement::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'type' => $type,
            'quantity' => 1,
            'previous_stock' => 0,
            'new_stock' => 1,
        ]);

        $movement->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();
    }
}
