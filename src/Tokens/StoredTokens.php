<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;

/**
 * The token pair of one connection, plus when it was connected, refreshed or lost.
 */
final readonly class StoredTokens
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public CarbonImmutable $expiresAt,
        public ?CarbonImmutable $disconnectedAt = null,
        public ?CarbonImmutable $connectedAt = null,
        public ?CarbonImmutable $refreshedAt = null,
        public ?string $lastError = null,
    ) {}

    public function isDisconnected(): bool
    {
        return $this->disconnectedAt !== null;
    }
}
