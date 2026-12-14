<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Throwable;

/**
 * Writes a token pair Exact has just issued. Exact has already invalidated the previous
 * refresh token by then, so a write that throws is tried again: three attempts in all.
 *
 * @internal
 */
final class TokenWriter
{
    private const int ATTEMPTS = 3;

    /**
     * Store a pair unconditionally, as after a new authorization.
     *
     * @throws Throwable what the last attempt threw
     */
    public static function store(TokenRepository $tokens, string $name, StoredTokens $pair): void
    {
        self::attempt(static fn () => $tokens->store($name, $pair));
    }

    /**
     * Store a refreshed pair only over the pair holding $expected. A refusal is final and
     * never tried again. A repository that cannot replace conditionally stores the pair
     * as it always did, and this returns true.
     *
     * @return bool whether the pair was stored
     *
     * @throws Throwable what the last attempt threw
     */
    public static function replace(TokenRepository $tokens, string $name, string $expected, StoredTokens $pair): bool
    {
        if (! $tokens instanceof ConditionalTokenRepository) {
            self::store($tokens, $name, $pair);

            return true;
        }

        return self::attempt(static fn (): bool => $tokens->replace($name, $expected, $pair));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private static function attempt(callable $write): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $write();
            } catch (Throwable $exception) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }
}
