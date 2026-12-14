<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tests\Integration;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\ExactServiceProvider;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Cache\RedisStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use PDO;
use Predis\Client as Redis;
use Predis\Collection\Iterator\Keyspace;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The base of tests/Integration: the package against Postgres, Redis, worker processes
 * and a fake Exact server (php -S) instead of SQLite, the array cache and Http::fake.
 *
 * Every test is a run of its own: a Postgres schema, a cache prefix, an APP_KEY, a
 * directory for the logs and control files, and a loopback port, which the workers it
 * starts share. Teardown stops every process the test started, drops the schema and
 * deletes the run's Redis keys, also after a failure.
 */
abstract class IntegrationTestCase extends TestCase
{
    /**
     * The run's configuration is explicit. Testbench's skeleton .env would otherwise also
     * leak into the environment of this process, such as REDIS_CLIENT=phpredis.
     *
     * @var bool
     */
    protected $loadEnvironmentVariables = false;

    protected string $run = '';

    protected string $directory = '';

    protected string $schema = '';

    /** @var list<string> */
    private array $schemas = [];

    /** @var array<string, mixed> */
    private array $shared = [];

    private ?Process $server = null;

    /** @var list<Process> */
    private array $workers = [];

    private int $batches = 0;

    /** @var array<int, Process> every process still to stop if this PHP process dies */
    private static array $live = [];

    private static bool $shutdownRegistered = false;

    protected function setUp(): void
    {
        if (! IntegrationHelpers::servicesConfigured()) {
            $this->markTestSkipped('The integration suite needs Postgres and Redis: set DB_CONNECTION=pgsql, DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD, REDIS_HOST and REDIS_PORT.');
        }

        self::registerShutdown();

        $this->run = bin2hex(random_bytes(5));
        $this->schema = "exact_it_{$this->run}";
        $this->directory = sys_get_temp_dir()."/exact-it-{$this->run}";
        (new Filesystem)->ensureDirectoryExists($this->directory, 0700);

        try {
            $port = $this->startFakeExact();
            $this->shared = IntegrationHelpers::configuration($this->run, $this->schema, $port, $this->directory);
            $this->createSchema($this->schema);

            parent::setUp();

            IntegrationHelpers::assertInfrastructure();
        } catch (Throwable $exception) {
            $this->cleanUp();

            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        $failure = $this->cleanUp();

        parent::tearDown();

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ExactServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        IntegrationHelpers::apply($app->make('config'), $this->shared);
    }

    /**
     * Change the run's configuration here and for every worker started from now on.
     *
     * @param  array<string, mixed>  $values
     */
    protected function share(array $values): void
    {
        $this->shared = [...$this->shared, ...$values];
        IntegrationHelpers::apply(config(), $values);

        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }
    }

    /**
     * Create the exact_connections table with the package's migration, on the connection
     * exact.database_connection selects.
     */
    protected function migrateTokenTable(): void
    {
        /** @var Migration&object{up: callable} $migration */
        $migration = include __DIR__.'/../../database/migrations/create_exact_connections_table.php.stub';
        $migration->up();
    }

    /**
     * A database cache store as exact.lock_store, with its entries on $data and its locks
     * on $locks: the cache and cache_locks tables of Laravel's cache migration.
     */
    protected function useDatabaseCache(string $data, string $locks): void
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

