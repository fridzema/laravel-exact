<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

/**
 * Stores the tokens of each named connection. Implementations must store the tokens
 * encrypted and must not cache them in memory across requests: another worker may have
 * refreshed them in the meantime.
 *
 * A refreshed pair is kept in the lock_store cache until its write returns. The package can
 * see the transactions of EloquentTokenRepository only, so a custom implementation must
 * make store() durable by the time it returns, outside any transaction the caller can
 * still roll back, and should implement ConditionalTokenRepository.
 */
interface TokenRepository
{
    public function get(string $name): ?StoredTokens;

    /**
     * Store a new token pair. Sets connected_at the first time and refreshed_at after
     * that, and clears a disconnected state.
     */
    public function store(string $name, StoredTokens $tokens): void;

    /**
     * Record that the tokens no longer work, so calls stop before reaching Exact.
     */
    public function markDisconnected(string $name, string $error): void;

    public function forget(string $name): void;
}
