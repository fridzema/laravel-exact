<?php

declare(strict_types=1);

namespace Fridzema\Exact\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A connection refreshed its token pair. Exact rotates the refresh token on every refresh.
 */
final class ExactTokenRefreshed
{
    use Dispatchable;

    public function __construct(public readonly string $connection) {}
}
