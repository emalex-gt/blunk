<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditBalanceAdjustment;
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

class AccountReceivableFinalReviewTest extends TestCase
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

    public function test_reversal_rejects_other_adjustments_keys_and_replays_only_the_original_request(): void
    {
        [, $branch, $actor, $customer, $account] = $this->fixture();
        $first = $this->adjustment($account, $branch, 'adjustment-first');
        $second = $this->adjustment($account, $branch, 'adjustment-second');
        $originalAmount = $first->amount;
        $originalReason = $first->reason;
        $this->movement($account, $branch, '2026-01-01 12:00:00', 'Ajuste original', 100);
        $originalMovement = CustomerAccountMovement::query()->sole();
        $request = ['idempotency_key' => 'adjustment-reverse-first', 'reason' => 'Motivo de reversión'];
        $this->actingAs($actor)->from(route('credits.accounts.statement', $customer));

        $this->post(route('credits.adjustments.reverse', $first), $request)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('credits.adjustments.reverse', $first), $request)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('credits.adjustments.reverse', $second), $request)->assertConflict();
        $this->post(route('credits.adjustments.reverse', $second), [
            ...$request, 'idempotency_key' => $first->idempotency_key,
        ])->assertConflict();
        $this->post(route('credits.adjustments.reverse', $first), [
            ...$request, 'reason' => 'Otro motivo de reversión',
        ])->assertConflict();

        $this->assertSame('90.00', $account->fresh()->current_balance);
        $this->assertNull($second->fresh()->reversed_at);
        $this->assertSame($originalAmount, $first->fresh()->amount);
        $this->assertSame($originalReason, $first->fresh()->reason);
        $this->assertSame($originalMovement->getAttributes(), $originalMovement->fresh()->getAttributes());
        $reverse = CustomerCreditBalanceAdjustment::query()->where('reversal_of_id', $first->id)->sole();
        $movement = CustomerAccountMovement::query()->where('type', 'manual_adjustment_reversal')->sole();
        $this->assertSame($first->id, $movement->metadata['adjustment_id']);
        $this->assertSame($reverse->id, $movement->metadata['reversal_id']);
    }

    public function test_reversal_is_denied_when_the_origin_branch_is_not_active(): void
    {
        [, $branch, $actor, , $account, $restricted] = $this->fixture();
        $adjustment = $this->adjustment($account, $restricted, 'adjustment-branch');
        $data = ['idempotency_key' => 'adjustment-branch-reverse', 'reason' => 'Motivo de reversión'];

        $this->actingAs($actor)->post(route('credits.adjustments.reverse', $adjustment), $data)->assertForbidden();
        app(BranchAccessService::class)->replaceAccess($actor, false, [$branch->id, $restricted->id], $branch->id);
        $this->actingAs($actor->fresh())->post(route('credits.adjustments.reverse', $adjustment), $data)->assertForbidden();
        $this->assertSame('100.00', $account->fresh()->current_balance);
        $this->assertNull($adjustment->fresh()->reversed_at);
    }

    public function test_statement_and_csv_share_guatemala_dates_and_only_export_the_active_branch(): void
    {
        [, $branch, $actor, $customer, $account, $restricted] = $this->fixture();
        $account->update(['branch_id' => $restricted->id]);
        $this->movement($account, $branch, '2026-01-02 05:59:59', 'Saldo visible anterior', 12);
        $this->movement($account, $restricted, '2026-01-02 05:59:59', 'Saldo privado anterior', 45);
        $this->movement($account, $branch, '2026-01-02 06:00:00', '=SUM(1,2)', 46);
        $this->movement($account, $restricted, '2026-01-02 18:00:00', 'Movimiento de sucursal privada', 47);
        for ($index = 1; $index <= 29; $index++) {
            $this->movement($account, $branch, '2026-01-03 00:01:00', "Abono {$index}", 48 + $index);
        }
        $this->movement($account, $branch, '2026-01-03 05:59:59', "  +VALOR(\"a,b\")\ntexto", 78);
        $this->movement($account, $branch, '2026-01-03 06:00:00', 'Día siguiente', 79);

        $filters = ['customer' => $customer, 'date_from' => '2026-01-02', 'date_to' => '2026-01-02'];
        $this->actingAs($actor)->get(route('credits.accounts.statement', $filters))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('filters.date_from', '2026-01-02')->where('filters.date_to', '2026-01-02')
                ->where('opening_balance', '12.00')->where('account.current_balance', '100.00')
                ->missing('account.branch_id')
                ->where('movements.total', 31)->has('movements.data', 30));

        $response = $this->get(route('credits.accounts.statement.csv', $filters + ['page' => 2]))
            ->assertOk()->assertDownload();
        $csv = fopen('php://temp', 'w+b');
        fwrite($csv, $response->streamedContent());
        rewind($csv);
        $rows = [];
        while (($row = fgetcsv($csv, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($csv);

        $this->assertCount(35, $rows);
        $this->assertSame('Saldo de arrastre', $rows[1][2]);
        $this->assertSame('12.00', $rows[1][5]);
        $this->assertSame('2026-01-02T00:00:00-06:00', $rows[2][0]);
        $this->assertSame("'=SUM(1,2)", $rows[2][2]);
        $this->assertSame("'  +VALOR(\"a,b\")\ntexto", $rows[32][2]);
        $this->assertSame('2026-01-02T23:59:59-06:00', $rows[32][0]);
        $this->assertSame('100.00', $rows[34][5]);
    }

    public function test_statement_validates_dates_and_csv_enforces_statement_permission(): void
    {
        [$business, $branch, $actor, $customer] = $this->fixture();
        $statement = route('credits.accounts.statement', $customer);
        $invalid = ['customer' => $customer, 'date_to' => '2026-02-30'];

        $this->actingAs($actor)->from($statement)->get(route('credits.accounts.statement', $invalid))
            ->assertRedirect($statement)->assertSessionHasErrors('date_to');
        $this->get(route('credits.accounts.statement.csv', $invalid))
            ->assertRedirect($statement)->assertSessionHasErrors('date_to');
        $this->get(route('credits.accounts.statement', [
            'customer' => $customer, 'date_from' => '2026-02-02', 'date_to' => '2026-02-01',
        ]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.date_from', '2026-02-01')->where('filters.date_to', '2026-02-02')
            ->where('opening_balance', null));

        [, , , $otherCustomer] = $this->fixture();
        $this->get(route('credits.accounts.statement.csv', $otherCustomer))->assertForbidden();

        $viewer = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        app(BranchAccessService::class)->replaceAccess($viewer, false, [$branch->id], $branch->id);
        $this->actingAs($viewer->fresh())->get(route('credits.accounts.statement.csv', $customer))->assertForbidden();
    }

    public function test_both_statement_modes_default_to_recent_blocks_and_output_the_selected_scope(): void
    {
        [$business, $branch, $actor, $customer, $account, $restricted] = $this->fixture();
        for ($i = 1; $i <= 53; $i++) {
            $this->movement($account, $branch, '2026-01-02 07:00:00', sprintf('Movimiento-%02d', $i), $i);
        }
        $this->movement($account, $restricted, '2026-01-03 07:00:00', 'No visible', 999);
        $this->actingAs($actor);
        foreach (['standard', 'notebook'] as $mode) {
            $business->tenantSetting()->firstOrFail()->update(['credit_statement_view' => $mode]);
            $this->get(route('credits.accounts.statement', $customer))->assertInertia(fn (Assert $page) => $page
                ->where('filters.date_from', '')->where('filters.date_to', '')->where('opening_balance', '3.00')
                ->where('account.current_balance', '100.00')->where('movements.total', 53)->has('movements.data', 50)
                ->where('movements.data.0.description', 'Movimiento-04')->where('movements.data.49.description', 'Movimiento-53'));
            $older = ['customer' => $customer, 'page' => 2];
            $this->get(route('credits.accounts.statement', $older))->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 3)->where('opening_balance', null)->where('movements.data.0.description', 'Movimiento-01')
                ->where('movements.data.2.description', 'Movimiento-03'));
            $this->get(route('credits.accounts.statement.print', $older))->assertOk()->assertSee('Bloque 2')
                ->assertSee('Movimiento-01')->assertDontSee('Movimiento-04')->assertDontSee('No visible');
            $csv = $this->get(route('credits.accounts.statement.csv', $older))->assertOk()->streamedContent();
            $this->assertStringContainsString('Bloque 2', $csv);
            $this->assertStringContainsString('Movimiento-03', $csv);
            $this->assertStringNotContainsString('Movimiento-04', $csv);

            $dated = $older + ['date_to' => '2026-01-02'];
            $this->get(route('credits.accounts.statement.print', $dated))->assertOk()->assertSee('Hasta 2026-01-02')
                ->assertSee('Movimiento-01')->assertSee('Movimiento-53')->assertDontSee('No visible');
            $fullCsv = $this->get(route('credits.accounts.statement.csv', $dated))->assertOk()->streamedContent();
            $this->assertStringContainsString('Movimiento-01', $fullCsv);
            $this->assertStringContainsString('Movimiento-53', $fullCsv);
            $this->assertStringNotContainsString('No visible', $fullCsv);
        }
    }

    private function fixture(): array
    {
        $business = Business::query()->create(['name' => 'Créditos', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
        TenantSetting::query()->create(['business_id' => $business->id, 'enable_credit_sales' => true, 'use_branches' => true]);
        foreach (['credits', 'branches'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true]);
        }
        $branch = BranchInventory::defaultBranch($business->id);
        $restricted = Branch::query()->create(['business_id' => $business->id, 'name' => 'Privada', 'code' => 'PRI', 'is_active' => true]);
        $actor = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($actor, 'owner');
        app(BranchAccessService::class)->replaceAccess($actor, false, [$branch->id], $branch->id);
        $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente de créditos']);
        $account = AccountsReceivable::accountFor($customer, $branch->id);
        $account->update(['current_balance' => 100]);

        return [$business, $branch, $actor->fresh(), $customer, $account, $restricted];
    }

    private function adjustment(CustomerCreditAccount $account, Branch $branch, string $key): CustomerCreditBalanceAdjustment
    {
        return CustomerCreditBalanceAdjustment::query()->create([
            'business_id' => $account->business_id, 'branch_id' => $branch->id, 'customer_id' => $account->customer_id,
            'customer_credit_account_id' => $account->id, 'idempotency_key' => $key, 'direction' => 'debit',
            'amount' => 10, 'reason' => 'Ajuste original',
        ]);
    }

    private function movement(CustomerCreditAccount $account, Branch $branch, string $utc, string $description, int $balance): void
    {
        CustomerAccountMovement::query()->make([
            'business_id' => $account->business_id, 'branch_id' => $branch->id, 'customer_id' => $account->customer_id,
            'customer_credit_account_id' => $account->id, 'type' => 'manual_adjustment', 'direction' => 'debit',
            'amount' => 1, 'description' => $description, 'balance_after' => $balance,
        ])->forceFill(['created_at' => $utc, 'updated_at' => $utc])->save();
    }
}
