<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Tests\Support\FailingLockStore;
use Fridzema\Exact\Tokens\InMemoryTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->originalNow = CarbonImmutable::getTestNow();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow($this->originalNow);
});

function doctorConnect(string $name = 'default', string $access = 'access', string $refresh = 'refresh'): void
{
    app(TokenRepository::class)->store($name, new StoredTokens($access, $refresh, CarbonImmutable::now()->addMinutes(10)));
}

/**
 * @param  array<string, mixed>  $options
 * @return array{int, string} the exit code and the output
 */
function doctorRun(array $options = []): array
{
    $exitCode = Artisan::call('exact:doctor', $options);

    return [$exitCode, Artisan::output()];
}

/**
 * A database cache store as exact.lock_store, with its data and its locks on the given
 * connections; null leaves the key out, so Laravel's own defaults apply.
 */
function doctorDatabaseStore(?string $data, ?string $locks): void
{
    foreach (['doctor_data', 'doctor_locks'] as $name) {
        config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    Schema::connection($locks ?? $data ?? 'testing')->create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config()->set('cache.stores.doctor-db', array_filter(['driver' => 'database', 'table' => 'cache', 'connection' => $data, 'lock_connection' => $locks]));
    config()->set('exact.lock_store', 'doctor-db');
}

/**
 * Token storage on a connection that reports $driver and whose session runs in $timezone:
 * it answers the UNIX_TIMESTAMP comparisons of the timezone check as MySQL would, but only
 * when it is asked on the writer. Everything else runs on an in-memory SQLite database.
 */
function doctorSessionTimezone(string $driver, string $timezone): void
{
    config()->set('database.connections.doctor_mysql', ['driver' => $driver, 'database' => ':memory:', 'prefix' => '']);
    config()->set('exact.database_connection', 'doctor_mysql');

    DB::extend('doctor_mysql', fn (array $config, string $name): SQLiteConnection => new class(new PDO('sqlite::memory:'), [...$config, 'name' => $name], $timezone) extends SQLiteConnection
    {
        /**
         * @param  array<string, mixed>  $config
         */
        public function __construct(PDO $pdo, array $config, private readonly string $timezone)
        {
            parent::__construct($pdo, ':memory:', '', $config);
        }

        public function scalar($query, $bindings = [], $useReadPdo = true): mixed
        {
            if ($useReadPdo !== false || ! preg_match_all("/UNIX_TIMESTAMP\('([^']+)'\) = (\d+)/", $query, $checks, PREG_SET_ORDER)) {
                return parent::scalar($query, $bindings, $useReadPdo);
            }

            foreach ($checks as [, $wallClock, $timestamp]) {
                if (CarbonImmutable::parse($wallClock, $this->timezone)->getTimestamp() !== (int) $timestamp) {
                    return 0;
                }
            }

            return 1;
        }
    });
}

/**
 * A repository that hands out a stored pair on the doctor's own read and throws a
 * RuntimeException on every read after it.
 */
function doctorFailingAfterFirstRead(): TokenRepository
{
    return new class implements TokenRepository
    {
        private int $reads = 0;

        public function get(string $name): ?StoredTokens
        {
            if ($this->reads++ > 0) {
                throw new RuntimeException('doctor-db-down');
            }

            return new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10));
        }

        public function store(string $name, StoredTokens $tokens): void {}

        public function markDisconnected(string $name, string $error): void {}

        public function forget(string $name): void {}
    };
}

function doctorPlainRepository(): TokenRepository
{
    return new class implements TokenRepository
    {
        public function get(string $name): ?StoredTokens
        {
            return null;
        }

        public function store(string $name, StoredTokens $tokens): void {}

        public function markDisconnected(string $name, string $error): void {}

        public function forget(string $name): void {}
    };
}

it('reports each connection that parses and fails one that does not, without its secret', function (): void {
    doctorConnect();
    config()->set('exact.connections.broken', ['client_id' => 'broken-id', 'client_secret' => 'broken-secret']);

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[ok] connection default: configured')
        ->toContain('[fail] connection broken: Exact connection "broken" needs client_id, client_secret and redirect_uri.')
        ->not->toContain('broken-secret')
        ->not->toContain('tokens broken')
        ->and($exitCode)->toBe(1);
});

it('fails when no connection is configured', function (): void {
    config()->set('exact.connections', []);

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] connections: exact.connections is empty')
        ->and($exitCode)->toBe(1);
});

it('warns that an array lock store holds its locks in one process only', function (): void {
    doctorConnect();

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[warn] lock store: "array" can lock, but in one process only')
        ->and($exitCode)->toBe(0);
});

