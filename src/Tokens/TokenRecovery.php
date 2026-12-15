<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Write-ahead recovery of refreshed token pairs. Exact invalidates the old refresh token
 * the moment it issues a new pair, so before the new pair is stored it is kept in the
 * lock_store cache, encrypted, under a key for the pair it replaces (its generation). The
 * entry is deleted only after the write has committed on the token connection, or once
 * the stored pair is confirmed to be another one. A pair whose write threw or was rolled
 * back is stored by the next refresh that starts from the same pair (recover()). Entries
 * nobody can reach any more expire after 30 days.
 *
 * The package sees the transactions of the default EloquentTokenRepository only. A custom
 * repository must make store() and replace() durable by the time they return, outside any
 * transaction the caller can still roll back, and should implement
 * ConditionalTokenRepository so replace() is atomic: the kept pair is deleted as soon as
 * its write returns.
 *
 * @internal
 */
final class TokenRecovery
{
    private const int DAYS = 30;

    /** The most kept pairs one call stores in a row; the next call goes on from there. */
    private const int MAX_HOPS = 10;

    public function __construct(private readonly TokenRepository $tokens) {}

    /**
     * Refuse, before any token request, an arrangement in which a pair Exact issues could
     * be lost: locks taken inside a transaction, or token writes inside a transaction that
     * the cache would share. A first pair from the callback has no earlier pair to recover
     * from, so its write must not be inside a transaction at all.
     *
     * @throws ExactConfigurationException
     */
    public function preflight(bool $initial = false): void
    {
        $transactional = $this->transactionalTokenConnection();

        ExactCache::assertKeepsRefreshedPairs($transactional !== null);

        if ($initial && $transactional !== null && ! app()->runningUnitTests()) {
            throw new ExactConfigurationException("The Exact tokens are written inside an open transaction on database connection \"{$transactional->getName()}\", so a rollback would lose the pair of a new connection. Set exact.database_connection to a connection outside the transaction.");
        }
    }

    /**
     * Keep $pair, which Exact issued in exchange for $expected, until it is stored.
     *
     * @return bool whether the cache accepted it
     */
    public function remember(string $name, string $expected, StoredTokens $pair): bool
    {
        // A cache failure can quote the key, so it is not reported.
        return rescue(static function () use ($name, $expected, $pair): bool {
            $encrypted = Crypt::encrypt([
                'access_token' => $pair->accessToken,
                'refresh_token' => $pair->refreshToken,
                'expires_at' => $pair->expiresAt->getTimestamp(),
                'expected' => $expected,
            ]);

            return ExactCache::store()->put(self::key($name, $expected), $encrypted, CarbonImmutable::now()->addDays(self::DAYS));
        }, false, false) === true;
    }

    /**
     * Store the pair kept for a refresh of $current, if there is one, over $current only,
     * then the pair kept for a refresh of that pair, and so on: a rolled-back call can
     * recover a pair and refresh it again, so each kept pair may itself have been spent.
     * Runs under the credential lock.
     *
     * @throws ExactNotConnectedException when the record was disconnected meanwhile
     * @throws ExactTransportException when a kept pair cannot be read or stored, the record
     *                                 was connected again meanwhile, or more pairs are kept
     *                                 than one call stores; nothing was sent
     */
    public function recover(string $name, StoredTokens $current): void
    {
        if ($current->isDisconnected()) {
            return;
        }

        $expected = $current->refreshToken;
        $this->importLegacy($name, $expected);

        for ($hops = 0; ; $hops++) {
            $entry = self::decode($this->read($name, self::key($name, $expected)), 'expected');

            if ($entry === null || ! hash_equals($entry['expected'], $expected)) {
                return;
            }

            // The stored refresh token is spent while a pair is kept for it: the call stops
            // here rather than refresh with it. The pairs stored so far stay stored.
            if ($hops === self::MAX_HOPS) {
                throw new ExactTransportException("More token pairs are kept for Exact connection \"{$name}\" than one call stores; the request was not sent. The next call stores the rest.", outcome: RequestOutcome::NotSent);
            }

            try {
                $stored = TokenWriter::replace($this->tokens, $name, $expected, $entry['pair']);
            } catch (Throwable $failure) {
                throw new ExactTransportException("A token pair kept for Exact connection \"{$name}\" could not be stored; the request was not sent. It stays kept and will be stored on the next call.", previous: $failure, outcome: RequestOutcome::NotSent);
            }

            $this->forget($name, $expected);

            if (! $stored && ! $this->holds($name, $entry['pair'])) {
                throw $this->superseded($name);
            }

            $expected = $entry['pair']->refreshToken;
        }
    }

    /**
     * Delete the pair kept for a refresh of $expected once the token connection has
     * committed. A rollback keeps it; so does a transaction the package cannot follow.
     */
    public function forget(string $name, string $expected): void
    {
        $key = self::key($name, $expected);
        $forget = static fn (): bool => rescue(static fn (): bool => ExactCache::store()->forget($key), false, false);
        $connection = $this->transactionalTokenConnection();

        if ($connection === null) {
            $forget();

            return;
        }

        self::transactionOf($connection)?->addCallback($forget);
    }

