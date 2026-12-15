<?php

declare(strict_types=1);

namespace Fridzema\Exact\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Exact answered 429. $division is null for a call without a division, such as current/Me.
 */
final class ExactRateLimited
{
    use Dispatchable;

    /**
     * @param  'minutely'|'daily'|'unknown'  $limit
     */
    public function __construct(
        public readonly string $connection,
        public readonly ?int $division,
        public readonly CarbonImmutable $retryAt,
        public readonly string $limit,
    ) {}
}
