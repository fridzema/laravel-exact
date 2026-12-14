<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps tokens in the exact_connections table, encrypted with APP_KEY.
 */
final class EloquentTokenRepository implements ConditionalTokenRepository
{
    public function get(string $name): ?StoredTokens
    {
        $record = ExactConnectionRecord::onWriteConnection()->where('name', $name)->first();

        if ($record === null || $record->access_token === null || $record->refresh_token === null || $record->expires_at === null) {
            return null;
        }

        return new StoredTokens(
            accessToken: $record->access_token,
            refreshToken: $record->refresh_token,
            expiresAt: $record->expires_at,
            disconnectedAt: $record->disconnected_at,
            connectedAt: $record->connected_at,
            refreshedAt: $record->refreshed_at,
            lastError: $record->last_error,
        );
    }

    public function store(string $name, StoredTokens $tokens): void
    {
        $this->write(ExactConnectionRecord::onWriteConnection()->firstOrNew(['name' => $name]), $name, $tokens);
    }

    /**
     * The record is read on the writer and locked for update in a transaction on the
     * token connection, so no other writer can change it between the check and the write.
     */
    public function replace(string $name, string $expectedRefreshToken, StoredTokens $tokens): bool
    {
        return $this->databaseConnection()->transaction(function () use ($name, $expectedRefreshToken, $tokens): bool {
            $query = ExactConnectionRecord::onWriteConnection()->where('name', $name);
            $query->getQuery()->lockForUpdate();
            $record = $query->first();

            if ($record === null || $record->disconnected_at !== null || $record->refresh_token === null || ! hash_equals($record->refresh_token, $expectedRefreshToken)) {
                return false;
            }

            $this->write($record, $name, $tokens);

            return true;
        });
    }

    /**
     * The connection the tokens are written on. Its transaction level tells whether a
     * write is durable when it returns or only once an outer transaction commits.
     */
    public function databaseConnection(): Connection
    {
        return DB::connection((new ExactConnectionRecord)->getConnectionName());
    }

    private function write(ExactConnectionRecord $record, string $name, StoredTokens $tokens): void
    {
        $now = CarbonImmutable::now();
        $isFirstConnection = $record->connected_at === null || $record->disconnected_at !== null;

        $record->access_token = $tokens->accessToken;
        $record->refresh_token = $tokens->refreshToken;
        $record->expires_at = $tokens->expiresAt;
        $record->connected_at = $isFirstConnection ? $now : $record->connected_at;
        $record->refreshed_at = $isFirstConnection ? null : $now;
        $record->disconnected_at = null;
        $record->last_error = null;

        if ($record->save() === false) {
            throw new ExactTransportException(sprintf('Storing the tokens of Exact connection "%s" was cancelled.', $name));
        }
    }

    public function markDisconnected(string $name, string $error): void
    {
        ExactConnectionRecord::query()->where('name', $name)->update([
            'disconnected_at' => CarbonImmutable::now('UTC'), // a query-builder update skips casts
            'last_error' => $error,
        ]);
    }

    public function forget(string $name): void
    {
        ExactConnectionRecord::query()->where('name', $name)->delete();
    }
}
