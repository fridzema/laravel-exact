<?php

declare(strict_types=1);

namespace Fridzema\Exact\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Exact answered 429 for a division.
 */
final class ExactRateLimited
{
    use Dispatchable;

    /**
     * @param  'minutely'|'daily'  $limit
     */
    public function __construct(
        public readonly string $connection,
        public readonly int $division,
        public readonly CarbonImmutable $retryAt,
        public readonly string $limit,
    ) {}
}