it('warns that a file lock store holds its locks on one host only', function (): void {
    $path = sys_get_temp_dir().'/exact-doctor-'.bin2hex(random_bytes(6));
    config()->set('cache.stores.doctor-file', ['driver' => 'file', 'path' => $path]);
    config()->set('exact.lock_store', 'doctor-file');

    [, $output] = doctorRun();
    File::deleteDirectory($path);

    expect($output)->toContain('[warn] lock store: "doctor-file" can lock, but on one host only');
});

it('fails a lock store that cannot hold locks', function (): void {
    doctorConnect();
    config()->set('cache.stores.doctor-null', ['driver' => 'null']);
    config()->set('exact.lock_store', 'doctor-null');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] lock store: The cache store "doctor-null" cannot hold locks; set exact.lock_store.')
        ->and($exitCode)->toBe(1);
});

it('fails a lock store that is not defined', function (): void {
    doctorConnect();
    config()->set('exact.lock_store', 'doctor-missing');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] lock store: "doctor-missing" could not be resolved (InvalidArgumentException)')
        ->toContain('[ok] tokens default')
        ->and($exitCode)->toBe(1);
});

it('fails a lock store whose test lock does not work', function (): void {
    doctorConnect();
    FailingLockStore::install('doctor-down');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] lock store: "doctor-down" could not take a test lock (RuntimeException)')
        ->not->toContain('[warn] lock store')
        ->and($exitCode)->toBe(1);
});

it('fails a lock store that refuses its test lock', function (): void {
    doctorConnect();
    Cache::extend('doctor-busy', fn () => Cache::repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): ArrayLock
        {
            return new class($this, $name, $seconds, $owner) extends ArrayLock
            {
                public function acquire(): bool
                {
                    return false;
                }
            };
        }
    }));
    config()->set('cache.stores.doctor-busy', ['driver' => 'doctor-busy']);
    config()->set('exact.lock_store', 'doctor-busy');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] lock store: "doctor-busy" could not take a test lock')
        ->not->toContain('could not take a test lock (')
        ->and($exitCode)->toBe(1);
});

it('checks the data and lock connections of a database lock store independently', function (?string $data, ?string $locks, bool $dataShared, bool $locksShared): void {
    doctorDatabaseStore($data, $locks);

    [, $output] = doctorRun();

    expect($output)->toContain('[ok] lock store: "doctor-db" can lock')
        ->and(str_contains($output, '[warn] lock store data: database connection "testing" is the default, so it shares your transactions'))->toBe($dataShared)
        ->and(str_contains($output, '[warn] lock store locks: database connection "testing" is the default, so it shares your transactions'))->toBe($locksShared);
})->with([
    'both on the default connection' => [null, null, true, true],
    'data on the default, locks apart' => [null, 'doctor_locks', true, false],
    'locks on the default, data apart' => ['doctor_data', 'testing', false, true],
    'locks following the data connection' => ['doctor_data', null, false, false],
]);

it('fails a database lock store that would take its locks inside an open transaction', function (): void {
    doctorConnect();
    doctorDatabaseStore('doctor_data', 'testing');

    $exitCode = DB::transaction(fn (): int => Artisan::call('exact:doctor'));

    expect(Artisan::output())->toContain('[fail] lock store locks: The cache store "doctor-db" takes its locks inside an open transaction on database connection "testing"')
        ->and($exitCode)->toBe(1);
});

it('does not fail a database lock store whose data connection alone is in a transaction', function (): void {
    doctorConnect();
    doctorDatabaseStore('testing', 'doctor_locks');

    $exitCode = DB::transaction(fn (): int => Artisan::call('exact:doctor'));

    expect(Artisan::output())->not->toContain('[fail]')
        ->and($exitCode)->toBe(0);
});

it('warns when token writes share your transactions', function (?string $connection, string $line): void {
    config()->set('exact.database_connection', $connection);

    [, $output] = doctorRun();

    expect($output)->toContain($line);
})->with([
    'not set' => [null, '[warn] token connection: exact.database_connection is not set, so token writes share your transactions'],
    'the default connection' => ['testing', '[warn] token connection: exact.database_connection is the default connection "testing", so token writes share your transactions'],
]);

it('accepts token writes on a connection of their own with the table on it', function (): void {
    config()->set('database.connections.doctor_tokens', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('exact.database_connection', 'doctor_tokens');
    /** @var Migration&object{up: callable} $migration */
    $migration = include __DIR__.'/../../database/migrations/create_exact_connections_table.php.stub';
    $migration->up();

    [, $output] = doctorRun();

    expect($output)->toContain('[ok] token connection: token writes use database connection "doctor_tokens"')
        ->toContain('[ok] token table: exact_connections exists on database connection "doctor_tokens"');
});

it('fails when the exact_connections table is missing', function (): void {
    Schema::drop('exact_connections');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] token table: exact_connections is missing on database connection "testing"; publish and run the migration')
        ->toContain('[fail] tokens default: reading the stored tokens threw Illuminate\Database\QueryException')
        ->and($exitCode)->toBe(1);
});

