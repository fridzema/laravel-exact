<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tests\Support;

use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use RuntimeException;

/**
 * A cache store whose locks fail like a lock backend that is down.
 */
final class FailingLockStore extends ArrayStore
{
    /**
     * @param  string  $name
     * @param  int  $seconds
     * @param  string|null  $owner
     */
    public function lock($name, $seconds = 0, $owner = null): ArrayLock
    {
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
