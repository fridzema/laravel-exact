<?php

declare(strict_types=1);

namespace Fridzema\Exact\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A connection received a new token pair through the OAuth callback.
 */
final class ExactConnected
{
    use Dispatchable;

    public function __construct(public readonly string $connection) {}
}
