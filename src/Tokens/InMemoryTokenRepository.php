<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;

/**
 * Keeps tokens in memory. Used by Exact::fake(); not for production.
 */
final class InMemoryTokenRepository implements TokenRepository
{
    /** @var array<string, StoredTokens> */
    private array $tokens = [];

    public function get(string $name): ?StoredTokens
    {
        return $this->tokens[$name] ?? null;
    }

    public function store(string $name, StoredTokens $tokens): void
    {
        $previous = $this->tokens[$name] ?? null;
        $now = CarbonImmutable::now();
        $isFirstConnection = $previous === null || $previous->isDisconnected();

        $this->tokens[$name] = new StoredTokens(
            accessToken: $tokens->accessToken,
            refreshToken: $tokens->refreshToken,
            expiresAt: $tokens->expiresAt,
            connectedAt: $isFirstConnection ? $now : $previous->connectedAt,
            refreshedAt: $isFirstConnection ? null : $now,
        );
    }

    public function markDisconnected(string $name, string $error): void
    {
        $tokens = $this->tokens[$name] ?? null;

        if ($tokens === null) {
            return;
        }

        $this->tokens[$name] = new StoredTokens(
            accessToken: $tokens->accessToken,
            refreshToken: $tokens->refreshToken,
            expiresAt: $tokens->expiresAt,
            disconnectedAt: CarbonImmutable::now(),
            connectedAt: $tokens->connectedAt,
            refreshedAt: $tokens->refreshedAt,
            lastError: $error,
        );
    }

    public function forget(string $name): void
    {
        unset($this->tokens[$name]);
    }
}
