<?php

namespace Tests\Feature;

use App\Models\OperationalIncident;
use App\Models\OperationalMonitorRun;
use App\Models\Business;
use App\Models\ElectronicDocument;
use App\Models\FelCancellationRequest;
use App\Models\FiscalDocumentIntent;
use App\Models\Sale;
use App\Models\User;
use App\Services\Fel\FelCancellationFinalizer;
use App\Services\System\OperationalIncidentManager;
use App\Services\System\OperationalMonitor;
use App\Support\BranchInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OperationalMonitorTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitor_excludes_a_second_execution_after_the_cache_lock_expires(): void
    {
        config(['operational_monitor.enabled' => true, 'operational_monitor.lock_seconds' => 60]);
        $contender = DB::build([...DB::connection()->getConfig(), 'name' => 'monitor_expired_lock_contender']);
        $this->assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $contender->selectOne('SELECT pg_backend_pid() AS pid')->pid);
        $secondRun = null;
        $interleaved = false;
        $previousRuns = OperationalMonitorRun::query()->count();
        $cursor = 'operational-monitor:fel-cancellations:P1';
        Cache::forever($cursor, ['after' => 1, 'through' => 2]);
        DB::listen(function ($query) use ($contender, $cursor, &$secondRun, &$interleaved): void {
            if ($interleaved || $query->sql !== 'select 1') {
                return;
            }
            $interleaved = true;
            $this->travel(61)->seconds();
            try {
                $expired = Cache::lock('operational-monitor:run', 60);
                $this->assertTrue($expired->get());
                $expired->release();
                $secondRun = DB::usingConnection($contender->getName(), function () {
                    DB::beginTransaction();
                    try {
                        return app(OperationalMonitor::class)->run();
                    } finally {
                        DB::rollBack();
                    }
                });
                $this->assertSame(['after' => 1, 'through' => 2], Cache::get($cursor));
            } finally {
                $this->travelBack();
            }
        });

        try {
            $firstRun = app(OperationalMonitor::class)->run();
            $this->assertFalse($firstRun['skipped']);
            $this->assertTrue($interleaved);
            $this->assertTrue($secondRun['skipped']);
            $this->assertDatabaseCount('operational_monitor_runs', $previousRuns + 1);
        } finally {
            $contender->disconnect();
        }
    }

    public function test_manager_deduplicates_an_incident_and_tracks_occurrences(): void
    {
        $manager = app(OperationalIncidentManager::class);
        $manager->observe('monitor:test-db', 'database_unavailable', 'P0', 'Base de datos no disponible.');
        $manager->observe('monitor:test-db', 'database_unavailable', 'P0', 'Base de datos no disponible.');
        $this->assertDatabaseCount('operational_incidents', 1);
        $this->assertSame(2, OperationalIncident::firstOrFail()->occurrence_count);
    }

    public function test_only_super_admin_can_view_or_acknowledge_monitor_incidents(): void
    {
        $incident = OperationalIncident::query()->create([
            'fingerprint' => 'monitor:test-access', 'type' => 'test', 'severity' => 'P1', 'status' => 'open',
            'message' => 'Prueba.', 'detected_at' => now(), 'last_occurred_at' => now(),
        ]);
        $user = User::factory()->create(['is_super_admin' => false]);
        $this->actingAs($user)->get(route('super-admin.system.monitor.index'))->assertForbidden();
        $this->actingAs($user)->post(route('super-admin.system.monitor.acknowledge', $incident))->assertForbidden();
    }

    public function test_absent_incidents_are_resolved_only_for_checks_that_completed(): void
    {
        $manager = app(OperationalIncidentManager::class);
        $queue = OperationalIncident::query()->create([
            'fingerprint' => 'monitor:failed_jobs', 'type' => 'queue_failed_jobs', 'severity' => 'P1', 'status' => 'open',
            'message' => 'Cola.', 'detected_at' => now(), 'last_occurred_at' => now(),
        ]);
        $fiscal = OperationalIncident::query()->create([
            'fingerprint' => 'monitor:fel_stale:1', 'type' => 'fel_stale_intents', 'severity' => 'P0', 'status' => 'open',
            'message' => 'FEL.', 'detected_at' => now(), 'last_occurred_at' => now(),
        ]);

        $manager->recoverAbsent([], ['queue']);

        $this->assertSame(OperationalIncident::RESOLVED, $queue->fresh()->status);
        $this->assertSame(OperationalIncident::OPEN, $fiscal->fresh()->status);
    }

    public function test_super_admin_can_see_the_last_monitor_execution_without_active_incidents(): void
    {
        OperationalMonitorRun::query()->create([
            'status' => 'healthy', 'checks' => ['database' => ['status' => 'ok', 'active_incidents' => 0]],
            'active_incident_count' => 0, 'started_at' => now()->subSecond(), 'finished_at' => now(), 'duration_ms' => 10,
        ]);
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)->get(route('super-admin.system.monitor.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuperAdmin/System/Monitor')
                ->where('lastRun.status', 'healthy')
                ->where('lastRun.active_incident_count', 0)
            );
    }

    public function test_a_truncated_fiscal_intent_sample_never_resolves_existing_fiscal_incidents(): void
    {
        config(['operational_monitor.enabled' => true, 'operational_monitor.fel_stale_minutes' => 5]);
        $firstBusiness = $this->business('Monitor sample one');
        $secondBusiness = $this->business('Monitor sample two');
        $legacy = OperationalIncident::query()->create([
            'fingerprint' => 'monitor:fel_stale:'.$firstBusiness->id,
            'business_id' => $firstBusiness->id,
            'type' => 'fel_stale_intents',
            'severity' => 'P0',
            'status' => OperationalIncident::OPEN,
            'message' => 'FEL.',
            'detected_at' => now(),
            'last_occurred_at' => now(),
        ]);

        foreach (range(1, 101) as $index) {
            $business = $index % 2 === 0 ? $firstBusiness : $secondBusiness;
            $intent = FiscalDocumentIntent::query()->create([
                'business_id' => $business->id,
                'country' => 'GT',
                'provider' => 'digifact',
                'environment' => $index % 3 === 0 ? 'production' : 'test',
                'document_type' => 'invoice',
                'operation_type' => 'sale',
                'internal_reference' => 'MON-SAMPLE-'.$index,
                'idempotency_key' => 'mon-sample-'.$index,
                'status' => FiscalDocumentIntent::UNKNOWN,
                'operation_payload' => [],
                'fiscal_payload' => [],
            ]);
            // updated_at is guarded on FiscalDocumentIntent, so persist the
            // intended stale timestamp without invoking Eloquent timestamps.
            FiscalDocumentIntent::query()->whereKey($intent->id)->update(['updated_at' => now()->subHour()]);
        }

        app(OperationalMonitor::class)->run();

        $this->assertSame(OperationalIncident::OPEN, $legacy->fresh()->status);
        $this->assertSame('partial', OperationalMonitorRun::query()->latest('id')->firstOrFail()->checks['fiscal']['status']);
    }

    public function test_a_successful_partial_fiscal_check_recovers_only_its_technical_failure(): void
    {
        config(['operational_monitor.enabled' => true, 'operational_monitor.fel_stale_minutes' => 5]);
        $business = $this->business('Monitor technical recovery');
        $technical = OperationalIncident::query()->create([
            'fingerprint' => 'monitor:fiscal_check_failed', 'type' => 'monitor_check_failed', 'severity' => 'P1',
            'status' => OperationalIncident::OPEN, 'message' => 'Comprobación fiscal.', 'detected_at' => now(), 'last_occurred_at' => now(),
        ]);
        $stale = OperationalIncident::query()->create([
            'fingerprint' => 'monitor:fel_stale:'.$business->id, 'business_id' => $business->id,
            'type' => 'fel_stale_intents', 'severity' => 'P0', 'status' => OperationalIncident::OPEN,
            'message' => 'FEL.', 'detected_at' => now(), 'last_occurred_at' => now(),
        ]);

        foreach (range(1, 101) as $index) {
            $intent = FiscalDocumentIntent::query()->create([
                'business_id' => $business->id, 'country' => 'GT', 'provider' => 'digifact', 'environment' => 'test',
                'document_type' => 'invoice', 'operation_type' => 'sale', 'internal_reference' => 'MON-TECH-'.$index,
                'idempotency_key' => 'mon-tech-'.$index, 'status' => FiscalDocumentIntent::UNKNOWN,
                'operation_payload' => [], 'fiscal_payload' => [],
            ]);
            // Keep this source genuinely truncated even though updated_at is guarded.
            FiscalDocumentIntent::query()->whereKey($intent->id)->update(['updated_at' => now()->subHour()]);
        }

        app(OperationalMonitor::class)->run();

        $this->assertSame(OperationalIncident::RESOLVED, $technical->fresh()->status);
        $this->assertSame(OperationalIncident::OPEN, $stale->fresh()->status);
    }

    public function test_ignored_test_tenant_preserves_production_monitoring(): void
    {
        config([
            'operational_monitor.enabled' => true,
            'operational_monitor.fel_stale_minutes' => 5,
            'operational_monitor.ignored_test_business_ids' => [],
            'operational_monitor.telegram.token' => null,
            'operational_monitor.telegram.chat_id' => null,
            'operational_monitor.mail_to' => [],
        ]);

        $ignored = $this->business('Ignored test tenant');
        $other = $this->business('Other tenant');

        $createIntent = function ($business, $environment, $reference) {
            $intent = FiscalDocumentIntent::query()->create([
                'business_id' => $business->id,
                'country' => 'GT',
                'provider' => 'digifact',
                'environment' => $environment,
                'document_type' => 'invoice',
                'operation_type' => 'sale',
                'internal_reference' => $reference,
                'idempotency_key' => $reference,
                'status' => FiscalDocumentIntent::UNKNOWN,
                'operation_payload' => [],
                'fiscal_payload' => [],
            ]);

            FiscalDocumentIntent::query()
                ->whereKey($intent->id)
                ->update(['updated_at' => now()->subHour()]);

            return $intent;
        };

        $intent = $createIntent($ignored, 'test', 'MON-IGNORE-TEST');

        app(OperationalMonitor::class)->run();

        $fingerprint = 'monitor:fel_stale:'.$ignored->id;

        $this->assertDatabaseHas('operational_incidents', [
            'fingerprint' => $fingerprint.':test',
            'status' => OperationalIncident::OPEN,
        ]);

        OperationalIncident::query()->create([
            'fingerprint' => $fingerprint,
            'business_id' => $ignored->id,
            'type' => 'fel_stale_intents',
            'severity' => 'P0',
            'status' => OperationalIncident::OPEN,
            'message' => 'Legacy alert.',
            'detected_at' => now(),
            'last_occurred_at' => now(),
        ]);

        config([
            'operational_monitor.ignored_test_business_ids' => [
                $ignored->id,
            ],
        ]);

        app(OperationalMonitor::class)->run();

        foreach ([$fingerprint, $fingerprint.':test'] as $key) {
            $this->assertDatabaseHas('operational_incidents', [
                'fingerprint' => $key,
                'status' => OperationalIncident::RESOLVED,
            ]);
        }

        $this->assertSame(
            FiscalDocumentIntent::UNKNOWN,
            $intent->fresh()->status
        );

        $createIntent($ignored, 'production', 'MON-IGNORE-PROD');
        $createIntent($other, 'test', 'MON-OTHER-TEST');

        app(OperationalMonitor::class)->run();

        $this->assertDatabaseHas('operational_incidents', [
            'fingerprint' => $fingerprint.':production',
            'status' => OperationalIncident::OPEN,
            'severity' => 'P0',
        ]);

        $this->assertDatabaseHas('operational_incidents', [
            'fingerprint' => 'monitor:fel_stale:'.$other->id.':test',
            'status' => OperationalIncident::OPEN,
        ]);

        $this->assertDatabaseHas('operational_incidents', [
            'fingerprint' => $fingerprint.':test',
            'status' => OperationalIncident::RESOLVED,
        ]);
    }

    public function test_monitor_tracks_fel_contingency_and_local_closure_until_complete_without_test_tenant_alerts(): void
    {
        $business = $this->business('FEL contingency monitor');
        $operator = User::factory()->create(['is_super_admin' => true]);
        config([
            'operational_monitor.enabled' => true,
            'operational_monitor.ignored_test_business_ids' => [$business->id],
            'operational_monitor.telegram.token' => null,
            'operational_monitor.telegram.chat_id' => null,
            'operational_monitor.mail_to' => [],
        ]);
        Http::fake();
        $production = $this->cancellationForMonitor($business, $operator, 1, 'production', true);
        $excluded = $this->cancellationForMonitor($business, $operator, 2, 'test', true);
        $warning = $this->cancellationForMonitor($business, $operator, 3, 'production', false);
        $uncertain = $this->cancellationForMonitor($business, $operator, 4, 'production', false);
        $uncertain->update(['status' => FelCancellationRequest::UNKNOWN]);
        $prefix = 'monitor:fel_cancellations:'.$business->id;

        DB::statement("ALTER TABLE fel_incidents ADD CONSTRAINT test_monitor_disallow_warning CHECK (severity <> 'warning')");
        try {
            app(OperationalMonitor::class)->run();
        } finally {
            DB::statement('ALTER TABLE fel_incidents DROP CONSTRAINT test_monitor_disallow_warning');
        }
        $this->assertDatabaseHas('operational_incidents', ['fingerprint' => $prefix.':production:P0', 'status' => OperationalIncident::OPEN]);
        $this->assertDatabaseMissing('operational_incidents', ['fingerprint' => $prefix.':test:P0']);
        $this->assertFalse($excluded->incident()->exists());
        $p1 = OperationalIncident::query()->where('fingerprint', $prefix.':production:P1')->sole();
        $this->assertSame(2, $p1->metadata['incidents_missing']);
        $this->assertSame(1, $p1->metadata['rejected']);
        $this->assertSame(1, $p1->metadata['unknown']);
        $this->assertSame('P0', $production->incident()->sole()->severity);

        $production->update([
            'status' => FelCancellationRequest::CONFIRMED, 'confirmed_at' => now(),
            'response_payload' => ['Codigo' => 1, 'Autorizacion' => $production->uuid],
        ]);
        app(OperationalMonitor::class)->run();
        $p0 = OperationalIncident::query()->where('fingerprint', $prefix.':production:P0')->sole();
        $this->assertSame(1, $p0->metadata['local_closure_pending']);
        $this->assertSame(0, $p1->fresh()->metadata['incidents_missing']);
        $this->assertSame('warning', $warning->incident()->sole()->severity);
        $this->actingAs($operator)->get(route('super-admin.system.monitor.index', ['type' => 'fel_cancellations_pending', 'environment' => 'production']))
            ->assertInertia(fn (Assert $page) => $page->where('incidents.total', 2));

        app(FelCancellationFinalizer::class)->finalize($production, $operator, $business->id);
        app(OperationalMonitor::class)->run();
        $this->assertSame(OperationalIncident::RESOLVED, $p0->fresh()->status);
        $this->assertSame(OperationalIncident::OPEN, $p1->fresh()->status);
        $this->assertSame('resolved', $production->incident()->sole()->status);
        $this->assertSame(1, $production->incident()->count());
        Http::assertNothingSent();
    }

    public function test_monitor_advances_both_priorities_without_closing_unchecked_alerts(): void
    {
        config(['operational_monitor.enabled' => true]);
        Http::fake();
        $business = $this->business('FEL monitor backlog');
        $other = $this->business('FEL monitor outside first page');
        $operator = User::factory()->create(['is_super_admin' => true]);

        for ($number = 1; $number <= 101; $number++) {
            $lastOrdinary = $this->cancellationForMonitor($business, $operator, $number, 'production', false);
        }
        $lastGroup = $this->cancellationForMonitor($other, $operator, 1, 'production', false);
        $fingerprint = "monitor:fel_cancellations:{$other->id}:production:P1";
        $alert = app(OperationalIncidentManager::class)->observe($fingerprint, 'fel_cancellations_pending', 'P1', 'Pendiente', [], $other->id);
        for ($number = 102; $number <= 202; $number++) {
            $lastUrgent = $this->cancellationForMonitor($business, $operator, $number, 'production', true);
        }
        $firstUrgent = FelCancellationRequest::query()->where('commercial_reversal_source', 'contingency')->oldest('id')->firstOrFail();

        app(OperationalMonitor::class)->run();
        $this->assertSame('P0', $firstUrgent->incident()->sole()->severity);
        $this->assertFalse($lastUrgent->incident()->exists());
        $this->assertFalse($lastOrdinary->incident()->exists());
        $this->assertFalse($lastGroup->incident()->exists());
        $this->assertSame(OperationalIncident::OPEN, $alert->fresh()->status);
        $arrivedDuringPass = $this->cancellationForMonitor($business, $operator, 203, 'production', false);

        app(OperationalMonitor::class)->run();
        $this->assertTrue($lastOrdinary->incident()->exists());
        $this->assertTrue($lastGroup->incident()->exists());
        $this->assertSame('P0', $lastUrgent->incident()->sole()->severity);
        $this->assertSame(OperationalIncident::OPEN, $alert->fresh()->status);
        $this->assertFalse($arrivedDuringPass->incident()->exists());

        $this->confirmMonitorCancellation($lastGroup, $operator);
        app(OperationalMonitor::class)->run();
        $this->assertSame(OperationalIncident::RESOLVED, $alert->fresh()->status);
        app(OperationalMonitor::class)->run();
        $this->assertTrue($arrivedDuringPass->incident()->exists());
        Http::assertNothingSent();
    }

    public function test_monitor_recovers_only_abandoned_dispatches_and_clears_the_alert_after_late_confirmation(): void
    {
        config(['operational_monitor.enabled' => true, 'digifact.certification_timeout' => 20, 'digifact.token_timeout' => 10]);
        Http::fake();
        $business = $this->business('FEL dispatched monitor');
        $operator = User::factory()->create(['is_super_admin' => true]);
        $recent = $this->dispatchedCancellation($business, $operator, 1, 15);
        $live = $this->dispatchedCancellation($business, $operator, 2, 180);
        $abandoned = $this->dispatchedCancellation($business, $operator, 3, 180);
        $fingerprint = "monitor:fel_cancellations:{$business->id}:production:P1";

        $contender = DB::build([...DB::connection()->getConfig(), 'name' => 'fel_monitor_contender']);
        $lock = 'fel-cancel:'.$live->id;
        $contender->selectOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
        try {
            app(OperationalMonitor::class)->run();
            $this->assertFalse($recent->incident()->exists());
            $this->assertFalse($live->incident()->exists());
            $this->assertSame(FelCancellationRequest::PENDING, $abandoned->fresh()->status);
            $this->assertSame('completed', $abandoned->sale()->sole()->status);
            $alert = OperationalIncident::query()->where('fingerprint', $fingerprint)->sole();
            $this->assertSame([['cancellation_id' => $abandoned->id, 'sale_id' => $abandoned->sale_id]], $alert->metadata['operations']);
            $this->assertSame(1, $alert->metadata['abandoned_dispatches']);

            app(OperationalMonitor::class)->run();
            $this->assertSame(1, $abandoned->incident()->count());
            $this->assertSame(2, $abandoned->events()->count());
            $this->confirmMonitorCancellation($abandoned, $operator);
        } finally {
            $contender->selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
            $contender->disconnect();
        }

        $this->confirmMonitorCancellation($live, $operator);
        app(OperationalMonitor::class)->run();
        $this->assertFalse($live->incident()->exists());
        $this->assertSame('resolved', $abandoned->incident()->sole()->status);
        $this->assertSame(1, $abandoned->incident()->count());
        $this->assertSame(1, $abandoned->events()->where('kind', 'attempt_result')->count());
        $this->assertSame('cancelled', $abandoned->sale()->sole()->status);
        $this->assertSame('cancelled', $abandoned->electronicDocument()->sole()->status);
        $this->assertDatabaseHas('operational_incidents', ['fingerprint' => $fingerprint, 'status' => OperationalIncident::RESOLVED]);
        Http::assertNothingSent();
    }

    private function dispatchedCancellation(Business $business, User $operator, int $number, int $age): FelCancellationRequest
    {
        $request = $this->cancellationForMonitor($business, $operator, $number, 'production', false);
        $request->update(['status' => FelCancellationRequest::PENDING, 'attempted_at' => now()->subSeconds($age)]);
        $attempt = $request->events()->make(['kind' => 'attempt_started', 'data' => ['tracks_dispatch' => true]]);
        $attempt->created_at = now()->subSeconds($age);
        $attempt->save();
        $dispatched = $request->events()->make(['kind' => 'attempt_dispatched', 'data' => ['attempt_id' => $attempt->id]]);
        $dispatched->created_at = now()->subSeconds($age);
        $dispatched->save();

        return $request;
    }

    private function confirmMonitorCancellation(FelCancellationRequest $request, User $operator): void
    {
        $response = ['Codigo' => 1, 'Autorizacion' => $request->uuid];
        if ($attempt = $request->events()->where('kind', 'attempt_started')->first()) {
            $request->events()->create(['kind' => 'attempt_result', 'data' => ['attempt_id' => $attempt->id, 'response' => $response]]);
        }
        $request->update(['status' => FelCancellationRequest::CONFIRMED, 'confirmed_at' => now(), 'response_payload' => $response]);
        app(FelCancellationFinalizer::class)->finalize($request, $operator, $request->business_id);
    }

    private function cancellationForMonitor(Business $business, User $operator, int $number, string $environment, bool $contingency): FelCancellationRequest
    {
        $branch = BranchInventory::defaultBranchForBusiness($business);
        $uuid = (string) Str::uuid();
        $sale = Sale::query()->create([
            'business_id' => $business->id, 'branch_id' => $branch->id, 'business_number' => $number, 'total' => '100.00',
            'document_type' => 'invoice', 'payment_method' => 'transfer', 'status' => $contingency ? 'cancelled' : 'completed',
            'certification_status' => 'certified', 'fel_uuid' => $uuid,
        ]);
        $document = ElectronicDocument::query()->create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'environment' => $environment,
            'provider' => 'digifact', 'document_type' => 'invoice', 'status' => 'certified', 'uuid' => $uuid,
        ]);
        $sale->update(['electronic_document_id' => $document->id]);

        return FelCancellationRequest::query()->create([
            'business_id' => $business->id, 'sale_id' => $sale->id, 'electronic_document_id' => $document->id,
            'uuid' => $uuid, 'provider' => 'digifact', 'environment' => $environment, 'reason' => 'Prueba de monitor',
            'status' => FelCancellationRequest::REJECTED,
            ...($contingency ? [
                'commercial_reversed_at' => now(), 'commercial_reversed_by' => $operator->id, 'commercial_branch_id' => $branch->id,
                'commercial_reversal_source' => 'contingency', 'commercial_reversal_reason' => 'Contingencia sintética del monitor',
            ] : []),
        ]);
    }

    private function business(string $name): Business
    {
        return Business::query()->create([
            'name' => $name,
            'slug' => str($name)->slug(),
            'currency' => 'GTQ',
            'country' => 'GT',
            'is_active' => true,
        ]);
    }
}
