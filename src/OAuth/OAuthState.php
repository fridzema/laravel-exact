<?php

declare(strict_types=1);

namespace Fridzema\Exact\OAuth;

use Fridzema\Exact\Support\ExactCache;
use Illuminate\Support\Str;

/**
 * One-time OAuth states. A state is bound to the connection it was issued for and is
 * removed on first use, so a callback link cannot be replayed or used for another
 * connection.
 */
final class OAuthState
{
    public const int MINUTES = 10;

    public function issue(string $connection): string
    {
        $state = Str::random(40);
        ExactCache::store()->put(self::key($state), $connection, now()->addMinutes(self::MINUTES));

        return $state;
    }

    public function pull(string $state, string $connection): bool
    {
        if ($state === '') {
            return false;
        }

        return ExactCache::store()->pull(self::key($state)) === $connection;
    }

    private static function key(string $state): string
    {
        return 'exact:oauth-state:'.$state;
    }
}
