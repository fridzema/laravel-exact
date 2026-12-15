<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

/**
 * The connection has no usable tokens. With code 401 Exact refused the access token of
 * the request; otherwise the request was never sent.
 */
final class ExactNotConnectedException extends ExactException
{
    public function outcome(): RequestOutcome
    {
        return $this->getCode() === 401 ? RequestOutcome::Refused : RequestOutcome::NotSent;
    }
}
