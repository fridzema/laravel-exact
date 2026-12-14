<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

/**
 * A token repository that can store a refreshed pair only over the pair it replaces.
 * Without it, a refresh that loses a race with a reconnect or a disconnect in another
 * process overwrites that process's result.
 */
interface ConditionalTokenRepository extends TokenRepository
{
    /**
     * Store $tokens only while a connected (not disconnected) record holds
     * $expectedRefreshToken. The check and the write must be atomic against every other
     * writer of the record.
     *
     * @return bool whether $tokens were stored; false when the record is missing,
     *              disconnected or holds another refresh token
     */
    public function replace(string $name, string $expectedRefreshToken, StoredTokens $tokens): bool;
}
