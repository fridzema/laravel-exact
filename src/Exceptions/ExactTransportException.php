<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use Throwable;

/**
 * Exact could not be reached, failed with a 5xx, or answered in a way that could not be
 * read. A write may or may not have taken effect: check before sending it again.
 * $exactMessage holds Exact's own message when it sent one, otherwise it is empty.
 */
final class ExactTransportException extends ExactException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly string $exactMessage = '',
    ) {
        parent::__construct($message, $code, $previous);
    }
}
