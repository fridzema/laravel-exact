<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tokens;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Models\ExactConnectionRecord;

/**
 * Keeps tokens in the exact_connections table, encrypted with APP_KEY.
 */
final class EloquentTokenRepository implements TokenRepository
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
        $record = ExactConnectionRecord::onWriteConnection()->firstOrNew(['name' => $name]);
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
