<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use Throwable;

/**
 * Exact answered and refused the request: a 4xx, or a failed read. Nothing was created
 * or changed. $exactMessage holds Exact's own message when it sent one, otherwise it is
 * empty; the HTTP status and a short excerpt of the answer are in getMessage().
 */
final class ExactRejectedException extends ExactException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $exactMessage,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function outcome(): RequestOutcome
    {
        return RequestOutcome::Refused;
    }
}
