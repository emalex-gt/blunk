<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\User;
use App\Support\FuelTerminalAccess;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FuelHttpWorker;
use Tests\TestCase;

class FuelTerminalPairingPostgresTest extends TestCase
{
    use DatabaseTruncation;

    protected array $tablesToTruncate = ['businesses', 'personal_access_tokens', 'model_has_permissions'];

    public function test_independent_concurrent_requests_cannot_both_claim_a_pairing_code(): void
    {
        $business = Business::query()->create([
            'slug' => 'terminal-concurrent', 'name' => 'Estación', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true,
        ]);
        $branch = Branch::query()->create(['business_id' => $business->id, 'name' => 'Central', 'is_active' => true]);
        $operator = User::factory()->create(['business_id' => $business->id, 'is_active' => true, 'all_branches_access' => true]);
        Permissions::assignDirectPermissions($operator, [Permissions::FUEL_VIEW]);
        $token = $operator->createToken('blunk-fuel:test', [
            'fuel:read', 'fuel:tenant:'.$business->id, 'fuel:branch:'.$branch->id,
        ]);

        $code = bin2hex(random_bytes(6));
        $terminalId = DB::table('fuel_terminals')->insertGetId([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'name' => 'Caja',
            'pairing_hash' => FuelTerminalAccess::pairingHash($code), 'pairing_expires_at' => now()->addMinutes(5),
        ]);
        $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'X-Blunk-Branch' => (string) $branch->id];
        $name = 'fuel-terminal-pair-'.Str::random(10);
        $url = '/api/fuel/v1/terminals/pair';
        $body = ['code' => $code];
        $worker = FuelHttpWorker::create($url, $headers, $body, $name);

        try {
            $credential = DB::transaction(function () use ($terminalId, $worker, $name, $headers, $url, $body): string {
                DB::table('fuel_terminals')->where('id', $terminalId)->lockForUpdate()->first();
                $worker->start();
                FuelHttpWorker::waitForLock($worker, $name, 'fuel_terminals');

                return $this->postJson($url, $body, $headers)->assertOk()->json('data.credential');
            });

            $loser = FuelHttpWorker::response($worker);
            $this->assertSame(422, $loser['status']);
            $this->assertArrayHasKey('code', $loser['body']['errors']);
            $this->assertArrayNotHasKey('data', $loser['body']);
            $this->assertDatabaseHas('fuel_terminals', [
                'id' => $terminalId, 'pairing_hash' => null, 'credential_hash' => hash('sha256', $credential),
            ]);
            $this->getJson('/api/fuel/v1/terminals/current', $headers + ['X-Blunk-Terminal' => $credential])
                ->assertOk()->assertJsonPath('data.id', $terminalId);
        } finally {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
}
