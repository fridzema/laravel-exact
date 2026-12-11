<?php

declare(strict_types=1);

namespace Fridzema\Exact\RateLimits;

use Carbon\CarbonImmutable;

/**
 * The last known rate limits of one division. Null means Exact has not told us yet.
 */
final readonly class RateLimits
{
    public function __construct(
        public ?int $minutelyLimit = null,
        public ?int $minutelyRemaining = null,
        public ?CarbonImmutable $minutelyResetAt = null,
        public ?int $dailyLimit = null,
        public ?int $dailyRemaining = null,
        public ?CarbonImmutable $dailyResetAt = null,
    ) {}

    /**
     * Whether the daily limit is used up and has not reset yet.
     */
    public function dailyExhausted(int $needed = 1): bool
    {
        return $this->dailyRemaining !== null && $this->dailyRemaining < $needed && $this->dailyResetAt?->isFuture() === true;
    }

    /**
     * Whether the minute limit is used up and has not reset yet.
     */
    public function minutelyExhausted(int $needed = 1): bool
    {
        return $this->minutelyRemaining !== null && $this->minutelyRemaining < $needed && $this->minutelyResetAt?->isFuture() === true;
    }
}