        $this->share([
            'cache.stores.integration_database' => ['driver' => 'database', 'connection' => $data, 'lock_connection' => $locks, 'table' => 'cache', 'lock_table' => 'cache_locks'],
            'exact.lock_store' => 'integration_database',
        ]);
    }

    /**
     * Another schema of this run, dropped with it.
     */
    protected function createSchema(string $schema): string
    {
        self::pdo()->exec('create schema "'.$schema.'"');
        $this->schemas[] = $schema;

        return $schema;
    }

    protected function storePair(string $access, string $refresh, int $secondsLeft): void
    {
        app(TokenRepository::class)->store('default', new StoredTokens($access, $refresh, CarbonImmutable::now()->addSeconds($secondsLeft)));
    }

    /**
     * The stored pair of "default", read in a new session.
     */
    protected function storedPair(): ?StoredTokens
    {
        foreach (array_keys(DB::getConnections()) as $name) {
            if (DB::connection($name)->transactionLevel() === 0) {
                DB::purge($name);
            }
        }

        return app(TokenRepository::class)->get('default');
    }

    /**
     * Run $callback in a transaction on $connection that is then rolled back, as a caller's
     * failing unit of work would be.
     */
    protected function rolledBack(callable $callback, string $connection = 'pgsql'): void
    {
        $rollback = new RuntimeException('caller rollback');

        try {
            DB::connection($connection)->transaction(static function () use ($callback, $rollback): void {
                $callback();

                throw $rollback;
            });
        } catch (RuntimeException $exception) {
            if ($exception !== $rollback) {
                throw $exception;
            }
        }
    }

    protected function caught(callable $callback): ?Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * Wait until a session of this run waits for a lock held by another one.
     */
    protected function waitForLockWait(): void
    {
        // pg_stat_activity is read on a session outside any transaction: inside one,
        // Postgres would answer from the transaction's first snapshot every time.
        IntegrationHelpers::waitFor(fn (): bool => (int) DB::connection('cache_data')->scalar(
            "select count(*) from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'",
            ["exact_it_{$this->run}"],
        ) > 0, 'a session to wait for a lock');
    }

    /**
     * Write a control file of the fake server, or remove it with null.
     */
    protected function control(string $name, ?string $value): void
    {
        $file = "{$this->directory}/{$name}";

        if ($value === null) {
            is_file($file) && unlink($file);
        } else {
            file_put_contents($file, $value);
        }
    }

    /**
     * The requests the fake server answered, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function requests(?string $pathEndsWith = null): array
    {
        $requests = $this->jsonLines('requests.log');

        return $pathEndsWith === null ? $requests : array_values(array_filter(
            $requests,
            static fn (array $request): bool => str_ends_with((string) $request['path'], $pathEndsWith),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function tokenRequests(?string $grant = null): array
    {
        return array_values(array_filter(
            $this->requests('/api/oauth2/token'),
            static fn (array $request): bool => $grant === null || $request['grant_type'] === $grant,
        ));
    }

    protected function clearRequests(): void
    {
        $file = "{$this->directory}/requests.log";
        is_file($file) && unlink($file);
    }

    /**
     * Wait until $count token requests have reached the fake server.
     */
    protected function waitForTokenArrivals(int $count): void
    {
        IntegrationHelpers::waitFor(fn (): bool => count($this->jsonLines('arrivals.log')) >= $count, "{$count} token request(s) at the fake server");
    }

    /**
     * The cache keys of refreshed pairs kept until they are stored (TokenRecovery).
     *
     * @return list<string>
     */
    protected function keptPairs(): array
    {
        $prefix = (string) config('cache.prefix');

        return array_values(array_filter(
            $this->redisKeys(),
            static fn (string $key): bool => str_starts_with($key, $prefix.'exact:unsaved-tokens:'),
        ));
    }

    /**
     * Delete the credential lock and the request lock of "default", as their expiry would:
     * both leases of the process holding them are lost. Both must be held right now.
     */
    protected function expireLeases(): void
    {
        $store = Cache::store('redis')->getStore();

        if (! $store instanceof RedisStore) {
            throw new RuntimeException('The redis cache store is not a RedisStore.');
        }

        foreach (['exact:refresh:default', 'exact:request:'.ConnectionConfig::fromConfig('default')->sequenceKey()] as $lock) {
            if ((int) $store->lockConnection()->exists($store->getPrefix().$lock) !== 1) {
                throw new RuntimeException("Lock {$lock} is not held.");
            }

            $store->lock($lock)->forceRelease();
        }
    }

    /**
     * A worker running `php tests/Integration/worker.php …$arguments`, not started yet.
     */
    protected function artisanWorker(string ...$arguments): Process
    {
        return $this->worker([PHP_BINARY, __DIR__.'/worker.php', ...$arguments]);
    }

    /**
     * The dedicated worker of the lease-loss scenario: one invoice POST through the package.
     */
    protected function invoiceWorker(): Process
    {
        return $this->worker([PHP_BINARY, __DIR__.'/InvoiceWorker.php']);
    }

    /**
     * Start the workers together: each boots and checks the infrastructure, then waits at
     * the start barrier until all of them are ready.
     */
    protected function startTogether(Process ...$workers): void
    {
        $batch = ++$this->batches;
        $start = "{$this->directory}/start-{$batch}";
        $ready = [];

        foreach ($workers as $index => $worker) {
            $ready[$index] = "{$this->directory}/ready-{$batch}-{$index}";
            $worker->setEnv([...$worker->getEnv(), IntegrationHelpers::READY_ENV => $ready[$index], IntegrationHelpers::START_ENV => $start]);
            $worker->start();
            self::$live[spl_object_id($worker)] = $worker;
        }

        IntegrationHelpers::waitFor(static function () use ($workers, $ready): bool {
            $all = true;

            foreach ($workers as $index => $worker) {
                if (is_file($ready[$index])) {
                    continue;
                }

                if (! $worker->isRunning()) {
                    throw new RuntimeException("A worker stopped before it was ready.\n".self::describe($worker));
                }

                $all = false;
            }

            return $all;
        }, 'the workers to boot');

        touch($start);
    }

    /**
     * Wait for the workers to exit; each may run PROCESS_TIMEOUT seconds in all.
     */
    protected function finish(Process ...$workers): void
    {
        foreach ($workers as $worker) {
            $worker->wait();
        }
    }

    protected function expectExitCode(Process $worker, int $code): void
    {
        expect($worker->getExitCode())->toBe($code, self::describe($worker)."\nrequests: ".json_encode($this->requests()));
    }

    protected static function describe(Process $worker): string
    {
        return sprintf("%s\nexit: %s\nstdout: %s\nstderr: %s", $worker->getCommandLine(), var_export($worker->getExitCode(), true), $worker->getOutput(), $worker->getErrorOutput());
    }

    /**
     * @param  list<string>  $command
     */
    private function worker(array $command): Process
    {
        $worker = new Process($command, dirname(__DIR__, 2), [
            IntegrationHelpers::CONFIG_ENV => json_encode($this->shared, JSON_THROW_ON_ERROR),
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'true',
        ], null, IntegrationHelpers::PROCESS_TIMEOUT);
        $this->workers[] = $worker;

        return $worker;
    }

    /**
     * Start the fake Exact server on a free loopback port and wait until it answers.
     */
    private function startFakeExact(): int
    {
        for ($attempt = 1; ; $attempt++) {
            $port = IntegrationHelpers::freePort();
            $server = new Process(
                [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/fake-exact/router.php'],
                $this->directory,
                ['PHP_CLI_SERVER_WORKERS' => '8', 'FAKE_EXACT_DIR' => $this->directory],
                null,
                null,
            );
            $server->start();
            $this->server = $server;
            self::$live[spl_object_id($server)] = $server;

            try {
                IntegrationHelpers::waitFor(static function () use ($server, $port): bool {
                    if (! $server->isRunning()) {
                        throw new RuntimeException("The fake Exact server stopped.\n".self::describe($server));
                    }

                    try {
                        return (string) (new Client)->get("http://127.0.0.1:{$port}/__ready", ['timeout' => 1, 'http_errors' => false])->getBody() === 'ready';
                    } catch (ConnectException) {
                        return false;
                    }
                }, 'the fake Exact server', 10);

                return $port;
            } catch (RuntimeException $exception) {
                // Another process may have taken the port in the meantime.
                self::stop($server);
                $this->server = null;

                if ($attempt === 3) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Stop every process, drop the schemas, delete the run's Redis keys and directory. Each
     * step runs even when an earlier one fails; the first failure is returned.
     */
    private function cleanUp(): ?Throwable
    {
        $failure = null;
        $step = static function (callable $callback) use (&$failure): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        };

        foreach ($this->workers as $worker) {
            $step(static fn () => self::stop($worker));
        }

        $this->workers = [];

        if ($this->server !== null) {
            $server = $this->server;
            $step(static fn () => self::stop($server));
            $this->server = null;
        }

        // The test's own sessions may hold locks; they end with their connections.
        $step(function (): void {
            if ($this->app !== null) {
                foreach (array_keys(DB::getConnections()) as $name) {
                    DB::purge($name);
                }
            }
        });

        foreach ($this->schemas as $schema) {
            $step(static function () use ($schema): void {
                $pdo = self::pdo();
                $pdo->exec("set lock_timeout = '10s'");
                $pdo->exec('drop schema if exists "'.$schema.'" cascade');
            });
        }

        $this->schemas = [];

        $step(function (): void {
            if ($this->run === '') {
                return;
            }

            $redis = self::predis();

            foreach (new Keyspace($redis, "exact_it_{$this->run}:*") as $key) {
                $redis->del([$key]);
            }
        });

        $step(function (): void {
            if ($this->directory !== '') {
                (new Filesystem)->deleteDirectory($this->directory);
            }
        });

        return $failure;
    }

    /**
     * @return list<string>
     */
    private function redisKeys(): array
    {
        return array_values(iterator_to_array(new Keyspace(self::predis(), "exact_it_{$this->run}:*"), false));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jsonLines(string $file): array
    {
        $path = "{$this->directory}/{$file}";

        if (! is_file($path)) {
            return [];
        }

        $lines = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $lines[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        return $lines;
    }

    /**
     * Stop a process and, for the fake server, the workers it forked: on macOS they outlive
     * their parent.
     */
    private static function stop(Process $process): void
    {
        unset(self::$live[spl_object_id($process)]);

        if (! $process->isRunning()) {
            return;
        }

        $children = [];
        $pid = $process->getPid();

        if ($pid !== null) {
            $list = new Process(['pgrep', '-P', (string) $pid]);
            $list->run();
            $children = array_map('intval', array_filter(explode("\n", trim($list->getOutput()))));
        }

        foreach ($children as $child) {
            posix_kill($child, SIGTERM);
        }

        $process->stop(2);

        foreach ($children as $child) {
            $deadline = microtime(true) + 2;

            while (posix_kill($child, 0) && microtime(true) < $deadline) {
                usleep(10_000);
            }

            if (posix_kill($child, 0)) {
                posix_kill($child, SIGKILL);
            }
        }
    }

    private static function registerShutdown(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }

        self::$shutdownRegistered = true;

        register_shutdown_function(static function (): void {
            foreach (self::$live as $process) {
                self::stop($process);
            }
        });
    }

    private static function pdo(): PDO
    {
        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', IntegrationHelpers::env('DB_HOST', '127.0.0.1'), IntegrationHelpers::env('DB_PORT', '5432'), IntegrationHelpers::env('DB_DATABASE', 'exact_it')),
            IntegrationHelpers::env('DB_USERNAME', 'exact'),
            IntegrationHelpers::env('DB_PASSWORD', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private static function predis(): Redis
    {
        return new Redis(IntegrationHelpers::redis());
    }
}
