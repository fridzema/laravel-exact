<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

/**
 * The configuration refuses the request, so it is never sent.
 */
final class ExactConfigurationException extends ExactException
{
    public function outcome(): RequestOutcome
    {
        return RequestOutcome::NotSent;
    }
}
