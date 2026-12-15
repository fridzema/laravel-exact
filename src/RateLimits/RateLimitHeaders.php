<?php

declare(strict_types=1);

namespace Fridzema\Exact\RateLimits;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads Exact's rate-limit headers. A pair is only read when its headers are present:
 * a minute 429 carries no daily headers, and those must not count as zero.
 */
final class RateLimitHeaders
{
    /**
     * IMF-fixdate, the only HTTP-date form a sender may generate (RFC 9110, 5.6.7).
     */
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    /**
     * RFC 9111 caps delta-seconds at 2^31; it also keeps an absurd value from overflowing
     * the date.
     */
    private const int MAX_DELTA_SECONDS = 2_147_483_648;

    /**
     * When Retry-After allows the next try: delta-seconds or an HTTP-date. Anything else
     * is null.
     */
    public static function retryAfter(ResponseInterface $response): ?CarbonImmutable
    {
        $value = $response->getHeaderLine('Retry-After');

        if (ctype_digit($value)) {
            return CarbonImmutable::now()->addSeconds(min((int) $value, self::MAX_DELTA_SECONDS));
        }

        $date = DateTimeImmutable::createFromFormat('!'.self::HTTP_DATE, $value, new DateTimeZone('UTC'));

        // The round trip refuses a date createFromFormat would roll over, such as 31 Nov.
        if ($date === false || $date->format(self::HTTP_DATE) !== $value) {
            return null;
        }

        return self::moment($date->getTimestamp() * 1000);
    }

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
