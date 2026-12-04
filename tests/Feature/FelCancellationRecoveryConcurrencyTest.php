<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\Sale;
use App\Models\User;
use App\Services\Fel\FelCancellationRequestService;
use App\Support\BranchInventory;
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
        } finally {
            DB::purge($contender);
            DB::purge($primary);
            config(["database.connections.{$primary}" => $original]);
            DB::statement('DROP SCHEMA "'.$schema.'" CASCADE');
        }
    }
}
