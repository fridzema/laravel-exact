<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tests\Integration;

use Carbon\CarbonImmutable;
use Closure;
use Fridzema\Exact\ExactServiceProvider;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\OAuth\OAuthState;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\ConditionalTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application as Testbench;
use RuntimeException;

/**
 * What the integration test process and its worker processes share: the configuration of
 * one run, booting a worker, the infrastructure check, the start barrier and bounded waits.
 */
final class IntegrationHelpers
{
    /** JSON of the run's configuration, which a worker applies exactly as the test did. */
    public const string CONFIG_ENV = 'EXACT_IT_CONFIG';

    /** A file the worker creates once it has booted and checked the infrastructure. */
    public const string READY_ENV = 'EXACT_IT_READY';

    /** A file the worker waits for before it starts its work: the start barrier. */
    public const string START_ENV = 'EXACT_IT_START';

    /** Every wait of the harness gives up after this many seconds. */
    public const float WAIT_LIMIT = 30.0;

    /** Seconds a worker process may run in all. */
    public const int PROCESS_TIMEOUT = 60;

    /**
     * Whether the environment names the services: DB_CONNECTION=pgsql and a REDIS_HOST.
     * Without them the suite is skipped; with them, unreachable services fail it.
     */
    public static function servicesConfigured(): bool
    {
        return self::env('DB_CONNECTION') === 'pgsql' && self::env('REDIS_HOST') !== null;
    }

