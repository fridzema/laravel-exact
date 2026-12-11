<?php

declare(strict_types=1);

namespace Fridzema\Exact\Facades;

use Fridzema\Exact\ExactConnection;
use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Testing\ExactFake;
use Fridzema\Exact\Tokens\InMemoryTokenRepository;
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

    /**
     * Connect the given connections with a fake token for tests. Fake the HTTP answers
     * with Http::fake() and Fridzema\Exact\Testing\ExactResponse.
     *
     * @param  list<string>  $connections
     */
    public static function fake(array $connections = ['default']): InMemoryTokenRepository
    {
        return ExactFake::install($connections);
    }

    protected static function getFacadeAccessor(): string
    {
        return ExactManager::class;
    }
}