it('fails the token table and timezone checks when the token database cannot be reached', function (): void {
    config()->set('database.connections.doctor_unreachable', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'exact', 'username' => 'exact', 'password' => '']);
    config()->set('exact.database_connection', 'doctor_unreachable');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] token table: checking exact_connections threw ')
        ->toContain('[fail] database timezone: reading the session timezone threw ')
        ->and($exitCode)->toBe(1);
});

it('skips the database timezone on drivers other than MySQL and MariaDB', function (): void {
    [, $output] = doctorRun();

    expect($output)->not->toContain('database timezone');
});

it('requires a MySQL or MariaDB session in UTC all year, read on the writer', function (string $driver, string $timezone, string $line): void {
    doctorSessionTimezone($driver, $timezone);

    [, $output] = doctorRun();

    expect($output)->toContain($line);
})->with([
    'MySQL in UTC' => ['mysql', 'UTC', '[ok] database timezone: database connection "doctor_mysql" runs in UTC'],
    'MariaDB at +00:00' => ['mariadb', '+00:00', '[ok] database timezone: database connection "doctor_mysql" runs in UTC'],
    'MySQL an hour ahead' => ['mysql', '+01:00', "[fail] database timezone: database connection \"doctor_mysql\" does not run in UTC all year; set 'timezone' => '+00:00' on it"],
    'MariaDB two hours behind' => ['mariadb', '-02:00', "[fail] database timezone: database connection \"doctor_mysql\" does not run in UTC all year; set 'timezone' => '+00:00' on it"],
    'MySQL in UTC in January only' => ['mysql', 'Europe/London', "[fail] database timezone: database connection \"doctor_mysql\" does not run in UTC all year; set 'timezone' => '+00:00' on it"],
]);

it('skips the SQL checks of a custom repository without a table and reports how it stores', function (Closure $repository, string $line): void {
    Schema::drop('exact_connections');
    app()->instance(TokenRepository::class, $repository());

    [, $output] = doctorRun();

    expect($output)->toContain($line)
        ->not->toContain('token table')
        ->not->toContain('token connection')
        ->not->toContain('database timezone')
        ->toContain('[fail] tokens default: not connected; run exact:connect');
})->with([
    'conditional' => [fn (): TokenRepository => new InMemoryTokenRepository, '[ok] token repository: Fridzema\Exact\Tokens\InMemoryTokenRepository replaces a refreshed pair conditionally'],
    'unconditional' => [fn (): TokenRepository => doctorPlainRepository(), '[warn] token repository: Fridzema\Exact\Tokens\TokenRepository@anonymous stores unconditionally; implement ConditionalTokenRepository'],
]);

it('reports a connected connection with its expiry in the application timezone', function (): void {
    config()->set('app.timezone', 'Europe/Amsterdam');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC'));
    doctorConnect();

    [, $output] = doctorRun();

    expect($output)->toContain('[ok] tokens default: connected; the access token expires 2026-12-14T13:10:00+01:00');
});

it('fails a connection that is not connected, naming it unless it is the default', function (): void {
    config()->set('exact.connections.other', [...config('exact.connections.default'), 'client_id' => 'other-client-id']);

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] tokens default: not connected; run exact:connect')
        ->toContain('[fail] tokens other: not connected; run exact:connect other')
        ->and($exitCode)->toBe(1);
});

it('fails a connection whose stored tokens do not decrypt', function (): void {
    doctorConnect();
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('o', 32)));
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] tokens default: stored tokens do not decrypt (APP_KEY changed?)')
        ->and($exitCode)->toBe(1);
});

it('fails a disconnected connection', function (): void {
    doctorConnect();
    app(TokenRepository::class)->markDisconnected('default', 'invalid_grant');

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain('[fail] tokens default: disconnected; run exact:connect')
        ->and($exitCode)->toBe(1);
});

it('warns when two connections share one Exact app', function (): void {
    doctorConnect();
    config()->set('exact.connections.second', [...config('exact.connections.default'), 'division' => 2]);

    [, $output] = doctorRun();

    expect($output)->toContain('[warn] shared app: connections "default", "second" share base_url and client_id; one refresh token per Exact user: use one connection and ->division()');
});

it('does not warn for connections of different Exact apps', function (): void {
    config()->set('exact.connections.second', [...config('exact.connections.default'), 'client_id' => 'other-client-id']);

    [, $output] = doctorRun();

    expect($output)->not->toContain('shared app');
});

