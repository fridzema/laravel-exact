<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Events\ExactTokenRefreshed;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Http\RequestContext;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Crypt;
use Picqer\Financials\Exact\Connection;
use Throwable;

/**
 * picqer's token callbacks for one connection. picqer calls them around its refresh:
 * lock(), then reload() so a pair refreshed by another worker is picked up (picqer then
 * skips its own request), then persist() after a successful refresh, then unlock().
 * picqer installs the new pair on itself before persist() and sends the waiting request
 * with it after persist() returns, so persist() throws to stop that request.
 */
final class TokenRefresher
{
    private ?Lock $lock = null;

    private bool $forceNextRefresh = false;

    private int $refreshes = 0;

    /** The refresh token of the pair reload() loaded onto picqer for the current refresh. */
    private ?string $replacing = null;

    public function __construct(
        private readonly string $connection,
        private readonly TokenRepository $tokens,
        private readonly ?RequestContext $context = null,
    ) {}

    public function attach(Connection $picqer): void
    {
        $picqer->setAcquireAccessTokenLockCallback($this->lock(...));
        $picqer->setRefreshAccessTokenCallback($this->reload(...));
        $picqer->setTokenUpdateCallback($this->persist(...));
        $picqer->setAcquireAccessTokenUnlockCallback($this->unlock(...));
    }

    /**
     * Copy the stored pair onto picqer, or fail when there is none to use.
     *
     * @return StoredTokens the pair now on picqer
     */
    public function load(Connection $picqer): StoredTokens
    {
        $tokens = $this->tokens->get($this->connection);

        if ($tokens === null || $tokens->isDisconnected()) {
            throw new ExactNotConnectedException("Exact connection \"{$this->connection}\" is not connected. Run exact:connect.");
        }

        $picqer->setAccessToken($tokens->accessToken);
        $picqer->setRefreshToken($tokens->refreshToken);
        $picqer->setTokenExpires($tokens->expiresAt->getTimestamp());

        return $tokens;
    }

    public function lock(Connection $picqer): void
    {
        // Credentials come before the request that waits on them: from here until that
        // request starts, a failure belongs to this acquisition and nothing was sent.
        $this->context?->refreshing();
        $this->lock = CredentialLock::acquire($this->connection);
    }

    /**
     * Make the next refresh happen even when the stored pair has not expired.
     */
    public function forceNextRefresh(): void
    {
        $this->forceNextRefresh = true;
    }

    /**
     * How many token pairs this refresher has stored.
     */
    public function refreshes(): int
    {
        return $this->refreshes;
    }

    /**
     * @see CredentialLock::seconds()
     */
    public static function lockSeconds(): int
    {
        return CredentialLock::seconds();
    }

    /**
     * Runs under the credential lock, before picqer decides whether to refresh.
     */
    public function reload(Connection $picqer): void
    {
        $this->replacing = null;
        $this->recoverUnsavedPair();
        // The pair picqer refreshes is the only pair the refresh may replace: it comes from
        // this one read, never from a second one that could see another process's write.
        $this->replacing = $this->load($picqer)->refreshToken;

        if ($this->forceNextRefresh) {
            $this->forceNextRefresh = false;
            $picqer->setTokenExpires(0);
        }
    }

