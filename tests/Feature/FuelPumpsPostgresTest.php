<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\FuelPump;
use App\Models\FuelPumpNozzle;
use App\Models\Product;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FuelPumpsPostgresTest extends TestCase
{
    // Fixtures must be visible to an independent HTTP worker and constraints
    // must be checked at a real commit, outside RefreshDatabase's transaction.
    use DatabaseTruncation;

    protected array $tablesToTruncate = ['businesses', 'personal_access_tokens', 'model_has_permissions'];

    public function test_incremental_migration_preserves_a_v1_row_and_its_replay(): void
    {
        [$business, $branch, $fuel, $headers] = $this->station();
        $migration = require database_path('migrations/2026_11_25_000004_add_fuel_pumps_and_nozzles.php');
        $body = $this->captureBody($fuel);
        $fingerprint = hash('sha256', json_encode(
            ['manual', $fuel, 1, 'liters', '2.000', '10.00', null, null, null],
            JSON_THROW_ON_ERROR,
        ));

        DB::beginTransaction();
        try {
            $migration->down();
            $id = DB::table('fuel_dispenses')->insertGetId([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'fuel_product_id' => $fuel,
                'pump_number' => 1, 'liters' => '2.000', 'unit_price' => '10.00', 'total' => '20.00',
                'entry_mode' => 'liters', 'source' => 'manual', 'source_key' => $body['request_key'],
                'request_fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $migration->up();
            $this->assertDatabaseHas('fuel_dispenses', [
                'id' => $id, 'pump_id' => null, 'nozzle_id' => null, 'request_fingerprint' => $fingerprint,
            ]);
            $this->postJson('/api/fuel/v1/dispenses/manual', $body, $headers)->assertOk()
                ->assertJsonPath('idempotent_replay', true)->assertJsonPath('data.id', $id)
                ->assertJsonPath('data.total', '20.00');
        } finally {
            DB::rollBack();
        }
    }

    public function test_referenced_equipment_cannot_be_deleted_at_commit(): void
    {
        [$business, $branch, $fuel, $headers] = $this->station();
        [$pump, $nozzle] = $this->equipment($business, $branch, $fuel);
        $id = $this->postJson('/api/fuel/v1/dispenses/manual', $this->captureBody($fuel, $pump, $nozzle), $headers)
            ->assertCreated()->json('data.id');

        foreach ([$nozzle, $pump] as $entity) {
            DB::beginTransaction();
            try {
                $entity->delete();
                $this->assertDatabaseMissing($entity->getTable(), ['id' => $entity->id]);
                try {
                    DB::commit();
                    $this->fail('A referenced equipment deletion must fail on commit.');
                } catch (\PDOException $exception) {
                    $this->assertSame('23503', (string) $exception->getCode());
                }
            } finally {
                // Commit failure ends the PostgreSQL transaction, but Laravel's
                // direct commit keeps its transaction level until rollback.
                DB::rollBack();
            }

            $this->assertDatabaseHas($entity->getTable(), ['id' => $entity->id]);
            $this->assertDatabaseHas('fuel_dispenses', ['id' => $id]);
        }
    }

    public function test_tenant_cleanup_can_remove_fuel_rows_in_v1_order_and_cascade_equipment(): void
    {
        [$business, $branch, $fuel, $headers] = $this->station();
        [$pump, $nozzle] = $this->equipment($business, $branch, $fuel);
        $this->postJson('/api/fuel/v1/dispenses/manual', $this->captureBody($fuel, $pump, $nozzle), $headers)
            ->assertCreated();

        // v1's immediate FK restrictions require history before its config.
        DB::transaction(function () use ($business): void {
            DB::table('fuel_dispenses')->where('business_id', $business->id)->delete();
            DB::table('fuel_product_configs')->where('business_id', $business->id)->delete();
            DB::table('businesses')->where('id', $business->id)->delete();
        });

        foreach (['branches', 'fuel_pumps', 'fuel_pump_nozzles', 'fuel_product_configs', 'fuel_dispenses'] as $table) {
            $this->assertDatabaseMissing($table, ['business_id' => $business->id]);
        }
    }

    public function test_blocked_identical_replay_recovers_after_equipment_and_fuel_are_disabled(): void
    {
        [$business, $branch, $fuel, $headers] = $this->station();
        [$pump, $nozzle] = $this->equipment($business, $branch, $fuel);
        $body = $this->captureBody($fuel, $pump, $nozzle);
        $workerName = 'fuel-replay-'.Str::random(12);
        $worker = $this->replayWorker($headers, $body, $workerName);

        try {
            $id = DB::transaction(function () use ($worker, $workerName, $headers, $body, $pump, $nozzle, $fuel): int {
                FuelPump::query()->lockForUpdate()->findOrFail($pump->id);
                $worker->start();
                $this->waitForRowLock($worker, $workerName);

                $id = $this->postJson('/api/fuel/v1/dispenses/manual', $body, $headers)
                    ->assertCreated()->json('data.id');
                $pump->update(['is_active' => false]);
                $nozzle->update(['is_active' => false]);
                DB::table('fuel_product_configs')->where('id', $fuel)->update(['is_active' => false]);

                return $id;
            });

            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $replay = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(200, $replay['status']);
            $this->assertTrue($replay['body']['idempotent_replay']);
            $this->assertSame($id, $replay['body']['data']['id']);
            $this->assertDatabaseCount('fuel_dispenses', 1);
        } finally {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }

    private function replayWorker(array $headers, array $body, string $workerName): Process
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            [$headers, $body, $name] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            \Illuminate\Support\Facades\DB::selectOne("SELECT set_config('application_name', ?, false)", [$name]);
            $request = \Illuminate\Http\Request::create('/api/fuel/v1/dispenses/manual', 'POST', server: [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => $headers['Authorization'],
                'HTTP_X_BLUNK_BRANCH' => $headers['X-Blunk-Branch'],
            ], content: json_encode($body, JSON_THROW_ON_ERROR));
            $response = $kernel->handle($request);
            echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
            $kernel->terminate($request, $response);
            PHP;

        $connection = config('database.connections.pgsql');

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => '',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => $connection['password'],
            'CACHE_STORE' => 'array',
        ], json_encode([$headers, $body, $workerName], JSON_THROW_ON_ERROR), 15);
    }

    private function waitForRowLock(Process $worker, string $workerName): void
    {
        $deadline = microtime(true) + 10;
        do {
            DB::selectOne('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne(
                "SELECT pid FROM pg_stat_activity WHERE application_name = ?
                    AND wait_event_type = 'Lock' AND query LIKE '%fuel_pumps%for update%'",
                [$workerName],
            );
            if ($waiting) {
                return;
            }

            usleep(20_000);
        } while ($worker->isRunning() && microtime(true) < $deadline);

        $this->fail('The replay worker did not wait for the pump row lock. '.$worker->getErrorOutput());
    }

    private function station(): array
    {
        $business = Business::query()->create([
            'name' => 'Estación PostgreSQL', 'slug' => 'fuel-postgres-tests', 'currency' => 'GTQ',
            'country' => 'GT', 'is_active' => true,
        ]);
        $branch = Branch::query()->create([
            'business_id' => $business->id, 'name' => 'Central', 'is_active' => true, 'fel_country' => 'GT',
        ]);
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Regular', 'sale_price' => '10.00', 'is_active' => true,
        ]);
        $fuel = DB::table('fuel_product_configs')->insertGetId([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id,
        ]);
        $operator = User::factory()->create([
            'business_id' => $business->id, 'current_branch_id' => $branch->id,
            'is_active' => true, 'all_branches_access' => true,
        ]);
        Permissions::assignDirectPermissions($operator, [Permissions::FUEL_VIEW, Permissions::FUEL_RECORD_MANUAL]);
        $token = $operator->createToken('blunk-fuel:postgres', [
            'fuel:read', 'fuel:manual', 'fuel:tenant:'.$business->id, 'fuel:branch:'.$branch->id,
        ]);

        return [$business, $branch, $fuel, [
            'Authorization' => 'Bearer '.$token->plainTextToken, 'X-Blunk-Branch' => (string) $branch->id,
        ]];
    }

    private function equipment(Business $business, Branch $branch, int $fuel): array
    {
        $pump = FuelPump::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'number' => 1, 'name' => 'Surtidor',
        ]);
        $nozzle = $pump->nozzles()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'number' => 1, 'fuel_product_id' => $fuel,
        ]);

        return [$pump, $nozzle];
    }

    private function captureBody(int $fuel, ?FuelPump $pump = null, ?FuelPumpNozzle $nozzle = null): array
    {
        $body = [
            'fuel_product_id' => $fuel, 'pump_number' => 1, 'entry_mode' => 'liters',
            'value' => '2.000', 'expected_price_per_liter' => '10.00', 'request_key' => (string) Str::uuid(),
        ];

        return $pump ? $body + ['pump_id' => $pump->id, 'nozzle_id' => $nozzle->id] : $body;
    }
}