it('asks Exact for current/Me on each connected connection with --online', function (): void {
    doctorConnect();
    config()->set('exact.connections.other', [...config('exact.connections.default'), 'client_id' => 'other-client-id']);
    Http::fake(['https://start.exactonline.nl/api/v1/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 1]]]])]);

    [, $output] = doctorRun(['--online' => true]);

    expect($output)->toContain('[ok] online default: Exact answered current/Me')
        ->not->toContain('online other');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains(urldecode($request->url()), 'current/Me?$select=CurrentDivision'));
});

it('fails --online with the exception class and status, never the answer', function (mixed $body, int $status, string $line): void {
    doctorConnect();
    Http::fake(['https://start.exactonline.nl/api/v1/current/Me*' => Http::response($body, $status)]);

    [$exitCode, $output] = doctorRun(['--online' => true]);

    expect($output)->toContain($line)
        ->not->toContain('doctor-marker')
        ->and($exitCode)->toBe(1);
})->with([
    'a gateway page' => ['<html>doctor-marker</html>', 502, '[fail] online default: the current/Me call failed (ExactTransportException, HTTP 502)'],
    'a refusal page' => ['<html>doctor-marker</html>', 403, '[fail] online default: the current/Me call failed (ExactRejectedException, HTTP 403)'],
    'a refusal in JSON' => [['error' => ['message' => ['value' => 'doctor-marker']]], 403, '[fail] online default: the current/Me call failed (ExactRejectedException, HTTP 403)'],
]);

it('fails --online on any exception by its class, after every earlier line', function (): void {
    app()->instance(TokenRepository::class, doctorFailingAfterFirstRead());
    Http::fake();

    [$exitCode, $output] = doctorRun(['--online' => true]);

    expect($output)->toContain('[ok] connection default: configured')
        ->toContain('[warn] lock store: "array" can lock, but in one process only')
        ->toContain('[warn] token repository: Fridzema\Exact\Tokens\TokenRepository@anonymous stores unconditionally')
        ->toContain('[ok] tokens default: connected')
        ->toContain('[fail] online default: the current/Me call failed (RuntimeException)')
        ->not->toContain('doctor-db-down')
        ->and($exitCode)->toBe(1);
    Http::assertNothingSent();
});

it('fails configuration that refuses every call', function (string $key, mixed $value, string $line): void {
    doctorConnect();
    config()->set($key, $value);

    [$exitCode, $output] = doctorRun();

    expect($output)->toContain($line)
        ->toContain('[ok] tokens default: connected')
        ->and($exitCode)->toBe(1);
})->with([
    'a timeout of 0' => ['exact.timeout', 0, '[fail] connections: exact.timeout must be a positive number of seconds.'],
    'a negative request wait' => ['exact.request_wait', -1, '[fail] connections: exact.request_wait must be zero or more seconds.'],
    'a default that names no connection' => ['exact.default', 'doctor-missing', '[fail] connections: exact.default names no configured connection'],
]);

it('fails a token repository that cannot be built instead of crashing', function (): void {
    config()->set('exact.token_repository', 'Doctor\Missing\TokenRepository');
    Http::fake();

    [$exitCode, $output] = doctorRun(['--online' => true]);

    expect($output)->toContain('[fail] token repository: cannot be built (ExactConfigurationException)')
        ->toContain('[ok] connection default: configured')
        ->not->toContain('token table')
        ->not->toContain('database timezone')
        ->not->toContain('tokens default')
        ->and($exitCode)->toBe(1);
    Http::assertNothingSent();
});

it('stays offline without --online', function (): void {
    doctorConnect();
    Http::fake();

    [$exitCode] = doctorRun();

    Http::assertNothingSent();
    expect($exitCode)->toBe(0);
});

it('never prints tokens', function (): void {
    doctorConnect(access: 'secret-access', refresh: 'secret-refresh');
    Http::fake(['https://start.exactonline.nl/api/v1/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 1]]]])]);

    [, $connected] = doctorRun(['--online' => true]);
    app(TokenRepository::class)->markDisconnected('default', 'secret-last-error');
    [, $disconnected] = doctorRun(['--online' => true]);

    expect($connected)->toContain('[ok] tokens default')
        ->and($disconnected)->toContain('[fail] tokens default: disconnected')
        ->not->toContain('[ok] tokens default')
        ->and($connected.$disconnected)
        ->not->toContain('secret-access')
        ->not->toContain('secret-refresh')
        ->not->toContain('secret-last-error')
        ->not->toContain('client-secret');
});

it('exits 0 when every line is ok or warn', function (): void {
    doctorConnect();

    [$exitCode, $output] = doctorRun();
    $lines = preg_split('/\R/', trim($output));

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('[warn] ')->not->toContain('[fail] ')
        ->and($lines)->each->toMatch('/^\[(ok|warn)\] [^:]+: \S/');
});

it('exits 1 when any line fails', function (): void {
    [$exitCode, $output] = doctorRun();
    $lines = preg_split('/\R/', trim($output));

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[fail] ')
        ->and($lines)->each->toMatch('/^\[(ok|warn|fail)\] [^:]+: \S/');
});
