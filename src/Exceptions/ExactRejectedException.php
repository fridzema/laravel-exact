<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use Throwable;

/**
 * Exact answered and refused the request, so nothing was created or changed.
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
}
