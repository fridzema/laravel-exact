<?php

declare(strict_types=1);

namespace Fridzema\Exact\RateLimits;

use Carbon\CarbonImmutable;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads Exact's rate-limit headers. A pair is only read when its headers are present:
 * a minute 429 carries no daily headers, and those must not count as zero.
 */
final class RateLimitHeaders
{
    /**
     * @return array{limit: int, remaining: int, reset: int}|null reset in epoch milliseconds
     */
    public static function minutely(ResponseInterface $response): ?array
    {
        return self::pair($response, 'X-RateLimit-Minutely-');
    }

    /**
     * @return array{limit: int, remaining: int, reset: int}|null reset in epoch milliseconds
     */
    public static function daily(ResponseInterface $response): ?array
    {
        return self::pair($response, 'X-RateLimit-');
    }

    public static function moment(int $milliseconds): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMs($milliseconds, date_default_timezone_get());
    }

    /**
     * @return array{limit: int, remaining: int, reset: int}|null
     */
    private static function pair(ResponseInterface $response, string $prefix): ?array
    {
        $remaining = $response->getHeaderLine($prefix.'Remaining');
        $reset = $response->getHeaderLine($prefix.'Reset');

        if (! ctype_digit($remaining) || ! ctype_digit($reset)) {
            return null;
        }

        $limit = $response->getHeaderLine($prefix.'Limit');

        return [
            'limit' => ctype_digit($limit) ? (int) $limit : 0,
            'remaining' => (int) $remaining,
            'reset' => (int) $reset,
        ];
    }
}
