<?php

use Fridzema\Exact\Tests\Integration\IntegrationTestCase;
use Fridzema\Exact\Tests\TestCase;

// tests/Integration runs against Postgres, Redis and real processes on a base of its own,
// as the integration group; everything else uses the SQLite and array-cache TestCase.
uses(TestCase::class)->in(...array_values(array_filter(
    glob(__DIR__.'/*') ?: [],
    static fn (string $path): bool => $path !== __DIR__.'/Integration',
)));
uses(IntegrationTestCase::class)->group('integration')->in('Integration');
