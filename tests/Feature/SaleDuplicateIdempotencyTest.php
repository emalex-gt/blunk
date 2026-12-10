<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\Customer;
use App\Models\ElectronicDocument;
use App\Models\FiscalDocumentIntent;
use App\Models\OperationIdempotencyKey;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\ProductPrice;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\TenantFelPhrase;
use App\Models\TenantFelSetting;
use App\Models\TenantModule;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\BranchInventory;
use App\Support\IdempotencyService;
use App\Support\Permissions;
use App\Services\Fel\FelException;
use App\Services\Fel\FelProviderRejectedException;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class SaleDuplicateIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        Permissions::syncDefaults();
    }

    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } finally {
            parent::tearDown();
        }
    }

    public function test_first_sale_request_with_idempotency_key_creates_sale(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, 'idem-sale-1'))
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $sale = Sale::query()->firstOrFail();

        $this->assertSame(1, Sale::query()->count());
        $this->assertDatabaseHas('operation_idempotency_keys', [
            'business_id' => $business->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => 'idem-sale-1',
            'status' => 'completed',
            'result_type' => 'sale',
            'result_id' => $sale->id,
        ]);
    }

    public function test_repeated_same_idempotency_key_returns_existing_sale_without_stock_or_cash_duplicate(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-sale-repeat');

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, Sale::query()->count());
        $this->assertSame(1, SaleItem::query()->count());
        $this->assertSame(1, SalePayment::query()->count());
        $this->assertSame(1, CashMovement::query()->where('type', 'sale_cash')->count());
        $this->assertSame(1, StockMovement::query()->where('type', 'sale')->count());
        $this->assertSame(4.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
    }

    public function test_same_idempotency_key_with_different_payload_returns_conflict(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-sale-conflict');

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $changedPayload = $payload;
        $changedPayload['items'][0]['quantity'] = 2;
        $changedPayload['payments'][0]['amount'] = 200;

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $changedPayload)
            ->assertStatus(409);

        $this->assertSame(1, Sale::query()->count());
        $this->assertSame(4.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
    }

    public function test_pre_line_discount_hash_replays_only_equivalent_integral_sales(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business);
        $product->update(['allow_decimal_quantity' => true]);
        $otherProduct = $this->product($business);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-before-line-discounts');
        array_unshift($payload['items'], ['product_id' => $otherProduct->id, 'quantity' => 1]);
        $payload['payments'][0]['amount'] = 200;
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();
        $record = OperationIdempotencyKey::query()->sole();
        $canonical = $this->expectedSaleIdempotencyPayload($payload, $record->branch_id, $business->id, $user->id);
        $this->assertSame(IdempotencyService::requestHash($canonical), $record->request_hash);
        $archivedHash = IdempotencyService::requestHash($this->preLineDiscountPayload($payload, $record->branch_id, $business->id, $user->id));
        $record->update(['request_hash' => $archivedHash]);

        $equivalent = $payload;
        $equivalent['items'] = array_reverse($equivalent['items']);
        $equivalent['items'][0]['quantity'] = '1.0000';
        $equivalent['items'][0]['line_discount_amount'] = 0;
        $this->post(route('sales.store'), $equivalent)->assertSessionHasNoErrors();

        foreach ([
            ['quantity' => '1.0001'], ['unit_price' => 101],
            ['line_discount_amount' => 1, 'line_discount_reason' => 'Cambio'],
            ['line_discount_reason' => 'Cambio sin importe'],
        ] as $changes) {
            $changed = $payload;
            $changed['items'][0] = array_replace($payload['items'][0], $changes);
            $this->post(route('sales.store'), $changed)->assertConflict();
        }
        $changed = $payload;
        $changed['payments'][0]['reference'] = 'Nueva referencia';
        $this->post(route('sales.store'), $changed)->assertConflict();
        $this->assertSame($archivedHash, $record->fresh()->request_hash);
        $this->assertSame(1, (int) $record->fresh()->replay_count);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_json_checkout_requires_opt_in_and_recovers_a_lost_receipt_response_without_reposting_effects(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-json-receipt');
        $headers = ['X-POS-Checkout' => '1'];
        config(['pos.json_checkout' => true]);
        $this->actingAs($user)->postJson(route('sales.store'), $payload, $headers)->assertOk()
            ->assertJsonPath('status', 'finalized')->assertJsonPath('replayed', false);
        $sale = Sale::query()->sole();
        $branchId = $sale->branch_id;
        $this->assertTrue(Permissions::userHas($user, Permissions::POS_SELL));
        $this->assertFalse(app(\App\Services\BranchAccessService::class)->canAccessBranch($user, $branchId, $business->id));

        $this->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $branchId, 'idempotency_key' => $payload['idempotency_key'],
        ]))->assertOk()->assertJsonPath('status', 'finalized')->assertJsonPath('sale_id', $sale->id);
        $this->postJson(route('sales.store'), $payload, $headers)->assertOk()
            ->assertJsonPath('status', 'finalized')->assertJsonPath('sale_id', $sale->id)
            ->assertJsonPath('replayed', true)->assertJsonPath('print_url', route('sales.receipt', $sale));

        $changed = $payload;
        $changed['payments'][0]['amount'] = 101;
        $this->postJson(route('sales.store'), $changed, $headers)->assertConflict()
            ->assertJsonPath('kind', 'payload_mismatch')->assertJsonMissingPath('print_url');
        $this->postJson(route('sales.store'), [...$payload, 'payments' => []], $headers)->assertAccepted()
            ->assertJsonPath('status', 'verification_required')->assertJsonValidationErrors('payments')
            ->assertJsonMissingPath('safe_to_edit')->assertJsonMissingPath('print_url');
        $this->postJson(route('sales.store'), [...$payload, 'idempotency_key' => 'unused-pos-key', 'payments' => []], $headers)
            ->assertUnprocessable()->assertJsonPath('status', 'validation_failed')->assertJsonPath('safe_to_edit', true)
            ->assertJsonValidationErrors('payments');
        [$foreignBusiness, $foreignCashier] = $this->tenant();
        $this->postJson(route('sales.store'), $payload + ['branch_id' => BranchInventory::defaultBranchForBusiness($foreignBusiness)->id], $headers)
            ->assertAccepted()->assertJsonPath('status', 'verification_required')->assertJsonValidationErrors('branch_id')->assertJsonMissingPath('print_url');
        config(['pos.json_checkout' => false]);
        $this->postJson(route('sales.store'), $payload, $headers)->assertRedirect(route('sales.create'))->assertSessionHas('receipt_sale_id', $sale->id);
        config(['pos.json_checkout' => true]);
        $this->actingAs($foreignCashier)->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $branchId, 'idempotency_key' => $payload['idempotency_key'],
        ]))->assertNotFound();
        $noCheckout = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($noCheckout, 'pre_seller');
        $this->actingAs($noCheckout)->postJson(route('sales.store'), $payload, $headers)->assertForbidden();
        $statusUrl = route('operation-drafts.pos-sale-status', ['branch_id' => $branchId, 'idempotency_key' => $payload['idempotency_key']]);
        $this->getJson($statusUrl)->assertForbidden();
        $otherCashier = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($otherCashier, 'cashier');
        $this->actingAs($otherCashier)->getJson($statusUrl)->assertOk()->assertJsonPath('status', 'not_found')->assertJsonMissingPath('sale_id');
        $otherBranch = \App\Models\Branch::query()->create(['business_id' => $business->id, 'name' => 'Otra sucursal', 'code' => 'NORTH', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $business->tenantSetting()->update(['use_branches' => true]);
        app(\App\Services\BranchAccessService::class)->replaceAccess($user, false, [$branchId, $otherBranch->id], $otherBranch->id);
        $this->actingAs($user->fresh())->withSession(['active_branch_id' => $otherBranch->id])
            ->postJson(route('sales.store'), $payload, $headers)->assertAccepted()
            ->assertJsonPath('status', 'verification_required')->assertJsonMissingPath('safe_to_edit')->assertJsonMissingPath('print_url');
        app(\App\Services\BranchAccessService::class)->replaceAccess($user, false, [$branchId], $branchId);
        $this->actingAs($user->fresh())->withSession(['active_branch_id' => $branchId])->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $otherBranch->id, 'idempotency_key' => $payload['idempotency_key'],
        ]))->assertForbidden();
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('receipt_url', route('sales.receipt', $sale));
        Permissions::assignRole($user, 'pre_seller');
        Permissions::assignDirectPermissions($user, [Permissions::POS_SELL]);
        $this->actingAs($user->fresh())->getJson($statusUrl)->assertOk()->assertJsonPath('status', 'finalized')->assertJsonPath('receipt_url', null);
        $this->postJson(route('sales.store'), $payload, $headers)->assertOk()
            ->assertJsonPath('status', 'finalized')->assertJsonPath('print_url', null)->assertJsonPath('replayed', true);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_json_checkout_with_a_running_key_cannot_release_an_uncommitted_operation(): void
    {
        config(['pos.json_checkout' => true]);
        [$business, $user] = $this->tenant();
        $product = $this->product($business);
        $payload = $this->salePayload($product, 'json-pos-in-flight') + [
            'branch_id' => BranchInventory::defaultBranch($business->id)->id,
            'checkout_context' => ['business_id' => $business->id, 'user_id' => $user->id],
            'checkout_expected_total' => '100.00',
        ];
        $payload['payments'] = [];
        $headers = ['X-POS-Checkout' => '1', 'X-POS-Checkout-Sealed' => '1'];
        $this->actingAs($user)->postJson(route('sales.checkout.prepare'), $payload, $headers)->assertNoContent();
        config(['pos.json_checkout' => false]);
        $lock = "pos-checkout:{$business->id}:{$user->id}:{$payload['idempotency_key']}";
        config(['database.connections.pos_checkout_peer' => config('database.connections.'.DB::getDefaultConnection())]);
        $peer = DB::connection('pos_checkout_peer');
        try {
            $peer->selectOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
            $this->actingAs($user)->postJson(route('sales.store'), $payload, $headers)->assertConflict()
                ->assertJsonPath('kind', 'processing')->assertJsonMissingPath('safe_to_edit');
            $this->getJson(route('operation-drafts.pos-sale-status', [
                'branch_id' => $payload['branch_id'], 'idempotency_key' => $payload['idempotency_key'],
            ]))->assertOk()->assertJsonPath('status', 'not_found')->assertJsonMissingPath('safe_to_edit');
        } finally {
            DB::purge('pos_checkout_peer');
        }
        $this->postJson(route('sales.store'), $payload, $headers)->assertUnprocessable()->assertJsonPath('safe_to_edit', true);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_recovery_reuses_prepared_bytes_after_session_loss_and_checkout_is_disabled(): void
    {
        config(['pos.json_checkout' => true]);
        [$business, $user] = $this->tenant();
        $product = $this->product($business);
        $branch = BranchInventory::defaultBranch($business->id);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'pos-prepared-recovery-key') + [
            'branch_id' => $branch->id, 'checkout_expected_total' => '100.00',
            'checkout_context' => ['business_id' => $business->id, 'user_id' => $user->id],
        ];
        $payload['items'][0]['unit_price'] = 100;
        $headers = ['X-POS-Checkout' => '1', 'X-POS-Checkout-Sealed' => '1'];
        $prepare = route('sales.checkout.prepare');
        $submit = route('sales.store');
        $status = route('operation-drafts.pos-sale-status', [
            'branch_id' => $branch->id, 'idempotency_key' => $payload['idempotency_key'],
        ]);
        $this->actingAs($user)->postJson($prepare, $payload, $headers)->assertNoContent();
        $this->getJson($status)->assertJsonPath('status', 'not_found');
        $this->assertDatabaseCount('sales', 0);

        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->postJson($submit, $payload, $headers)->assertUnauthorized();
        config(['pos.json_checkout' => false]);
        $this->actingAs($user)->post($submit, $payload)->assertConflict();
        $this->postJson($prepare, $payload, $headers)->assertNoContent();
        $mutated = $payload;
        $mutated['items'][0]['quantity'] = 2;
        $this->postJson($prepare, $mutated, $headers)->assertConflict()->assertJsonPath('kind', 'payload_mismatch');
        $this->postJson($submit, $mutated, $headers)->assertConflict()->assertJsonPath('kind', 'payload_mismatch');

        $peer = User::factory()->create(['business_id' => $business->id, 'is_active' => true]);
        Permissions::assignRole($peer, 'cashier');
        $this->actingAs($peer)->postJson($submit, $payload, $headers)->assertForbidden();
        [, $foreign] = $this->tenant();
        $this->actingAs($foreign)->postJson($submit, $payload, $headers)->assertForbidden();
        $this->assertDatabaseCount('sales', 0);

        $this->actingAs($user)->postJson($submit, $payload, $headers)->assertOk()->assertJsonPath('replayed', false);
        $sale = Sale::query()->sole();
        $this->getJson($status)->assertJsonPath('status', 'finalized')->assertJsonPath('sale_id', $sale->id);
        $this->postJson($submit, $payload, $headers)->assertOk()->assertJsonPath('replayed', true);
        OperationIdempotencyKey::query()->where('idempotency_key', $payload['idempotency_key'])->delete();
        $this->postJson($submit, $payload, $headers)->assertAccepted()->assertJsonPath('status', 'verification_required');
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('sale_payments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_prepared_pos_checkout_rechecks_branch_and_rejects_price_drift(): void
    {
        config(['pos.json_checkout' => true]);
        [$business, $user] = $this->tenant();
        $product = $this->product($business);
        $branch = BranchInventory::defaultBranch($business->id);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'pos-prepared-price-drift') + [
            'branch_id' => $branch->id, 'checkout_expected_total' => '100.00',
            'checkout_context' => ['business_id' => $business->id, 'user_id' => $user->id],
        ];
        $payload['items'][0]['unit_price'] = 100;
        $headers = ['X-POS-Checkout' => '1', 'X-POS-Checkout-Sealed' => '1'];
        $this->actingAs($user)->postJson(route('sales.checkout.prepare'), $payload, $headers)->assertNoContent();
        $other = \App\Models\Branch::query()->create(['business_id' => $business->id, 'name' => 'Sucursal de prueba', 'code' => 'OTHER', 'is_active' => true]);
        TenantModule::query()->create(['business_id' => $business->id, 'module' => 'branches', 'is_enabled' => true, 'enabled_at' => now()]);
        $business->tenantSetting()->update(['use_branches' => true]);
        app(\App\Services\BranchAccessService::class)->replaceAccess($user, false, [$branch->id, $other->id], $other->id);
        $this->actingAs($user->fresh())->withSession(['active_branch_id' => $other->id])
            ->postJson(route('sales.store'), $payload, $headers)->assertForbidden();

        ProductPrice::query()->where('product_id', $product->id)->update(['price' => 101]);
        $product->update(['sale_price' => 101]);
        $this->withSession(['active_branch_id' => $branch->id])->postJson(route('sales.store'), $payload, $headers)
            ->assertUnprocessable()->assertJsonPath('safe_to_edit', true)->assertJsonValidationErrors('items.0.unit_price');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertNull(DB::table('pos_checkout_submissions')->value('result_recorded_at'));
    }

    public function test_pos_trace_accepts_individual_and_batched_events_with_scope_and_limits(): void
    {
        [$business, $user] = $this->tenant();
        [, $foreign] = $this->tenant();
        config(['logging.operations.enabled' => true, 'logging.operations.businesses' => (string) $business->id]);
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->times(12)->withArgs(fn (string $event, array $context) =>
            $event === 'pos.sale.trace' && $context['business_id'] === $business->id && $context['user_id'] === $user->id);
        Log::partialMock()->shouldReceive('channel')->with(config('logging.operations.channel', 'blunk_operations'))->andReturn($logger);
        $url = route('sales.trace.timing');
        $trace = ['trace_id' => Str::uuid()->toString()];
        $event = ['phase' => 'post_started', 'duration_ms' => 15.26];
        $this->actingAs($user)->postJson($url, $trace + $event)->assertNoContent();
        foreach ([8, 8] as $count) {
            $this->postJson($url, $trace + ['events' => array_fill(0, $count, $event)])->assertNoContent();
        }
        $this->postJson($url, $trace + ['events' => array_fill(0, 9, $event)])->assertUnprocessable();
        $this->postJson($url, $trace + ['events' => [['phase' => 'bad', 'duration_ms' => -5]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['events.0.phase', 'events.0.duration_ms']);
        $this->postJson($url, $trace + ['events' => [$event], 'padding' => str_repeat('x', 8192)])->assertStatus(413);
        $this->actingAs($foreign)->postJson($url, $trace + $event)->assertNoContent();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('fiscal_document_intents', 0);
        config(['logging.operations.enabled' => false, 'pos.json_checkout' => true]);
        $product = $this->product($business);
        $this->openCashRegister($business, $user);
        $this->actingAs($user)->postJson(route('sales.store'), $this->salePayload($product, 'sale-after-invalid-trace'), ['X-POS-Checkout' => '1'])
            ->assertOk()->assertJsonPath('status', 'finalized');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_trace_log_failure_does_not_interrupt_json_checkout(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business);
        $this->openCashRegister($business, $user);
        config(['logging.operations.enabled' => true, 'logging.operations.businesses' => (string) $business->id, 'pos.json_checkout' => true]);
        $failedWrites = 0;
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->andReturnUsing(function (string $event) use (&$failedWrites) {
            if (in_array($event, ['pos.sale.trace', 'pos.sale.received', 'pos.sale.operation_completed'], true)) {
                $failedWrites++;
                throw new \RuntimeException('Almacenamiento de telemetría no disponible.');
            }
        });
        $log = Log::partialMock();
        $log->shouldReceive('channel')->with(config('logging.operations.channel', 'blunk_operations'))->andReturn($logger);
        $log->shouldReceive('info')->byDefault()->andReturnNull();
        foreach (['idempotency.created', 'idempotency.completed', 'Sale transaction completed'] as $name) {
            $log->shouldReceive('info')->once()->with($name, Mockery::type('array'))->andThrow(new \RuntimeException('Log general no disponible.'));
        }

        $this->actingAs($user)->postJson(route('sales.store'), $this->salePayload($product, 'sale-trace-sink-failed')
            + ['trace_id' => Str::uuid()->toString()], ['X-POS-Checkout' => '1'])
            ->assertOk()->assertJsonPath('status', 'finalized');
        $this->assertGreaterThan(0, $failedWrites);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_decimal_sale_idempotency_canonicalizes_equivalent_quantities_and_rejects_a_different_quantity(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $product->update(['allow_decimal_quantity' => true]);
        $this->openCashRegister($business, $user);

        $payload = $this->salePayload($product, 'idem-sale-decimal');
        $payload['items'][0]['quantity'] = '1.0';
        $payload['payments'][0]['amount'] = 100;

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $equivalent = $payload;
        $equivalent['items'][0]['quantity'] = '1.0000';
        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $equivalent)->assertSessionHasNoErrors();

        $different = $payload;
        $different['items'][0]['quantity'] = '1.25';
        $different['payments'][0]['amount'] = 125;
        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $different)
            ->assertStatus(409);

        $this->assertSame(1, Sale::query()->count());
        $this->assertSame(1, SaleItem::query()->count());
        $this->assertSame(1, SalePayment::query()->count());
        $this->assertSame(1, CashMovement::query()->where('type', 'sale_cash')->count());
        $this->assertSame(1, StockMovement::query()->where('type', 'sale')->count());
        $this->assertSame('4.0000', (string) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
    }

    public function test_completed_sale_replay_rejects_changed_customer_product_quantity_or_payment_without_duplicate_effects(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $otherProduct = $this->product($business, name: 'Producto alterno', stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente validado',
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);
        $otherCustomer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Otro cliente validado',
            'doc_type' => 'NIT',
            'doc_number' => '12345678',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);
        $payload = $this->salePayload($product, 'idem-sale-immutable-payload', customer: [
            'id' => $customer->id,
            'name' => $customer->name,
            'doc_type' => 'NIT',
            'doc_number' => '57289085',
            'country' => 'GT',
        ]);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $mutations = [
            function (array $candidate) use ($otherCustomer): array {
                $candidate['customer']['id'] = $otherCustomer->id;
                $candidate['customer']['name'] = $otherCustomer->name;
                $candidate['customer']['doc_number'] = $otherCustomer->doc_number;

                return $candidate;
            },
            function (array $candidate): array {
                $candidate['customer']['doc_number'] = '99999999';

                return $candidate;
            },
            function (array $candidate) use ($otherProduct): array {
                $candidate['items'][0]['product_id'] = $otherProduct->id;

                return $candidate;
            },
            function (array $candidate): array {
                $candidate['items'][0]['quantity'] = 2;
                $candidate['payments'][0]['amount'] = 200;

                return $candidate;
            },
            function (array $candidate): array {
                $candidate['payments'][0]['method'] = 'card';

                return $candidate;
            },
        ];

        foreach ($mutations as $mutate) {
            $this->actingAs($user)
                ->from(route('sales.create'))
                ->post(route('sales.store'), $mutate($payload))
                ->assertStatus(409);
        }

        $this->assertSame(1, Sale::query()->count());
        $this->assertSame(1, SaleItem::query()->count());
        $this->assertSame(1, SalePayment::query()->count());
        $this->assertSame(1, CashMovement::query()->where('type', 'sale_cash')->count());
        $this->assertSame(1, StockMovement::query()->where('type', 'sale')->count());
        $this->assertSame(4.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame(5.0, (float) ProductBranchStock::query()->where('product_id', $otherProduct->id)->value('stock'));
    }

    public function test_inertia_pos_payload_conflict_returns_an_operational_error_instead_of_a_generic_409_page(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-sale-inertia-conflict');

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $changedPayload = $payload;
        $changedPayload['items'][0]['quantity'] = 2;
        $changedPayload['payments'][0]['amount'] = 200;

        $this->actingAs($user)
            ->withHeader('X-Inertia', 'true')
            ->from(route('sales.create'))
            ->post(route('sales.store'), $changedPayload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors([
                'idempotency_key' => 'La venta cambió después del intento anterior. Intenta confirmar nuevamente.',
            ]);

        $this->assertSame(1, Sale::query()->count());
    }

    public function test_sales_audit_duplicates_detects_same_sale_fingerprint_within_window(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);

        $first = $this->historicalSale($business, $user, $product, 1, 98, now());
        $second = $this->historicalSale($business, $user, $product, 1, 99, now()->addSeconds(20));

        $this->artisan('sales:audit-duplicates', [
            '--business' => $business->id,
            '--window-seconds' => 60,
            '--report' => true,
        ])
            ->expectsOutputToContain('grupos_duplicados: 1')
            ->expectsOutputToContain("ventas {$first->id}, {$second->id}")
            ->assertExitCode(0);
    }

    public function test_sales_audit_duplicates_does_not_match_same_total_with_different_items(): void
    {
        [$business, $user] = $this->tenant();
        $firstProduct = $this->product($business, name: 'A', stock: 5, salePrice: 100);
        $secondProduct = $this->product($business, name: 'B', stock: 5, salePrice: 100);

        $this->historicalSale($business, $user, $firstProduct, 1, 98, now());
        $this->historicalSale($business, $user, $secondProduct, 1, 99, now()->addSeconds(20));

        $this->artisan('sales:audit-duplicates', [
            '--business' => $business->id,
            '--window-seconds' => 60,
        ])
            ->expectsOutputToContain('grupos_duplicados: 0')
            ->assertExitCode(0);
    }

    public function test_repair_dry_run_does_not_modify_duplicate_sale(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $keep = $this->historicalSale($business, $user, $product, 1, 98, now());
        $duplicate = $this->historicalSale($business, $user, $product, 1, 99, now()->addSeconds(20));

        $this->artisan('sales:audit-duplicates', [
            '--business' => $business->id,
            '--keep-sale-id' => $keep->id,
            '--duplicate-sale-id' => $duplicate->id,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('modo: dry-run')
            ->assertExitCode(0);

        $this->assertSame('completed', $duplicate->refresh()->status);
    }

    public function test_repair_blocks_duplicate_with_fel_document(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $keep = $this->historicalSale($business, $user, $product, 1, 98, now());
        $duplicate = $this->historicalSale($business, $user, $product, 1, 99, now()->addSeconds(20));
        ElectronicDocument::query()->create([
            'business_id' => $business->id,
            'sale_id' => $duplicate->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'status' => 'certified',
        ]);

        $this->artisan('sales:audit-duplicates', [
            '--business' => $business->id,
            '--keep-sale-id' => $keep->id,
            '--duplicate-sale-id' => $duplicate->id,
            '--confirm' => true,
        ])
            ->expectsOutputToContain('Requiere anulacion fiscal')
            ->assertExitCode(1);

        $this->assertSame('completed', $duplicate->refresh()->status);
    }

    public function test_repair_confirm_cancels_duplicate_and_reverses_stock_and_cash_when_cash_session_is_open(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 3, salePrice: 100);
        $session = $this->openCashRegister($business, $user);
        $keep = $this->historicalSale($business, $user, $product, 1, 98, now(), withEffects: true, session: $session);
        $duplicate = $this->historicalSale($business, $user, $product, 1, 99, now()->addSeconds(20), withEffects: true, session: $session);

        $this->artisan('sales:audit-duplicates', [
            '--business' => $business->id,
            '--keep-sale-id' => $keep->id,
            '--duplicate-sale-id' => $duplicate->id,
            '--confirm' => true,
        ])
            ->expectsOutputToContain('modo: confirm')
            ->assertExitCode(0);

        $this->assertSame('cancelled', $duplicate->refresh()->status);
        $this->assertStringContainsString('conserva venta '.$keep->id, (string) $duplicate->cancellation_reason);
        $this->assertSame(2.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame(1, CashMovement::query()->where('type', 'sale_cash_cancel')->count());
        $this->assertSame(100.0, (float) $session->refresh()->expected_cash);
        $this->assertSame(2, Sale::query()->count());
    }

    public function test_repair_confirm_blocks_cash_duplicate_when_cash_session_is_closed(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 3, salePrice: 100);
        $session = $this->openCashRegister($business, $user);
        $keep = $this->historicalSale($business, $user, $product, 1, 98, now(), withEffects: true, session: $session);
        $duplicate = $this->historicalSale($business, $user, $product, 1, 99, now()->addSeconds(20), withEffects: true, session: $session);
        $session->forceFill([
            'status' => 'closed',
            'closed_at' => now(),
        ])->save();

        $this->artisan('sales:audit-duplicates', [
            '--business' => $business->id,
            '--keep-sale-id' => $keep->id,
            '--duplicate-sale-id' => $duplicate->id,
            '--confirm' => true,
        ])
            ->expectsOutputToContain('sesion cerrada')
            ->assertExitCode(1);

        $this->assertSame('completed', $duplicate->refresh()->status);
        $this->assertSame(1.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame(0, CashMovement::query()->where('type', 'sale_cash_cancel')->count());
    }

    public function test_sale_cancel_blocks_a_second_distinct_key_without_reversing_stock_or_cash_twice(): void
    {
        [$business, $user] = $this->tenant();
        Permissions::assignDirectPermissions($user, [Permissions::SALES_CANCEL]);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $session = $this->openCashRegister($business, $user);
        $sale = $this->historicalSale($business, $user, $product, 1, 100, now(), withEffects: true, session: $session);

        $this->actingAs($user)->post(route('sales.cancel', $sale), [
            'idempotency_key' => 'idem-sale-cancel-1',
            'reason' => 'Error de captura',
        ])->assertRedirect(route('sales.show', $sale));

        $this->actingAs($user)->post(route('sales.cancel', $sale), [
            'idempotency_key' => 'idem-sale-cancel-2',
            'reason' => 'Error de captura',
        ])->assertSessionHasErrors('reason');

        $this->assertSame('cancelled', $sale->refresh()->status);
        $this->assertSame(5.0, (float) ProductBranchStock::query()->where('product_id', $product->id)->value('stock'));
        $this->assertSame(1, CashMovement::query()->where('type', 'sale_cash_cancel')->count());
        $this->assertSame(0.0, (float) $session->refresh()->expected_cash);
    }

    public function test_replayed_invoice_idempotency_without_certified_document_returns_safe_error(): void
    {
        [$business, $user] = $this->tenant();
        $this->enableFelInvoices($business);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $branch = BranchInventory::activeBranch($business->id);
        $payload = $this->salePayload($product, 'idem-invoice-pending-fel', 'invoice', [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'consumidor_final' => true,
            'department' => 'Guatemala',
            'municipality' => 'Guatemala',
        ]);
        $sale = $this->historicalSale($business, $user, $product, 1, 100, now());
        $sale->forceFill([
            'document_type' => 'invoice',
            'status' => 'completed',
        ])->save();
        ElectronicDocument::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'document_type' => 'invoice',
            'status' => 'pending',
        ]);

        OperationIdempotencyKey::query()->create([
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => 'idem-invoice-pending-fel',
            'request_hash' => IdempotencyService::requestHash($this->expectedSaleIdempotencyPayload($payload, $branch->id, $business->id, $user->id)),
            'status' => IdempotencyService::STATUS_COMPLETED,
            'result_type' => 'sale',
            'result_id' => $sale->id,
            'response_payload' => ['sale_id' => $sale->id, 'document_type' => 'invoice'],
            'completed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('document_type');

        $this->assertSame(1, Sale::query()->count());
        $this->assertSame(0, ElectronicDocument::query()->where('status', 'certified')->count());
    }

    public function test_resilient_invoice_idempotency_persists_and_replays_its_fiscal_intent(): void
    {
        [$business, $user] = $this->tenant();
        $this->enableFelInvoices($business);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-resilient-invoice', 'invoice', [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'consumidor_final' => true,
        ]);

        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('buildIntentPayload')->once()->andReturn([
            'Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')],
        ]);
        $invoice->shouldReceive('certifyIntent')->once()->andReturn([
            'request_payload' => [],
            'response_payload' => ['RESPONSE' => [['UUID' => 'UUID-IDEM-INTENT', 'Serie' => 'A', 'Numero' => '1']]],
            'identifiers' => ['uuid' => 'UUID-IDEM-INTENT', 'series' => 'A', 'number' => '1', 'certification_date' => now()],
            'issued_at' => now(),
        ]);
        $invoice->shouldReceive('extractCertificationIdentifiers')->once()->andReturn([
            'uuid' => 'UUID-IDEM-INTENT',
            'series' => 'A',
            'number' => '1',
            'certification_date' => now(),
        ]);
        $this->app->instance(DigifactInvoiceService::class, $invoice);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $this->assertSame(FiscalDocumentIntent::FINALIZED, $intent->status);
        $this->assertDatabaseHas('operation_idempotency_keys', [
            'business_id' => $business->id,
            'operation_type' => 'pos_sale',
            'idempotency_key' => 'idem-resilient-invoice',
            'result_type' => 'fiscal_document_intent',
            'result_id' => $intent->id,
        ]);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, FiscalDocumentIntent::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, Sale::query()->where('business_id', $business->id)->count());
    }

    public function test_explicitly_rejected_fiscal_intent_returns_a_structured_status_and_a_new_key_creates_a_new_intent(): void
    {
        [$business, $user] = $this->tenant();
        $this->enableFelInvoices($business);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-rejected-fiscal-intent', 'invoice', [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'consumidor_final' => true,
        ]);

        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('buildIntentPayload')->twice()->andReturn([
            'Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')],
        ]);
        $invoice->shouldReceive('certifyIntent')->twice()->andThrow(
            new FelProviderRejectedException('Rechazo fiscal explícito.', responsePayload: ['code' => 'REJECTED']),
        );
        $this->app->instance(DigifactInvoiceService::class, $invoice);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors([
                'fiscal_intent_status' => 'rejected',
                'document_type' => 'Digifact rechazó explícitamente la certificación. No se registraron efectos de venta.',
            ]);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('fiscal_intent_status');

        $this->assertSame(1, FiscalDocumentIntent::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, Sale::query()->where('business_id', $business->id)->count());

        $replacementPayload = [...$payload, 'idempotency_key' => 'idem-rejected-fiscal-intent-retry'];

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $replacementPayload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasErrors('fiscal_intent_status');

        $this->assertSame(2, FiscalDocumentIntent::query()->where('business_id', $business->id)->count());
        $this->assertSame(0, Sale::query()->where('business_id', $business->id)->count());
    }

    public function test_ambiguous_fiscal_intent_replay_keeps_the_same_key_without_reemitting(): void
    {
        [$business, $user] = $this->tenant();
        $this->enableFelInvoices($business);
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $payload = $this->salePayload($product, 'idem-unknown-fiscal-intent', 'invoice', [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'CF',
            'consumidor_final' => true,
        ]);

        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('buildIntentPayload')->once()->andReturn([
            'Header' => ['IssuedDateTime' => now('America/Guatemala')->format('Y-m-d\\TH:i:sP')],
        ]);
        $invoice->shouldReceive('certifyIntent')->once()->andThrow(new FelException('Resultado fiscal incierto.'));
        $this->app->instance(DigifactInvoiceService::class, $invoice);

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        $this->actingAs($user)->from(route('sales.create'))->post(route('sales.store'), $payload)
            ->assertRedirect(route('sales.create'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        $intent = FiscalDocumentIntent::query()->where('business_id', $business->id)->sole();
        $this->assertSame(FiscalDocumentIntent::UNKNOWN, $intent->status);
        $record = OperationIdempotencyKey::query()->where('idempotency_key', $payload['idempotency_key'])->sole();
        $historical = $this->preLineDiscountPayload($payload, $record->branch_id, $business->id, $user->id);
        $historicalHash = IdempotencyService::requestHash($historical);
        $record->update(['request_hash' => $historicalHash]);
        config(['pos.json_checkout' => true]);
        $this->postJson(route('sales.store'), $payload, ['X-POS-Checkout' => '1'])->assertAccepted()
            ->assertJsonPath('status', 'fiscal_unknown')->assertJsonPath('fiscal_intent_id', $intent->id)->assertJsonMissingPath('print_url');
        $this->postJson(route('sales.store'), [...$payload, 'payments' => []], ['X-POS-Checkout' => '1'])->assertAccepted()
            ->assertJsonPath('status', 'verification_required')->assertJsonMissingPath('safe_to_edit');
        $this->getJson(route('operation-drafts.pos-sale-status', [
            'branch_id' => $intent->branch_id, 'idempotency_key' => $payload['idempotency_key'],
        ]))->assertOk()->assertJsonPath('status', 'fiscal_unknown')->assertJsonMissingPath('sale_id');
        $this->assertSame($historicalHash, $record->fresh()->request_hash);
        $this->assertSame(0, Sale::query()->where('business_id', $business->id)->count());
        $this->assertSame(2, OperationIdempotencyKey::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', 'idem-unknown-fiscal-intent')
            ->value('replay_count'));
    }

    public function test_pos_reuses_one_generic_final_consumer_customer(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = [
            'name' => 'Consumidor Final',
            'doc_type' => 'CF',
            'doc_number' => 'C/F',
            'consumidor_final' => true,
        ];

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'generic-cf-sale-1', customer: $customer))
            ->assertRedirect();
        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'generic-cf-sale-2', customer: $customer))
            ->assertRedirect();

        $customers = Customer::query()->where('business_id', $business->id)->get();
        $saleCustomerIds = Sale::query()->where('business_id', $business->id)->pluck('customer_id')->unique()->values();

        $this->assertCount(1, $customers);
        $this->assertSame('CF', $customers->first()->normalized_tax_id);
        $this->assertSame([$customers->first()->id], $saleCustomerIds->all());
    }

    public function test_pos_keeps_final_consumer_delivery_details_only_in_the_sale_snapshot(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'generic-cf-delivery-details', customer: [
                'name' => 'Consumidor Final',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'consumidor_final' => true,
                'address' => '5a Avenida 10-25',
                'address_reference' => 'Frente al mercado',
                'department' => 'Guatemala',
                'municipality' => 'Mixco',
                'phone' => '5555-0101',
            ]))
            ->assertRedirect();

        $generic = Customer::getOrCreateGenericFinalConsumer($business);
        $sale = Sale::query()->where('business_id', $business->id)->sole();

        $this->assertSame($generic->id, $sale->customer_id);
        $this->assertNull($generic->fresh()->address);
        $this->assertNull($generic->fresh()->address_reference);
        $this->assertNull($generic->fresh()->phone);
        $this->assertNull($generic->fresh()->department);
        $this->assertNull($generic->fresh()->municipality);
        $this->assertSame('5a Avenida 10-25', $sale->customer_address);
        $this->assertSame('Frente al mercado', $sale->customer_address_reference);
        $this->assertSame('Guatemala', $sale->customer_department);
        $this->assertSame('Mixco', $sale->customer_municipality);
        $this->assertSame('5555-0101', $sale->customer_phone);
    }

    public function test_a_new_final_consumer_sale_does_not_inherit_previous_delivery_details(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'generic-cf-with-delivery-details', customer: [
                'name' => 'Consumidor Final',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'consumidor_final' => true,
                'address' => 'Dirección temporal',
                'department' => 'Guatemala',
                'municipality' => 'Guatemala',
                'phone' => '5555-0101',
            ]))
            ->assertRedirect();
        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'generic-cf-without-delivery-details', customer: [
                'name' => 'Consumidor Final',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'consumidor_final' => true,
            ]))
            ->assertRedirect();

        $sales = Sale::query()->where('business_id', $business->id)->orderBy('id')->get();

        $this->assertCount(2, $sales);
        $this->assertSame('Dirección temporal', $sales->first()->customer_address);
        $this->assertNull($sales->last()->customer_address);
        $this->assertNull($sales->last()->customer_phone);
        $this->assertSame($sales->first()->customer_id, $sales->last()->customer_id);
    }

    public function test_fel_invoice_uses_the_active_branch_location_for_a_customer_without_one(): void
    {
        \Illuminate\Support\Facades\Http::fake([]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();

        [$business, $user] = $this->tenant();
        $this->enableFelInvoices($business);

        BranchInventory::defaultBranchForBusiness($business)->update([
            'department' => 'Guatemala',
            'municipality' => 'Guatemala',
            'fel_establishment_code' => '1',
            'fel_establishment_name' => 'Casa Matriz',
            'fel_address' => 'Direccion fiscal de prueba',
            'fel_postal_code' => '01057',
            'fel_department' => 'Guatemala',
            'fel_municipality' => 'Mixco',
            'fel_country' => 'GT',
        ]);

        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);

        $realInvoice = app(DigifactInvoiceService::class);

        $invoice = Mockery::mock(DigifactInvoiceService::class);
        $invoice->shouldReceive('buildIntentPayload')
            ->once()
            ->andReturnUsing(
                fn (Sale $sale, ...$args) => $realInvoice->buildIntentPayload($sale, ...$args)
            );

        $invoice->shouldReceive('certifyIntent')
            ->once()
            ->andThrow(new FelException('Resultado fiscal incierto.'));

        $this->app->instance(DigifactInvoiceService::class, $invoice);

        $this->actingAs($user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), $this->salePayload($product, 'fel-branch-location-fallback', 'invoice', [
                'name' => 'Consumidor Final',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'consumidor_final' => true,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $intent = FiscalDocumentIntent::query()
            ->where('business_id', $business->id)
            ->sole();

        $snapshot = $intent->operation_payload['sale'];

        $this->assertArrayHasKey('customer_department', $snapshot);
        $this->assertArrayHasKey('customer_municipality', $snapshot);
        $this->assertNull($snapshot['customer_department']);
        $this->assertNull($snapshot['customer_municipality']);

        $this->assertSame('CF', data_get($intent->fiscal_payload, 'Buyer.TaxID'));
        $this->assertSame('Guatemala', data_get($intent->fiscal_payload, 'Buyer.AddressInfo.State'));
        $this->assertSame('Mixco', data_get($intent->fiscal_payload, 'Buyer.AddressInfo.District'));
        $this->assertNotEmpty(data_get($intent->fiscal_payload, 'Buyer.AddressInfo.City'));

        $customer = Customer::query()
            ->where('business_id', $business->id)
            ->sole();

        $this->assertNull($customer->department);
        $this->assertNull($customer->municipality);

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_personalized_final_consumer_never_mutates_the_selected_generic_customer(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $generic = Customer::getOrCreateGenericFinalConsumer($business);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'personalized-cf-from-generic', customer: [
                'id' => $generic->id,
                'name' => 'Cliente mostrador',
                'doc_type' => 'CF',
                'doc_number' => 'CF',
                'consumidor_final' => true,
                'department' => 'Guatemala',
                'municipality' => 'Guatemala',
            ]))
            ->assertRedirect();

        $sale = Sale::query()->where('business_id', $business->id)->sole();

        $this->assertNotSame($generic->id, $sale->customer_id);
        $this->assertSame('Consumidor Final', $generic->fresh()->name);
        $this->assertNull($generic->fresh()->department);
        $this->assertSame('Cliente mostrador', $sale->customer_name);
    }

    public function test_pos_keeps_personalized_final_consumer_separate_from_generic_customer(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'generic-cf-sale-3', customer: [
                'name' => 'Consumidor Final',
                'doc_number' => 'CF',
                'consumidor_final' => true,
            ]))
            ->assertRedirect();
        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'personal-cf-sale-1', customer: [
                'name' => 'Juan Perez',
                'doc_number' => 'CF',
                'consumidor_final' => true,
            ]))
            ->assertRedirect();

        $this->assertSame(2, Customer::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, Customer::query()
            ->where('business_id', $business->id)
            ->where('name', 'Consumidor Final')
            ->count());
        $this->assertSame(1, Customer::query()
            ->where('business_id', $business->id)
            ->where('name', 'Juan Perez')
            ->count());
    }

    public function test_pos_reuses_existing_real_tax_id_after_normalization(): void
    {
        [$business, $user] = $this->tenant();
        $product = $this->product($business, stock: 5, salePrice: 100);
        $this->openCashRegister($business, $user);
        $customer = Customer::query()->create([
            'business_id' => $business->id,
            'name' => 'Cliente con NIT',
            'doc_type' => 'NIT',
            'doc_number' => '5728-9085',
            'country' => 'GT',
            'name_locked' => true,
            'tax_lookup_verified_at' => now(),
        ]);

        $this->actingAs($user)
            ->post(route('sales.store'), $this->salePayload($product, 'real-nit-sale-1', customer: [
                'name' => 'Cliente con NIT',
                'doc_type' => 'NIT',
                'doc_number' => '57289085',
            ]))
            ->assertRedirect();

        $this->assertSame(1, Customer::query()->where('business_id', $business->id)->count());
        $this->assertSame($customer->id, Sale::query()->where('business_id', $business->id)->sole()->customer_id);
    }

    private function tenant(): array
    {
        $business = Business::query()->create([
            'name' => 'Tenant',
            'slug' => 'tenant-'.uniqid(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);

        TenantSetting::query()->create([
            'business_id' => $business->id,
            'max_users' => 10,
            'use_branches' => false,
            'products_shared_across_branches' => true,
            'allow_receipts' => true,
            'allow_invoices' => false,
        ]);

        foreach (['pos', 'cash_register'] as $module) {
            TenantModule::query()->create([
                'business_id' => $business->id,
                'module' => $module,
                'is_enabled' => true,
                'enabled_at' => now(),
            ]);
        }

        $user = User::factory()->create([
            'business_id' => $business->id,
            'role' => 'cashier',
            'is_active' => true,
        ]);
        Permissions::assignRole($user, 'cashier');

        return [$business, $user];
    }

    private function product(Business $business, string $name = 'Producto', int $stock = 5, float $salePrice = 100): Product
    {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'code' => 'SKU-'.uniqid(),
            'cost_price' => 50,
            'sale_price' => $salePrice,
            'stock' => $stock,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        $branch = BranchInventory::defaultBranch($business->id);

        ProductBranchStock::query()->updateOrCreate(
            ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id],
            ['stock' => $stock],
        );

        PriceType::query()->where('business_id', $business->id)->update(['is_default' => false]);
        $priceType = PriceType::query()->updateOrCreate(
            ['business_id' => $business->id, 'name' => 'General'],
            ['is_default' => true, 'is_active' => true],
        );

        ProductPrice::query()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'price_type_id' => $priceType->id,
            'price' => $salePrice,
            'is_active' => true,
        ]);

        return $product;
    }

    private function openCashRegister(Business $business, User $user): CashRegisterSession
    {
        return CashRegisterSession::query()->create([
            'business_id' => $business->id,
            'branch_id' => BranchInventory::activeBranch($business->id)->id,
            'opened_by' => $user->id,
            'status' => 'open',
            'opening_amount' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);
    }

    private function salePayload(
        Product $product,
        string $idempotencyKey,
        string $documentType = 'receipt',
        ?array $customer = null,
    ): array
    {
        return [
            'idempotency_key' => $idempotencyKey,
            'document_type' => $documentType,
            'customer' => $customer,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                ],
            ],
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 100,
                ],
            ],
        ];
    }

    /** Frozen format from c7a2587^, independently of the current checkout hash. */
    private function preLineDiscountPayload(array $data, int $branchId, int $businessId, int $userId): array
    {
        $items = array_map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
            'price_type_id' => $item['price_type_id'] ?? null,
            'unit_price' => isset($item['unit_price']) ? round((float) $item['unit_price'], 4) : null,
            'price_source' => $item['price_source'] ?? null,
            'manual_price' => (bool) ($item['manual_price'] ?? false),
            'quotation_item_id' => $item['quotation_item_id'] ?? null,
            'credit_line_id' => $item['credit_line_id'] ?? null,
        ], $data['items']);
        $key = fn (array $item): string => implode('|', [
            $item['product_id'], $item['quotation_item_id'], $item['credit_line_id'],
            $item['price_type_id'], $item['unit_price'], $item['quantity'],
        ]);
        usort($items, fn ($left, $right) => strcmp($key($left), $key($right)));

        return [
            'business_id' => $businessId, 'branch_id' => $branchId, 'user_id' => $userId,
            'operation_type' => 'pos_sale', 'document_type' => $data['document_type'] ?? null,
            'payment_condition' => $data['payment_condition'] ?? 'paid', 'due_date' => $data['due_date'] ?? null,
            'note' => $data['note'] ?? null, 'customer' => $data['customer'] ?? null,
            'payments' => $data['payments'] ?? [], 'items' => $items, 'discount' => $data['discount'] ?? null,
            'quotation_id' => $data['quotation_id'] ?? null,
            'quotation_expired_confirmed' => (bool) ($data['quotation_expired_confirmed'] ?? false),
        ];
    }

    private function expectedSaleIdempotencyPayload(array $data, int $branchId, int $businessId, int $userId): array
    {
        return [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'operation_type' => 'pos_sale',
            'document_type' => $data['document_type'] ?? null,
            'payment_condition' => $data['payment_condition'] ?? 'paid',
            'due_date' => $data['due_date'] ?? null,
            'note' => $data['note'] ?? null,
            'customer' => $data['customer'] ?? null,
            'payments' => $data['payments'] ?? [],
            'items' => collect($data['items'] ?? [])
                ->map(fn (array $item) => [
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'quantity' => \App\Support\Inventory\ProductQuantityPolicy::canonicalForIdempotency($item['quantity'] ?? 0),
                    'price_type_id' => $item['price_type_id'] ?? null,
                    'unit_price' => isset($item['unit_price']) ? round((float) $item['unit_price'], 4) : null,
                    'price_source' => $item['price_source'] ?? null,
                    'manual_price' => (bool) ($item['manual_price'] ?? false),
                    'quotation_item_id' => $item['quotation_item_id'] ?? null,
                    'credit_line_id' => $item['credit_line_id'] ?? null,
                    'line_discount_amount' => isset($item['line_discount_amount']) ? round((float) $item['line_discount_amount'], 2) : null,
                    'line_discount_reason' => $item['line_discount_reason'] ?? null,
                ])
                ->sortBy(fn (array $item) => implode('|', [
                    $item['product_id'],
                    $item['quotation_item_id'] ?? '',
                    $item['credit_line_id'] ?? '',
                    $item['price_type_id'] ?? '',
                    $item['unit_price'] ?? '',
                    $item['quantity'],
                    $item['line_discount_amount'] ?? '',
                    $item['line_discount_reason'] ?? '',
                ]))
                ->values()
                ->all(),
            'discount' => $data['discount'] ?? null,
            'quotation_id' => $data['quotation_id'] ?? null,
            'quotation_expired_confirmed' => (bool) ($data['quotation_expired_confirmed'] ?? false),
        ];
    }

    private function enableFelInvoices(Business $business): void
    {
        TenantSetting::query()
            ->where('business_id', $business->id)
            ->update(['allow_invoices' => true]);

        BranchInventory::defaultBranchForBusiness($business)->update([
            'department' => 'Guatemala',
            'municipality' => 'Guatemala',
        ]);

        TenantModule::query()->create([
            'business_id' => $business->id,
            'module' => 'fel_gt',
            'is_enabled' => true,
            'enabled_at' => now(),
        ]);

        $settings = TenantFelSetting::query()->create([
            'business_id' => $business->id,
            'provider' => 'digifact',
            'environment' => 'test',
            'enabled' => true,
            'issuer_tax_id' => '1234567', 'issuer_name' => 'Razón Social de Prueba, S.A.',
            'username' => 'TESTUSER',
            'password' => 'secret',
            'test_base_url' => 'https://testnucgt.digifact.com/api',
            'establishment_code' => '1',
            'establishment_name' => 'Casa Matriz',
            'establishment_address' => 'Ciudad',
            'establishment_postal_code' => '01001',
            'establishment_municipality' => 'Guatemala',
            'establishment_department' => 'Guatemala',
            'establishment_country' => 'GT',
            'affiliate_type' => 'GEN',
        ]);

        TenantFelPhrase::query()->create([
            'business_id' => $business->id,
            'tenant_fel_setting_id' => $settings->id,
            'data_identifier' => '1',
            'phrase_type' => '1',
            'scenario_code' => '2',
            'type_data' => '1',
            'type_value' => '1',
            'scenario_data' => '1',
            'scenario_value' => '2',
        ]);
    }

    private function historicalSale(
        Business $business,
        User $user,
        Product $product,
        int $quantity,
        int $number,
        mixed $createdAt,
        bool $withEffects = false,
        ?CashRegisterSession $session = null,
    ): Sale {
        $branch = BranchInventory::defaultBranch($business->id);
        $total = $quantity * (float) $product->sale_price;

        $sale = Sale::query()->create([
            'business_id' => $business->id,
            'business_number' => $number,
            'branch_id' => $branch->id,
            'customer_id' => null,
            'customer_name' => null,
            'customer_doc_type' => null,
            'customer_doc_number' => null,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'amount_paid' => $total,
            'credit_balance' => 0,
            'is_credit_sale' => false,
            'document_type' => 'receipt',
            'status' => 'completed',
            'created_by' => $user->id,
            'subtotal_before_discount' => $total,
            'discount_amount' => 0,
            'total' => $total,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        SaleItem::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $quantity,
            'unit_price' => $product->sale_price,
            'unit_cost' => $product->cost_price,
            'total_cost' => $quantity * (float) $product->cost_price,
            'profit_amount' => $total - ($quantity * (float) $product->cost_price),
            'total' => $total,
        ]);

        SalePayment::query()->create([
            'business_id' => $business->id,
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => $total,
        ]);

        if ($withEffects) {
            BranchInventory::decrease($product, $branch->id, $quantity);
            StockMovement::query()->create([
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'type' => 'sale',
                'quantity' => -1 * $quantity,
                'previous_stock' => null,
                'new_stock' => null,
                'note' => 'Venta '.$number,
                'created_by' => $user->id,
            ]);

            if ($session) {
                CashMovement::query()->create([
                    'business_id' => $business->id,
                    'branch_id' => $branch->id,
                    'cash_register_session_id' => $session->id,
                    'type' => 'sale_cash',
                    'amount' => $total,
                    'reference_type' => 'sale',
                    'reference_id' => $sale->id,
                    'description' => 'Venta '.$number,
                    'created_by' => $user->id,
                ]);
                $session->forceFill(['expected_cash' => (float) $session->expected_cash + $total])->save();
            }
        }

        return $sale;
    }
}
