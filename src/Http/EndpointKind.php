<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

/**
 * What an outgoing Exact address is, see Endpoint for the supported routes.
 *
 * @internal
 */
enum EndpointKind
{
    case Token;
    case User;
    case Rest;
    case Beta;
    case Legacy;
    case Other;
}
