<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class FuelHttpWorker
{
    public static function create(string $path, array $headers, array $body, string $applicationName): Process
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            [$path, $headers, $body, $name] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            \Illuminate\Support\Facades\DB::selectOne("SELECT set_config('application_name', ?, false)", [$name]);
            $request = \Illuminate\Http\Request::create($path, 'POST', server: [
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
        ], json_encode([$path, $headers, $body, $applicationName], JSON_THROW_ON_ERROR), 15);
    }

    public static function waitForLock(Process $worker, string $applicationName, string $table): void
    {
        $deadline = microtime(true) + 10;
        do {
            DB::selectOne('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne(
                "SELECT pid FROM pg_stat_activity WHERE application_name = ?
                    AND wait_event_type = 'Lock' AND query LIKE ?",
                [$applicationName, '%"'.$table.'"%for update%'],
            );
            if ($waiting) {
                return;
            }

            usleep(20_000);
        } while ($worker->isRunning() && microtime(true) < $deadline);

        throw new RuntimeException("The HTTP worker did not wait for a row lock on {$table}.");
    }

    public static function response(Process $worker): array
    {
        if ($worker->wait() !== 0) {
            throw new RuntimeException('The independent Fuel HTTP worker failed.');
        }

        return json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
