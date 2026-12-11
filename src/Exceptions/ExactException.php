<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

use RuntimeException;

/**
 * Base type for everything this package throws. Catch the subclasses to decide what to do:
 * ExactNotConnectedException (reconnect), ExactRejectedException (nothing was created),
 * ExactTransportException (outcome unknown), ExactRateLimitedException (retry later),
 * ExactConfigurationException (fix config).
 */
class ExactException extends RuntimeException {}
