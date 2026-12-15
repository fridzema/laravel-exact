<?php

declare(strict_types=1);

namespace Fridzema\Exact\Jobs\Middleware;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\RateLimits\RateLimitStore;

/**
 * Queue job middleware: puts a job back on the queue until the limit resets when the
 * division has fewer calls left than the job needs. Never sleeps. The connection must be
 * configured and its configuration valid, or the job fails with ExactConfigurationException.
 *
 *     public function middleware(): array
 *     {
 *         return [RespectExactRateLimits::for('default', $this->division, expectedCalls: 3)];
 *     }
 */
final class RespectExactRateLimits
{
    private function __construct(
        private readonly string $connection,
        private readonly int $division,
        private readonly int $expectedCalls,
    ) {}

    public static function for(string $connection, int $division, int $expectedCalls = 1): self
    {
        return new self($connection, $division, max(1, $expectedCalls));
    }

    /**
     * @throws ExactConfigurationException when the connection is not configured or its configuration is invalid
     */
    public function handle(object $job, callable $next): mixed
    {
        // Counters are kept per Exact app, which connections with other names may share.
        $app = ConnectionConfig::fromConfig($this->connection)->sequenceKey();
        $limits = app(RateLimitStore::class)->get($app, $this->division);

        $resetAt = match (true) {
            $limits->dailyExhausted($this->expectedCalls) => $limits->dailyResetAt,
            $limits->minutelyExhausted($this->expectedCalls) => $limits->minutelyResetAt,
            default => null,
        };

        if ($resetAt instanceof CarbonImmutable && method_exists($job, 'release')) {
            $job->release(max(1, (int) ceil(now()->diffInMilliseconds($resetAt) / 1000)));

            return null;
        }

        return $next($job);
    }
}