    public function persist(Connection $picqer): void
    {
        $accessToken = $picqer->getAccessToken();
        $refreshToken = $picqer->getRefreshToken();

        if (! is_string($accessToken) || ! is_string($refreshToken)) {
            return;
        }

        $tokens = new StoredTokens(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: CarbonImmutable::createFromTimestamp($picqer->getTokenExpires()),
        );
        $expected = $this->replacing;
        $this->replacing = null;

        if ($expected === null) {
            $this->abandon($picqer);
        }

        // Exact has already invalidated the previous refresh token: this pair is the only
        // way back in without a new exact:connect, so try hard to keep it.
        try {
            $stored = TokenWriter::replace($this->tokens, $this->connection, $expected, $tokens);
        } catch (Throwable $failure) {
            $kept = rescue(fn (): bool => ExactCache::store()->put(self::unsavedKey($this->connection), Crypt::encrypt([
                'access_token' => $tokens->accessToken,
                'refresh_token' => $tokens->refreshToken,
                'expires_at' => $tokens->expiresAt->getTimestamp(),
                'replaces' => $expected,
            ]), now()->addDays(30)), false);

            throw new ExactTransportException(
                $kept === true
                    ? "Exact issued a new token pair for connection \"{$this->connection}\", but storing it failed. It is kept in the cache and stored on the next refresh."
                    : "Exact issued a new token pair for connection \"{$this->connection}\", but storing it failed. When the next call reports invalid_grant, run exact:connect.",
                0,
                $failure,
            );
        }

        if (! $stored) {
            $this->abandon($picqer);
        }

        $this->refreshes++;

        ExactTokenRefreshed::dispatch($this->connection);
    }

    /**
     * The refresh lost its race: another process reconnected or disconnected the
     * connection while it ran, so the pair Exact just issued is neither stored nor used.
     * picqer has already installed it and would send the waiting request with it next; it
     * is taken off picqer and the request is stopped. The next operation starts from what
     * is stored, never from the other identity within this one.
     *
     * @throws ExactNotConnectedException when no usable pair is stored any more
     * @throws ExactTransportException when another pair is stored; the request was not sent
     */
    private function abandon(Connection $picqer): never
    {
        $picqer->setAccessToken(null);
        $picqer->setRefreshToken(null);
        $picqer->setTokenExpires(0);

        try {
            $current = $this->tokens->get($this->connection);
        } catch (Throwable $exception) {
            throw new ExactTransportException("The tokens of Exact connection \"{$this->connection}\" changed while they were being refreshed; the request was not sent.", 0, $exception, '', RequestOutcome::NotSent);
        }

        if ($current === null || $current->isDisconnected()) {
            throw new ExactNotConnectedException("Exact connection \"{$this->connection}\" was disconnected while its tokens were being refreshed; the request was not sent. Run exact:connect.");
        }

        throw new ExactTransportException("Exact connection \"{$this->connection}\" was connected again while its tokens were being refreshed; the request was not sent.", 0, null, '', RequestOutcome::NotSent);
    }

    /**
     * Store a pair that a refresh received but could not store, unless the stored pair has
     * changed since (a reconnect, or a disconnect). Runs under the credential lock.
     */
    private function recoverUnsavedPair(): void
    {
        $cache = ExactCache::store();
        $encrypted = $cache->get(self::unsavedKey($this->connection));

        if (! is_string($encrypted)) {
            return;
        }

        $pair = rescue(static fn (): mixed => Crypt::decrypt($encrypted), null, false);

        if (is_array($pair) && is_string($pair['access_token'] ?? null) && is_string($pair['refresh_token'] ?? null) && is_int($pair['expires_at'] ?? null)) {
            $stored = $this->tokens->get($this->connection);

            // Only the pair the refresh started from may be replaced: after a reconnect or
            // a disconnect, the kept pair is stale.
            if ($stored !== null && ! $stored->isDisconnected() && is_string($pair['replaces'] ?? null) && hash_equals($pair['replaces'], $stored->refreshToken)) {
                $this->tokens->store($this->connection, new StoredTokens(
                    accessToken: $pair['access_token'],
                    refreshToken: $pair['refresh_token'],
                    expiresAt: CarbonImmutable::createFromTimestamp($pair['expires_at']),
                ));
            }
        }

        $cache->forget(self::unsavedKey($this->connection));
    }

    private static function unsavedKey(string $connection): string
    {
        return "exact:unsaved-tokens:{$connection}";
    }

    /**
     * picqer calls this in a finally block. A lock that cannot be released expires on its
     * own; the failure is reported but must not replace the refresh's own result, which
     * says whether the waiting request was sent.
     */
    public function unlock(Connection $picqer): void
    {
        $lock = $this->lock;
        $this->lock = null;

        rescue(static fn () => $lock?->release());
    }
}
