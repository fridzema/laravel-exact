<?php

use Fridzema\Exact\Tests\Integration\IntegrationTestCase;
use Fridzema\Exact\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// tests/Integration runs against Postgres, Redis and real processes on a base of its own,
// as the integration group; everything else uses the SQLite and array-cache TestCase.
uses(TestCase::class)->in(...array_values(array_filter(
    glob(__DIR__.'/*') ?: [],
    static fn (string $path): bool => $path !== __DIR__.'/Integration',
)));
uses(IntegrationTestCase::class)->group('integration')->in('Integration');

/**
 * The exception $callback throws, or null when it returns.
 */
function thrownBy(callable $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

/**
 * Run $callback in a transaction on $connection that the caller then rolls back. Only
 * that rollback is swallowed, checked by identity: anything else the callback or the
 * transaction throws reaches the test.
 */
function rolledBack(callable $callback, ?string $connection = null): void
{
    $rollback = new RuntimeException('caller rollback');

    try {
        DB::connection($connection)->transaction(function () use ($callback, $rollback): void {
            $callback();

            throw $rollback;
        });
    } catch (Throwable $exception) {
        if ($exception !== $rollback) {
            throw $exception;
        }
    }
}

/**
 * How many requests to the OAuth token endpoint Http::fake() has recorded.
 */
function tokenRequestCount(): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'oauth2/token'))->count();
}
