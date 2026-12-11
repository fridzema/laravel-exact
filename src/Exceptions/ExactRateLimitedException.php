<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Exact refused the request because a rate limit is used up. Retry at $retryAt.
 */
final class ExactRateLimitedException extends ExactException
{
    /**
     * @param  'minutely'|'daily'  $limit
     */
    public function __construct(
        string $message,
        public readonly CarbonImmutable $retryAt,
        public readonly string $limit,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 429, $previous);
    }
}
