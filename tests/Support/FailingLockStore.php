<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tests\Support;

use Closure;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * A cache store whose locks fail like a lock backend that is down. With a prefix, only
 * the locks whose name starts with it fail; the others work like an array store's.
 */
final class FailingLockStore extends ArrayStore
{
    public function __construct(private readonly string $prefix = '')
    {
        parent::__construct();
    }

    /**
     * Register a cache driver named $driver for this store; the caller still points the
     * store configuration and exact.lock_store at it.
     */
    public static function install(string $driver, string $prefix = ''): void
    {
        Cache::extend($driver, (new self($prefix))->factory());
        config()->set("cache.stores.{$driver}", ['driver' => $driver]);
        config()->set('exact.lock_store', $driver);
    }

    /**
     * Not static: Cache::extend binds the closure to the application.
     *
     * @return Closure(): Repository
     */
    private function factory(): Closure
    {
        $store = $this;

        return function () use ($store): Repository {
            return new Repository($store);
        };
    }

    /**
     * @param  string  $name
     * @param  int  $seconds
     * @param  string|null  $owner
     */
    public function lock($name, $seconds = 0, $owner = null): ArrayLock
    {
        if ($this->prefix !== '' && ! str_starts_with($name, $this->prefix)) {
            return parent::lock($name, $seconds, $owner);
        }

        return new class($this, $name, $seconds, $owner) extends ArrayLock
        {
            public function block($seconds, $callback = null): never
            {
                throw new RuntimeException('lock backend down');
            }

            public function get($callback = null): never
            {
                throw new RuntimeException('lock backend down');
            }
        };
    }
}
