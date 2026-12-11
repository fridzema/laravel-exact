<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Events\ExactTokenRefreshed;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Picqer\Financials\Exact\Connection;

/**
 * picqer's token callbacks for one connection. picqer calls them around its refresh:
 * lock(), then reload() so a pair refreshed by another worker is picked up (picqer then
 * skips its own request), then persist() after a successful refresh, then unlock().
 */
final class TokenRefresher
{
    private ?Lock $lock = null;

    private bool $forceNextRefresh = false;

    public function __construct(
        private readonly string $connection,
        private readonly TokenRepository $tokens,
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
     */
    public function load(Connection $picqer): void
    {
        $tokens = $this->tokens->get($this->connection);

        if ($tokens === null || $tokens->isDisconnected()) {
            throw new ExactNotConnectedException("Exact connection \"{$this->connection}\" is not connected. Run exact:connect.");
        }

        $picqer->setAccessToken($tokens->accessToken);
        $picqer->setRefreshToken($tokens->refreshToken);
        $picqer->setTokenExpires($tokens->expiresAt->getTimestamp());
    }

    public function lock(Connection $picqer): void
    {
        $store = ExactCache::store()->getStore();

        if (! $store instanceof LockProvider || $store instanceof NullStore) {
            throw new ExactConfigurationException('The cache store "'.ExactCache::storeName().'" cannot hold locks; set exact.lock_store.');
        }

        $lock = $store->lock("exact:refresh:{$this->connection}", self::lockSeconds());

        try {
            $lock->block(20);
        } catch (LockTimeoutException $exception) {
            throw new ExactTransportException("Timed out waiting for the token refresh of Exact connection \"{$this->connection}\".", 0, $exception);
        }

        $this->lock = $lock;
    }

    /**
     * Make the next refresh happen even when the stored pair has not expired.
     */
    public function forceNextRefresh(): void
    {
        $this->forceNextRefresh = true;
    }

    /**
     * The lock must outlive the slowest token request, or a second worker could refresh
     * with a refresh token Exact has already rotated and disconnect the connection.
     */
    public static function lockSeconds(): int
    {
        $timeout = config('exact.timeout');

        return max(30, (is_int($timeout) ? $timeout : 30) + 15);
    }

    public function reload(Connection $picqer): void
    {
        $this->load($picqer);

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

        $this->tokens->store($this->connection, new StoredTokens(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: CarbonImmutable::createFromTimestamp($picqer->getTokenExpires()),
        ));

        ExactTokenRefreshed::dispatch($this->connection);
    }

    public function unlock(Connection $picqer): void
    {
        $this->lock?->release();
        $this->lock = null;
    }
}
