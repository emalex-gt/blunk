<?php

namespace Tests\Feature;

use App\Models\PaymentConfirmation;
use App\Services\PaymentConfirmationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

class PaymentConfirmationConcurrencyTest extends PaymentConfirmationTestCase
{
    use DatabaseMigrations;

    protected function beforeRefreshingDatabase(): void
    {
        parent::beforeRefreshingDatabase();
    }

    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        // The committed fixture must be visible to both connections. A fresh schema
        // on the next test avoids relying on unrelated legacy down migrations.
        $this->beforeApplicationDestroyed(function () {
            RefreshDatabaseState::$migrated = false;
        });
    }

    public function test_payment_confirmation_serializes_competing_writers_and_rejects_stale_request(): void
    {
        [, , $user, $product] = $this->tenant();
        $this->configure(['sale' => ['transfer']]);
        $this->sell($product, 'concurrent-payment-test');
        $record = PaymentConfirmation::query()->sole();
        $service = app(PaymentConfirmationService::class);
        $primary = DB::getDefaultConnection();
        config(['database.connections.confirmation_contender' => config("database.connections.$primary")]);

        try {
            DB::transaction(function () use ($record, $service, $user) {
                $scope = fn () => PaymentConfirmation::query()->where('business_id', $record->business_id);
                $this->assertSame('updated', $service->transition($scope(), $record->id, 'observe', 0, $user->id, 'Primera revisión'));

                DB::usingConnection('confirmation_contender', function () use ($scope, $record, $service, $user) {
                    DB::statement("SET lock_timeout TO '150ms'");
                    try {
                        $service->transition($scope(), $record->id, 'confirm', 0, $user->id, null);
                        $this->fail('La segunda conexión no esperó por la fila bloqueada.');
                    } catch (QueryException $exception) {
                        $this->assertSame('55P03', $exception->errorInfo[0]);
                    }
                });
            });

            DB::usingConnection('confirmation_contender', function () use ($record, $service, $user) {
                $scope = PaymentConfirmation::query()->where('business_id', $record->business_id);
                $this->assertSame('rejected', $service->transition($scope, $record->id, 'confirm', 0, $user->id, null));
            });

            $this->assertSame('observed', $record->refresh()->status);
            $this->assertSame(1, $record->version);
            $this->assertSame(1, $record->history()->count());
        } finally {
            DB::purge('confirmation_contender');
        }
    }
}
