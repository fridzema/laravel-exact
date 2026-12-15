<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use Throwable;

/**
 * Exact could not be reached, failed with a 5xx, or answered in a way that could not be
 * read. Also thrown when a request is refused before it is sent because requests cannot be
 * coordinated, and when tokens cannot be stored locally (for example a cancelled save).
 * Unless outcome() is NotSent, a write may or may not have taken effect: check before
 * sending it again. $exactMessage holds Exact's own message when it sent one,
 * otherwise it is empty.
 */
final class ExactTransportException extends ExactException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly string $exactMessage = '',
        private readonly RequestOutcome $outcome = RequestOutcome::Unknown,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function outcome(): RequestOutcome
    {
        return $this->outcome;
    }
}
