<?php

declare(strict_types=1);

namespace Fridzema\Exact\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Exact no longer accepts the connection's refresh token. Someone has to run exact:connect
 * again; listen to this event to alert them.
 */
final class ExactDisconnected
{
    use Dispatchable;

    public function __construct(
        public readonly string $connection,
        public readonly string $reason,
    ) {}
}
