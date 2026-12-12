<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\FuelPump;
use App\Models\FuelPumpNozzle;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FuelPumpsApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/fuel/v1';

    private Business $business;
    private Branch $branch;
    private User $operator;
    private int $fuel;
    private FuelPump $pump;
    private FuelPumpNozzle $nozzle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = $this->business('fuel');
        $this->branch = $this->branch($this->business, 'Central');
        $this->operator = User::factory()->create([
            'business_id' => $this->business->id,
            'current_branch_id' => $this->branch->id,
            'is_active' => true,
            'is_super_admin' => false,
            'all_branches_access' => false,
        ]);
        $this->operator->branchAccesses()->create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
        ]);
        Permissions::assignDirectPermissions($this->operator, [
            Permissions::FUEL_VIEW, Permissions::FUEL_RECORD_MANUAL, Permissions::FUEL_RECORD_AUTO,
        ]);
        $this->fuel = $this->fuel($this->branch, 'Regular');
        $this->pump = $this->pump($this->branch);
        $this->nozzle = $this->pump->nozzles()->create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'number' => 1,
            'fuel_product_id' => $this->fuel,
            'is_active' => true,
        ]);
    }

    public function test_admin_permission_requires_an_explicit_assignment_and_sync_does_not_grant_it(): void
    {
        $permission = Permission::query()->where('key', Permissions::FUEL_MANAGE_PUMPS)->firstOrFail();
        $this->assertDatabaseMissing('role_has_permissions', ['permission_id' => $permission->id]);
        $this->assertDatabaseMissing('model_has_permissions', ['permission_id' => $permission->id]);

        Permissions::syncDefaults();
        $this->assertFalse(Role::query()->whereHas('permissions', fn ($query) => $query->where('permissions.id', $permission->id))->exists());
        $superAdmin = User::factory()->create(['is_super_admin' => true]);
        $this->assertFalse(Permissions::userHas($superAdmin, Permissions::FUEL_MANAGE_PUMPS));
        Permissions::assignDirectPermissions($superAdmin, [Permissions::FUEL_MANAGE_PUMPS]);
        $this->assertTrue(Permissions::userHas($superAdmin, Permissions::FUEL_MANAGE_PUMPS));

        $this->withoutVite()->actingAs($this->operator)->get(route('fuel.pumps.index'))->assertForbidden();
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_MANAGE_PUMPS]);
        $this->get(route('fuel.pumps.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Fuel/Pumps')
                ->where('branch.id', $this->branch->id)->where('branch.name', $this->branch->name));
    }

    public function test_admin_can_create_update_and_toggle_pumps_and_nozzles_with_scoped_unique_numbers(): void
    {
        $this->asAdmin();
        $anotherBranch = $this->branch($this->business, 'Otra');
        $this->pump($anotherBranch, 2);
        $data = ['number' => 2, 'name' => 'Isla norte', 'supports_manual' => true, 'supports_automatic' => false];
        $this->post(route('fuel.pumps.store'), $data)->assertSessionHas('success', 'Surtidor creado.');
        $second = FuelPump::query()->where('branch_id', $this->branch->id)->where('number', 2)->firstOrFail();

        $this->post(route('fuel.pumps.store'), $data)->assertSessionHasErrors('number');
        $this->put(route('fuel.pumps.update', $second), array_replace($data, ['number' => 1, 'is_active' => true]))
            ->assertSessionHasErrors('number');
        $this->put(route('fuel.pumps.update', $second), array_replace($data, [
            'name' => 'Isla este', 'is_active' => false, 'supports_manual' => false, 'supports_automatic' => true,
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fuel_pumps', [
            'id' => $second->id, 'name' => 'Isla este', 'is_active' => false,
            'supports_manual' => false, 'supports_automatic' => true,
        ]);
        $this->put(route('fuel.pumps.update', $second), array_replace($data, ['number' => 3, 'is_active' => true]))
            ->assertSessionHasNoErrors();

        $nozzleData = ['number' => 1, 'fuel_product_id' => $this->fuel, 'is_active' => true];
        $this->post(route('fuel.pumps.nozzles.store', $second), $nozzleData)->assertSessionHasNoErrors();
        $this->post(route('fuel.pumps.nozzles.store', $second), $nozzleData)->assertSessionHasErrors('number');
        $this->post(route('fuel.pumps.nozzles.store', $second), array_replace($nozzleData, ['number' => 2]))
            ->assertSessionHasNoErrors();
        $nozzle = $second->nozzles()->where('number', 1)->firstOrFail();
        $url = route('fuel.pumps.nozzles.update', [$second, $nozzle]);
        $this->put($url, array_replace($nozzleData, ['number' => 2]))->assertSessionHasErrors('number');
        $this->put($url, array_replace($nozzleData, ['is_active' => false]))->assertSessionHasNoErrors();
        $updated = ['number' => 3, 'fuel_product_id' => $this->fuel($this->branch, 'Premium'), 'is_active' => true];
        $this->put($url, $updated)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fuel_pump_nozzles', $updated + ['id' => $nozzle->id]);
    }

    public function test_admin_cannot_edit_other_branches_or_tenants_or_use_their_fuel(): void
    {
        $this->asAdmin();
        $otherBranch = $this->branch($this->business, 'Otra');
        $foreign = $this->branch($this->business('foreign'), 'Externa');
        $body = ['number' => 2, 'name' => 'Editado', 'is_active' => true];
        foreach ([$otherBranch, $foreign] as $branch) {
            $otherPump = $this->pump($branch);
            $this->put(route('fuel.pumps.update', $otherPump), $body)->assertNotFound();
            $this->post(route('fuel.pumps.nozzles.store', $this->pump), [
                'number' => 2, 'fuel_product_id' => $this->fuel($branch, $branch->name),
            ])->assertSessionHasErrors('fuel_product_id');
        }
        $this->put(route('fuel.pumps.nozzles.update', [$this->pump($this->branch, 2), $this->nozzle]), $body)
            ->assertNotFound();
    }

    public function test_inertia_navigation_and_validation_errors_use_the_current_nozzle_form(): void
    {
        $this->withoutVite();
        $this->asAdmin();
        $index = route('fuel.pumps.index');
        $headers = ['X-Inertia-Error-Bag' => 'new-nozzle-'.$this->pump->id];

        $this->from($index)->post(route('fuel.pumps.nozzles.store', $this->pump), [
            'number' => $this->nozzle->number, 'fuel_product_id' => $this->fuel,
        ], $headers)->assertRedirect($index);

        $this->get($index, $headers)->assertInertia(fn (Assert $page) => $page->component('Fuel/Pumps')
            ->where('auth.permissions', [Permissions::FUEL_MANAGE_PUMPS])
            ->where('branch.id', $this->branch->id)
            ->has('errors.new-nozzle-'.$this->pump->id.'.number')
            ->missing('errors.number'));
    }

    public function test_admin_can_deactivate_a_nozzle_with_unavailable_fuel(): void
    {
        $this->asAdmin();
        DB::table('fuel_product_configs')->where('id', $this->fuel)->update(['is_active' => false]);
        $url = route('fuel.pumps.nozzles.update', [$this->pump, $this->nozzle]);
        $payload = ['number' => 1, 'fuel_product_id' => $this->fuel, 'is_active' => false];
        $this->put($url, $payload)->assertSessionHasNoErrors();
        $this->assertFalse($this->nozzle->fresh()->is_active);
        $this->put($url, array_replace($payload, ['is_active' => true]))->assertSessionHasErrors('fuel_product_id');
    }

    public function test_api_scopes_pumps_to_the_authorized_tenant_and_branch(): void
    {
        $another = $this->branch($this->business, 'Otra');
        $foreign = $this->branch($this->business('foreign'), 'Externa');
        $otherPump = $this->pump($another);
        $foreignPump = $this->pump($foreign);
        // Include both branches in the token to exercise live access checks.
        $this->withHeaders($this->headers($another, $foreign))->getJson(self::API.'/pumps')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->pump->id);
        foreach ([$otherPump, $foreignPump] as $pump) {
            $this->getJson(self::API."/pumps/{$pump->id}/dispenses")->assertNotFound();
        }
        foreach ([$another, $foreign] as $branch) {
            $this->getJson(self::API.'/pumps', ['X-Blunk-Branch' => (string) $branch->id])->assertForbidden();
        }
    }

    public function test_capabilities_require_live_permissions_token_abilities_and_pump_support(): void
    {
        $this->withHeaders($this->headers());
        $this->getJson(self::API.'/pumps')->assertOk()
            ->assertJsonPath('data.0.capabilities', ['manual' => true, 'automatic' => true]);

        $this->pump->update(['supports_automatic' => false]);
        $this->getJson(self::API.'/pumps')->assertOk()
            ->assertJsonPath('data.0.capabilities', ['manual' => true, 'automatic' => false]);

        $this->pump->update(['supports_automatic' => true]);
        $this->withHeaders($this->headersFor(['fuel:manual']));
        $this->getJson(self::API.'/pumps')->assertOk()
            ->assertJsonPath('data.0.capabilities', ['manual' => true, 'automatic' => false]);

        $this->withHeaders($this->headers());
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_VIEW]);
        $this->getJson(self::API.'/pumps')->assertOk()
            ->assertJsonPath('data.0.capabilities', ['manual' => false, 'automatic' => false]);
        $this->record($this->payload())->assertForbidden();
    }

    public function test_recording_rejects_mismatched_fuel_and_inactive_pumps_or_nozzles(): void
    {
        $this->withHeaders($this->headers());
        $payload = $this->payload();
        $partial = $payload;
        unset($partial['nozzle_id']);
        $this->record($partial)->assertUnprocessable()->assertJsonValidationErrors('nozzle_id');
        $this->record(array_replace($payload, ['fuel_product_id' => $this->fuel($this->branch, 'Premium')]))
            ->assertUnprocessable()->assertJsonValidationErrors('nozzle_id');

        $this->nozzle->update(['is_active' => false]);
        $this->record($payload)->assertUnprocessable()->assertJsonValidationErrors('nozzle_id');
        $this->nozzle->update(['is_active' => true]);

        $this->pump->update(['is_active' => false]);
        $this->record($payload)->assertUnprocessable()->assertJsonValidationErrors('pump_id');
        $this->getJson(self::API.'/pumps')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('fuel_dispenses', 0);
    }

    public function test_automatic_capture_respects_device_scope_and_pump_capability(): void
    {
        $body = $this->payload() + ['device_id' => 'station-1', 'external_event_id' => 'event-1'];
        unset($body['request_key']);
        $url = self::API.'/dispenses/automatic';
        $this->withHeaders($this->headers())->postJson($url, $body)->assertForbidden();

        $this->withHeaders($this->headersFor(['fuel:automatic', 'fuel:device:station-1']));
        $this->pump->update(['supports_automatic' => false]);
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors('pump_id');
        $this->pump->update(['supports_automatic' => true]);
        $this->postJson($url, $body)->assertCreated()->assertJsonPath('data.source', 'automatic');
        $this->postJson($url, $body)->assertOk()->assertJsonPath('idempotent_replay', true);
    }

    public function test_v1_operator_login_bootstrap_and_logout_still_work(): void
    {
        $login = $this->postJson(self::API.'/auth/token', [
            'email' => $this->operator->email, 'password' => 'password', 'device_name' => 'Android Fuel',
        ])->assertOk()->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('default_branch_id', $this->branch->id)
            ->assertJsonPath('abilities', ['fuel:read', 'fuel:manual']);

        $this->withToken($login->json('access_token'))->withHeader('X-Blunk-Branch', (string) $this->branch->id);
        $this->getJson(self::API.'/bootstrap')->assertOk()->assertJsonPath('api_version', 'fuel/v1')
            ->assertJsonPath('capabilities.manual_consumption', true)
            ->assertJsonPath('capabilities.automatic_consumption', false)
            ->assertJsonPath('capabilities.configured_pumps', true)
            ->assertJsonPath('capabilities.payments', false)
            ->assertJsonPath('fuel_products.0.id', $this->fuel);

        $this->postJson(self::API.'/auth/logout')->assertOk()->assertJsonPath('revoked', true);
        app('auth')->forgetGuards();
        $this->getJson(self::API.'/bootstrap')->assertUnauthorized();
    }

    public function test_legacy_requests_without_ids_keep_the_original_fingerprint_and_can_replay(): void
    {
        $this->withHeaders($this->headers());
        $body = $this->payload();
        unset($body['pump_id'], $body['nozzle_id']);
        $fingerprint = hash('sha256', json_encode([
            'manual', $this->fuel, 1, 'liters', '2.000', '10.00', null, null, null,
        ], JSON_THROW_ON_ERROR));

        $this->record($body)->assertCreated()->assertJsonPath('data.pump_id', null)->assertJsonPath('data.nozzle_id', null);
        $this->assertDatabaseHas('fuel_dispenses', [
            'source_key' => $body['request_key'], 'request_fingerprint' => $fingerprint,
        ]);
        DB::table('fuel_product_configs')->where('id', $this->fuel)->update(['is_active' => false]);

        $this->record($body)->assertOk()->assertJsonPath('idempotent_replay', true);
        $this->assertDatabaseCount('fuel_dispenses', 1);
    }

    public function test_v2_replay_preserves_history_after_admin_changes_and_conflicts_on_a_different_payload(): void
    {
        $this->withHeaders($this->headers());
        $body = $this->payload();
        $first = $this->record($body)->assertCreated()->assertJsonPath('idempotent_replay', false);

        $this->asAdmin();
        $newFuel = $this->fuel($this->branch, 'Premium');
        $this->put(route('fuel.pumps.nozzles.update', [$this->pump, $this->nozzle]), [
            'number' => 2, 'fuel_product_id' => $newFuel, 'is_active' => false,
        ])->assertSessionHasNoErrors();
        $this->put(route('fuel.pumps.update', $this->pump), [
            'number' => 5, 'name' => 'Renumerado', 'is_active' => false,
        ])->assertSessionHasNoErrors();
        DB::table('fuel_product_configs')->where('id', $this->fuel)->update(['is_active' => false]);

        app('auth')->forgetGuards();
        Permissions::assignDirectPermissions($this->operator, [
            Permissions::FUEL_VIEW, Permissions::FUEL_RECORD_MANUAL,
        ]);
        $this->record($body)->assertOk()->assertJsonPath('idempotent_replay', true)
            ->assertJsonPath('data', $first->json('data'));
        $this->record(array_replace($body, ['value' => '3']))->assertConflict();
        $this->assertDatabaseCount('fuel_dispenses', 1);
        $this->assertDatabaseHas('fuel_dispenses', [
            'nozzle_id' => $this->nozzle->id, 'fuel_product_id' => $this->fuel, 'pump_number' => 1,
        ]);
    }

    public function test_pending_count_matches_listing_and_recording_has_no_economic_side_effects(): void
    {
        $this->withHeaders($this->headers());
        $tables = ['sales', 'sale_payments', 'cash_movements', 'stock_movements', 'fiscal_document_intents'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
        $pending = [];
        for ($i = 0; $i < 5; $i++) {
            $pending[] = $this->record($this->payload())->assertCreated()->json('data.id');
        }
        foreach (['status', 'payment_status', 'invoice_status'] as $column) {
            DB::table('fuel_dispenses')->where('id', array_pop($pending))->update([$column => 'excluded']);
        }

        $this->getJson(self::API.'/pumps')->assertOk()->assertJsonPath('data.0.pending_dispenses_count', 2);
        $this->getJson(self::API."/pumps/{$this->pump->id}/dispenses?status=pending")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $pending[1])
            ->assertJsonPath('data.1.id', $pending[0]);
        $this->getJson(self::API."/pumps/{$this->pump->id}/dispenses")->assertOk()->assertJsonCount(5, 'data');
        foreach ($before as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
    }

    public function test_fuel_amount_and_liters_modes_keep_distinct_authoritative_values(): void
    {
        $this->withHeaders($this->headers());
        $productId = DB::table('fuel_product_configs')->where('id', $this->fuel)->value('product_id');
        Product::query()->findOrFail($productId)->update(['sale_price' => '31.50']);
        $amount = array_replace($this->payload(), [
            'entry_mode' => 'amount', 'value' => '1.00', 'expected_price_per_liter' => '31.50',
        ]);

        $this->record(array_replace($amount, ['expected_price_per_liter' => '30.00']))->assertUnprocessable()
            ->assertJsonValidationErrors('expected_price_per_liter');
        $this->assertDatabaseCount('fuel_dispenses', 0);

        $id = $this->record($amount)->assertCreated()
            ->assertJsonPath('data.liters', '0.032')->assertJsonPath('data.price_per_liter', '31.50')
            ->assertJsonPath('data.total', '1.00')->assertJsonPath('data.entry_mode', 'amount')
            ->assertJsonPath('data.currency', 'GTQ')->assertJsonPath('data.status', 'recorded')
            ->assertJsonPath('data.payment_status', 'unpaid')->assertJsonPath('data.invoice_status', 'not_requested')
            ->json('data.id');
        $this->record($amount)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.total', '1.00')
            ->assertJsonPath('idempotent_replay', true);
        $this->record(array_replace($this->payload(), ['value' => '0.032', 'expected_price_per_liter' => '31.50']))
            ->assertCreated()->assertJsonPath('data.entry_mode', 'liters')->assertJsonPath('data.liters', '0.032')
            ->assertJsonPath('data.total', '1.01');

        $row = DB::table('fuel_dispenses')->where('id', $id)->sole();
        $this->assertSame('0.032', (string) $row->liters);
        $this->assertSame('1.00', (string) $row->total);
        $this->assertSame(2, DB::table('fuel_dispenses')->where('business_id', $this->business->id)->count());
    }

    public function test_database_rejects_cross_scope_links_and_partial_pump_nozzle_pairs(): void
    {
        $otherBranch = $this->branch($this->business, 'Otra');
        $foreign = $this->branch($this->business('foreign'), 'Externa');
        $otherPump = $this->pump($otherBranch);
        $otherFuel = $this->fuel($otherBranch, 'Premium');
        $this->withHeaders($this->headers());
        $id = $this->record($this->payload())->assertCreated()->json('data.id');

        $this->assertConstraintViolation('23503', 'fuel_pumps_branch_scope_fk', fn () =>
            DB::table('fuel_pumps')->where('id', $this->pump->id)->update(['branch_id' => $foreign->id]));
        $this->assertConstraintViolation('23503', 'fuel_nozzles_pump_scope_fk', fn () =>
            DB::table('fuel_pump_nozzles')->where('id', $this->nozzle->id)->update(['pump_id' => $otherPump->id]));
        $this->assertConstraintViolation('23503', 'fuel_nozzles_config_scope_fk', fn () =>
            DB::table('fuel_pump_nozzles')->where('id', $this->nozzle->id)->update(['fuel_product_id' => $otherFuel]));
        $this->assertConstraintViolation('23503', 'fuel_dispenses_pump_scope_fk', fn () =>
            DB::table('fuel_dispenses')->where('id', $id)->update(['pump_id' => $otherPump->id]));
        $this->assertConstraintViolation('23503', 'fuel_dispenses_nozzle_scope_fk', fn () =>
            DB::table('fuel_dispenses')->where('id', $id)->update(['pump_id' => $this->pump($this->branch, 2)->id]));
        $this->assertConstraintViolation('23503', 'fuel_dispenses_nozzle_scope_fk', fn () =>
            DB::table('fuel_pump_nozzles')->where('id', $this->nozzle->id)->delete());
        foreach (['pump_id', 'nozzle_id'] as $column) {
            $this->assertConstraintViolation('23514', 'fuel_dispenses_pump_nozzle_pair', fn () =>
                DB::table('fuel_dispenses')->where('id', $id)->update([$column => null]));
        }
    }

    private function assertConstraintViolation(string $state, string $constraint, callable $write): void
    {
        try {
            DB::transaction(function () use ($state, $constraint, $write): void {
                if ($state === '23503') {
                    DB::statement("SET CONSTRAINTS {$constraint} IMMEDIATE");
                }
                $write();
            });
            $this->fail("Expected {$constraint} to reject the write.");
        } catch (QueryException $exception) {
            $this->assertSame($state, (string) $exception->getCode());
            $this->assertStringContainsString($constraint, $exception->getMessage());
        }
    }

    private function asAdmin(): void
    {
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_MANAGE_PUMPS]);
        $this->actingAs($this->operator, 'web');
    }

    private function headers(Branch ...$extraBranches): array
    {
        return $this->headersFor(['fuel:manual', 'fuel:automatic'], ...$extraBranches);
    }

    private function headersFor(array $abilities, Branch ...$extraBranches): array
    {
        app('auth')->forgetGuards();
        $token = $this->operator->createToken('blunk-fuel:test', [
            'fuel:read', 'fuel:tenant:'.$this->business->id, 'fuel:branch:'.$this->branch->id,
            ...$abilities,
            ...array_map(fn (Branch $branch) => 'fuel:branch:'.$branch->id, $extraBranches),
        ]);
        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Blunk-Branch' => (string) $this->branch->id];
    }

    private function payload(): array
    {
        return [
            'fuel_product_id' => $this->fuel, 'pump_number' => 1, 'pump_id' => $this->pump->id,
            'nozzle_id' => $this->nozzle->id, 'entry_mode' => 'liters', 'value' => '2',
            'expected_price_per_liter' => '10.00', 'request_key' => (string) Str::uuid(),
        ];
    }

    private function record(array $body): TestResponse
    {
        return $this->postJson(self::API.'/dispenses/manual', $body);
    }

    private function business(string $suffix): Business
    {
        return Business::query()->create([
            'name' => "Business {$suffix}", 'slug' => "business-{$suffix}", 'currency' => 'GTQ',
            'country' => 'GT', 'is_active' => true,
        ]);
    }

    private function branch(Business $business, string $name): Branch
    {
        return Branch::query()->create([
            'business_id' => $business->id, 'name' => $name, 'code' => $name, 'is_active' => true, 'fel_country' => 'GT',
        ]);
    }

    private function fuel(Branch $branch, string $name): int
    {
        $product = Product::query()->create([
            'business_id' => $branch->business_id, 'name' => $name, 'sale_price' => 10,
            'cost_price' => 8, 'stock' => 100, 'is_active' => true,
        ]);
        return DB::table('fuel_product_configs')->insertGetId([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id,
            'product_id' => $product->id, 'label' => $name, 'is_active' => true,
        ]);
    }

    private function pump(Branch $branch, int $number = 1): FuelPump
    {
        return FuelPump::query()->create([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'number' => $number,
            'name' => "Surtidor {$number}", 'is_active' => true, 'supports_manual' => true, 'supports_automatic' => true,
        ]);
    }
}
