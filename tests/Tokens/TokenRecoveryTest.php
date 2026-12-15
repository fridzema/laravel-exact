<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Errors\ErrorTranslator;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\OAuth\OAuthState;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tests\Support\CommitThenFailRepository;
use Fridzema\Exact\Tokens\ConditionalTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRecovery;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The cache key of the pair kept for a refresh that replaced $refresh.
 */
function recoveryKey(string $refresh): string
{
    return 'exact:unsaved-tokens:default:'.hash_hmac('sha256', $refresh, Crypt::getKey());
}

function recoverySeed(string $refresh = 'old-refresh', int $secondsLeft = 5): void
{
    app(TokenRepository::class)->store('default', new StoredTokens(str_replace('refresh', 'access', $refresh), $refresh, CarbonImmutable::now()->addSeconds($secondsLeft)));
}

/**
 * Exact answers every refresh with new-access/new-refresh and every Accounts read with an
 * empty page.
 */
function recoveryFakeExact(): void
{
    Http::fake([
        'https://start.exactonline.nl/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        'https://start.exactonline.nl/api/v1/1/crm/Accounts*' => Http::response(['d' => ['results' => []]]),
    ]);
}

/**
 * @return list<string|null> the Authorization header of every Accounts request, in order
 */
function recoveryAccountsBearers(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts'))
        ->map(fn (array $pair): ?string => $pair[0]->header('Authorization')[0] ?? null)
        ->values()
        ->all();
}

function recoveryStoredRefresh(): ?string
{
    return app(TokenRepository::class)->get('default')?->refreshToken;
}

function recoveryAssertNoSecrets(string $message): void
{
    foreach (['old-access', 'old-refresh', 'new-access', 'new-refresh', hash_hmac('sha256', 'old-refresh', Crypt::getKey())] as $secret) {
        expect($message)->not->toContain($secret);
    }
}

/**
 * An array store for exact.lock_store whose put() and get() of kept pairs can be made to
 * fail or to run another process's step first.
 *
 * @return ArrayStore&object{onPut: ?Closure, onGet: ?Closure}
 */
function recoverySpyStore(): ArrayStore
{
    $store = new class extends ArrayStore
    {
        public ?Closure $onPut = null;

        public ?Closure $onGet = null;

        public function get($key): mixed
        {
            if ($this->onGet !== null && str_starts_with($key, 'exact:unsaved-tokens:')) {
                ($this->onGet)($key);
            }

            return parent::get($key);
        }

        public function put($key, $value, $seconds): bool
        {
            if ($this->onPut !== null && str_starts_with($key, 'exact:unsaved-tokens:')) {
                return ($this->onPut)($key);
            }

            return parent::put($key, $value, $seconds);
        }
    };

    Cache::extend('recovery-spy', function () use ($store) {
        return Cache::repository($store);
    });
    config()->set('cache.stores.recovery-spy', ['driver' => 'recovery-spy']);
    config()->set('exact.lock_store', 'recovery-spy');

    return $store;
}

/**
 * @return array<int, string>
 */
function &recoveryFiles(): array
{
    static $files = [];

    return $files;
}

/**
 * A SQLite database in its own file, so a transaction on it is independent of the others.
 */
function recoverySqlite(string $name): void
{
    $path = sys_get_temp_dir().'/exact-recovery-'.$name.'-'.bin2hex(random_bytes(6)).'.sqlite';
    touch($path);
    recoveryFiles()[] = $path;
    config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true]);
}

/**
 * A database cache store as exact.lock_store, with its entries on $data and its locks on $locks.
 */
function recoveryDatabaseStore(string $data, string $locks): void
{
    Schema::connection($data)->create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::connection($locks)->create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config()->set('cache.stores.recovery-db', ['driver' => 'database', 'connection' => $data, 'lock_connection' => $locks, 'table' => 'cache', 'lock_table' => 'cache_locks']);
    config()->set('exact.lock_store', 'recovery-db');
}