    /**
     * A pair that could not be kept is durable only once its write commits. When that write
     * joined an open transaction on the token connection, a rollback loses the pair, and
     * the refresh token it replaced is already spent: that is reported when the rollback
     * happens, or at once when the transaction cannot be followed.
     */
    public function reportIfRolledBack(string $name): void
    {
        $connection = $this->transactionalTokenConnection();

        if ($connection === null) {
            return;
        }

        $database = $connection->getName();
        $transaction = self::transactionOf($connection);

        // Laravel 12.10 added rollback callbacks; before it, the rollback cannot be followed.
        if ($transaction !== null && method_exists($transaction, 'addCallbackForRollback')) { // @phpstan-ignore function.alreadyNarrowedType (absent before Laravel 12.10)
            $transaction->addCallbackForRollback(static fn () => report(new ExactTransportException("A token pair Exact issued for connection \"{$name}\" could not be kept, and the transaction on database connection \"{$database}\" that stored it rolled back; the refresh token it replaced is spent. Reconnection (exact:connect) may be required.")));

            return;
        }

        report(new ExactTransportException("A token pair Exact issued for connection \"{$name}\" could not be kept and is stored inside an open transaction on database connection \"{$database}\": it is not durable until that transaction commits. Reconnection (exact:connect) may be required if it rolls back."));
    }

    /**
     * Whether a refused replacement finds $pair itself stored: an earlier attempt of the
     * same write committed and then failed, or another process stored the same pair.
     */
    public function holds(string $name, StoredTokens $pair): bool
    {
        $current = rescue(fn (): ?StoredTokens => $this->tokens->get($name), null, false);

        return $current instanceof StoredTokens && ! $current->isDisconnected() && hash_equals($current->refreshToken, $pair->refreshToken);
    }

    /**
     * Why a refreshed or kept pair could not replace the stored pair: the record was
     * removed, disconnected or connected again meanwhile.
     */
    public function superseded(string $name): ExactNotConnectedException|ExactTransportException
    {
        try {
            $current = $this->tokens->get($name);
        } catch (Throwable $exception) {
            return new ExactTransportException("The tokens of Exact connection \"{$name}\" changed while they were being refreshed; the request was not sent.", previous: $exception, outcome: RequestOutcome::NotSent);
        }

        if ($current === null || $current->isDisconnected()) {
            return new ExactNotConnectedException("Exact connection \"{$name}\" was disconnected while its tokens were being refreshed; the request was not sent. Run exact:connect.");
        }

        return new ExactTransportException("Exact connection \"{$name}\" was connected again while its tokens were being refreshed; the request was not sent.", outcome: RequestOutcome::NotSent);
    }

    /**
     * Earlier versions kept one pair per connection, under a key without a generation. A
     * pair kept for $expected moves to its generation once; the slot is then retired.
     */
    private function importLegacy(string $name, string $expected): void
    {
        $key = "exact:unsaved-tokens:{$name}";
        $encrypted = $this->read($name, $key);

        if ($encrypted === null) {
            return;
        }

        $legacy = self::decode($encrypted, 'replaces');

        if ($legacy !== null && hash_equals($legacy['expected'], $expected) && ! $this->remember($name, $expected, $legacy['pair'])) {
            throw new ExactTransportException("A token pair kept for Exact connection \"{$name}\" by an earlier version could not be moved; the request was not sent.", outcome: RequestOutcome::NotSent);
        }

        rescue(static fn (): bool => ExactCache::store()->forget($key), false, false);
    }

    /**
     * Without the kept pair the stored refresh token may already be spent, and refreshing
     * with it would disconnect the connection, so a failed read stops the refresh.
     */
    private function read(string $name, string $key): mixed
    {
        try {
            return ExactCache::store()->get($key);
        } catch (Throwable) {
            // The failure can quote the key, so it is not passed on.
            throw new ExactTransportException("The token pairs kept for Exact connection \"{$name}\" could not be read; the request was not sent.", outcome: RequestOutcome::NotSent);
        }
    }

    /**
     * @return array{pair: StoredTokens, expected: string}|null
     */
    private static function decode(mixed $encrypted, string $expectedField): ?array
    {
        if (! is_string($encrypted)) {
            return null;
        }

        $data = rescue(static fn (): mixed => Crypt::decrypt($encrypted), null, false);

        if (! is_array($data)
            || ! is_string($data['access_token'] ?? null)
            || ! is_string($data['refresh_token'] ?? null)
            || ! is_int($data['expires_at'] ?? null)
            || ! is_string($data[$expectedField] ?? null)) {
            return null;
        }

        return [
            'pair' => new StoredTokens($data['access_token'], $data['refresh_token'], CarbonImmutable::createFromTimestamp($data['expires_at'])),
            'expected' => $data[$expectedField],
        ];
    }

    /**
     * The generation key: an HMAC of the replaced refresh token, keyed by the application
     * key, so the cache never holds the token itself.
     */
    private static function key(string $name, string $expected): string
    {
        return "exact:unsaved-tokens:{$name}:".hash_hmac('sha256', $expected, Crypt::getKey());
    }

    /**
     * The token connection while a token write would join an open transaction on it, so
     * the write is durable only once that transaction commits. Null when the write is
     * durable when it returns, or when the repository's connection cannot be seen.
     */
    private function transactionalTokenConnection(): ?Connection
    {
        if (! $this->tokens instanceof EloquentTokenRepository) {
            return null;
        }

        $connection = $this->tokens->databaseConnection();

        return $connection->transactionLevel() > 0 ? $connection : null;
    }

    /**
     * The innermost open transaction of $connection, or null when it cannot be followed.
     * Connection::afterCommit() follows the innermost transaction of any connection; only
     * a commit of the token connection makes a token write durable.
     */
    private static function transactionOf(Connection $connection): ?DatabaseTransactionRecord
    {
        $manager = app()->bound('db.transactions') ? app('db.transactions') : null;

        return $manager instanceof DatabaseTransactionsManager
            ? $manager->callbackApplicableTransactions()->last(static fn (DatabaseTransactionRecord $record): bool => $record->connection === $connection->getName())
            : null;
    }
}
