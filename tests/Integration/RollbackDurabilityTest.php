<?php

declare(strict_types=1);

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Facades\Exact;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

it('keeps a pair refreshed on its own token connection when the caller rolls back', function (): void {
    // exact_tokens is a second connection entry: another session on the same tables.
    $this->share(['exact.database_connection' => 'exact_tokens']);
    $this->migrateTokenTable();
    $this->storePair('old-access', 'old-refresh', 5);

    $refreshed = null;
    $this->rolledBack(function () use (&$refreshed): void {
        $refreshed = Exact::connection()->refresh();
    });

    $stored = DB::connection('pgsql')->table('exact_connections')->where('name', 'default')->value('refresh_token');

    expect($refreshed)->toBeTrue()
        ->and(DB::connection('pgsql')->transactionLevel())->toBe(0)
        ->and($this->tokenRequests('refresh_token'))->toHaveCount(1)
        ->and(Crypt::decryptString((string) $stored))->toBe('refreshed-refresh-1')
        ->and($this->storedPair()?->refreshToken)->toBe('refreshed-refresh-1')
        ->and($this->keptPairs())->toBe([]);
})->group('integration');

it('refuses a database cache that a rollback would take the pair or the lock from', function (string $data, string $locks, string $rolledBack, string $reason): void {
    $this->migrateTokenTable();
    $this->useDatabaseCache($data, $locks);
    $this->storePair('old-access', 'old-refresh', 5);

    $thrown = null;
    $this->rolledBack(function () use (&$thrown): void {
        $thrown = $this->caught(fn () => Exact::connection()->get('crm/Accounts'));
    }, $rolledBack);

    expect($thrown)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($thrown?->getMessage())->toContain($reason)
        ->and($this->requests())->toBe([]);

    // Outside a transaction the same store keeps the pair until it is stored.
    Exact::connection()->get('crm/Accounts');

    expect($this->storedPair()?->refreshToken)->toBe('refreshed-refresh-1')
        ->and($this->tokenRequests())->toHaveCount(1)
        ->and(DB::connection($data)->table('cache')->where('key', 'like', '%exact:unsaved-tokens:%')->count())->toBe(0);
})->with([
    'pair kept in the transaction of the token writes' => ['pgsql', 'cache_locks', 'pgsql', 'would keep a refreshed pair inside a transaction'],
    'locks taken inside a transaction' => ['cache_data', 'cache_locks', 'cache_locks', 'transactional lock'],
])->group('integration');

it('refreshes inside a transaction with a database cache when the tokens have their own connection', function (): void {
    $this->share(['exact.database_connection' => 'exact_tokens']);
    $this->migrateTokenTable();
    $this->useDatabaseCache('pgsql', 'cache_locks');
    $this->storePair('old-access', 'old-refresh', 5);

    $this->rolledBack(fn () => Exact::connection()->get('crm/Accounts'));

    expect($this->storedPair()?->refreshToken)->toBe('refreshed-refresh-1');

    Exact::connection()->get('crm/Accounts');

    expect($this->tokenRequests())->toHaveCount(1)
        ->and(array_column($this->requests('/crm/Accounts'), 'bearer'))->toBe(array_fill(0, 2, hash('sha256', 'refreshed-access-1')));
})->group('integration');

it('recovers the chain of pairs two rolled-back refreshes left behind', function (): void {
    // The tokens are written on the default connection, inside the caller's transactions;
    // Redis keeps each refreshed pair until it is stored.
    $this->migrateTokenTable();
    $this->storePair('old-access', 'old-refresh', 5);
    // The first pair expires at once, as if ten minutes passed before the next call.
    $this->control('FAKE_EXACT_TOKEN_SCRIPT', json_encode([
        ['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '5'],
        ['access_token' => 'newer-access', 'refresh_token' => 'newer-refresh', 'expires_in' => '600'],
        ['status' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'spent']],
    ], JSON_THROW_ON_ERROR));

    $this->rolledBack(fn () => Exact::connection()->get('crm/Accounts'));
    // Recovers new, refreshes it with new-refresh, and is rolled back again.
    $this->rolledBack(fn () => Exact::connection()->get('crm/Accounts'));

    expect($this->storedPair()?->refreshToken)->toBe('old-refresh')
        ->and($this->tokenRequests())->toHaveCount(2)
        ->and($this->keptPairs())->toHaveCount(2);

    Exact::connection()->get('crm/Accounts');

    $stored = $this->storedPair();

    expect(array_column($this->requests('/crm/Accounts'), 'bearer'))->toBe([hash('sha256', 'new-access'), hash('sha256', 'newer-access'), hash('sha256', 'newer-access')])
        ->and(array_column($this->tokenRequests(), 'refresh_token'))->toBe([hash('sha256', 'old-refresh'), hash('sha256', 'new-refresh')])
        ->and($stored?->refreshToken)->toBe('newer-refresh')
        ->and($stored?->isDisconnected())->toBeFalse()
        ->and($this->keptPairs())->toBe([]);
})->group('integration');