afterEach(function (): void {
    $files = &recoveryFiles();
    foreach ($files as $path) {
        File::delete($path);
    }
    $files = [];
});

it('heals a refresh that the caller rolled back', function (): void {
    recoverySeed();
    recoveryFakeExact();

    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));

    expect(recoveryStoredRefresh())->toBe('old-refresh');

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access', 'Bearer new-access'])
        ->and(tokenRequestCount())->toBe(1)
        ->and(recoveryStoredRefresh())->toBe('new-refresh')
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull();
});

it('keeps the pair when the recovery is rolled back too', function (): void {
    recoverySeed();
    recoveryFakeExact();

    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));
    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));

    expect(recoveryStoredRefresh())->toBe('old-refresh')
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->not->toBeNull();

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access', 'Bearer new-access', 'Bearer new-access'])
        ->and(tokenRequestCount())->toBe(1)
        ->and(recoveryStoredRefresh())->toBe('new-refresh')
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull();
});

it('recovers a chain of pairs when a recovered pair was refreshed again and rolled back', function (): void {
    recoverySeed();
    // The first pair expires at once, as if ten minutes passed before the next call.
    Http::fake([
        'https://start.exactonline.nl/api/oauth2/token' => Http::sequence()
            ->push(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '5'])
            ->push(['access_token' => 'newer-access', 'refresh_token' => 'newer-refresh', 'expires_in' => '600'])
            ->push(['error' => 'invalid_grant', 'error_description' => 'spent'], 400),
        'https://start.exactonline.nl/api/v1/1/crm/Accounts*' => Http::response(['d' => ['results' => []]]),
    ]);

    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));
    // Recovers new, refreshes it with new-refresh, and is rolled back again.
    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));

    expect(recoveryStoredRefresh())->toBe('old-refresh')
        ->and(tokenRequestCount())->toBe(2);

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access', 'Bearer newer-access', 'Bearer newer-access'])
        ->and(tokenRequestCount())->toBe(2)
        ->and(recoveryStoredRefresh())->toBe('newer-refresh')
        ->and(app(TokenRepository::class)->get('default')?->isDisconnected())->toBeFalse()
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull()
        ->and(ExactCache::store()->get(recoveryKey('new-refresh')))->toBeNull();
});

it('stops before a spent token when more pairs are kept than one call stores', function (): void {
    recoverySeed('p0-refresh');
    $recovery = new TokenRecovery(app(TokenRepository::class));
    // Each kept pair but the last was refreshed again, so its access token has expired.
    foreach (range(1, 11) as $hop) {
        $recovery->remember('default', 'p'.($hop - 1).'-refresh', new StoredTokens("p{$hop}-access", "p{$hop}-refresh", CarbonImmutable::now()->addSeconds($hop === 11 ? 600 : -60)));
    }
    recoveryFakeExact();

    $thrown = thrownBy(fn () => Exact::connection()->get('crm/Accounts'));

    expect($thrown)->toBeInstanceOf(ExactTransportException::class)
        ->and($thrown->outcome())->toBe(RequestOutcome::NotSent)
        ->and(recoveryStoredRefresh())->toBe('p10-refresh');
    Http::assertNothingSent();

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer p11-access'])
        ->and(tokenRequestCount())->toBe(0)
        ->and(recoveryStoredRefresh())->toBe('p11-refresh');
});

