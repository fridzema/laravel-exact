<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tests\Support;

use Fridzema\Exact\Tokens\ConditionalTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use RuntimeException;

/**
 * A repository whose first replace() commits and then throws, like a database connection
 * that drops after the commit. TokenWriter tries again, and the retry finds the pair it
 * wrote already stored.
 */
final class CommitThenFailRepository implements ConditionalTokenRepository
{
    public int $replaces = 0;

    public function __construct(private readonly ConditionalTokenRepository $inner) {}

    public function get(string $name): ?StoredTokens
    {
        return $this->inner->get($name);
    }

    public function store(string $name, StoredTokens $tokens): void
    {
        $this->inner->store($name, $tokens);
    }

    public function replace(string $name, string $expectedRefreshToken, StoredTokens $tokens): bool
    {
        $replaced = $this->inner->replace($name, $expectedRefreshToken, $tokens);

        if ($this->replaces++ === 0) {
            throw new RuntimeException('Connection lost after the commit.');
        }

        return $replaced;
    }

    public function markDisconnected(string $name, string $error): void
    {
        $this->inner->markDisconnected($name, $error);
    }

    public function forget(string $name): void
    {
        $this->inner->forget($name);
    }
}
