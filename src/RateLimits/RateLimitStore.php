<?php

declare(strict_types=1);

namespace Fridzema\Exact\RateLimits;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Psr\Http\Message\ResponseInterface;

/**
 * Keeps the last known rate limits per Exact app and division in the cache, so every
 * worker and every connection of the app sees them: Exact counts per app and company.
 * Answers can arrive out of order, so a window only moves forward and, within one
 * window, the count only goes down.
 */
final class RateLimitStore
{
    /**
     * Lock timeouts, transaction refusals and cache errors propagate and skip this
     * observation: the caller reports them.
     *
     * @param  string  $app  the connection's ConnectionConfig::sequenceKey()
     *
     * @throws LockTimeoutException when another merge keeps the lock
     * @throws ExactConfigurationException when the merge lock would be taken inside an open transaction
     */
    public function record(string $app, int $division, ResponseInterface $response): void
    {
        $minutely = RateLimitHeaders::minutely($response);
        $daily = RateLimitHeaders::daily($response);

        if ($minutely === null && $daily === null) {
            return;
        }

        $merge = fn () => $this->merge($app, $division, $minutely, $daily);

        // With sequential requests, the request lock already serialises an app's merges.
        // Parallel requests take a merge lock, or one answer could overwrite another. A
        // lock taken inside an open transaction would hold other workers at the database.
        if (config('exact.sequential_requests', true) === false) {
            ExactCache::assertLocksOutsideTransactions();
            ExactCache::lockProvider()->lock("exact:rate-limits-lock:{$app}:{$division}", 5)->block(2, $merge);

            return;
        }

        $merge();
    }

    /**
     * @param  string  $app  the connection's ConnectionConfig::sequenceKey()
     */
    public function get(string $app, int $division): RateLimits
    {
        $stored = $this->raw($app, $division);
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
     * @param  array{limit: int, remaining: int, reset: int}|null  $minutely
     * @param  array{limit: int, remaining: int, reset: int}|null  $daily
     */
    private function merge(string $app, int $division, ?array $minutely, ?array $daily): void
    {
        $stored = $this->raw($app, $division);
        $stored['minutely'] = self::mergeWindow($stored['minutely'] ?? null, $minutely);
        $stored['daily'] = self::mergeWindow($stored['daily'] ?? null, $daily);

        $latestReset = max($stored['minutely']['reset'] ?? 0, $stored['daily']['reset'] ?? 0);
        $seconds = (int) ceil(($latestReset - now()->getTimestampMs()) / 1000);

        ExactCache::store()->put(self::key($app, $division), $stored, max(60, min($seconds, 86400)));
    }

    /**
     * A later reset is a newer window. Within one window the lowest count is the latest: a
     * late answer must not hand back calls that were already made.
     *
     * @param  array{limit: int, remaining: int, reset: int}|null  $stored
     * @param  array{limit: int, remaining: int, reset: int}|null  $observed
     * @return array{limit: int, remaining: int, reset: int}|null
     */
    private static function mergeWindow(?array $stored, ?array $observed): ?array
    {
        if ($observed === null || ($stored !== null && $stored['reset'] > $observed['reset'])) {
            return $stored;
        }

        if ($stored !== null && $stored['reset'] === $observed['reset']) {
            $observed['remaining'] = min($stored['remaining'], $observed['remaining']);
        }

        return $observed;
    }

    /**
     * @return array{minutely?: array{limit: int, remaining: int, reset: int}|null, daily?: array{limit: int, remaining: int, reset: int}|null}
     */
    private function raw(string $app, int $division): array
    {
        $stored = ExactCache::store()->get(self::key($app, $division));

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

    private static function key(string $app, int $division): string
    {
        return "exact:rate-limits:{$app}:{$division}";
    }
}
