<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Http\PicqerClientFactory;

/**
 * Hands out Exact connections by name. Bound as a scoped instance, so every request
 * (Octane included) and every queued job starts with fresh connections.
 */
final class ExactManager
{
    /** @var array<string, ExactConnection> */
    private array $connections = [];

    public function __construct(private readonly PicqerClientFactory $clients) {}

    public function connection(?string $name = null): ExactConnection
    {
        $name ??= $this->defaultConnection();

        if (! isset($this->connections[$name])) {
            $config = ConnectionConfig::fromConfig($name);
            $this->connections[$name] = new ExactConnection($config, $config->division, $this->clients);
        }

        return $this->connections[$name];
    }

    public function defaultConnection(): string
    {
        $default = config('exact.default');

        return is_string($default) && $default !== '' ? $default : 'default';
    }
}
