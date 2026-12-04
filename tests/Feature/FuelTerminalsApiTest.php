<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\FuelPump;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FuelTerminalsApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/fuel/v1';
    private Business $business;
    private Branch $branch;
    private User $operator;
    private FuelPump $pump;
    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = $this->business('fuel-terminal');
        $this->branch = $this->branch($this->business, 'Central');
        $this->operator = User::factory()->create([
            'business_id' => $this->business->id, 'current_branch_id' => $this->branch->id,
            'is_active' => true, 'all_branches_access' => false,
        ]);
        $this->grantBranch($this->branch);
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_VIEW]);
        $this->pump = $this->pump($this->branch);
    }

    public function test_admin_permission_must_be_explicit_and_assignment_is_scoped_to_the_branch(): void
    {
        Permissions::syncDefaults();
        $this->actingAs($this->operator)->get('/fuel/terminals')->assertForbidden();
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_VIEW, 'fuel.manage_terminals']);
        $this->withoutVite()->get('/fuel/terminals')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Fuel/Terminals')
                ->where('branches.0.id', $this->branch->id)->has('terminals', 0));

        $other = $this->branch($this->business, 'Otra');
        $foreign = $this->branch($this->business('foreign-terminal'), 'Externa');
        $this->post('/fuel/terminals', ['name' => 'Caja', 'branch_id' => $other->id, 'pump_ids' => []])
            ->assertSessionHasErrors('branch_id');
        $this->post('/fuel/terminals', ['name' => 'Caja', 'branch_id' => $this->branch->id, 'pump_ids' => [$this->pump($foreign)->id]])
            ->assertSessionHasErrors('pump_ids');
        $id = $this->createTerminal();
        $this->assertDatabaseHas('fuel_terminal_pumps', ['terminal_id' => $id, 'pump_id' => $this->pump->id]);
    }

    public function test_pairing_is_scoped_consumed_once_and_requires_a_separate_credential(): void
    {
        $id = $this->createTerminal();
        $this->armPairing($id);
        $code = $this->code;
        $this->assertDatabaseMissing('fuel_terminals', ['id' => $id, 'pairing_hash' => $code]);
        $headers = $this->apiHeaders();
        $this->postJson(self::API.'/terminals/pair', ['code' => $code], $headers)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.terminal.id', $id)->assertJsonPath('data.terminal.pump_ids', [$this->pump->id]);
        $this->postJson(self::API.'/terminals/pair', ['code' => $code], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->getJson(self::API.'/terminals/current', $headers + ['X-Blunk-Terminal-Id' => (string) $id])->assertForbidden();
        $this->getJson(self::API.'/bootstrap', $headers)->assertOk()
            ->assertJsonPath('capabilities.terminal_pairing', true)->assertJsonPath('capabilities.payments', false);
        $this->assertDatabaseHas('fuel_terminals', ['id' => $id, 'pairing_hash' => null]);
    }

    public function test_rotation_revocation_and_pairing_again_invalidate_old_credentials(): void
    {
        $id = $this->createTerminal();
        $this->armPairing($id);
        $headers = $this->apiHeaders();
        $credential = $this->pair($headers);
        $this->assertDatabaseMissing('fuel_terminals', ['id' => $id, 'credential_hash' => $credential]);
        $old = $headers + ['X-Blunk-Terminal' => $credential];
        $this->getJson(self::API.'/terminals/current', $old)->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonMissingPath('data.credential_hash')->assertJsonMissingPath('data.credential');

        $rotated = $this->postJson(self::API.'/terminals/refresh', [], $old)->assertOk()->json('data.credential');
        $this->assertNotSame($credential, $rotated);
        $this->getJson(self::API.'/terminals/current', $old)->assertForbidden();
        $fresh = $headers + ['X-Blunk-Terminal' => $rotated];
        $this->getJson(self::API.'/terminals/current', $fresh)->assertOk();

        $this->asAdmin();
        $this->post("/fuel/terminals/{$id}/revoke")->assertRedirect()->assertSessionHas('success');
        $headers = $this->apiHeaders();
        $this->getJson(self::API.'/terminals/current', $headers + ['X-Blunk-Terminal' => $rotated])->assertForbidden();
        $this->asAdmin()->postJson("/fuel/terminals/{$id}/pairing-code")->assertOk();
        $this->assertDatabaseHas('fuel_terminals', ['id' => $id, 'credential_hash' => null, 'revoked_at' => null]);
    }

    public function test_expired_code_and_expired_credential_fail_closed(): void
    {
        $id = $this->createTerminal();
        $this->armPairing($id);
        $this->travel(6)->minutes();
        $headers = $this->apiHeaders();
        $this->postJson(self::API.'/terminals/pair', ['code' => $this->code], $headers)->assertUnprocessable();
        $this->armPairing($id);
        $headers = $this->apiHeaders();
        $credential = $this->pair($headers);
        $this->travel(31)->days();
        $headers = $this->apiHeaders() + ['X-Blunk-Terminal' => $credential];
        $this->getJson(self::API.'/terminals/current', $headers)->assertForbidden();
        $this->postJson(self::API.'/terminals/refresh', [], $headers)->assertForbidden();
    }

    public function test_wrong_branch_tenant_and_operator_cannot_use_pairing_or_terminal_credentials(): void
    {
        $another = $this->branch($this->business, 'Otra');
        $this->grantBranch($another);
        $id = $this->createTerminal();
        $this->armPairing($id);

        $otherBranch = $this->apiHeaders($another);
        $this->postJson(self::API.'/terminals/pair', ['code' => $this->code], $otherBranch)->assertUnprocessable();
        $correct = $this->apiHeaders();
        $credential = $this->pair($correct);
        $this->getJson(self::API.'/terminals/current', $this->apiHeaders($another) + ['X-Blunk-Terminal' => $credential])->assertForbidden();

        $foreign = $this->business('other-terminal');
        $branch = $this->branch($foreign, 'Foreign');
        $user = User::factory()->create(['business_id' => $foreign->id, 'is_active' => true, 'all_branches_access' => true]);
        Permissions::assignDirectPermissions($user, [Permissions::FUEL_VIEW]);
        $this->getJson(self::API.'/terminals/current', $this->apiHeaders($branch, $user) + ['X-Blunk-Terminal' => $credential])->assertForbidden();

        Permissions::assignDirectPermissions($this->operator, []);
        $this->getJson(self::API.'/terminals/current', $this->apiHeaders() + ['X-Blunk-Terminal' => $credential])->assertForbidden();
    }

    public function test_moving_a_terminal_revokes_its_credential_and_limits_pumps_to_the_new_branch(): void
    {
        $next = $this->branch($this->business, 'Siguiente');
        $this->grantBranch($next);
        $nextPump = $this->pump($next);
        FuelPump::query()->create([
            'business_id' => $this->business->id, 'branch_id' => $next->id, 'number' => 2, 'name' => 'Sin asignar',
        ]);
        $id = $this->createTerminal();
        $this->armPairing($id);
        $headers = $this->apiHeaders();
        $credential = $this->pair($headers);

        $this->asAdmin()->put("/fuel/terminals/{$id}", [
            'name' => 'Caja móvil', 'branch_id' => $next->id, 'pump_ids' => [$nextPump->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('fuel_terminal_pumps', ['terminal_id' => $id, 'pump_id' => $this->pump->id]);
        $this->assertDatabaseHas('fuel_terminal_pumps', ['terminal_id' => $id, 'pump_id' => $nextPump->id]);
        $this->getJson(self::API.'/terminals/current', $this->apiHeaders() + ['X-Blunk-Terminal' => $credential])->assertForbidden();
        $this->armPairing($id);
        $headers = $this->apiHeaders($next);
        $current = $headers + ['X-Blunk-Terminal' => $this->pair($headers)];
        $this->getJson(self::API.'/terminals/current', $current)->assertOk()->assertJsonPath('data.pump_ids', [$nextPump->id]);
        $nextPump->update(['is_active' => false]);
        $this->getJson(self::API.'/terminals/current', $current)->assertOk()->assertJsonPath('data.pump_ids', []);
    }

    private function business(string $slug): Business
    {
        return Business::query()->create(['slug' => $slug, 'name' => $slug, 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
    }

    private function branch(Business $business, string $name): Branch
    {
        return Branch::query()->create(['business_id' => $business->id, 'name' => $name, 'is_active' => true]);
    }

    private function grantBranch(Branch $branch): void
    {
        $this->operator->branchAccesses()->create(['business_id' => $this->business->id, 'branch_id' => $branch->id]);
    }

    private function pump(Branch $branch): FuelPump
    {
        return FuelPump::query()->create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'number' => 1, 'name' => 'Isla']);
    }

    private function createTerminal(): int
    {
        $this->asAdmin()->post('/fuel/terminals', [
            'name' => 'Caja de estación', 'branch_id' => $this->branch->id, 'pump_ids' => [$this->pump->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('fuel_terminals')->where('business_id', $this->business->id)->value('id');
    }

    private function armPairing(int $id): void
    {
        $this->code = $this->asAdmin()->postJson("/fuel/terminals/{$id}/pairing-code")->assertOk()
            ->assertJsonMissingPath('data.credential')->json('data.code');
    }

    private function pair(array $headers): string
    {
        return $this->postJson(self::API.'/terminals/pair', ['code' => $this->code], $headers)
            ->assertOk()->json('data.credential');
    }

    private function asAdmin(): self
    {
        Permissions::assignDirectPermissions($this->operator, [Permissions::FUEL_VIEW, 'fuel.manage_terminals']);

        return $this->actingAs($this->operator, 'web');
    }

    private function apiHeaders(?Branch $branch = null, ?User $operator = null): array
    {
        app('auth')->forgetGuards();
        $branch ??= $this->branch;
        $operator ??= $this->operator;
        $token = $operator->createToken('blunk-fuel:test', [
            'fuel:read', 'fuel:tenant:'.$operator->business_id, 'fuel:branch:'.$branch->id,
        ]);

        return ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Blunk-Branch' => (string) $branch->id];
    }
}
