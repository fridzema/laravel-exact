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
    protected static function getFacadeAccessor(): string
    {
        return ExactManager::class;
    }
}
