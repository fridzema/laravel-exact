<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\ConditionalTokenRepository;
use Fridzema\Exact\Tokens\EloquentTokenRepository;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks the configuration, the lock store, the token storage and the stored tokens of
 * every connection, and with --online asks Exact. It prints one status line per check,
 * never a token, an authorization code, a response body or the stored last error. Only
 * configuration messages are shown in full; any other exception by its class only.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'exact:doctor {--online : Also ask Exact for current/Me on every connected connection}';

    protected $description = 'Check the Exact configuration, lock store, token storage and tokens';

    /** @var list<array{'ok'|'warn'|'fail', string, string}> */
    private array $rows = [];

    public function handle(): int
    {
        $this->rows = [];
        $configs = $this->connections();
        $this->lockStore();
        $tokens = $this->tokenRepository();
        $connected = [];

        if ($tokens instanceof EloquentTokenRepository) {
            $this->tokenConnection();
            $this->tokenTable($tokens);
            $this->databaseTimezone($tokens);
        } elseif ($tokens !== null) {
            $this->customRepository($tokens);
        }

        // ExactManager needs the repository as well, so it is built only once that works.
        if ($tokens !== null) {
            $default = $this->laravel->make(ExactManager::class)->defaultConnection();

            foreach ($configs as $config) {
                if ($this->storedTokens($tokens, $config->name, $default)) {
                    $connected[] = $config->name;
                }
            }
        }

        $this->sharedApps($configs);

        if ($this->option('online') === true) {
            foreach ($connected as $name) {
                $this->online($this->laravel->make(ExactManager::class), $name);
            }
        }

        foreach ($this->rows as [$status, $check, $detail]) {
            $this->line("[{$status}] {$check}: {$detail}");
        }

        return in_array('fail', array_column($this->rows, 0), true) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Every entry of exact.connections must parse; the ones that do are checked further.
     * The timeout, the request wait and the default connection must allow a call at all.
     *
     * @return list<ConnectionConfig>
     */
    private function connections(): array
    {
        foreach ([PicqerClientFactory::timeout(...), PicqerClientFactory::requestWait(...)] as $setting) {
            try {
                $setting();
            } catch (ExactConfigurationException $exception) {
                $this->add('fail', 'connections', $exception->getMessage());
            }
        }

        $connections = config('exact.connections');

        if (! is_array($connections) || $connections === []) {
            $this->add('fail', 'connections', 'exact.connections is empty');

            return [];
        }

        $configs = [];

        foreach (array_keys($connections) as $name) {
            try {
                $configs[] = ConnectionConfig::fromConfig((string) $name);
                $this->add('ok', "connection {$name}", 'configured');
            } catch (ExactConfigurationException $exception) {
                $this->add('fail', "connection {$name}", $exception->getMessage());
            }
        }

        // The same fallback as ExactManager::defaultConnection(), which needs the repository.
        $default = config('exact.default');

        if (! ConnectionConfig::exists(is_string($default) && $default !== '' ? $default : 'default')) {
            $this->add('fail', 'connections', 'exact.default names no configured connection');
        }

        return $configs;
    }

    /**
     * The lock store must take and release a real lock, across processes and hosts. A
     * database store's data and lock connections are resolved and checked separately.
     */
    private function lockStore(): void
    {
        $name = '"'.ExactCache::storeName().'"';

        try {
            $store = ExactCache::lockProvider();
        } catch (ExactConfigurationException $exception) {
            $this->add('fail', 'lock store', $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            $this->add('fail', 'lock store', "{$name} could not be resolved (".$exception::class.')');

            return;
        }

        $failure = self::lockFailure($store);

        if ($failure !== null) {
            $this->add('fail', 'lock store', "{$name} {$failure}");
        } elseif ($store instanceof ArrayStore) {
            $this->add('warn', 'lock store', "{$name} can lock, but in one process only");
        } elseif ($store instanceof FileStore) {
            $this->add('warn', 'lock store', "{$name} can lock, but on one host only");
        } else {
            $this->add('ok', 'lock store', "{$name} can lock");
        }

        if (! $store instanceof DatabaseStore) {
            return;
        }

        $this->sharedTransactions('lock store data', $store->getConnection());
        $this->sharedTransactions('lock store locks', $store->getLockConnection() ?? $store->getConnection());

        try {
            ExactCache::assertLocksOutsideTransactions();
        } catch (ExactConfigurationException $exception) {
            $this->add('fail', 'lock store locks', $exception->getMessage());
        }
    }

    /**
     * Why the store could not take and release a lock, or null when it could.
     */
    private static function lockFailure(LockProvider $store): ?string
    {
        try {
            $lock = $store->lock('exact:doctor:'.Str::random(8), 5);

            if ($lock->get() !== true) {
                return 'could not take a test lock';
            }

            return $lock->release() ? null : 'could not release its test lock';
        } catch (Throwable $exception) {
            return 'could not take a test lock ('.$exception::class.')';
        }
    }

    private function sharedTransactions(string $check, ConnectionInterface $connection): void
    {
        $name = $connection instanceof Connection ? $connection->getName() : null;

        if ($name !== null && $name === config('database.default')) {
            $this->add('warn', $check, "database connection \"{$name}\" is the default, so it shares your transactions");
        }
    }

    private function tokenConnection(): void
    {
        $connection = config('exact.database_connection');

        if (! is_string($connection) || $connection === '') {
            $this->add('warn', 'token connection', 'exact.database_connection is not set, so token writes share your transactions');
        } elseif ($connection === config('database.default')) {
            $this->add('warn', 'token connection', "exact.database_connection is the default connection \"{$connection}\", so token writes share your transactions");
        } else {
            $this->add('ok', 'token connection', "token writes use database connection \"{$connection}\"");
        }
    }

    private function tokenTable(EloquentTokenRepository $tokens): void
    {
        $table = (new ExactConnectionRecord)->getTable();

        try {
            $connection = $tokens->databaseConnection();
            $exists = $connection->getSchemaBuilder()->hasTable($table);
        } catch (Throwable $exception) {
            $this->add('fail', 'token table', "checking {$table} threw ".$exception::class);

            return;
        }

        $on = "on database connection \"{$connection->getName()}\"";

        if ($exists) {
            $this->add('ok', 'token table', "{$table} exists {$on}");
        } else {
            $this->add('fail', 'token table', "{$table} is missing {$on}; publish and run the migration");
        }
    }

    /**
     * The token instants are stored as UTC wall clocks and read on the writer, whose
     * MySQL or MariaDB session must then run in UTC all year. A wall clock in January and
     * one in July must both read as UTC: a zone such as Europe/London matches UTC in
     * winter only. This works for named zones and SYSTEM without the timezone tables.
     * Other drivers are not checked.
     */
    private function databaseTimezone(EloquentTokenRepository $tokens): void
    {
        try {
            $connection = $tokens->databaseConnection();

            if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                return;
            }

            $utc = $connection->scalar("SELECT UNIX_TIMESTAMP('2026-01-15 12:00:00') = 1768478400 AND UNIX_TIMESTAMP('2026-07-15 12:00:00') = 1784116800", [], false);
        } catch (Throwable $exception) {
            $this->add('fail', 'database timezone', 'reading the session timezone threw '.$exception::class);

            return;
        }

        $subject = "database connection \"{$connection->getName()}\"";

        if (is_numeric($utc) && (int) $utc === 1) {
            $this->add('ok', 'database timezone', "{$subject} runs in UTC");
        } else {
            $this->add('fail', 'database timezone', "{$subject} does not run in UTC all year; set 'timezone' => '+00:00' on it");
        }
    }

    /**
     * The bound repository, or null when exact.token_repository cannot be built.
     */
    private function tokenRepository(): ?TokenRepository
    {
        try {
            return $this->laravel->make(TokenRepository::class);
        } catch (Throwable $exception) {
            $this->add('fail', 'token repository', 'cannot be built ('.class_basename($exception).')');

            return null;
        }
    }

    private function customRepository(TokenRepository $tokens): void
    {
        $class = get_debug_type($tokens);

        if ($tokens instanceof ConditionalTokenRepository) {
            $this->add('ok', 'token repository', "{$class} replaces a refreshed pair conditionally");
        } else {
            $this->add('warn', 'token repository', "{$class} stores unconditionally; implement ConditionalTokenRepository");
        }
    }

    /**
     * Whether the connection is connected: its tokens are stored, decrypt and are not
     * marked disconnected.
     */
    private function storedTokens(TokenRepository $tokens, string $name, string $default): bool
    {
        $check = "tokens {$name}";
        $connect = 'run exact:connect'.($name === $default ? '' : " {$name}");

        try {
            $stored = $tokens->get($name);
        } catch (DecryptException) {
            $this->add('fail', $check, 'stored tokens do not decrypt (APP_KEY changed?)');

            return false;
        } catch (Throwable $exception) {
            $this->add('fail', $check, 'reading the stored tokens threw '.$exception::class);

            return false;
        }

        if ($stored === null || $stored->isDisconnected()) {
            $this->add('fail', $check, ($stored === null ? 'not connected' : 'disconnected')."; {$connect}");

            return false;
        }

        $this->add('ok', $check, 'connected; the access token expires '.self::local($stored->expiresAt));

        return true;
    }

    /**
     * Exact keeps one refresh token per Exact user and app: two connections of the same
     * app connected by the same user take each other's refresh token away.
     *
     * @param  list<ConnectionConfig>  $configs
     */
    private function sharedApps(array $configs): void
    {
        $names = [];

        foreach ($configs as $config) {
            $names[$config->sequenceKey()][] = $config->name;
        }

        foreach ($names as $group) {
            if (count($group) > 1) {
                $this->add('warn', 'shared app', 'connections "'.implode('", "', $group).'" share base_url and client_id; one refresh token per Exact user: use one connection and ->division()');
            }
        }
    }

    private function online(ExactManager $manager, string $name): void
    {
        try {
            $manager->connection($name)->get('current/Me', ['$select' => 'CurrentDivision']);
            $this->add('ok', "online {$name}", 'Exact answered current/Me');
        } catch (Throwable $exception) {
            // The message may quote Exact's answer, so only its class and status are shown.
            // Any throwable is caught: the lines are printed only at the end.
            $status = $exception instanceof ExactException && $exception->getCode() !== 0 ? ', HTTP '.$exception->getCode() : '';
            $this->add('fail', "online {$name}", 'the current/Me call failed ('.class_basename($exception).$status.')');
        }
    }

    /**
     * @param  'ok'|'warn'|'fail'  $status
     */
    private function add(string $status, string $check, string $detail): void
    {
        $this->rows[] = [$status, $check, $detail];
    }

    /**
     * Stored instants are UTC; an operator reads them in the application timezone.
     */
    private static function local(CarbonImmutable $instant): string
    {
        $timezone = config('app.timezone');

        return $instant->setTimezone(is_string($timezone) && $timezone !== '' ? $timezone : 'UTC')->toIso8601String();
    }
}
