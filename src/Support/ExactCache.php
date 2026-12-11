<?php

declare(strict_types=1);

namespace Fridzema\Exact\Support;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * The cache store from exact.lock_store, used for OAuth states, the refresh lock and
 * the rate-limit counters.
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
}