it('keeps the pair until the transaction on the token connection commits', function (): void {
    recoverySeed();
    recoveryFakeExact();

    DB::transaction(function (): void {
        Exact::connection()->get('crm/Accounts');

        expect(ExactCache::store()->get(recoveryKey('old-refresh')))->not->toBeNull();
    });

    expect(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull()
        ->and(recoveryStoredRefresh())->toBe('new-refresh');
});

it('does not take the commit of another connection for the commit of the token connection', function (): void {
    recoverySqlite('recovery_exact');
    config()->set('exact.database_connection', 'recovery_exact');
    (include __DIR__.'/../../database/migrations/create_exact_connections_table.php.stub')->up();
    recoverySeed();
    recoveryFakeExact();

    DB::connection('recovery_exact')->beginTransaction();
    // A transaction on the default connection opens inside it and commits first.
    DB::transaction(fn () => Exact::connection()->get('crm/Accounts'));

    expect(ExactCache::store()->get(recoveryKey('old-refresh')))->not->toBeNull();

    DB::connection('recovery_exact')->rollBack();
    Exact::connection()->get('crm/Accounts');

    expect(tokenRequestCount())->toBe(1)
        ->and(recoveryAccountsBearers())->toBe(['Bearer new-access', 'Bearer new-access'])
        ->and(recoveryStoredRefresh())->toBe('new-refresh');
});

it('reports a kept pair when storing it fails, and stores it on the next call', function (): void {
    recoverySeed();
    recoveryFakeExact();
    ExactConnectionRecord::saving(fn (): bool => false);
    $raw = Exact::connection()->picqer();

    $thrown = thrownBy(fn () => $raw->get('crm/Accounts'));
    $translated = (new ErrorTranslator)->translate($thrown, 'default');

    expect($translated)->toBeInstanceOf(ExactTransportException::class)
        ->and($translated->outcome())->toBe(RequestOutcome::NotSent)
        ->and($translated->getMessage())->toContain('kept and will be stored on the next call')
        ->and($translated->getMessage())->not->toContain('connected again');
    recoveryAssertNoSecrets($translated->getMessage());
    // The unconfirmed pair is off the raw client, and the read was not sent.
    expect($raw->getAccessToken())->toBeNull()
        ->and($raw->getRefreshToken())->toBeNull()
        ->and($raw->getTokenExpires())->toBe(0)
        ->and(recoveryAccountsBearers())->toBe([]);

    ExactConnectionRecord::flushEventListeners();
    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access'])
        ->and(tokenRequestCount())->toBe(1)
        ->and(recoveryStoredRefresh())->toBe('new-refresh');
});

it('says reconnection may be required when the pair can be neither kept nor stored', function (Closure $put): void {
    recoverySpyStore()->onPut = $put;
    recoverySeed();
    recoveryFakeExact();
    ExactConnectionRecord::saving(fn (): bool => false);

    $thrown = thrownBy(fn () => Exact::connection()->get('crm/Accounts'));

    expect($thrown)->toBeInstanceOf(ExactTransportException::class)
        ->and($thrown->outcome())->toBe(RequestOutcome::NotSent)
        ->and($thrown->getMessage())->toContain('exact:connect')
        ->and($thrown->getMessage())->not->toContain('kept');
    recoveryAssertNoSecrets($thrown->getMessage());
    expect(recoveryAccountsBearers())->toBe([]);
})->with([
    'a cache write that returns false' => [fn (): bool => false],
    'a cache write that throws' => [fn (): bool => throw new RuntimeException('Cache is down.')],
]);

it('still stores the pair when it cannot be kept', function (Closure $put): void {
    recoverySpyStore()->onPut = $put;
    recoverySeed();
    recoveryFakeExact();

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access'])
        ->and(recoveryStoredRefresh())->toBe('new-refresh');
})->with([
    'a cache write that returns false' => [fn (): bool => false],
    'a cache write that throws' => [fn (): bool => throw new RuntimeException('Cache is down.')],
]);

it('drops the kept pair on exact:disconnect', function (): void {
    recoverySeed();
    recoveryFakeExact();
    ExactConnectionRecord::saving(fn (): bool => false);

    expect(thrownBy(fn () => Exact::connection()->get('crm/Accounts')))->toBeInstanceOf(ExactTransportException::class)
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->not->toBeNull();

    $this->artisan('exact:disconnect', ['--force' => true])->assertSuccessful();

    expect(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull()
        ->and(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('disconnects a connection whose tokens no longer decrypt', function (): void {
    recoverySeed();
    // As after an APP_KEY change: the stored values no longer decrypt.
    DB::table('exact_connections')->where('name', 'default')->update(['refresh_token' => 'not-a-payload', 'access_token' => 'not-a-payload']);

    $this->artisan('exact:disconnect', ['--force' => true])->assertSuccessful();

    expect(DB::table('exact_connections')->where('name', 'default')->exists())->toBeFalse();
});

it('keeps a newer entry when a delayed refresh writes and cleans up its own generation', function (): void {
    recoverySeed('mid-refresh');
    $recovery = new TokenRecovery(app(TokenRepository::class));

    expect($recovery->remember('default', 'mid-refresh', new StoredTokens('newest-access', 'newest-refresh', CarbonImmutable::now()->addSeconds(600))))->toBeTrue();

    // A process that refreshed from old-refresh long ago writes its entry late, then cleans up.
    $recovery->remember('default', 'old-refresh', new StoredTokens('mid-access', 'mid-refresh', CarbonImmutable::now()->addSeconds(600)));
    $recovery->forget('default', 'old-refresh');

    expect(ExactCache::store()->get(recoveryKey('mid-refresh')))->not->toBeNull();

    recoveryFakeExact();
    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer newest-access'])
        ->and(tokenRequestCount())->toBe(0)
        ->and(recoveryStoredRefresh())->toBe('newest-refresh');
});

it('keeps the reconnect and sends nothing when the pair is replaced during recovery', function (): void {
    $store = recoverySpyStore();
    recoverySeed();
    recoveryFakeExact();
    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));
    // Another process reconnects while this one recovers the kept pair.
    $store->onGet = function (string $key): void {
        if ($key === recoveryKey('old-refresh')) {
            app(TokenRepository::class)->store('default', new StoredTokens('reconnected-access', 'reconnected-refresh', CarbonImmutable::now()->addSeconds(600)));
        }
    };

    $thrown = thrownBy(fn () => Exact::connection()->get('crm/Accounts'));
    $store->onGet = null;

    expect($thrown)->toBeInstanceOf(ExactTransportException::class)
        ->and($thrown->outcome())->toBe(RequestOutcome::NotSent)
        ->and($thrown->getMessage())->toContain('connected again')
        ->and(recoveryAccountsBearers())->toBe(['Bearer new-access'])
        ->and(recoveryStoredRefresh())->toBe('reconnected-refresh')
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull();

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access', 'Bearer reconnected-access'])
        ->and(tokenRequestCount())->toBe(1);
});

it('goes on from a kept pair that a retried write finds already stored', function (): void {
    recoverySeed();
    recoveryFakeExact();
    $repository = new CommitThenFailRepository(app(TokenRepository::class));
    app()->instance(TokenRepository::class, $repository);
    app()->forgetScopedInstances();
    (new TokenRecovery($repository))->remember('default', 'old-refresh', new StoredTokens('new-access', 'new-refresh', CarbonImmutable::now()->addSeconds(600)));

    Exact::connection()->get('crm/Accounts');

    expect($repository->replaces)->toBe(2)
        ->and(recoveryAccountsBearers())->toBe(['Bearer new-access'])
        ->and(tokenRequestCount())->toBe(0)
        ->and(recoveryStoredRefresh())->toBe('new-refresh')
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull();
});

it('imports a pair kept by an earlier version once', function (): void {
    recoverySeed();
    recoveryFakeExact();
    ExactCache::store()->put('exact:unsaved-tokens:default', Crypt::encrypt([
        'access_token' => 'legacy-access',
        'refresh_token' => 'legacy-refresh',
        'expires_at' => CarbonImmutable::now()->addSeconds(600)->getTimestamp(),
        'replaces' => 'old-refresh',
    ]), now()->addDays(30));

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer legacy-access'])
        ->and(tokenRequestCount())->toBe(0)
        ->and(recoveryStoredRefresh())->toBe('legacy-refresh')
        ->and(ExactCache::store()->get('exact:unsaved-tokens:default'))->toBeNull()
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull();
});

it('retires a stale pair kept by an earlier version', function (): void {
    recoverySeed();
    recoveryFakeExact();
    ExactCache::store()->put('exact:unsaved-tokens:default', Crypt::encrypt([
        'access_token' => 'legacy-access',
        'refresh_token' => 'legacy-refresh',
        'expires_at' => CarbonImmutable::now()->addSeconds(600)->getTimestamp(),
        'replaces' => 'refresh-before-a-reconnect',
    ]), now()->addDays(30));

    Exact::connection()->get('crm/Accounts');

    expect(recoveryAccountsBearers())->toBe(['Bearer new-access'])
        ->and(tokenRequestCount())->toBe(1)
        ->and(recoveryStoredRefresh())->toBe('new-refresh')
        ->and(ExactCache::store()->get('exact:unsaved-tokens:default'))->toBeNull();
});

it('refuses an array recovery store inside a transaction outside tests', function (): void {
    recoverySeed();
    recoveryFakeExact();
    $this->app['env'] = 'production';

    $thrown = null;
    rolledBack(function () use (&$thrown): void {
        $thrown = thrownBy(fn () => Exact::connection()->get('crm/Accounts'));
    });

    expect($thrown)->toBeInstanceOf(ExactConfigurationException::class);
    Http::assertNothingSent();
});

it('refuses a database recovery store inside the transaction of the token writes', function (): void {
    recoverySqlite('recovery_locks');
    recoveryDatabaseStore(data: 'testing', locks: 'recovery_locks');
    recoverySeed();
    recoveryFakeExact();

    $thrown = null;
    rolledBack(function () use (&$thrown): void {
        $thrown = thrownBy(fn () => Exact::connection()->get('crm/Accounts'));
    });

    expect($thrown)->toBeInstanceOf(ExactConfigurationException::class);
    Http::assertNothingSent();

    // Outside a transaction the same store keeps the pair until it is stored.
    Exact::connection()->get('crm/Accounts');

    expect(recoveryStoredRefresh())->toBe('new-refresh')
        ->and(tokenRequestCount())->toBe(1)
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->toBeNull();
});

it('refuses transactional locks', function (): void {
    recoverySqlite('recovery_data');
    recoverySqlite('recovery_locks');
    recoveryDatabaseStore(data: 'recovery_data', locks: 'recovery_locks');
    recoverySeed();
    recoveryFakeExact();

    $thrown = null;
    rolledBack(function () use (&$thrown): void {
        $thrown = thrownBy(fn () => Exact::connection()->get('crm/Accounts'));
    }, 'recovery_locks');

    expect($thrown)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($thrown->getMessage())->toContain('transactional lock');
    Http::assertNothingSent();
});

it('refreshes inside a transaction when the tokens have their own database', function (): void {
    recoverySqlite('recovery_exact');
    recoverySqlite('recovery_locks');
    config()->set('exact.database_connection', 'recovery_exact');
    (include __DIR__.'/../../database/migrations/create_exact_connections_table.php.stub')->up();
    recoveryDatabaseStore(data: 'testing', locks: 'recovery_locks');
    recoverySeed();
    recoveryFakeExact();

    rolledBack(fn () => Exact::connection()->get('crm/Accounts'));

    expect(recoveryStoredRefresh())->toBe('new-refresh');

    Exact::connection()->get('crm/Accounts');

    expect(tokenRequestCount())->toBe(1)
        ->and(recoveryAccountsBearers())->toBe(['Bearer new-access', 'Bearer new-access']);
});

it('asks to connect again when the callback cannot store the pair', function (): void {
    recoveryFakeExact();
    ExactConnectionRecord::saving(fn (): bool => false);
    $state = app(OAuthState::class)->issue('default');

    $this->get("/exact/callback/default?code=abc&state={$state}")
        ->assertStatus(502)
        ->assertSee('Start the connection again');

    expect(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('refuses the callback before the code exchange when the tokens would be written in a transaction', function (): void {
    // An independent recovery store does not help a first pair: no earlier pair can be recovered.
    recoverySqlite('recovery_data');
    recoverySqlite('recovery_locks');
    recoveryDatabaseStore(data: 'recovery_data', locks: 'recovery_locks');
    recoveryFakeExact();
    $state = app(OAuthState::class)->issue('default');
    $this->app['env'] = 'production';

    DB::beginTransaction();

    try {
        $this->get("/exact/callback/default?code=abc&state={$state}")->assertStatus(500);
    } finally {
        DB::rollBack();
    }

    Http::assertNothingSent();
    expect(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('reports a pair that could not be kept once the transaction holding its write rolls back', function (): void {
    recoverySpyStore()->onPut = fn (): bool => false;
    recoverySeed();
    recoveryFakeExact();
    Exceptions::fake();

    rolledBack(function (): void {
        Exact::connection()->get('crm/Accounts');

        Exceptions::assertNothingReported();
    });

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(function (ExactTransportException $exception): bool {
        recoveryAssertNoSecrets($exception->getMessage());

        return str_contains($exception->getMessage(), 'rolled back') && str_contains($exception->getMessage(), 'exact:connect');
    });
    expect(recoveryStoredRefresh())->toBe('old-refresh');
})->skip(fn (): bool => ! method_exists(DatabaseTransactionRecord::class, 'addCallbackForRollback'), 'Rollback callbacks arrived in Laravel 12.10.');

it('reports nothing when the transaction holding the write of a pair that could not be kept commits', function (): void {
    recoverySpyStore()->onPut = fn (): bool => false;
    recoverySeed();
    recoveryFakeExact();
    Exceptions::fake();

    DB::transaction(fn () => Exact::connection()->get('crm/Accounts'));

    Exceptions::assertNothingReported();
    expect(recoveryStoredRefresh())->toBe('new-refresh');
})->skip(fn (): bool => ! method_exists(DatabaseTransactionRecord::class, 'addCallbackForRollback'), 'Rollback callbacks arrived in Laravel 12.10.');

it('reports at once a pair that could not be kept when the transaction holding its write cannot be followed', function (): void {
    recoverySpyStore()->onPut = fn (): bool => false;
    recoverySeed();
    recoveryFakeExact();
    Exceptions::fake();
    // As on a Laravel version without rollback callbacks: the transaction cannot be followed.
    app()->instance('db.transactions', new class extends DatabaseTransactionsManager
    {
        public function callbackApplicableTransactions(): Collection
        {
            return new Collection;
        }
    });

    DB::transaction(function (): void {
        Exact::connection()->get('crm/Accounts');

        Exceptions::assertReported(fn (ExactTransportException $exception): bool => str_contains($exception->getMessage(), 'until that transaction commits'));
    });
});

function recoveryKeptPair(): StoredTokens
{
    return new StoredTokens('kept-access', 'kept-refresh', CarbonImmutable::now()->addSeconds(600));
}

it('does not store a kept pair over a disconnected connection', function (): void {
    $tokens = app(TokenRepository::class);
    $recovery = new TokenRecovery($tokens);
    recoverySeed();
    expect($recovery->remember('default', 'old-refresh', recoveryKeptPair()))->toBeTrue();
    $tokens->markDisconnected('default', 'invalid_grant');

    $recovery->recover('default', $tokens->get('default'));

    expect($tokens->get('default')?->isDisconnected())->toBeTrue()
        ->and(ExactCache::store()->get(recoveryKey('old-refresh')))->not->toBeNull();
});

it('keeps a pair it could not store and reports that nothing was sent', function (): void {
    recoverySeed();
    $failing = new class(app(TokenRepository::class)) implements ConditionalTokenRepository
    {
        public function __construct(private readonly TokenRepository $inner) {}

        public function get(string $name): ?StoredTokens
        {
            return $this->inner->get($name);
        }

        public function store(string $name, StoredTokens $tokens): void
        {
            $this->inner->store($name, $tokens);
        }

        public function replace(string $name, string $expectedRefreshToken, StoredTokens $tokens): bool
        {
            throw new RuntimeException('database down');
        }

        public function markDisconnected(string $name, string $error): void
        {
            $this->inner->markDisconnected($name, $error);
        }

        public function forget(string $name): void
        {
            $this->inner->forget($name);
        }
    };
    $recovery = new TokenRecovery($failing);
    $recovery->remember('default', 'old-refresh', recoveryKeptPair());

    expect(fn () => $recovery->recover('default', $failing->get('default')))
        ->toThrow(function (ExactTransportException $exception): void {
            expect($exception->outcome())->toBe(RequestOutcome::NotSent)
                ->and($exception->getMessage())->toContain('could not be stored; the request was not sent');
        });
    expect(ExactCache::store()->get(recoveryKey('old-refresh')))->not->toBeNull()
        ->and(recoveryStoredRefresh())->toBe('old-refresh');
});

it('reports a token change it cannot read back as not sent', function (): void {
    $unreadable = new class implements TokenRepository
    {
        public function get(string $name): ?StoredTokens
        {
            throw new RuntimeException('database down');
        }

        public function store(string $name, StoredTokens $tokens): void {}

        public function markDisconnected(string $name, string $error): void {}

        public function forget(string $name): void {}
    };

    $exception = (new TokenRecovery($unreadable))->superseded('default');

    expect($exception)->toBeInstanceOf(ExactTransportException::class)
        ->and($exception->outcome())->toBe(RequestOutcome::NotSent)
        ->and($exception->getPrevious())->toBeInstanceOf(RuntimeException::class);
});

it('stops before any request when a pair kept by an earlier version cannot be moved', function (): void {
    recoverySeed();
    recoveryFakeExact();
    $store = recoverySpyStore();
    ExactCache::store()->put('exact:unsaved-tokens:default', Crypt::encrypt([
        'access_token' => 'legacy-access',
        'refresh_token' => 'legacy-refresh',
        'expires_at' => CarbonImmutable::now()->addSeconds(600)->getTimestamp(),
        'replaces' => 'old-refresh',
    ]), now()->addDays(30));
    $store->onPut = fn (): bool => false;

    expect(fn () => Exact::connection()->get('crm/Accounts'))
        ->toThrow(ExactTransportException::class, 'by an earlier version could not be moved; the request was not sent.');
    expect(tokenRequestCount())->toBe(0)
        ->and(recoveryAccountsBearers())->toBe([])
        ->and(ExactCache::store()->get('exact:unsaved-tokens:default'))->not->toBeNull();
});

it('stops before any request when kept pairs cannot be read, without naming the cache key', function (): void {
    recoverySeed();
    recoveryFakeExact();
    $store = recoverySpyStore();
    $store->onGet = function (string $key): never {
        throw new RuntimeException("cache down reading {$key}");
    };

    try {
        Exact::connection()->get('crm/Accounts');
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->outcome())->toBe(RequestOutcome::NotSent)
            ->and($exception->getMessage())->toBe('The token pairs kept for Exact connection "default" could not be read; the request was not sent.')
            ->and($exception->getPrevious())->toBeNull();
    }

    expect(tokenRequestCount())->toBe(0)
        ->and(recoveryAccountsBearers())->toBe([]);
});

it('ignores a kept entry that is not a token pair and refreshes as usual', function (): void {
    recoverySeed();
    recoveryFakeExact();
    ExactCache::store()->put(recoveryKey('old-refresh'), Crypt::encrypt(['unexpected' => 'shape']), now()->addDays(30));

    Exact::connection()->get('crm/Accounts');

    expect(tokenRequestCount())->toBe(1)
        ->and(recoveryStoredRefresh())->toBe('new-refresh');
});
