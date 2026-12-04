<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\BranchAccessService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AccountReceivableHistoryTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_settled_blocked_accounts_leave_pending_and_remain_in_history_and_statement(): void
    {
        [$business, $branch, $user] = $this->tenant();
        $settled = $this->customer($business, 'Cliente liquidado', '57289085');
        $pending = $this->customer($business, 'Cliente pendiente', '1234567');
        $this->charge($branch, $settled, $user, 1);
        $this->charge($branch, $pending, $user, 2);
        $this->actingAs($user)->post(route('credits.payments.store'), [
            'idempotency_key' => 'history-settle-01',
            'customer_id' => $settled->id,
            'amount' => '100.00',
            'payment_method' => 'transfer',
        ])->assertRedirect()->assertSessionHasNoErrors();
        AccountsReceivable::accountFor($settled)->update(['is_blocked' => true]);

        $this->get(route('credits.accounts.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Accounts')->where('filters.balanceStatus', 'pending')
            ->has('accounts.data', 1)->where('accounts.data.0.customer.id', $pending->id));

        $this->get(route('credits.accounts.index', [
            'balance_status' => 'zero', 'status' => 'blocked', 'customer_search' => '57289085',
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Accounts')->has('accounts.data', 1)
            ->where('accounts.data.0.customer.id', $settled->id)
            ->where('accounts.data.0.is_blocked', true)
            ->where('accounts.data.0.visible_zero_balance_reason', 'settled')
            ->where('accounts.data.0.current_balance', '0.00'));

        $this->get(route('credits.accounts.index', ['balance_status' => 'all']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Accounts')->has('accounts.data', 2));

        $today = now(tenantTimezone($business))->toDateString();
        $this->get(route('credits.accounts.statement', ['customer' => $settled->id, 'date_from' => $today, 'date_to' => $today]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Credits/Statement')
                ->where('account.current_balance', '0.00')->has('movements.data', 2)
                ->where('movements.data.0.type', 'charge')->where('movements.data.1.type', 'payment'));
    }

    public function test_filtered_payment_history_exposes_the_selected_customer_to_the_authorized_payment_form(): void
    {
        [$business, $branch, $owner] = $this->tenant();
        $customer = $this->customer($business, 'Cliente del historial', '57289085');
        $this->charge($branch, $customer, $owner, 1);
        $url = route('credits.payments.index', ['customer_id' => $customer->id]);

        $this->actingAs($owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Payments')->has('payment_form')
            ->where('customer_filter.id', $customer->id)
            ->where('customer_filter.doc_number', '57289085')
            ->where('customer_filter.current_balance', '100.00'));

        $reader = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignDirectPermissions($reader, [Permissions::CREDITS_PAYMENTS_VIEW]);
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('payment_form', null)->where('customer_filter.id', $customer->id)
            ->missing('customer_filter.current_balance'));

        [$other] = $this->tenant();
        $foreign = $this->customer($other, 'Cliente externo al historial', '1234567');
        $this->actingAs($owner)->get(route('credits.payments.index', ['customer_id' => $foreign->id]))->assertNotFound();
    }

    public function test_zero_balance_distinguishes_cancelled_sales_from_accounts_without_movements(): void
    {
        [$business, $branch, $user] = $this->tenant();
        $cancelled = $this->customer($business, 'Cliente anulado', '1234567');
        $empty = $this->customer($business, 'Cliente sin operaciones', '6543210');
        $sale = $this->charge($branch, $cancelled, $user, 1);
        AccountsReceivable::accountFor($empty, $branch->id);
        DB::transaction(fn () => AccountsReceivable::cancelSaleCharge($sale, $user));

        $this->actingAs($user)->get(route('credits.accounts.index', ['balance_status' => 'zero']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Credits/Accounts')->has('accounts.data', 2)
                ->where('accounts.data.0.customer.id', $cancelled->id)
                ->where('accounts.data.0.visible_zero_balance_reason', 'cancelled')
                ->where('accounts.data.1.customer.id', $empty->id)
                ->where('accounts.data.1.visible_zero_balance_reason', null)
                ->where('accounts.data.1.movements_max_created_at', null));
    }

    public function test_history_keeps_global_balance_but_does_not_disclose_unauthorized_branch_movements_or_other_tenants(): void
    {
        [$business, $branch, $user] = $this->tenant(branches: true);
        [$outsideBusiness, $outsideBranch, $outsideUser] = $this->tenant();
        $restricted = Branch::query()->create(['business_id' => $business->id, 'name' => 'Privada', 'code' => 'PRI', 'is_active' => true]);
        $customer = $this->customer($business, 'Cliente interno', '1234567');
        $other = $this->customer($outsideBusiness, 'Cliente externo', '6543210');
        $this->charge($restricted, $customer, $user, 1);
        $this->charge($outsideBranch, $other, $outsideUser, 1);

        $this->actingAs($user->fresh())->get(route('credits.accounts.index', ['balance_status' => 'all']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Credits/Accounts')->has('accounts.data', 1)
                ->where('accounts.data.0.customer.id', $customer->id)->where('accounts.data.0.current_balance', '100.00')
                ->where('accounts.data.0.movements_max_created_at', null));
        $this->get(route('credits.accounts.statement', $customer))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Credits/Statement')->where('account.current_balance', '100.00')->has('movements.data', 0));
        $this->get(route('credits.accounts.statement', $other))->assertForbidden();

        $noPermission = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'is_active' => true]);
        app(BranchAccessService::class)->replaceAccess($noPermission, false, [$branch->id], $branch->id);
        $this->actingAs($noPermission->fresh())->get(route('credits.accounts.index', ['balance_status' => 'all']))->assertForbidden();
        $this->get(route('credits.accounts.statement', $customer))->assertForbidden();
    }

    public function test_zero_balance_reason_uses_the_latest_global_movement_only_when_visible(): void
    {
        [$business, $branch, $user] = $this->tenant(branches: true);
        $restricted = Branch::query()->create(['business_id' => $business->id, 'name' => 'Privada', 'code' => 'PRI', 'is_active' => true]);
        $customer = $this->customer($business, 'Cliente multisucursal', '1234567');
        $this->charge($branch, $customer, $user, 1);
        $this->actingAs($user->fresh())->post(route('credits.payments.store'), [
            'idempotency_key' => 'history-settle-visible-01',
            'customer_id' => $customer->id,
            'amount' => '100.00',
            'payment_method' => 'transfer',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $visiblePayment = $this->get(route('credits.accounts.index', ['balance_status' => 'zero']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.visible_zero_balance_reason', 'settled'))
            ->inertiaProps('accounts.data.0.movements_max_created_at');

        $this->travel(1)->seconds();
        $laterSale = $this->charge($restricted, $customer, $user, 2);
        DB::transaction(fn () => AccountsReceivable::cancelSaleCharge($laterSale, $user));

        $this->get(route('credits.accounts.index', ['balance_status' => 'zero']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.current_balance', '0.00')
                ->where('accounts.data.0.visible_zero_balance_reason', 'undetermined')
                ->where('accounts.data.0.movements_max_created_at', $visiblePayment));

        app(BranchAccessService::class)->replaceAccess($user, false, [$branch->id, $restricted->id], $branch->id);
        $this->actingAs($user->fresh())->get(route('credits.accounts.index', ['balance_status' => 'zero']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.visible_zero_balance_reason', 'cancelled'));
    }

    private function tenant(bool $branches = false): array
    {
        $business = Business::query()->create(['name' => 'Historial', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
        TenantSetting::query()->create([
            'business_id' => $business->id, 'allow_receipts' => true, 'enable_credit_sales' => true, 'use_branches' => $branches,
        ]);
        foreach ($branches ? ['credits', 'branches'] : ['credits'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true, 'enabled_at' => now()]);
        }
        $branch = BranchInventory::defaultBranch($business->id);
        $user = User::factory()->create(['business_id' => $business->id, 'current_branch_id' => $branch->id, 'role' => 'owner', 'is_active' => true]);
        Permissions::assignRole($user, 'owner');
        if ($branches) {
            app(BranchAccessService::class)->replaceAccess($user, false, [$branch->id], $branch->id);
        }

        return [$business, $branch, $user];
    }

    private function customer(Business $business, string $name, string $document): Customer
    {
        return Customer::query()->create(['business_id' => $business->id, 'name' => $name, 'doc_type' => 'NIT', 'doc_number' => $document]);
    }

    private function charge(Branch $branch, Customer $customer, User $user, int $number): Sale
    {
        $sale = Sale::query()->create([
            'business_id' => $customer->business_id, 'branch_id' => $branch->id, 'business_number' => $number,
            'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_doc_number' => $customer->doc_number,
            'total' => 100, 'payment_method' => 'credit', 'payment_status' => 'unpaid', 'credit_balance' => 100,
            'is_credit_sale' => true, 'document_type' => 'receipt', 'status' => 'completed', 'created_by' => $user->id,
        ]);
        AccountsReceivable::createCharge($sale, $user->id);

        return $sale;
    }
}
