<?php

declare(strict_types=1);

namespace Fridzema\Exact\Exceptions;

/**
 * What became of the one request that failed. It says nothing about earlier requests of
 * the same call() callback: those may have taken effect.
 */
enum RequestOutcome: string
{
    /** The request never left: nothing was created or changed. Sending it again is safe. */
    case NotSent = 'not_sent';

    /** Exact received the request and refused it: nothing was created or changed. */
    case Refused = 'refused';

    /** The request may have taken effect. Check before sending a write again. */
    case Unknown = 'unknown';
}
