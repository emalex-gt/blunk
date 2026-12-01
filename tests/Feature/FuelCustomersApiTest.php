<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerTaxLookup;
use App\Models\Product;
use App\Models\TenantFelPhrase;
use App\Models\TenantFelSetting;
use App\Models\TenantModule;
use App\Models\User;
use App\Support\GuatemalaNitCustomerResolver;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class FuelCustomersApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/fuel/v1';
    private const NIT = '57289085';
    private const CUI = '2249256361307';

    private Business $business;
    private Branch $branch;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Permissions::syncDefaults();

        $this->business = $this->business('fuel-customers');
        $this->branch = $this->branch($this->business);
        $this->operator = User::factory()->create([
            'business_id' => $this->business->id, 'current_branch_id' => $this->branch->id,
            'is_active' => true, 'all_branches_access' => false,
        ]);
        $this->operator->branchAccesses()->create(['business_id' => $this->business->id, 'branch_id' => $this->branch->id]);
        Permissions::assignDirectPermissions($this->operator, [
            Permissions::FUEL_VIEW, Permissions::CUSTOMERS_VIEW, Permissions::CUSTOMERS_CREATE,
        ]);
        foreach (['customers', 'fel_gt'] as $module) {
            TenantModule::query()->create(['business_id' => $this->business->id, 'module' => $module, 'is_enabled' => true]);
        }
        $this->withHeaders($this->headers());
    }

    public function test_customer_search_paginates_shared_tenant_results_and_excludes_merged_or_nameless_rows(): void
    {
        $first = $this->customer($this->business, ['name' => 'Cliente uno', 'doc_number' => self::NIT]);
        $second = $this->customer($this->business, ['name' => 'Cliente dos', 'doc_type' => 'CUI', 'doc_number' => self::CUI]);
        $this->customer($this->business, ['name' => 'Cliente fusionado', 'merged_into_customer_id' => $first->id]);
        $this->customer($this->business, ['name' => ' ', 'commercial_name' => 'Cliente sin nombre']);
        $this->customer($this->business('other'), ['name' => 'Cliente ajeno', 'doc_number' => self::NIT]);

        $this->getJson(self::API.'/customers/search?q=Cliente&limit=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->id)->assertJsonPath('pagination.next_after_id', $first->id)
            ->assertJsonMissingPath('data.0.doc_number')->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.address');
        $this->getJson(self::API."/customers/search?q=Cliente&limit=1&after_id={$first->id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('pagination.has_more', false);
        $this->getJson(self::API.'/customers/search?q=5728908-5')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
        $this->getJson(self::API.'/customers/search?q=2249-25636-1307')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second->id);
        $this->getJson(self::API.'/customers/search?q=%25%25%25')->assertOk()->assertJsonCount(0, 'data');

        $another = $this->branch($this->business);
        $this->operator->branchAccesses()->create(['business_id' => $this->business->id, 'branch_id' => $another->id]);
        $this->withHeaders($this->headers($another))->getJson(self::API.'/customers/search?q=Cliente')->assertOk()
            ->assertJsonPath('data.0.id', $first->id);
    }

    public function test_live_permissions_and_branch_access_control_endpoints_and_capabilities(): void
    {
        $this->getJson(self::API.'/bootstrap')->assertOk()
            ->assertJsonPath('capabilities.customer_search', true)
            ->assertJsonPath('capabilities.customer_tax_lookup', true)
            ->assertJsonPath('capabilities.payments', false);
        $unauthorized = $this->branch($this->business);
        $this->withHeaders($this->headers($unauthorized));
        $this->getJson(self::API.'/customers/search?q=Cliente')->assertForbidden();

        $this->withHeaders($this->headers());
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_VIEW, Permissions::CUSTOMERS_VIEW]);
        $this->postJson(self::API.'/customers/tax-lookup', ['doc_type' => 'NIT', 'doc_number' => self::NIT])->assertForbidden();
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_VIEW]);
        $this->getJson(self::API.'/customers/search?q=Cliente')->assertForbidden();
        $this->getJson(self::API.'/bootstrap')->assertOk()
            ->assertJsonPath('capabilities.customer_search', false)
            ->assertJsonPath('capabilities.customer_tax_lookup', false);
    }

    public function test_verified_lookup_creates_one_customer_and_reuses_the_authoritative_identity(): void
    {
        $this->provider();
        Http::fake(['*' => Http::response(['RESPONSE' => [['NIT' => self::NIT, 'NOMBRE' => 'Nombre oficial']]])]);
        $payload = ['doc_type' => 'nit', 'doc_number' => '5728908-5', 'name' => 'Nombre de Android'];
        $id = $this->postJson(self::API.'/customers/tax-lookup', $payload)->assertOk()
            ->assertJsonPath('data.name', 'Nombre oficial')->assertJsonPath('data.doc_number', self::NIT)
            ->assertJsonPath('data.tax_verified', true)->assertJsonMissingPath('data.tax_lookup_payload')->json('data.id');
        $this->postJson(self::API.'/customers/tax-lookup', $payload)->assertOk()->assertJsonPath('data.id', $id);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_fuel_rechecks_inconsistent_cache_without_changing_legacy_cache_behavior(): void
    {
        $this->provider();
        $cache = $this->nitCache('Nombre cacheado', [
            'RESPONSE' => [['NIT' => '1234567', 'NOMBRE' => 'Nombre cacheado']],
        ]);
        Http::fake(['*' => Http::response(['RESPONSE' => [['NIT' => self::NIT, 'NOMBRE' => 'Nombre oficial']]])]);

        $this->assertSame('cache', GuatemalaNitCustomerResolver::lookupTaxData($this->business, self::NIT)['source']);
        Http::assertNothingSent();

        $this->postJson(self::API.'/customers/tax-lookup', ['doc_type' => 'NIT', 'doc_number' => self::NIT])
            ->assertOk()->assertJsonPath('data.name', 'Nombre oficial')->assertJsonPath('data.tax_verified', true);
        Http::assertSentCount(1);
        $this->assertSame('Nombre oficial', $cache->fresh()->name);
    }

    public function test_cache_without_evidence_or_with_a_different_name_cannot_verify_a_customer(): void
    {
        $this->provider();
        $cache = $this->nitCache('Nombre cacheado', null);
        Http::fake(['*' => Http::response([], 503)]);
        $body = ['doc_type' => 'NIT', 'doc_number' => self::NIT];

        $this->postJson(self::API.'/customers/tax-lookup', $body)->assertStatus(503)
            ->assertJsonPath('reason_code', 'lookup_unavailable');

        $cache->update(['raw_response' => ['RESPONSE' => [['NIT' => self::NIT, 'NOMBRE' => 'Otro nombre']]]]);
        $this->postJson(self::API.'/customers/tax-lookup', $body)->assertStatus(503)
            ->assertJsonPath('reason_code', 'lookup_unavailable');

        $cache->update(['raw_response' => 'Respuesta no estructurada']);
        $this->postJson(self::API.'/customers/tax-lookup', $body)->assertStatus(503)
            ->assertJsonPath('reason_code', 'lookup_unavailable');

        Http::assertSentCount(3);
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_fuel_reuses_a_coherent_digifact_cache_without_a_provider_request(): void
    {
        Http::fake();
        $this->nitCache('Nombre oficial', ['RESPONSE' => [['NIT' => '5728908-5', 'NOMBRE' => 'Nombre oficial']]]);

        $this->postJson(self::API.'/customers/tax-lookup', ['doc_type' => 'NIT', 'doc_number' => self::NIT])
            ->assertOk()->assertJsonPath('data.name', 'Nombre oficial')->assertJsonPath('data.tax_verified', true);
        Http::assertNothingSent();
        $this->assertDatabaseCount('customers', 1);
    }

    public function test_ambiguous_provider_rows_do_not_verify_a_nit_or_populate_the_cache(): void
    {
        $this->provider();
        Http::fakeSequence()
            ->push(['RESPONSE' => [['NOMBRE' => 'Nombre sin NIT']]])
            ->push(['RESPONSE' => [['NIT' => self::NIT]], 'NOMBRE' => 'Nombre fuera de la fila'])
            ->push(['RESPONSE' => [
                ['NIT' => self::NIT, 'NOMBRE' => 'Nombre A'],
                ['NIT' => self::NIT, 'NOMBRE' => 'Nombre B'],
            ]])
            ->push(['RESPONSE' => [['NIT' => self::NIT, 'nit' => '1234567', 'NOMBRE' => 'Identificadores en conflicto']]]);
        $body = ['doc_type' => 'NIT', 'doc_number' => self::NIT];

        for ($i = 0; $i < 4; $i++) {
            $this->postJson(self::API.'/customers/tax-lookup', $body)->assertStatus(503)
                ->assertJsonPath('reason_code', 'lookup_unavailable');
        }

        Http::assertSentCount(4);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('customer_tax_lookups', 0);
    }

    public function test_cui_revalidation_updates_the_existing_customer_with_provider_data_only(): void
    {
        $this->provider();
        $existing = $this->customer($this->business, ['name' => 'Nombre no verificado', 'doc_type' => 'CUI', 'doc_number' => self::CUI]);
        Http::fake(['*' => Http::response(['RESPONSE' => [['CUI' => self::CUI, 'NOMBRE' => 'Nombre CUI', 'STATUS' => 'A']]])]);

        $this->postJson(self::API.'/customers/tax-lookup', ['doc_type' => 'CUI', 'doc_number' => self::CUI])
            ->assertOk()->assertJsonPath('data.id', $existing->id)->assertJsonPath('data.name', 'Nombre CUI')
            ->assertJsonPath('data.tax_verified', true);
        $this->assertDatabaseCount('customers', 1);
        $this->assertTrue($existing->fresh()->name_locked);
    }

    public function test_invalid_identity_is_rejected_without_using_the_provider(): void
    {
        Http::fake();
        foreach ([['CUI', '1'], ['NIT', 'CF'], ['NIT', null]] as [$type, $number]) {
            $this->postJson(self::API.'/customers/tax-lookup', ['doc_type' => $type, 'doc_number' => $number])
                ->assertUnprocessable()->assertJsonValidationErrors('doc_number');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_provider_errors_are_distinguished_without_exposing_provider_payload(): void
    {
        $this->provider();
        Http::fakeSequence()
            ->push(['REQUEST_DATA' => [['Codigo' => 1]], 'RESPONSE' => []])
            ->push(['message' => 'Internal provider data'], 503)
            ->pushFailedConnection('cURL error 28: Operation timed out');
        $payload = ['doc_type' => 'NIT', 'doc_number' => self::NIT];

        $this->postJson(self::API.'/customers/tax-lookup', $payload)->assertNotFound()
            ->assertJsonPath('reason_code', 'identity_not_found');
        $this->postJson(self::API.'/customers/tax-lookup', $payload)->assertStatus(503)
            ->assertJsonPath('reason_code', 'lookup_unavailable')->assertDontSee('Internal provider data');
        $this->postJson(self::API.'/customers/tax-lookup', $payload)->assertStatus(504)
            ->assertJsonPath('reason_code', 'lookup_timeout');
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_nit_response_cannot_verify_a_different_identity(): void
    {
        $this->provider();
        Http::fake(['*' => Http::response(['RESPONSE' => [['NIT' => '1234567', 'NOMBRE' => 'Otro cliente']]])]);

        $this->postJson(self::API.'/customers/tax-lookup', ['doc_type' => 'NIT', 'doc_number' => self::NIT])
            ->assertStatus(503)->assertJsonPath('reason_code', 'lookup_unavailable');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('customer_tax_lookups', 0);
    }

    public function test_final_consumer_uses_the_stored_dispense_total_and_never_uses_the_provider(): void
    {
        Http::fake();
        $large = $this->dispense($this->branch, '2500.00');
        $small = $this->dispense($this->branch, '2499.99');
        $foreign = $this->dispense($this->branch($this->business('foreign-dispense')), '10.00');
        $url = self::API.'/customers/tax-lookup';

        $this->postJson($url, ['doc_type' => 'CF'])->assertUnprocessable()->assertJsonValidationErrors('dispense_id');
        $this->postJson($url, ['doc_type' => 'CF', 'dispense_id' => $foreign])->assertNotFound();
        $this->postJson($url, ['doc_type' => 'CF', 'dispense_id' => $large, 'total' => '10.00'])->assertUnprocessable()
            ->assertJsonPath('reason_code', 'final_consumer_not_allowed');
        $body = ['doc_type' => 'CF', 'dispense_id' => $small, 'name' => 'Android'];
        $id = $this->postJson($url, $body)->assertOk()
            ->assertJsonPath('data.name', 'Consumidor Final')->assertJsonPath('data.tax_verified', false)->json('data.id');
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.id', $id);
        Http::assertNothingSent();
        $this->assertDatabaseCount('customers', 1);
    }

    private function business(string $slug): Business
    {
        return Business::query()->create(['slug' => $slug, 'name' => $slug, 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
    }

    private function branch(Business $business): Branch
    {
        return Branch::query()->create(['business_id' => $business->id, 'name' => 'Central', 'is_active' => true]);
    }

    private function customer(Business $business, array $data): Customer
    {
        return Customer::query()->create($data + [
            'business_id' => $business->id, 'country' => 'GT', 'doc_type' => 'NIT', 'phone' => '12345678', 'address' => 'Privada',
        ]);
    }

    private function headers(?Branch $branch = null): array
    {
        app('auth')->forgetGuards();
        $branch ??= $this->branch;
        $token = $this->operator->createToken('blunk-fuel:test', [
            'fuel:read', 'fuel:tenant:'.$this->business->id, 'fuel:branch:'.$branch->id,
        ]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Blunk-Branch' => (string) $branch->id];
    }

    private function nitCache(string $name, ?array $raw): CustomerTaxLookup
    {
        return CustomerTaxLookup::query()->create([
            'business_id' => $this->business->id, 'country' => 'GT', 'doc_type' => 'NIT',
            'doc_number' => self::NIT, 'name' => $name, 'provider' => 'digifact',
            'raw_response' => $raw, 'last_lookup_at' => now(),
        ]);
    }

    private function provider(): void
    {
        $settings = TenantFelSetting::query()->create([
            'business_id' => $this->business->id, 'provider' => 'digifact', 'environment' => 'test', 'enabled' => true,
            'issuer_tax_id' => '5888492', 'username' => 'TESTUSER', 'password' => 'test-secret',
            'token' => 'test-token', 'token_expires_at' => now()->addHour(),
            'test_base_url' => 'https://digifact.example.test/api', 'affiliate_type' => 'GEN',
        ]);
        TenantFelPhrase::query()->create([
            'business_id' => $this->business->id, 'tenant_fel_setting_id' => $settings->id,
            'data_identifier' => '1', 'phrase_type' => '1', 'scenario_code' => '2',
            'type_data' => '1', 'type_value' => '1', 'scenario_data' => '1', 'scenario_value' => '2',
        ]);
        $this->assertTrue($settings->isConfigured(), $settings->configurationErrorMessage());
    }

    private function dispense(Branch $branch, string $total): int
    {
        $product = Product::query()->create([
            'business_id' => $branch->business_id, 'name' => 'Regular', 'sale_price' => 10,
        ]);
        $fuel = DB::table('fuel_product_configs')->insertGetId([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'product_id' => $product->id,
        ]);

        return DB::table('fuel_dispenses')->insertGetId([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'fuel_product_id' => $fuel,
            'pump_number' => 1, 'liters' => '1.000', 'unit_price' => $total, 'total' => $total,
            'entry_mode' => 'liters', 'source' => 'manual', 'source_key' => (string) Str::uuid(),
            'request_fingerprint' => str_repeat('a', 64),
        ]);
    }
}
