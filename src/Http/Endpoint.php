<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * The one place that decides what an outgoing Exact address is and which division it is for:
 * the division guard, the paging continuations and absolute URLs all ask it.
 *
 * Supported routes, matched on the raw path and case-sensitively, in this order:
 *
 *  - /api/oauth2/token                                  Token, no division
 *  - /api/v1/current/...  and  /api/v1/system/Users...  User, no division
 *  - /api/v1/beta/{division}/...                        Beta
 *  - /api/v1/{division}/...                             Rest
 *  - /docs/XMLUpload.aspx, /docs/XMLDownload.aspx and /docs/SysAttachment.aspx
 *    with a _Division_ query parameter                  Legacy
 *
 * A division is one to nine digits. Anything else is Other, also an unknown path that
 * carries a division parameter: the caller decides whether Other may leave.
 *
 * Refused with an ExactConfigurationException, before anything is classified: a path with a
 * backslash, an encoded dot, slash or backslash, or a dot segment; a division parameter
 * (any case, with "." or a space for "_") that is not a number or that appears with two
 * different values; and a Rest or Beta address whose query names another division than
 * its path. Messages never carry the address.
 *
 * @internal
 */
final readonly class Endpoint
{
    private const LEGACY_PATHS = ['/docs/XMLUpload.aspx', '/docs/XMLDownload.aspx', '/docs/SysAttachment.aspx'];

    public function __construct(public EndpointKind $kind, public ?int $division) {}

    /**
     * @throws ExactConfigurationException
     */
    public static function parse(UriInterface $uri): self
    {
        $path = $uri->getPath();

        $segments = explode('/', $path);

        if (preg_match('/\\\\|%2e|%2f|%5c/i', $path) === 1 || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            throw new ExactConfigurationException('An Exact request path may not contain dot segments or encoded separators.');
        }

        if ($path === '/api/oauth2/token') {
            return new self(EndpointKind::Token, null);
        }

        if (preg_match('#^/api/v1/(?:current/|system/Users(?:$|[(/?]))#', $path) === 1) {
            return new self(EndpointKind::User, null);
        }

        if (preg_match('#^/api/v1/beta/(\d{1,9})(?:/|$)#', $path, $match) === 1) {
            return self::consistent(EndpointKind::Beta, (int) $match[1], $uri);
        }

        if (preg_match('#^/api/v1/(\d{1,9})(?:/|$)#', $path, $match) === 1) {
            return self::consistent(EndpointKind::Rest, (int) $match[1], $uri);
        }

        if (in_array($path, self::LEGACY_PATHS, true)) {
            $division = self::queryDivision($uri->getQuery());

            return $division === null ? new self(EndpointKind::Other, null) : new self(EndpointKind::Legacy, $division);
        }

        return new self(EndpointKind::Other, null);
    }

    /**
     * What an address is, or null when it is refused.
     */
    public static function tryParse(UriInterface $uri): ?self
    {
        try {
            return self::parse($uri);
        } catch (ExactConfigurationException) {
            return null;
        }
    }

    /**
     * Whether a request goes to the OAuth token endpoint.
     */
    public static function isTokenRequest(RequestInterface $request): bool
    {
        return self::tryParse($request->getUri())?->kind === EndpointKind::Token;
    }

    /**
     * A division in the path and one in the query must be the same.
     */
    private static function consistent(EndpointKind $kind, int $division, UriInterface $uri): self
    {
        $named = self::queryDivision($uri->getQuery());

        if ($named !== null && $named !== $division) {
            throw self::conflict();
        }

        return new self($kind, $division);
    }

    /**
     * The division the query names, however the parameter is written; null when it names none.
     */
    private static function queryDivision(string $query): ?int
    {
        $found = [];

        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);

            if (strtolower(strtr(urldecode($parts[0]), '. ', '__')) !== '_division_') {
                continue;
            }

            $value = rawurldecode($parts[1] ?? '');

            if (preg_match('/^\d{1,9}\z/', $value) !== 1) {
                throw self::conflict();
            }

            $found[(int) $value] = true;
        }

        if (count($found) > 1) {
            throw self::conflict();
        }

        return $found === [] ? null : array_key_first($found);
    }

    private static function conflict(): ExactConfigurationException
    {
        return new ExactConfigurationException('An Exact request names conflicting divisions.');
    }
}
