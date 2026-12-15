<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use RuntimeException;

/**
 * Base type for everything this package throws. Catch the subclasses to decide what to do:
 * ExactNotConnectedException (reconnect), ExactRejectedException (nothing was created),
 * ExactTransportException (may have taken effect), ExactRateLimitedException (retry
 * later), ExactConfigurationException (fix config). outcome() says whether the failing
 * request was sent.
 */
class ExactException extends RuntimeException
{
    /**
     * What became of the request that failed. Within a call() callback this is only the
     * last request: earlier requests of the same callback may have taken effect.
     */
    public function outcome(): RequestOutcome
    {
        return RequestOutcome::Unknown;
    }
}
