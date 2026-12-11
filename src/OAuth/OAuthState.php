<?php

declare(strict_types=1);

namespace Fridzema\Exact\OAuth;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Support\Str;

/**
 * One-time OAuth states. A state is bound to the connection it was issued for and, when
 * started from the browser, to that browser's session. It is checked and removed in one
 * step under a lock, so a callback link works once, only for its connection, and a
 * callback for the wrong connection does not use it up.
 */
final class OAuthState
{
    public const int MINUTES = 10;

    /**
     * @param  string|null  $owner  binds the state to whoever started the connection, such
     *                              as a hash of the browser session; null for exact:connect,
     *                              whose link is opened in a browser that has no session yet
     *
     * @throws ExactConfigurationException when the cache store cannot keep the state until the callback
     */
    public function issue(string $connection, ?string $owner = null): string
    {
        ExactCache::assertKeepsOAuthState();

        $state = Str::random(40);
        ExactCache::store()->put(self::key($state), ['connection' => $connection, 'owner' => $owner], now()->addMinutes(self::MINUTES));

        return $state;
    }

    public function pull(string $state, string $connection, ?string $owner = null): bool
    {
        if ($state === '') {
            return false;
        }

        $lock = ExactCache::lockProvider()->lock(self::key($state).':lock', 10);

        // Another callback with this state is being handled right now: only one may win.
        if ($lock->get() !== true) {
            return false;
        }

        try {
            $stored = ExactCache::store()->get(self::key($state));

            if (! is_array($stored) || ($stored['connection'] ?? null) !== $connection) {
                return false;
            }

            $expected = $stored['owner'] ?? null;

            if (is_string($expected) && ($owner === null || ! hash_equals($expected, $owner))) {
                return false;
            }

            ExactCache::store()->forget(self::key($state));

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The owner of a browser-started connection: the session, hashed so the session id
     * itself is never stored in the cache.
     */
    public static function sessionOwner(string $sessionId): string
    {
        return hash('sha256', 'exact-oauth|'.$sessionId);
    }

    private static function key(string $state): string
    {
        return 'exact:oauth-state:'.hash('sha256', $state);
    }
}
