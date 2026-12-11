<?php

declare(strict_types=1);

namespace Fridzema\Exact\Testing;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Tokens\InMemoryTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;

/**
 * Behind Exact::fake(): connects the given connections with a long-lived in-memory token,
 * so tests make no token requests. HTTP is not faked; call Http::fake() yourself.
 */
final class ExactFake
{
    /**
     * @param  list<string>  $connections
     */
    public static function install(array $connections = ['default']): InMemoryTokenRepository
    {
        $tokens = new InMemoryTokenRepository;

        foreach ($connections as $name) {
            $key = "exact.connections.{$name}";
            $config = config($key);
            $config = is_array($config) ? $config : [];

            config()->set($key, array_merge([
                'base_url' => 'https://start.exactonline.nl',
                'client_id' => 'fake-client-id',
                'client_secret' => 'fake-client-secret',
                'redirect_uri' => "https://localhost/exact/callback/{$name}",
                'allowed_divisions' => [],
            ], array_filter($config, static fn (mixed $value): bool => $value !== null && $value !== ''), [
                'division' => isset($config['division']) && $config['division'] !== '' ? $config['division'] : 1,
            ]));

            $tokens->store($name, new StoredTokens('fake-access-token', 'fake-refresh-token', CarbonImmutable::now()->addYear()));
        }

        app()->instance(TokenRepository::class, $tokens);
        app()->forgetInstance(ExactManager::class);

        return $tokens;
    }
}
