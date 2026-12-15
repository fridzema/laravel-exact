<?php

declare(strict_types=1);

namespace Fridzema\Exact\Support;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;

/**
 * The cache store from exact.lock_store, used for OAuth states, the refresh lock, the
 * refreshed token pairs kept until they are stored, and the rate-limit counters.
 */
final class ExactCache
{
    public static function store(): Repository
    {
        $store = config('exact.lock_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    public static function storeName(): string
    {
        $store = config('exact.lock_store') ?? config('cache.default');

        return is_string($store) ? $store : 'default';
    }

    /**
     * The store as a lock provider, or a configuration error when it cannot hold locks.
     *
     * @throws ExactConfigurationException
     */
    public static function lockProvider(): LockProvider
    {
        $store = self::store()->getStore();

        if (! $store instanceof LockProvider || $store instanceof NullStore) {
            throw new ExactConfigurationException('The cache store "'.self::storeName().'" cannot hold locks; set exact.lock_store.');
        }

        return $store;
    }

    /**
     * An OAuth state is issued in one process (a command or request) and read in the
     * callback request, so the store must keep it between processes. The array store
     * only does that within one test.
     *
     * @throws ExactConfigurationException
     */
    public static function assertKeepsOAuthState(): void
    {
        $store = self::lockProvider();

        if ($store instanceof ArrayStore && ! app()->runningUnitTests()) {
            throw new ExactConfigurationException('The cache store "'.self::storeName().'" forgets the connect link when this process ends, so the callback would refuse it; set exact.lock_store to a shared store such as redis or database.');
        }
    }

    /**
     * Refuse a database store that would take its locks inside an open transaction: other
     * processes cannot see them until it commits, so they coordinate nothing. The locks
     * use the store's lock_connection, else its connection, else the default connection.
     *
     * @throws ExactConfigurationException
     */
    public static function assertLocksOutsideTransactions(): void
    {
        $store = self::lockProvider();

        if (! $store instanceof DatabaseStore) {
            return;
        }

        $locks = $store->getLockConnection() ?? $store->getConnection();

        if ($locks->transactionLevel() > 0) {
            throw new ExactConfigurationException('The cache store "'.self::storeName().'" takes its locks inside an open transaction on database connection "'.self::connectionName($locks).'", where other processes cannot see them. Exact requests and tokens are not coordinated under transactional locks; give the store a lock_connection outside the transaction.');
        }
    }

    /**
     * Refuse a store that cannot keep a refreshed pair safe until it is stored. A database
     * store's lock connection and data connection are checked separately: locks taken
     * inside a transaction stay invisible to other processes until it commits, and a pair
     * kept inside the same transaction as the token write is rolled back with it.
     *
     * @param  bool  $tokenWritesInTransaction  whether the token write would join an open transaction
     *
     * @throws ExactConfigurationException
     */
    public static function assertKeepsRefreshedPairs(bool $tokenWritesInTransaction): void
    {
        self::assertLocksOutsideTransactions();

        if (! $tokenWritesInTransaction) {
            return;
        }

        $store = self::lockProvider();

        if ($store instanceof DatabaseStore && $store->getConnection()->transactionLevel() > 0) {
            throw new ExactConfigurationException('The Exact tokens are written inside an open transaction, and the cache store "'.self::storeName().'" would keep a refreshed pair inside a transaction on database connection "'.self::connectionName($store->getConnection()).'" too, so a rollback would lose it. Set exact.database_connection or exact.lock_store to one outside the transaction.');
        }

        if ($store instanceof ArrayStore && ! app()->runningUnitTests()) {
            throw new ExactConfigurationException('The Exact tokens are written inside an open transaction, and the cache store "'.self::storeName().'" keeps a refreshed pair only in this process, so a rollback would lose it. Set exact.database_connection to a connection outside the transaction, or exact.lock_store to a shared store.');
        }
    }

    private static function connectionName(ConnectionInterface $connection): string
    {
        return $connection instanceof Connection ? (string) $connection->getName() : $connection->getDatabaseName();
    }
}
