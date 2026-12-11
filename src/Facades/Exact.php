<?php

declare(strict_types=1);

namespace Fridzema\Exact\Facades;

use Fridzema\Exact\ExactConnection;
use Fridzema\Exact\ExactManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static ExactConnection connection(?string $name = null)
 * @method static string defaultConnection()
 *
 * @see ExactManager
 */
final class Exact extends Facade
{
    /**
     * Resolve from the container every time: the manager is scoped per request and per
     * job, and a cached facade instance would outlive that scope.
     *
     * @var bool
     */
    protected static $cached = false;

    protected static function getFacadeAccessor(): string
    {
        return ExactManager::class;
    }
}