    public static function env(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * The configuration of one run. Every Postgres connection entry is a session of its
     * own on the run's schema; the application name marks the run's sessions.
     *
     * @return array<string, mixed>
     */
    public static function configuration(string $run, string $schema, int $port, string $directory): array
    {
        $postgres = [
            'driver' => 'pgsql',
            'host' => self::env('DB_HOST', '127.0.0.1'),
            'port' => self::env('DB_PORT', '5432'),
            'database' => self::env('DB_DATABASE', 'exact_it'),
            'username' => self::env('DB_USERNAME', 'exact'),
            'password' => self::env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => $schema,
            'sslmode' => 'prefer',
            'timezone' => 'UTC',
            'application_name' => "exact_it_{$run}",
        ];

        return [
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'pgsql',
            'database.connections.pgsql' => $postgres,
            // A second entry for exact.database_connection, and two for database cache stores.
            'database.connections.exact_tokens' => $postgres,
            'database.connections.cache_data' => $postgres,
            'database.connections.cache_locks' => $postgres,
            'database.redis' => [
                // No phpredis extension needed: predis is a dev dependency.
                'client' => 'predis',
                'options' => ['cluster' => 'redis'],
                'default' => self::redis(),
            ],
            'cache.default' => 'redis',
            'cache.prefix' => "exact_it_{$run}:",
            'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'default', 'lock_connection' => 'default'],
            'session.driver' => 'array',
            'logging.default' => 'integration',
            'logging.channels.integration' => ['driver' => 'single', 'path' => "{$directory}/laravel.log", 'level' => 'debug'],
            'exact.lock_store' => 'redis',
            'exact.database_connection' => null,
            'exact.sequential_requests' => true,
            'exact.connections.default' => [
                'base_url' => "http://127.0.0.1:{$port}",
                'client_id' => 'integration-client',
                'client_secret' => 'integration-secret',
                'redirect_uri' => 'http://127.0.0.1/exact/callback/default',
                'division' => 1,
                'allowed_divisions' => [1],
            ],
        ];
    }

    /**
     * @return array{host: string, port: string, password: string|null, database: string}
     */
    public static function redis(): array
    {
        return [
            'host' => self::env('REDIS_HOST', '127.0.0.1') ?? '127.0.0.1',
            'port' => self::env('REDIS_PORT', '6379') ?? '6379',
            // A .env file loaded by another test may have put the string "null" here.
            'password' => in_array(self::env('REDIS_PASSWORD'), [null, 'null', '(null)'], true) ? null : self::env('REDIS_PASSWORD'),
            'database' => self::env('REDIS_DB', '0') ?? '0',
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function apply(Repository $config, array $values): void
    {
        foreach ($values as $key => $value) {
            $config->set($key, $value);
        }
    }

    /**
     * Boot a worker's Testbench application with the run's configuration, check the
     * infrastructure and wait at the start barrier.
     */
    public static function bootWorker(): Application
    {
        /** @var array<string, mixed> $values */
        $values = json_decode(self::env(self::CONFIG_ENV) ?? 'null', true, 512, JSON_THROW_ON_ERROR)
            ?? throw new RuntimeException(self::CONFIG_ENV.' is not set.');

        $app = Testbench::create(
            resolvingCallback: static function (Application $app) use ($values): void {
                // Booting callbacks run after the configuration files are loaded.
                $app->booting(static fn (Application $app) => self::apply($app->make('config'), $values));
            },
            options: ['extra' => ['providers' => [ExactServiceProvider::class], 'dont-discover' => ['*']]],
        );

        self::assertInfrastructure();
        self::awaitStart();

        return $app;
    }

    /**
     * Test-only worker commands next to the package's own: a conditional replacement of the
     * stored pair, and a reconnect through the real OAuth callback.
     */
    public static function registerWorkerCommands(ConsoleKernel $kernel): void
    {
        if (! $kernel instanceof Kernel) {
            throw new RuntimeException('The worker needs the framework console kernel.');
        }

        $kernel->command('it:replace {expected} {access} {refresh}', function (string $expected, string $access, string $refresh): int {
            $tokens = app(TokenRepository::class);

            if (! $tokens instanceof ConditionalTokenRepository) {
                throw new RuntimeException('The token repository cannot replace conditionally.');
            }

            $replaced = $tokens->replace('default', $expected, new StoredTokens($access, $refresh, CarbonImmutable::now()->addSeconds(600)));

            /** @var Command $this */
            $this->line($replaced ? 'replaced' : 'refused');

            return 0;
        });

        $kernel->command('it:reconnect', function (): int {
            $state = app(OAuthState::class)->issue('default');
            $response = app(HttpKernel::class)->handle(Request::create('/exact/callback/default', 'GET', ['state' => $state, 'code' => 'integration-code']));

            /** @var Command $this */
            $this->line($response->getStatusCode().' '.$response->getContent());

            return $response->getStatusCode() === 200 ? 0 : 1;
        });
    }

    /**
     * Fail unless the application and the token store talk to Postgres in UTC sessions
     * and the lock store is a reachable Redis.
     */
    public static function assertInfrastructure(): void
    {
        $tokens = (new ExactConnectionRecord)->getConnectionName() ?? DB::getDefaultConnection();

        foreach (array_unique([DB::getDefaultConnection(), $tokens]) as $name) {
            $connection = DB::connection($name);

            if ($connection->getDriverName() !== 'pgsql') {
                throw new RuntimeException("Database connection \"{$name}\" is not Postgres.");
            }

            $zone = self::sessionTimezone($name);

            if (! in_array($zone, ['UTC', 'Etc/UTC'], true)) {
                throw new RuntimeException("Database connection \"{$name}\" runs its session in {$zone}, not UTC.");
            }
        }

        $store = ExactCache::store()->getStore();

        if (! $store instanceof RedisStore) {
            throw new RuntimeException('The Exact lock store is not Redis.');
        }

        if (stripos((string) $store->connection()->ping(), 'PONG') === false) {
            throw new RuntimeException('Redis does not answer.');
        }
    }

    public static function sessionTimezone(string $connection): string
    {
        $row = (array) DB::connection($connection)->selectOne('show timezone');

        return (string) reset($row);
    }

    /**
     * Report readiness, then wait until the test lets every worker of the batch go.
     */
    public static function awaitStart(): void
    {
        $ready = self::env(self::READY_ENV);
        $start = self::env(self::START_ENV);

        if ($ready === null || $start === null) {
            return;
        }

        touch($ready);
        self::waitFor(static fn (): bool => is_file($start), 'the start signal');
    }

    /**
     * Poll $condition until it returns something other than false or null.
     *
     * @template T
     *
     * @param  Closure(): T  $condition
     * @return T
     */
    public static function waitFor(Closure $condition, string $what, float $seconds = self::WAIT_LIMIT): mixed
    {
        $deadline = microtime(true) + $seconds;

        while (true) {
            clearstatcache();
            $result = $condition();

            if ($result !== false && $result !== null) {
                return $result;
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException("Gave up waiting for {$what} after {$seconds} seconds.");
            }

            usleep(10_000);
        }
    }

    /**
     * The most requests the fake server was answering at one moment.
     *
     * @param  list<array<string, mixed>>  $requests  log lines with start and end
     */
    public static function maxConcurrent(array $requests): int
    {
        $events = [];

        foreach ($requests as $request) {
            $events[] = [(float) $request['start'], 1];
            $events[] = [(float) $request['end'], -1];
        }

        // At the same instant an end comes before a start: touching is not overlapping.
        usort($events, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $current = 0;
        $max = 0;

        foreach ($events as [, $delta]) {
            $current += $delta;
            $max = max($max, $current);
        }

        return $max;
    }

    /**
     * A loopback port nobody listens on right now.
     */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);

        if ($socket === false) {
            throw new RuntimeException("No free loopback port: {$message}");
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
