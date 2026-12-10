<?php

namespace Tests;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (in_array(DatabaseTruncation::class, class_uses_recursive(static::class), true)) {
            // These tests commit rows for independent connections. RefreshDatabase
            // only rolls back rows written by the test that owns its transaction.
            $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        }

        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }
}
