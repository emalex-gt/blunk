<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\Sale;
use App\Models\TenantFelPhrase;
use App\Models\TenantFelSetting;
use App\Models\User;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\Fel\FelCancellationRequestService;
use App\Services\Fel\FelException;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FelCancellationRecoveryConcurrencyTest extends TestCase
{
    private const REVIEW_NOTE = 'Resultado contrastado con el documento de soporte.';

    public function test_postgres_serializes_independent_approvals_and_consumes_evidence_once(): void
    {
        $this->withPostgresConnections(function (string $contender, string $schema) {
            $business = Business::query()->create(['name' => 'FEL concurrente', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
            $branch = BranchInventory::defaultBranchForBusiness($business);
            $uuid = '5B5BA194-22C5-4377-99D4-B8F86820533D';
            $sale = Sale::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => 1,
                'status' => 'completed', 'document_type' => 'invoice', 'total' => '100.00', 'payment_method' => 'transfer',
            ]);
            $document = ElectronicDocument::query()->create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact',
                'environment' => 'test', 'status' => 'certified', 'document_type' => 'invoice', 'uuid' => $uuid,
            ]);
            $request = FelCancellationRequest::query()->create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'electronic_document_id' => $document->id,
                'provider' => 'digifact', 'environment' => 'test', 'uuid' => $uuid,
                'reason' => 'Conciliación de prueba', 'status' => FelCancellationRequest::UNKNOWN,
                'response_payload' => ['Codigo' => '9019', 'Mensaje' => 'Respuesta histórica de prueba.'],
                'request_payload' => [
                    'Taxid' => '000005888492', 'IdReceptor' => 'CF', 'Autorizacion' => $uuid,
                    'FechaEmisionDocumentoAnular' => now('America/Guatemala')->subDay()->format('Y-m-d\TH:i:s'),
                ],
            ]);
            $reporter = User::factory()->create(['is_super_admin' => true]);
            $reviewer = User::factory()->create(['is_super_admin' => true]);
            $other = User::factory()->create(['is_super_admin' => true]);
            Http::preventStrayRequests();
            Http::fake();
            $service = app(FelCancellationRequestService::class);
            $reference = 'DIGIFACT-RACE-018';
            $evidence = $service->recordEvidence($request, $reporter, [
                'source' => 'digifact_support', 'reference' => $reference, 'outcome' => 'cancelled',
                'uuid' => $uuid, 'issuer' => '5888492', 'receiver' => 'CF', 'environment' => 'test',
                'total' => '100.00', 'notes' => 'Prueba de verificación concurrente.',
                'cancelled_at' => now('America/Guatemala')->subMinute()->format('Y-m-d\TH:i'),
                'observed_at' => now('America/Guatemala')->format('Y-m-d\TH:i:s'),
            ], UploadedFile::fake()->createWithContent('evidencia.pdf', "%PDF-1.4\n%%EOF"));
            $primaryPid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $compete = fn () => DB::usingConnection($contender, function () use ($schema, $primaryPid, $service, $request, $other, $evidence, $reference) {
                $backend = DB::selectOne('SELECT current_schema() AS schema, pg_backend_pid() AS pid');
                $this->assertSame($schema, $backend->schema);
                $this->assertNotSame($primaryPid, $backend->pid);
                DB::statement("SET lock_timeout TO '200ms'");

                return $service->approveEvidence($request, $other, $evidence->id, $reference, self::REVIEW_NOTE);
            });

            $lockKey = 'fel-cancel:'.$request->id;
            DB::selectOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$lockKey], false);
            try {
                $compete();
                $this->fail('Una sesión de envío activa debe impedir la recuperación.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('activo', $exception->getMessage());
            } finally {
                DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey], false);
            }

            DB::transaction(function () use ($service, $request, $reviewer, $evidence, $reference, $compete) {
                $service->approveEvidence($request, $reviewer, $evidence->id, $reference, self::REVIEW_NOTE);
                try {
                    $compete();
                    $this->fail('La segunda conexión debía esperar el bloqueo de la solicitud.');
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', $exception->errorInfo[0]);
                    $this->assertStringContainsString('fel_cancellation_requests', $exception->getSql());
                }
            });

            try {
                $compete();
                $this->fail('La evidencia ya fue consumida.');
            } catch (ValidationException) {
                $this->assertSame(1, $request->events()->where('kind', 'evidence_approved')->count());
            }
            $this->assertSame(FelCancellationRequest::CONFIRMED, $request->fresh()->status);
            $this->assertSame($request->response_payload, $request->fresh()->response_payload);
            $this->assertSame(1, $request->events()->where('kind', 'historical_result')->count());
            try {
                DB::transaction(fn () => DB::table('fel_cancellation_events')->where('id', $evidence->id)->update(['kind' => 'replaced']));
                $this->fail('El historial de recuperación es de solo adición.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
            try {
                DB::transaction(fn () => DB::table('fel_cancellation_events')->where('id', $evidence->id)->delete());
                $this->fail('El historial no admite eliminación directa.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
            try {
                DB::transaction(fn () => DB::table('businesses')->where('id', $business->id)->delete());
                $this->fail('La eliminación del negocio debe respetar el historial fiscal.');
            } catch (QueryException $exception) {
                $this->assertSame('P0001', $exception->errorInfo[0]);
                $this->assertStringContainsString('FEL cancellation requests are retained', $exception->getMessage());
            }
            $this->assertTrue($request->events()->whereKey($evidence->id)->exists());
            $this->assertSame('completed', $sale->fresh()->status);
            Http::assertNothingSent();
        });
    }

    public function test_postgres_serializes_contingency_with_provider_response_and_finalization(): void
    {
        $this->withPostgresConnections(function (string $contender) {
            config(['digifact.cancel_invoice_enabled' => true]);
            $business = Business::query()->create(['name' => 'FEL contingencia concurrente', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
            $branch = BranchInventory::defaultBranchForBusiness($business);
            $settings = TenantFelSetting::query()->create([
                'business_id' => $business->id, 'enabled' => true, 'cancel_contingency_enabled' => true,
                'provider' => 'digifact', 'environment' => 'test', 'issuer_tax_id' => '5888492',
                'username' => 'TESTUSER', 'password' => 'test-password', 'token' => 'cached-token',
                'token_expires_at' => now()->addHour(), 'test_base_url' => 'https://testnucgt.digifact.com/api', 'affiliate_type' => 'GEN',
            ]);
            TenantFelPhrase::query()->create([
                'business_id' => $business->id, 'tenant_fel_setting_id' => $settings->id,
                'data_identifier' => '1', 'phrase_type' => '1', 'scenario_code' => '2',
                'type_data' => '1', 'type_value' => '1', 'scenario_data' => '1', 'scenario_value' => '2',
            ]);
            $actor = User::factory()->create(['is_super_admin' => true]);
            Permissions::assignDirectPermissions($actor, [Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
            $uuid = '5B5BA194-22C5-4377-99D4-B8F86820533D';
            $sale = Sale::query()->create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => 1,
                'status' => 'completed', 'document_type' => 'invoice', 'total' => '100.00', 'payment_method' => 'transfer',
                'customer_doc_number' => 'CF', 'certification_status' => 'certified', 'fel_uuid' => $uuid,
            ]);
            $document = ElectronicDocument::query()->create([
                'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact', 'environment' => 'test',
                'status' => 'certified', 'document_type' => 'invoice', 'uuid' => $uuid, 'issued_at' => now(),
                'request_payload' => ['Seller' => ['TaxID' => '5888492'], 'Buyer' => ['TaxID' => 'CF']],
            ]);
            $sale->update(['electronic_document_id' => $document->id]);
            $service = app(FelCancellationRequestService::class);
            $finalizer = app(FelCancellationFinalizer::class);
            $reason = 'Contingencia concurrente sintética';
            $primaryPid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $compete = fn (FelCancellationRequest $request) => DB::usingConnection($contender, function () use ($finalizer, $sale, $request, $actor, $reason, $primaryPid) {
                $this->assertNotSame($primaryPid, DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
                DB::statement("SET lock_timeout TO '200ms'");

                return $finalizer->cancelInternally($sale, $request, $actor, $reason);
            });
            $calls = 0;
            Http::preventStrayRequests();
            Http::fake(function () use ($document, $compete, $uuid, &$calls) {
                $calls++;
                try {
                    $compete($document->cancellationRequest()->sole());
                    $this->fail('El despacho fiscal activo debe excluir la contingencia en otra conexión.');
                } catch (ValidationException $exception) {
                    $this->assertStringContainsString('activo', $exception->getMessage());
                }

                return $calls === 1 ? Http::response(['Codigo' => 9019]) : Http::response(['Codigo' => 1, 'Autorizacion' => $uuid]);
            });

            $rejected = $service->request($document, $reason, $actor->id);
            $lockSettings = fn (bool $exclusive) => DB::usingConnection($contender, function () use ($exclusive, $settings) {
                return DB::transaction(function () use ($exclusive, $settings) {
                    DB::statement("SET LOCAL lock_timeout TO '200ms'");
                    $query = TenantFelSetting::query()->whereKey($settings->id);

                    return ($exclusive ? $query->lockForUpdate() : $query->sharedLock())->firstOrFail();
                });
            });
            DB::transaction(function () use ($finalizer, $sale, $rejected, $actor, $reason, $lockSettings, $settings) {
                $finalizer->cancelInternally($sale, $rejected, $actor, $reason);
                $this->assertSame($settings->id, $lockSettings(false)->id);
                try {
                    $lockSettings(true);
                    $this->fail('La configuración FEL debe conservar su bloqueo compartido hasta el commit comercial.');
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', $exception->errorInfo[0]);
                    $this->assertStringContainsString('tenant_fel_settings', $exception->getSql());
                }
            });
            $this->assertSame($settings->id, $lockSettings(true)->id);
            $rejected->refresh();
            $token = $service->retryToken($rejected, $service->attemptContext($rejected));
            $this->assertNotNull($token);
            $confirmed = $service->retry($rejected, $actor, $token, self::REVIEW_NOTE);
            $this->assertSame(FelCancellationRequest::CONFIRMED, $confirmed->status);

            DB::transaction(function () use ($finalizer, $confirmed, $actor, $business, $compete) {
                $finalizer->finalize($confirmed, $actor, $business->id);
                try {
                    $compete($confirmed);
                    $this->fail('La finalización conserva el bloqueo de la solicitud hasta su commit.');
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', $exception->errorInfo[0]);
                    $this->assertStringContainsString('fel_cancellation_requests', $exception->getSql());
                }
            });
            $compete($confirmed);
            $this->assertSame(1, $confirmed->events()->where('kind', 'commercial_reversed')->count());
            $this->assertSame('resolved', $confirmed->incident()->sole()->status);
            $this->assertDatabaseCount('cash_register_closing_corrections', 1);
            Http::assertSentCount(2);
        });
    }

    public function test_postgres_contingency_and_payment_serialize_on_the_account_in_both_orders(): void
    {
        $this->withPostgresConnections(function (string $contender): void {
            Http::fake();
            $business = Business::query()->create(['name' => 'Cartera FEL concurrente', 'country' => 'GT', 'currency' => 'GTQ', 'is_active' => true]);
            $branch = BranchInventory::defaultBranchForBusiness($business);
            TenantFelSetting::query()->create([
                'business_id' => $business->id, 'enabled' => true, 'cancel_contingency_enabled' => true,
                'provider' => 'digifact', 'environment' => 'test',
            ]);
            $actor = User::factory()->create(['is_super_admin' => true]);
            Permissions::assignDirectPermissions($actor, [Permissions::SALES_CANCEL_FEL_CONTINGENCY]);
            $other = DB::connection($contender);
            $this->assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $other->selectOne('SELECT pg_backend_pid() AS pid')->pid);
            $assertBlockedOn = function (string $connection, callable $action, string $table): void {
                try {
                    DB::usingConnection($connection, fn () => DB::transaction(function () use ($action): void {
                        DB::statement("SET LOCAL lock_timeout TO '200ms'");
                        $action();
                    }));
                    $this->fail("La operación debía esperar el bloqueo de {$table}.");
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', $exception->errorInfo[0]);
                    $this->assertStringContainsString('"'.$table.'"', $exception->getSql());
                }
            };

            foreach ([true, false] as $paymentFirst) {
                $customer = Customer::query()->create(['business_id' => $business->id, 'name' => 'Cliente sintético', 'country' => 'GT']);
                $uuid = (string) \Illuminate\Support\Str::uuid();
                $sale = Sale::query()->create([
                    'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => $paymentFirst ? 1 : 2,
                    'customer_id' => $customer->id, 'is_credit_sale' => true, 'credit_balance' => '100.00', 'amount_paid' => '0.00',
                    'payment_status' => 'unpaid', 'status' => 'completed', 'document_type' => 'invoice', 'total' => '100.00',
                    'payment_method' => 'credit', 'certification_status' => 'certified', 'fel_uuid' => $uuid,
                ]);
                $document = ElectronicDocument::query()->create([
                    'business_id' => $business->id, 'sale_id' => $sale->id, 'provider' => 'digifact', 'environment' => 'test',
                    'status' => 'certified', 'document_type' => 'invoice', 'uuid' => $uuid, 'issued_at' => now(),
                ]);
                $sale->update(['electronic_document_id' => $document->id]);
                $request = FelCancellationRequest::query()->create([
                    'business_id' => $business->id, 'sale_id' => $sale->id, 'electronic_document_id' => $document->id,
                    'provider' => 'digifact', 'environment' => 'test', 'uuid' => $uuid,
                    'reason' => 'Rechazo simulado', 'status' => FelCancellationRequest::REJECTED, 'response_payload' => ['Codigo' => 9019],
                ]);
                $account = AccountsReceivable::createCharge($sale, $actor->id)->account()->sole();
                $pay = fn () => AccountsReceivable::recordPayment($customer, $branch->id, 40, 'transfer', null, null, $actor);
                $reverse = fn () => app(FelCancellationFinalizer::class)->cancelInternally($sale, $request, $actor, 'Reversión de cartera sintética');

                if ($paymentFirst) {
                    $payment = DB::transaction(function () use ($account, $assertBlockedOn, $contender, $pay, $reverse) {
                        $account->newQuery()->whereKey($account->id)->lockForUpdate()->firstOrFail();
                        $assertBlockedOn($contender, $reverse, 'customer_credit_accounts');
                        // The payment must still be able to acquire the sale lock.
                        $payment = $pay();
                        $assertBlockedOn($contender, $reverse, 'customer_credit_accounts');

                        return $payment;
                    });
                    $this->assertNull($request->fresh()->commercial_reversed_at);
                    $this->assertSame(1, DB::table('customer_credit_payments')->where('customer_id', $customer->id)->count());
                    try {
                        DB::usingConnection($contender, $reverse);
                        $this->fail('Una venta con abonos confirmados no admite reversión.');
                    } catch (FelException $exception) {
                        $this->assertStringContainsString('abonos registrados', $exception->getMessage());
                    }
                    $this->assertDatabaseHas('customer_credit_payment_allocations', ['payment_id' => $payment->id, 'sale_id' => $sale->id, 'amount' => '40.00']);
                } else {
                    $primary = DB::getDefaultConnection();
                    DB::usingConnection($contender, fn () => DB::transaction(function () use ($reverse, $assertBlockedOn, $primary, $pay): void {
                        $reverse();
                        $assertBlockedOn($primary, $pay, 'customer_credit_accounts');
                    }));
                    DB::usingConnection($contender, $reverse);
                    try {
                        $pay();
                        $this->fail('El abono no debe aplicarse después de eliminar la deuda.');
                    } catch (ValidationException $exception) {
                        $this->assertArrayHasKey('amount', $exception->errors());
                    }
                    $this->assertDatabaseMissing('customer_credit_payments', ['customer_id' => $customer->id]);
                }

                $this->assertSame($paymentFirst ? '60.00' : '0.00', $account->fresh()->current_balance);
                $this->assertSame($paymentFirst ? '60.00' : '0.00', $sale->fresh()->credit_balance);
                $this->assertSame($paymentFirst ? 'completed' : 'cancelled', $sale->fresh()->status);
                $this->assertSame($paymentFirst ? 0 : 1, $request->events()->where('kind', 'commercial_reversed')->count());
                $this->assertSame($paymentFirst ? 0 : 1, DB::table('customer_account_movements')->where('sale_id', $sale->id)->where('type', 'cancellation')->count());
                $this->assertSame($paymentFirst ? 0 : 1, DB::table('cash_register_closing_corrections')->where('sale_id', $sale->id)->count());
                $this->assertDatabaseMissing('cash_movements', ['business_id' => $business->id]);
            }
            Http::assertNothingSent();
        });
    }

    private function withPostgresConnections(callable $test): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('blunk_test', DB::connection()->getDatabaseName());
        $this->assertSame(0, DB::transactionLevel());
        $primary = DB::getDefaultConnection();
        $contender = 'fel_recovery_contender';
        $original = config("database.connections.{$primary}");
        $schema = 'fel_cancel_race_'.bin2hex(random_bytes(8));
        DB::statement('CREATE SCHEMA "'.$schema.'"');
        $connection = array_replace($original, ['search_path' => $schema]);
        config(["database.connections.{$primary}" => $connection, "database.connections.{$contender}" => $connection]);
        DB::purge($primary);

        try {
            $this->assertSame($schema, DB::selectOne('SELECT current_schema() AS name')->name);
            $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
            $test($contender, $schema);
        } finally {
            DB::purge($contender);
            DB::purge($primary);
            config(["database.connections.{$primary}" => $original]);
            DB::statement('DROP SCHEMA "'.$schema.'" CASCADE');
        }
    }
}
