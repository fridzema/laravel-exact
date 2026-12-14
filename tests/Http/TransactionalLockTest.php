<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * @return array<int, string>
 */
function &txLockFiles(): array
{
    static $files = [];

    return $files;
}

/**
 * A SQLite database in its own file, so a transaction on it is independent of the others.
 */
function txLockSqlite(string $name): void
{
    $path = sys_get_temp_dir().'/exact-txlock-'.$name.'-'.bin2hex(random_bytes(6)).'.sqlite';
    touch($path);
    txLockFiles()[] = $path;
    config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
}

/**
 * A database cache store as exact.lock_store with $settings, and its lock table on $locks.
 *
 * @param  array<string, string>  $settings
 */
function txLockStore(array $settings, string $locks): void
{
    Schema::connection($locks)->create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config()->set('cache.stores.txlock-db', ['driver' => 'database', 'table' => 'cache', 'lock_table' => 'cache_locks', ...$settings]);
    config()->set('exact.lock_store', 'txlock-db');
}

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(600)));
    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);
});

afterEach(function (): void {
    $files = &txLockFiles();
    foreach ($files as $path) {
        File::delete($path);
    }
    $files = [];
});

it('refuses a request whose turn would be taken inside a transaction, before sending it', function (array $settings): void {
    txLockSqlite('txlock_other');
    txLockStore($settings, locks: 'testing');

    $thrown = null;
    DB::transaction(function () use (&$thrown): void {
        $thrown = rescue(fn () => Exact::connection()->get('crm/Accounts'), fn (Throwable $e): Throwable => $e, false);
    });

    expect($thrown)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($thrown->outcome())->toBe(RequestOutcome::NotSent)
        ->and($thrown->getMessage())->toContain('transactional lock')
        ->and($thrown->getMessage())->toContain('"testing"');
    Http::assertNothingSent();
})->with([
    'locks on the default connection' => [[]],
    'locks on the store connection' => [['connection' => 'testing']],
    'locks on the lock connection' => [['connection' => 'txlock_other', 'lock_connection' => 'testing']],
]);

it('sends a request on a database lock store outside a transaction', function (): void {
    txLockStore(['connection' => 'testing'], locks: 'testing');

    Exact::connection()->get('crm/Accounts');

    Http::assertSentCount(1);
});

it('sends a request inside a transaction when the locks have a connection of their own', function (): void {
    txLockSqlite('txlock_locks');
    txLockStore(['connection' => 'testing', 'lock_connection' => 'txlock_locks'], locks: 'txlock_locks');

    DB::transaction(fn () => Exact::connection()->get('crm/Accounts'));

    Http::assertSentCount(1);
});

it('does not check the lock connection when requests are not sequenced', function (): void {
    config()->set('exact.sequential_requests', false);
    txLockStore(['connection' => 'testing'], locks: 'testing');

    DB::transaction(fn () => Exact::connection()->get('crm/Accounts'));

    Http::assertSentCount(1);
});
