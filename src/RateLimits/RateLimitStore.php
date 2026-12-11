<?php

declare(strict_types=1);

namespace Fridzema\Exact\RateLimits;

use Fridzema\Exact\Support\ExactCache;
use Psr\Http\Message\ResponseInterface;

/**
 * Keeps the last known rate limits per connection and division in the cache, so every
 * worker sees them.
 */
final class RateLimitStore
{
    public function record(string $name, int $division, ResponseInterface $response): void
    {
        $minutely = RateLimitHeaders::minutely($response);
        $daily = RateLimitHeaders::daily($response);

        if ($minutely === null && $daily === null) {
            return;
        }

        $stored = $this->raw($name, $division);
        $stored['minutely'] = $minutely ?? $stored['minutely'] ?? null;
        $stored['daily'] = $daily ?? $stored['daily'] ?? null;

        $latestReset = max($stored['minutely']['reset'] ?? 0, $stored['daily']['reset'] ?? 0);
        $seconds = (int) ceil(($latestReset - now()->getTimestampMs()) / 1000);

        ExactCache::store()->put(self::key($name, $division), $stored, max(60, min($seconds, 86400)));
    }

    public function get(string $name, int $division): RateLimits
    {
        $stored = $this->raw($name, $division);
        $minutely = $stored['minutely'] ?? null;
        $daily = $stored['daily'] ?? null;

        return new RateLimits(
            minutelyLimit: $minutely['limit'] ?? null,
            minutelyRemaining: $minutely['remaining'] ?? null,
            minutelyResetAt: $minutely === null ? null : RateLimitHeaders::moment($minutely['reset']),
            dailyLimit: $daily['limit'] ?? null,
            dailyRemaining: $daily['remaining'] ?? null,
            dailyResetAt: $daily === null ? null : RateLimitHeaders::moment($daily['reset']),
        );
    }

    /**
     * @return array{minutely?: array{limit: int, remaining: int, reset: int}|null, daily?: array{limit: int, remaining: int, reset: int}|null}
     */
    private function raw(string $name, int $division): array
    {
        $stored = ExactCache::store()->get(self::key($name, $division));

        if (! is_array($stored)) {
            return [];
        }

        return [
            'minutely' => self::pairOrNull($stored['minutely'] ?? null),
            'daily' => self::pairOrNull($stored['daily'] ?? null),
        ];
    }

    /**
     * @return array{limit: int, remaining: int, reset: int}|null
     */
    private static function pairOrNull(mixed $pair): ?array
    {
        if (! is_array($pair) || ! is_int($pair['limit'] ?? null) || ! is_int($pair['remaining'] ?? null) || ! is_int($pair['reset'] ?? null)) {
            return null;
        }

        return ['limit' => $pair['limit'], 'remaining' => $pair['remaining'], 'reset' => $pair['reset']];
    }

    private static function key(string $name, int $division): string
    {
        return "exact:rate-limits:{$name}:{$division}";
    }
}
