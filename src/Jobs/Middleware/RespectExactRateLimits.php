<?php

declare(strict_types=1);

namespace Fridzema\Exact\Jobs\Middleware;

use Carbon\CarbonImmutable;
use Fridzema\Exact\RateLimits\RateLimitStore;

/**
 * Queue job middleware: puts a job back on the queue until the limit resets when the
 * division has fewer calls left than the job needs. Never sleeps.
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

    public function handle(object $job, callable $next): mixed
    {
        $limits = app(RateLimitStore::class)->get($this->connection, $this->division);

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
