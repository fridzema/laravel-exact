<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * A rate limit is used up. Retry at $retryAt. Usually Exact refused the request itself;
 * when the token request was refused first, the request was never sent. $limit is
 * 'unknown' when the answer shows neither the minute window nor a used-up daily limit.
 */
final class ExactRateLimitedException extends ExactException
{
    /**
     * @param  'minutely'|'daily'|'unknown'  $limit
     */
    public function __construct(
        string $message,
        public readonly CarbonImmutable $retryAt,
        public readonly string $limit,
        ?Throwable $previous = null,
        private readonly RequestOutcome $outcome = RequestOutcome::Refused,
    ) {
        parent::__construct($message, 429, $previous);
    }

    public function outcome(): RequestOutcome
    {
        return $this->outcome;
    }
}
