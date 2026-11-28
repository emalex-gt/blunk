<?php

namespace Tests\Feature;

use App\Models\SupplierPayableAccount;
use App\Models\SupplierPayableCharge;
use App\Models\SupplierPayment;
use App\Services\SupplierPayablesService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

class SupplierPayablesConcurrencyTest extends SupplierPayablesTestCase
{
    use DatabaseMigrations;

    protected function beforeRefreshingDatabase(): void
    {
        parent::beforeRefreshingDatabase();
    }

    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function () {
            RefreshDatabaseState::$migrated = false;
        });
    }

    public function test_competing_supplier_payments_wait_for_the_account_and_recheck_the_balance(): void
    {
        [$business, $branch, $actor, $product] = $this->tenant();
        $this->grantPayables($actor);
        $this->enablePayables();
        $supplier = $this->supplier($business);
        $this->buy($supplier, $product, $branch, '100', 'concurrent-payable-purchase');
        $primary = DB::getDefaultConnection();
        config(['database.connections.payable_contender' => config("database.connections.$primary")]);
        $compete = fn () => app(SupplierPayablesService::class)->recordPayment(
            $supplier, $branch->id, '60', 'transfer', null, null, $actor, 'second-payable-writer',
        );

        try {
            $backend = DB::selectOne('select pg_backend_pid() as pid')->pid;
            DB::transaction(function () use ($supplier, $compete, $backend) {
                $this->supplierPay($supplier, '70', 'first-payable-writer')->assertSessionHasNoErrors();

                DB::usingConnection('payable_contender', function () use ($compete, $backend) {
                    $this->assertNotSame($backend, DB::selectOne('select pg_backend_pid() as pid')->pid);
                    DB::statement("SET lock_timeout TO '200ms'");
                    DB::statement("SET statement_timeout TO '4s'");
                    try {
                        $compete();
                        $this->fail('El segundo pago no esperó por el bloqueo de la cuenta.');
                    } catch (QueryException $exception) {
                        $this->assertSame('55P03', $exception->errorInfo[0]);
                        $this->assertStringContainsString('supplier_payable_accounts', $exception->getSql());
                    }
                });
            });

            $this->supplierPay($supplier, '60', 'second-payable-writer')->assertSessionHasErrors('amount');
            $this->assertSame('30.00000', SupplierPayableAccount::query()->sole()->current_balance);
            $this->assertSame('30.00000', SupplierPayableCharge::query()->sole()->outstanding);
            $this->assertSame('70.00000', SupplierPayment::query()->sole()->amount);
            $this->assertDatabaseCount('supplier_payment_allocations', 1);
            $this->assertDatabaseCount('supplier_payable_movements', 2);
        } finally {
            DB::purge('payable_contender');
        }
    }
}
