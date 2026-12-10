<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\ManualBillingAdjustment;
use App\Models\ManualBillingControl;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantModule;
use App\Models\User;
use App\Services\ManualBillingControlService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManualBillingConcurrencyTest extends TestCase
{
    private const CONTENDER = 'manual_billing_contender';

    private ?string $schema = null;

    private string $primary;

    private array $originalConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->primary = DB::getDefaultConnection();
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame(0, DB::transactionLevel());

        $this->originalConfig = config("database.connections.{$this->primary}");
        $schema = 'manual_billing_race_'.bin2hex(random_bytes(8));
        DB::statement('CREATE SCHEMA "'.$schema.'"');
        $this->schema = $schema;
        $connection = array_replace($this->originalConfig, ['search_path' => $schema]);
        config([
            "database.connections.{$this->primary}" => $connection,
            'database.connections.'.self::CONTENDER => $connection,
        ]);
        DB::purge($this->primary);
        $backend = DB::selectOne('SELECT current_schema() AS schema, pg_backend_pid() AS pid');
        $this->assertSame($schema, $backend->schema);
        $this->onContender(function () use ($schema, $backend): void {
            $other = DB::selectOne('SELECT current_schema() AS schema, pg_backend_pid() AS pid');
            $this->assertSame($schema, $other->schema);
            $this->assertNotSame($backend->pid, $other->pid);
        });

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->withoutExceptionHandling([ValidationException::class]);
        Permissions::syncDefaults();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->schema !== null) {
                DB::setDefaultConnection($this->primary);
                DB::purge(self::CONTENDER);
                DB::purge($this->primary);
                config(["database.connections.{$this->primary}" => $this->originalConfig]);
                DB::statement('DROP SCHEMA "'.$this->schema.'" CASCADE');
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_reversals_with_distinct_keys_make_only_one_compensation(): void
    {
        [$business, $branch, $winner, $contender, $product, $stock] = $this->tenant();
        DB::table('manual_billing_inventory_openings')->insert([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'quantity' => '7.0000',
            'effective_at' => now()->subDay(),
            'reason' => 'Apertura para prueba de concurrencia',
            'created_by' => $winner->id,
            'created_at' => now(),
        ]);
        $this->actingAs($winner)->postJson(route('manual-billing.adjust'), [
            'product_id' => $product->id,
            'quantity' => '3.1250',
            'reason' => 'Ajuste de control para la prueba',
            'idempotency_key' => 'manual-race-original',
        ])->assertRedirect();
        $original = ManualBillingAdjustment::query()->sole();
        $url = route('manual-billing.adjustments.reverse', $original);
        $first = ['reason' => 'Reversión confirmada', 'idempotency_key' => 'manual-race-reversal-first'];
        $second = ['reason' => 'Reversión concurrente', 'idempotency_key' => 'manual-race-reversal-second'];
        $reverse = fn () => $this->actingAs($contender)->postJson($url, $second);

        DB::transaction(function () use ($original, $winner, $url, $first, $reverse): void {
            $this->actingAs($winner)->postJson($url, $first)->assertRedirect();
            $this->assertDatabaseHas('manual_billing_adjustments', ['reversal_of_id' => $original->id]);
            $this->expectLockTimeout($reverse, 'manual_billing_adjustments');
        });

        $this->onContender($reverse)->assertUnprocessable()->assertJsonValidationErrors('adjustment');
        $reversal = ManualBillingAdjustment::query()->where('reversal_of_id', $original->id)->sole();
        $this->assertSame($first['idempotency_key'], $reversal->idempotency_key);
        $this->assertSame($winner->id, $reversal->created_by);
        $this->assertSame('-3.1250', $reversal->quantity);
        $this->assertSame('3.1250', $original->refresh()->quantity);
        $this->assertSame('7.0000', $stock->refresh()->stock);

        $attributes = $reversal->getAttributes();
        $this->travel(1)->minutes();
        $this->actingAs($winner)->postJson($url, $first)->assertRedirect();
        $this->assertSame($attributes, $reversal->refresh()->getAttributes());
        $this->assertDatabaseCount('manual_billing_adjustments', 2);
    }

    public function test_contradictory_resolutions_wait_and_keep_the_first_decision(): void
    {
        [$business, $branch, $winner, $contender, $product] = $this->tenant();
        [, $control] = $this->captureControl($business, $branch, $winner, $product);
        $url = route('manual-billing.resolve', $control);
        $first = ['status' => 'not_invoiced', 'reason' => 'Motivo de la primera resolución'];
        $confirm = fn () => $this->actingAs($contender)->postJson($url, ['status' => 'confirmed']);

        DB::transaction(function () use ($winner, $url, $first, $confirm): void {
            $this->actingAs($winner)->postJson($url, $first)->assertRedirect();
            $this->expectLockTimeout($confirm, 'sales');
        });

        $attributes = $control->refresh()->getAttributes();
        $this->onContender($confirm)->assertUnprocessable()->assertJsonValidationErrors('control');
        $this->assertSame($attributes, $control->refresh()->getAttributes());
        $this->assertSame('not_invoiced', $control->status);
        $this->assertSame($first['reason'], $control->reason);
        $this->assertSame($winner->id, $control->resolved_by);
        $this->assertNotNull($control->resolved_at);

        $this->travel(1)->minutes();
        $this->actingAs($winner)->postJson($url, $first)->assertRedirect();
        $this->assertSame($attributes, $control->refresh()->getAttributes());
    }

    public function test_concurrent_web_openings_wait_and_cannot_overwrite_the_first_opening(): void
    {
        [, $branch, $winner, $contender, $product, $stock] = $this->tenant();
        $url = route('manual-billing.inventory.open');
        $first = ['product_id' => $product->id, 'quantity' => '4.1250', 'reason' => 'Conteo del responsable'];
        $second = fn () => $this->actingAs($contender)->postJson($url, array_replace($first, ['quantity' => '7.0000']));
        DB::transaction(function () use ($url, $first, $winner, $second): void {
            $this->actingAs($winner)->postJson($url, $first)->assertRedirect();
            $this->expectLockTimeout($second, 'branches');
        });

        $this->onContender($second)->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->assertDatabaseHas('manual_billing_inventory_openings', [
            'branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => '4.1250', 'created_by' => $winner->id,
        ]);
        $this->assertDatabaseCount('manual_billing_inventory_openings', 1);
        $this->assertSame('7.0000', $stock->fresh()->stock);
    }

    public function test_resolution_waits_for_a_sale_cancellation_then_keeps_the_control_cancelled(): void
    {
        [$business, $branch, $winner, $contender, $product, $stock] = $this->tenant();
        [$sale, $control] = $this->captureControl($business, $branch, $winner, $product);
        $confirm = fn () => $this->actingAs($contender)->postJson(route('manual-billing.resolve', $control), [
            'status' => 'confirmed',
        ]);

        DB::transaction(function () use ($sale, $winner, $confirm): void {
            $this->actingAs($winner)->postJson(route('sales.cancel', $sale), [
                'idempotency_key' => 'manual-race-sale-cancel',
                'reason' => 'Anulación comercial de prueba',
            ])->assertRedirect(route('sales.show', $sale));
            $this->expectLockTimeout($confirm, 'sales');
        });

        $attributes = $control->refresh()->getAttributes();
        $this->onContender($confirm)->assertUnprocessable()->assertJsonValidationErrors('control');
        $this->assertSame('cancelled', $sale->refresh()->status);
        $this->assertSame('cancelled', $control->refresh()->status);
        $this->assertSame($attributes, $control->getAttributes());
        $this->assertSame('8.0000', $stock->refresh()->stock);
    }

    private function onContender(callable $operation): mixed
    {
        return DB::usingConnection(self::CONTENDER, function () use ($operation) {
            DB::statement("SET lock_timeout TO '200ms'");
            DB::statement("SET statement_timeout TO '4s'");

            return $operation();
        });
    }

    private function expectLockTimeout(callable $operation, string $table): void
    {
        try {
            $this->onContender($operation);
            $this->fail('La segunda conexión debía esperar el bloqueo antes de que la primera confirmara.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->errorInfo[0]);
            $this->assertStringContainsString('from "'.$table.'"', strtolower($exception->getSql()));
            $this->assertMatchesRegularExpression('/for update\b/i', $exception->getSql());
        }
    }

    /** @return array{Business, Branch, User, User, Product, ProductBranchStock} */
    private function tenant(): array
    {
        $business = Business::query()->create([
            'name' => 'Facturación manual concurrente',
            'slug' => 'control-'.bin2hex(random_bytes(4)),
            'country' => 'GT',
            'currency' => 'GTQ',
            'is_active' => true,
        ]);
        $business->tenantSetting()->create(['manual_billing_control_enabled' => true, 'allow_receipts' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'pos', 'is_enabled' => true]);
        $branch = BranchInventory::defaultBranch($business->id);
        $ownerAttributes = [
            'business_id' => $business->id, 'current_branch_id' => $branch->id, 'role' => 'owner', 'is_active' => true,
        ];
        $winner = User::factory()->create($ownerAttributes);
        $contender = User::factory()->create($ownerAttributes);
        Permissions::assignRole($winner, 'owner');
        Permissions::assignRole($contender, 'owner');
        foreach ([$winner, $contender] as $operator) {
            $operator->branchAccesses()->create(['business_id' => $business->id, 'branch_id' => $branch->id]);
        }
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Producto con control',
            'sale_price' => '10.00', 'cost_price' => '5.00', 'stock' => '7.0000', 'is_active' => true,
            'requires_manual_billing_control' => true, 'allow_decimal_quantity' => true,
        ]);
        $stock = ProductBranchStock::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => '7.0000',
        ]);

        return [$business, $branch, $winner, $contender, $product, $stock];
    }

    /** @return array{Sale, ManualBillingControl} */
    private function captureControl(Business $business, Branch $branch, User $owner, Product $product): array
    {
        $sale = Sale::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'created_by' => $owner->id,
            'business_number' => 1, 'document_type' => 'receipt', 'status' => 'completed',
            'payment_method' => 'card', 'payment_status' => 'paid', 'total' => '10.00', 'amount_paid' => '10.00',
        ]);
        $sale->items()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => '1.0000', 'unit_price' => '10.00', 'unit_cost' => '5.00', 'total' => '10.00',
            'total_cost' => '5.00', 'profit_amount' => '5.00',
        ]);
        $sale->payments()->create(['business_id' => $business->id, 'method' => 'card', 'amount' => '10.00']);
        $control = app(ManualBillingControlService::class)->capture($sale);
        $this->assertNotNull($control);

        return [$sale, $control];
    }
}
