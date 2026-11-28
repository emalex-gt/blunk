<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CashRegisterSession;
use App\Models\CreditReceiptLine;
use App\Models\CreditReceiptLineInvoice;
use App\Models\Customer;
use App\Models\FiscalDocumentIntent;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\Sale;
use App\Models\TenantModule;
use App\Models\User;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Support\BranchInventory;
use App\Support\CloudinaryUploader;
use App\Support\Credits;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CreditReservationConcurrencyTest extends TestCase
{
    private const CONTENDER = 'reservation_contender';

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
        $schema = 'credit_race_'.bin2hex(random_bytes(8));
        DB::statement('CREATE SCHEMA "'.$schema.'"');
        $this->schema = $schema;
        $connection = array_replace($this->originalConfig, ['search_path' => $schema]);
        config(["database.connections.{$this->primary}" => $connection, 'database.connections.'.self::CONTENDER => $connection]);
        DB::purge($this->primary);
        $backend = DB::selectOne('SELECT current_schema() AS schema, pg_backend_pid() AS pid');
        $this->assertSame($schema, $backend->schema);
        $this->onContender(function () use ($schema, $backend) {
            $other = DB::selectOne('SELECT current_schema() AS schema, pg_backend_pid() AS pid');
            $this->assertSame($schema, $other->schema);
            $this->assertNotSame($backend->pid, $other->pid);
        });

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->withoutVite();
        $this->withoutExceptionHandling([ValidationException::class]);
        Http::preventStrayRequests();
        Permissions::syncDefaults();
        $this->admin();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->schema !== null) {
                DB::setDefaultConnection($this->primary);
                DB::purge(self::CONTENDER);
                DB::purge($this->primary);
                config(["database.connections.{$this->primary}" => $this->originalConfig]);
                // The generated schema is the only object removed. The public test
                // schema and its fixtures are never migrated or truncated here.
                DB::statement('DROP SCHEMA "'.$this->schema.'" CASCADE');
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_two_ordinary_fel_sales_finalize_without_serializing_tenant_settings(): void
    {
        [$business, $owner, $product] = $this->tenant();
        $branch = BranchInventory::defaultBranch($business->id);
        $first = $this->certifiedIntent($business, $owner, $product, 1);
        $secondProduct = $this->product($business);
        $second = $this->certifiedIntent($business, $owner, $secondProduct, 2);
        $service = app(FiscalDocumentIntentService::class);

        DB::transaction(function () use ($first, $second, $service) {
            $this->assertSame(FiscalDocumentIntent::FINALIZED, $service->finalize($first, true)->status);
            $this->onContender(function () use ($second, $service) {
                $this->assertSame(FiscalDocumentIntent::FINALIZED, $service->finalize($second, true)->status);
            });
        });

        $this->assertSame(2, Sale::query()->where('status', 'completed')->count());
        $this->assertSame(2, FiscalDocumentIntent::query()->where('status', FiscalDocumentIntent::FINALIZED)->count());
        $this->assertDatabaseHas('product_branch_stocks', ['branch_id' => $branch->id, 'product_id' => $product->id, 'stock' => '9.0000']);
        $this->assertDatabaseHas('product_branch_stocks', ['branch_id' => $branch->id, 'product_id' => $secondProduct->id, 'stock' => '9.0000']);
    }

    public function test_fel_associations_in_persisted_formats_take_the_credit_settings_lock(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant(reserve: true);
        $this->reserve($owner, $product, $customer, 'reserve-for-fel-formats')->assertSessionHasNoErrors();
        $lineId = CreditReceiptLine::query()->sole()->id;
        $formats = [
            ['credit_line_ids' => [$product->id => $lineId]],
            ['credit_line_associations' => ['version' => 2, 'by_item_index' => [$lineId]]],
            ['credit_line_associations' => ['version' => 3, 'by_item_index' => [['credit_line_id' => $lineId, 'quantity' => 1]]]],
            ['credit_line_associations' => ['version' => 4, 'by_item_index' => [['credit_line_id' => $lineId, 'quantity' => '1.0000']]]],
            ['credit_reservation_invoice_plan' => ['lines' => [['credit_line_id' => $lineId]]]],
        ];
        $intents = [];
        foreach ($formats as $offset => $format) {
            $intent = $this->certifiedIntent($business, $owner, $product, $offset + 1);
            $intent->update(['operation_payload' => $intent->operation_payload + $format]);
            $intents[] = FiscalDocumentIntent::query()->select(['id', 'business_id'])->findOrFail($intent->id);
        }

        DB::transaction(function () use ($business, $intents) {
            $business->tenantSetting()->lockForUpdate()->firstOrFail();
            foreach ($intents as $intent) {
                $this->expectLockTimeout(fn () => app(FiscalDocumentIntentService::class)->finalize($intent, true), 'tenant_settings');
            }
        });

        $this->assertSame(count($formats), FiscalDocumentIntent::query()->where('status', FiscalDocumentIntent::CERTIFIED)->count());
    }

    public function test_reservation_creation_waits_for_activation_and_uses_committed_settings(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant();
        $create = fn () => $this->reserve($owner, $product, $customer, 'reserve-after-activation');

        DB::transaction(function () use ($business, $create) {
            $this->saveSettings($business, true)->assertRedirect()->assertSessionHasNoErrors();
            $this->expectLockTimeout($create);
        });

        $this->assertDatabaseCount('credit_receipt_lines', 0);
        $this->onContender($create)->assertRedirect()->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $this->assertSame('2.0000', $line->qty_pending);
        $this->assertSame('2.0000', $line->qty_reserved);
    }

    public function test_activation_waits_for_inventory_exit_and_rechecks_stock_after_commit(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant();
        $this->reserve($owner, $product, $customer, 'reserve-before-exit')->assertSessionHasNoErrors();

        DB::transaction(function () use ($business, $owner, $product) {
            $this->actingAs($owner)->postJson(route('stock.adjustments.store'), [
                'idempotency_key' => 'stock-exit-first', 'product_id' => $product->id,
                'type' => 'decrease', 'quantity' => 9, 'note' => 'Salida concurrente de prueba',
            ])->assertOk();
            $this->expectLockTimeout(fn () => $this->saveSettings($business, true));
        });

        $this->onContender(fn () => $this->saveSettings($business, true))
            ->assertSessionHasErrors('reserve_stock_on_credit_reservations');
        $this->assertFalse($business->tenantSetting()->firstOrFail()->reserve_stock_on_credit_reservations);
        $this->assertSame('0.0000', CreditReceiptLine::query()->sole()->qty_reserved);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'stock' => '1.0000']);
    }

    public function test_deactivation_waits_for_invoicing_and_releases_only_the_remainder(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant(reserve: true);
        $this->reserve($owner, $product, $customer, 'reserve-before-invoicing')->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();

        DB::transaction(function () use ($business, $owner, $customer, $product, $line) {
            $this->invoice($owner, $customer, $product, $line)->assertRedirect()->assertSessionHasNoErrors();
            $this->expectLockTimeout(fn () => $this->saveSettings($business, false));
        });

        $this->onContender(fn () => $this->saveSettings($business, false))->assertSessionHasNoErrors();
        $this->assertSame('1.0000', $line->refresh()->qty_invoiced);
        $this->assertSame('1.0000', $line->qty_pending);
        $this->assertSame('0.0000', $line->qty_reserved);
        $this->assertSame('partially_invoiced', $line->status);
    }

    public function test_settings_of_different_tenants_do_not_block_each_other(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant();
        [$other, $otherOwner, $otherProduct, $otherCustomer] = $this->tenant();
        $this->reserve($owner, $product, $customer, 'reserve-first-tenant')->assertSessionHasNoErrors();
        $this->reserve($otherOwner, $otherProduct, $otherCustomer, 'reserve-other-tenant')->assertSessionHasNoErrors();

        DB::transaction(function () use ($business, $other) {
            $this->saveSettings($business, true)->assertSessionHasNoErrors();
            $this->onContender(fn () => $this->saveSettings($other, true))->assertSessionHasNoErrors();
        });

        $this->assertSame(['2.0000', '2.0000'], CreditReceiptLine::query()->orderBy('id')->pluck('qty_reserved')->all());
    }

    public function test_sale_reversal_waits_for_deactivation_and_does_not_reserve_reopened_quantity(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant(reserve: true);
        $this->reserve($owner, $product, $customer, 'reserve-before-reversal')->assertSessionHasNoErrors();
        $line = CreditReceiptLine::query()->sole();
        $this->invoice($owner, $customer, $product, $line)->assertSessionHasNoErrors();
        $sale = Sale::query()->sole();
        $cancel = fn () => $this->actingAs($owner)->post(route('sales.cancel', $sale), [
            'idempotency_key' => 'reverse-after-settings', 'reason' => 'Anulación concurrente de prueba',
        ]);

        DB::transaction(function () use ($business, $cancel) {
            $this->saveSettings($business, false)->assertSessionHasNoErrors();
            $this->expectLockTimeout($cancel);
        });

        $this->onContender($cancel)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $sale->refresh()->status);
        $this->assertNotNull(CreditReceiptLineInvoice::query()->sole()->reversed_at);
        $this->assertSame('0.0000', $line->refresh()->qty_invoiced);
        $this->assertSame('2.0000', $line->qty_pending);
        $this->assertSame('0.0000', $line->qty_reserved);
    }

    public function test_logo_upload_and_cleanup_do_not_hold_tenant_lock(): void
    {
        [$business] = $this->tenant();
        $business->update(['logo_public_id' => 'old-id', 'logo_url' => 'https://example.test/old.png']);
        $probe = function () use ($business): void {
            $this->onContender(fn () => DB::transaction(fn () => Credits::lockInventoryConfiguration($business->id)));
        };
        $this->mock(CloudinaryUploader::class, function ($cloudinary) use ($probe, $business) {
            $cloudinary->shouldReceive('uploadImage')->once()->andReturnUsing(function () use ($probe) {
                $probe();

                return ['public_id' => 'new-id', 'secure_url' => 'https://example.test/new.png'];
            });
            $cloudinary->shouldReceive('destroy')->once()->with('old-id')->andReturnUsing(function () use ($probe, $business) {
                $probe();
                $this->assertSame('new-id', $business->fresh()->logo_public_id);
            });
        });

        $this->saveSettings($business, true, $this->logo())->assertSessionHasNoErrors();
        $this->assertSame('new-id', $business->fresh()->logo_public_id);
    }

    public function test_rejected_activation_only_removes_the_staged_logo(): void
    {
        [$business, $owner, $product, $customer] = $this->tenant();
        $business->update(['logo_public_id' => 'old-id', 'logo_url' => 'https://example.test/old.png']);
        $this->reserve($owner, $product, $customer, 'reserve-without-stock', 11)->assertSessionHasNoErrors();
        $this->mock(CloudinaryUploader::class, function ($cloudinary) {
            $cloudinary->shouldReceive('uploadImage')->once()
                ->andReturn(['public_id' => 'new-id', 'secure_url' => 'https://example.test/new.png']);
            $cloudinary->shouldReceive('destroy')->once()->with('new-id');
        });

        $this->saveSettings($business, true, $this->logo())->assertSessionHasErrors('reserve_stock_on_credit_reservations');
        $this->assertSame('old-id', $business->fresh()->logo_public_id);
        $this->assertFalse($business->tenantSetting()->firstOrFail()->reserve_stock_on_credit_reservations);
        $this->assertSame('0.0000', CreditReceiptLine::query()->sole()->qty_reserved);
    }

    private function onContender(callable $operation): mixed
    {
        return DB::usingConnection(self::CONTENDER, function () use ($operation) {
            DB::statement("SET lock_timeout TO '200ms'");
            DB::statement("SET statement_timeout TO '4s'");

            return $operation();
        });
    }

    private function expectLockTimeout(callable $operation, string $table = 'businesses'): void
    {
        try {
            $this->onContender($operation);
            $this->fail('La segunda conexión debía esperar la transacción todavía abierta.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->errorInfo[0]);
            $this->assertStringContainsString('from "'.$table.'"', strtolower($exception->getSql()));
            $this->assertMatchesRegularExpression('/for (share|update)\b/i', $exception->getSql());
        }
    }

    private function tenant(bool $reserve = false): array
    {
        $business = Business::query()->create([
            'name' => 'Reservas concurrentes', 'slug' => 'reservas-'.bin2hex(random_bytes(4)),
            'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true,
        ]);
        $business->tenantSetting()->create([
            'enable_credit_reservations' => true, 'reserve_stock_on_credit_reservations' => $reserve,
            'allow_negative_stock' => false, 'allow_receipts' => true,
        ]);
        foreach (['credits', 'pos', 'inventory', 'cash_register'] as $module) {
            TenantModule::query()->create(['business_id' => $business->id, 'module' => $module, 'is_enabled' => true]);
        }
        $branch = BranchInventory::defaultBranch($business->id);
        $owner = User::factory()->create([
            'business_id' => $business->id, 'current_branch_id' => $branch->id, 'role' => 'owner', 'is_active' => true,
        ]);
        Permissions::assignRole($owner, 'owner');
        CashRegisterSession::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'opened_by' => $owner->id,
            'status' => 'open', 'opening_amount' => 0, 'opened_at' => now(),
        ]);
        $customer = Customer::query()->create([
            'business_id' => $business->id, 'name' => 'Cliente Concurrente', 'doc_type' => 'NIT',
            'doc_number' => '57289085', 'country' => 'GT', 'name_locked' => true,
            'tax_lookup_verified_at' => now(), 'tax_lookup_payload' => ['NIT' => '57289085', 'NOMBRE' => 'Cliente Concurrente'],
        ]);

        return [$business, $owner, $this->product($business), $customer];
    }

    private function product(Business $business): Product
    {
        $product = Product::query()->create([
            'business_id' => $business->id, 'name' => 'Producto de prueba', 'code' => 'SKU-'.bin2hex(random_bytes(4)),
            'sale_price' => '10.00', 'cost_price' => '5.00', 'stock' => '10.0000', 'is_active' => true,
        ]);
        ProductBranchStock::query()->create([
            'business_id' => $business->id, 'branch_id' => BranchInventory::defaultBranch($business->id)->id,
            'product_id' => $product->id, 'stock' => '10.0000',
        ]);

        return $product;
    }

    private function admin(): User
    {
        return User::query()->where('email', 'reservation-race-admin@example.test')->first()
            ?? User::factory()->create([
                'email' => 'reservation-race-admin@example.test', 'role' => 'super_admin',
                'is_super_admin' => true, 'is_active' => true,
            ]);
    }

    private function saveSettings(Business $business, bool $reserve, ?UploadedFile $logo = null): \Illuminate\Testing\TestResponse
    {
        $data = [
            'name' => $business->name, 'slug' => $business->slug, 'country' => 'GT', 'is_active' => true,
            'max_users' => 10, 'receipt_format' => 'ticket', 'allow_receipts' => true, 'allow_invoices' => false,
            'enable_credit_reservations' => true, 'reserve_stock_on_credit_reservations' => $reserve,
            'allow_negative_stock' => false, 'modules' => ['credits', 'pos', 'inventory', 'cash_register'],
        ];

        return $this->actingAs($this->admin())->from(route('super-admin.tenants.edit', $business))
            ->put(route('super-admin.tenants.update', $business), $logo === null ? $data : [...$data, 'logo' => $logo]);
    }

    private function reserve(User $owner, Product $product, Customer $customer, string $key, int $quantity = 2): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($owner)->post(route('credits.receipts.store'), [
            'idempotency_key' => $key, 'customer' => $this->identity($customer),
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => '10.00']],
        ]);
    }

    private function invoice(User $owner, Customer $customer, Product $product, CreditReceiptLine $line): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($owner)->post(route('sales.store'), [
            'idempotency_key' => 'invoice-concurrent-stock', 'document_type' => 'receipt',
            'customer' => $this->identity($customer),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'credit_line_id' => $line->id]],
            'payments' => [['method' => 'cash', 'amount' => 10]],
        ]);
    }

    private function identity(Customer $customer): array
    {
        return $customer->only(['id', 'name', 'doc_type', 'doc_number', 'country']);
    }

    private function certifiedIntent(Business $business, User $owner, Product $product, int $number): FiscalDocumentIntent
    {
        $branch = BranchInventory::defaultBranch($business->id);
        $sale = Sale::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => $number,
            'status' => 'fiscal_pending', 'payment_status' => 'pending', 'payment_method' => 'transfer',
            'document_type' => 'invoice', 'total' => '10.00', 'created_by' => $owner->id,
        ]);
        $sale->items()->create([
            'business_id' => $business->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => 1, 'unit_price' => '10.00', 'unit_cost' => '5.00', 'total' => '10.00',
        ]);

        return FiscalDocumentIntent::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'created_by' => $owner->id,
            'country' => 'GT', 'provider' => 'digifact', 'environment' => 'test', 'document_type' => 'invoice',
            'operation_type' => 'sale', 'internal_reference' => 'RACE-'.$number,
            'status' => FiscalDocumentIntent::CERTIFIED, 'finalized_sale_id' => $sale->id,
            'operation_payload' => [
                'sale' => ['is_credit_sale' => false],
                'items' => [['product_id' => $product->id, 'quantity' => '1.0000']],
                'payments' => [['method' => 'transfer', 'amount' => 10]],
            ],
            'fiscal_payload' => ['Header' => ['IssuedDateTime' => now()->toIso8601String()]],
            'provider_response' => ['RESPONSE' => [['UUID' => 'TEST-RACE-'.$number, 'Serie' => 'A', 'Numero' => (string) $number]]],
            'certified_at' => now(),
        ]);
    }

    private function logo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('logo.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB9sAAAAASUVORK5CYII=',
        ));
    }
}
