<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Events\ExactTokenRefreshed;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Http\RequestContext;
use Illuminate\Contracts\Cache\Lock;
use Picqer\Financials\Exact\Connection;
use Throwable;

/**
 * picqer's token callbacks for one connection. picqer calls them around its refresh:
 * lock(), then reload() so a pair refreshed by another worker is picked up (picqer then
 * skips its own request), then persist() after a successful refresh, then unlock().
 * picqer installs the new pair on itself before persist() and sends the waiting request
 * with it after persist() returns, so persist() throws to stop that request. persist()
 * keeps the new pair in TokenRecovery before it writes it, and reload() stores a kept
 * pair before anything else. The refresh event is dispatched from unlock(), after the
 * credential lock is released.
 */
final class TokenRefresher
{
    /** Exact refuses, and may punish, a token request for a pair younger than this. */
    public const int MIN_SECONDS_BETWEEN_PAIRS = 570;

    /** The only token lifetime whose issuance can be derived from the expiry. */
    private const int SUPPORTED_LIFETIME = 600;

    private ?Lock $lock = null;

    private bool $forceNextRefresh = false;

    private int $refreshes = 0;

    /** A stored pair whose event waits for the credential lock to be released. */
    private bool $refreshedEventPending = false;

    /** The refresh token of the pair reload() loaded onto picqer for the current refresh. */
    private ?string $replacing = null;

    private readonly TokenRecovery $recovery;

    public function __construct(
        private readonly string $connection,
        private readonly TokenRepository $tokens,
        private readonly ?RequestContext $context = null,
    ) {
        $this->recovery = new TokenRecovery($tokens);
    }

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
        // Before the lock and any token request: an arrangement that could lose the pair
        // Exact issues is refused while nothing has been rotated yet.
        $this->recovery->preflight();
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

        try {
            // A pair an earlier refresh of the stored pair received but could not store
            // is stored first: the stored refresh token was spent on it.
            $this->recovery->recover($this->connection, $this->load($picqer));
        } catch (Throwable $exception) {
            $this->clear($picqer);

            throw $exception;
        }

        // The pair picqer refreshes is the only pair the refresh may replace: picqer gets it
        // from this read, and the refresh keeps it as the pair to replace.
        $stored = $this->load($picqer);
        $this->replacing = $stored->refreshToken;

        if ($this->forceNextRefresh) {
            $this->forceNextRefresh = false;

            // A suppressed force leaves the stored expiry on picqer, which then decides
            // by itself whether the pair has expired.
            if ($this->mayRefreshEarly($stored)) {
                $picqer->setTokenExpires(0);
            }
        }
    }

    /**
     * Exact wants 570 seconds between two token pairs. The supported lifetime is 600
     * seconds, so the pair was issued at its expiry minus 600 and may be replaced from
     * 30 seconds before that expiry on, never earlier. An expiry further away means a
     * lifetime that is not known; the audit dates of the stored row say nothing about
     * issuance, so such a pair is not replaced early.
     */
    private function mayRefreshEarly(StoredTokens $stored): bool
    {
        $secondsLeft = $stored->expiresAt->getTimestamp() - CarbonImmutable::now()->getTimestamp();

        return $secondsLeft < self::SUPPORTED_LIFETIME - self::MIN_SECONDS_BETWEEN_PAIRS;
    }

    public function persist(Connection $picqer): void
    {
        $expected = $this->replacing;
        $this->replacing = null;
        $accessToken = $picqer->getAccessToken();
        $refreshToken = $picqer->getRefreshToken();

        if (! is_string($accessToken) || ! is_string($refreshToken)) {
            // Nothing can be stored, so the waiting request must not go out on it.
            $this->clear($picqer);

            throw new ExactTransportException("Exact connection \"{$this->connection}\" has no token pair to store after its refresh; the request was not sent.", outcome: RequestOutcome::NotSent);
        }

        $tokens = new StoredTokens(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: CarbonImmutable::createFromTimestamp($picqer->getTokenExpires()),
        );

        if ($expected === null) {
            $this->abandon($picqer);
        }

        // Exact has already invalidated the previous refresh token: this pair is the only
        // way back in without a new exact:connect. It is kept before it is stored, so a
        // write that fails or is rolled back can be repeated by the next refresh.
        $kept = $this->recovery->remember($this->connection, $expected, $tokens);

        try {
            $stored = TokenWriter::replace($this->tokens, $this->connection, $expected, $tokens);
        } catch (Throwable $failure) {
            // Not confirmed in storage: the waiting request must not use it, nor may a
            // retained raw client later.
            $this->clear($picqer);

            throw new ExactTransportException(
                $kept
                    ? "Exact issued a new token pair for connection \"{$this->connection}\", but storing it failed; the request was not sent. The pair is kept and will be stored on the next call."
                    : "Exact issued a new token pair for connection \"{$this->connection}\", but neither storing nor keeping it succeeded; the request was not sent. Reconnection (exact:connect) may be required.",
                previous: $failure,
                outcome: RequestOutcome::NotSent,
            );
        }

        // Kept until the write commits; after a refusal the stored pair is another one.
        $this->recovery->forget($this->connection, $expected);

        if (! $stored && ! $this->recovery->holds($this->connection, $tokens)) {
            $this->abandon($picqer);
        }

        if (! $kept) {
            $this->recovery->reportIfRolledBack($this->connection);
        }

        $this->refreshes++;
        $this->refreshedEventPending = true;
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
        $this->clear($picqer);

        throw $this->recovery->superseded($this->connection);
    }

    /**
     * Take the pair off picqer, so its next use starts from what is stored.
     */
    private function clear(Connection $picqer): void
    {
        $picqer->setAccessToken(null);
        $picqer->setRefreshToken(null);
        $picqer->setTokenExpires(0);
    }

    /**
     * picqer calls this in a finally block. A lock that cannot be released expires on its
     * own; the failure is reported but must not replace the refresh's own result, which
     * says whether the waiting request was sent. The refresh event follows the release, so
     * a listener never runs under the lock; its failure is reported the same way.
     */
    public function unlock(Connection $picqer): void
    {
        $lock = $this->lock;
        $this->lock = null;

        rescue(static fn () => $lock?->release());

        $dispatch = $this->refreshedEventPending;
        $this->refreshedEventPending = false;

        if ($dispatch) {
            rescue(fn () => ExactTokenRefreshed::dispatch($this->connection));
        }
    }
}
