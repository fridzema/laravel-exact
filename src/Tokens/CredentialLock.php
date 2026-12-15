<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Throwable;

/**
 * The one lock around every change to a connection's credentials: a token refresh,
 * storing a new connection from the callback, marking it disconnected and forgetting it.
 * Exact rotates the refresh token on each of those, so two of them must never overlap.
 */
final class CredentialLock
{
    public const int WAIT_SECONDS = 20;

    /**
     * Acquire the lock, waiting up to WAIT_SECONDS for another holder.
     *
     * @throws ExactTransportException when another holder keeps it too long; whatever
     *                                 waited on the lock was not sent
     */
    public static function acquire(string $connection): Lock
    {
        try {
            $lock = ExactCache::lockProvider()->lock("exact:refresh:{$connection}", self::seconds());
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException $exception) {
            throw new ExactTransportException("Timed out waiting for another change to the tokens of Exact connection \"{$connection}\".", previous: $exception, outcome: RequestOutcome::NotSent);
        } catch (ExactConfigurationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw new ExactTransportException('The tokens could not be coordinated because the lock backend failed.', outcome: RequestOutcome::NotSent);
        }

        return $lock;
    }

    /**
     * Run $callback while holding the lock.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(string $connection, callable $callback): mixed
    {
        $lock = self::acquire($connection);

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * The lock must outlive the slowest refresh: the wait for the request turn, the token
     * request with its connect timeout, and storing the new tokens. Otherwise a second
     * worker could refresh with a refresh token Exact has already rotated and disconnect
     * the connection.
     *
     * @throws ExactConfigurationException when the timeout or the request wait is invalid
     */
    public static function seconds(): int
    {
        return PicqerClientFactory::requestWait() + PicqerClientFactory::timeout() + PicqerClientFactory::CONNECT_TIMEOUT + 30;
    }
}
