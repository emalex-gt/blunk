<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerTaxLookup;
use App\Models\TenantModule;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\FuelHttpWorker;
use Tests\TestCase;

class FuelCustomerVerificationPostgresTest extends TestCase
{
    use DatabaseTruncation;

    protected array $tablesToTruncate = ['businesses', 'personal_access_tokens', 'model_has_permissions'];

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concurrent_nit_lookups_return_one_verified_customer(bool $withUnverifiedCustomer): void
    {
        Http::preventStrayRequests();
        Permissions::syncDefaults();
        $business = Business::query()->create([
            'slug' => 'fuel-nit-concurrent', 'name' => 'Estación', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true,
        ]);
        $branch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Central', 'is_active' => true]);
        $operator = User::factory()->create(['business_id' => $business->id, 'is_active' => true, 'all_branches_access' => true]);
        Permissions::assignDirectPermissions($operator, [
            Permissions::FUEL_VIEW, Permissions::CUSTOMERS_VIEW, Permissions::CUSTOMERS_CREATE,
        ]);
        foreach (['customers', 'fel_gt'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true]);
        }
        $token = $operator->createToken('blunk-fuel:test', [
            'fuel:read', 'fuel:tenant:'.$business->id, 'fuel:branch:'.$branch->id,
        ]);

        $nit = '57289085';
        $name = 'Nombre oficial';
        CustomerTaxLookup::query()->create([
            'business_id' => $business->id, 'country' => 'GT', 'doc_type' => 'NIT', 'doc_number' => $nit,
            'name' => $name, 'provider' => 'digifact', 'last_lookup_at' => now(),
            'raw_response' => ['RESPONSE' => [['NIT' => $nit, 'NOMBRE' => $name]]],
        ]);
        $unverified = $withUnverifiedCustomer ? Customer::query()->create([
            'business_id' => $business->id, 'country' => 'GT', 'doc_type' => 'NIT', 'doc_number' => $nit,
            'name' => 'Nombre por verificar',
        ]) : null;

        $path = '/api/fuel/v1/customers/tax-lookup';
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Blunk-Branch' => (string) $branch->id];
        $body = ['doc_type' => 'NIT', 'doc_number' => $nit];
        $workerName = 'fuel-nit-'.Str::random(10);
        $worker = FuelHttpWorker::create($path, $headers, $body, $workerName);

        try {
            $first = DB::transaction(function () use ($business, $worker, $workerName, $path, $body, $headers): array {
                Business::query()->lockForUpdate()->findOrFail($business->id);
                $worker->start();
                FuelHttpWorker::waitForLock($worker, $workerName, 'businesses');

                return $this->postJson($path, $body, $headers)->assertOk()
                    ->assertJsonPath('data.tax_verified', true)->json('data');
            });

            $second = FuelHttpWorker::response($worker);
            $this->assertSame(200, $second['status']);
            $this->assertSame($first, $second['body']['data']);
            if ($unverified) {
                $this->assertSame($unverified->id, $first['id']);
            }
            $customers = Customer::query()->where('business_id', $business->id)->get();
            $this->assertCount(1, $customers);
            $this->assertSame($name, $customers->first()->name);
            $this->assertTrue($customers->first()->name_locked);
            $this->assertNotNull($customers->first()->tax_lookup_verified_at);
        } finally {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
}
