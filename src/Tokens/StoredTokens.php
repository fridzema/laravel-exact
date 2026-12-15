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

    /**
     * The pair in a decoded token answer, expiring after its expires_in, or null when the
     * answer holds no usable pair: both tokens non-empty strings and a positive lifetime.
     *
     * @internal
     */
    public static function fromTokenAnswer(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $accessToken = $data['access_token'] ?? null;
        $refreshToken = $data['refresh_token'] ?? null;
        $lifetime = $data['expires_in'] ?? null;

        if (is_string($lifetime) && preg_match('/^\d+$/', $lifetime) === 1) {
            $lifetime = (int) $lifetime;
        }

        if (! is_string($accessToken) || $accessToken === ''
            || ! is_string($refreshToken) || $refreshToken === ''
            || ! is_int($lifetime) || $lifetime <= 0) {
            return null;
        }

        return new self(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: CarbonImmutable::now()->addSeconds($lifetime),
        );
    }

    public function isDisconnected(): bool
    {
        return $this->disconnectedAt !== null;
    }
}
