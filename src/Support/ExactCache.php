<?php

declare(strict_types=1);

namespace Fridzema\Exact\Support;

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
}
