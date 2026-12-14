<?php

declare(strict_types=1);

namespace Fridzema\Exact\OAuth;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Tokens\StoredTokens;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The two OAuth steps of connecting: the address where the Exact user approves the app,
 * and exchanging the code Exact returns for a token pair.
 */
final class Authorizer
{
    public function url(ConnectionConfig $config, string $state): string
    {
        return $config->baseUrl.'/api/oauth2/auth?'.http_build_query([
            'client_id' => $config->clientId,
            'redirect_uri' => $config->redirectUri,
            'response_type' => 'code',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @throws ExactRejectedException when Exact refuses the code
     * @throws ExactTransportException when Exact cannot be reached, fails or answers without a token pair
     */
    public function exchange(ConnectionConfig $config, string $code): StoredTokens
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout(self::timeout())
                ->post($config->baseUrl.'/api/oauth2/token', [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $config->redirectUri,
                    'client_id' => $config->clientId,
                    'client_secret' => $config->clientSecret,
                ]);
        } catch (ConnectionException $exception) {
            throw new ExactTransportException('Exact could not be reached.', 0, $exception);
        }

        $status = $response->status();
        $accessToken = $response->json('access_token');
        $refreshToken = $response->json('refresh_token');

        if ($response->failed()) {
            $error = self::oauthError($response);

            if ($response->serverError()) {
                throw new ExactTransportException(
                    $error === null ? "Exact failed with HTTP {$status}." : "Exact failed with HTTP {$status}: {$error}",
                    $status,
                    null,
                    $error ?? '',
                );
            }

            throw new ExactRejectedException(
                $error === null ? "Exact did not connect (HTTP {$status})." : "Exact did not connect (HTTP {$status}): {$error}",
                $status,
                $error ?? '',
            );
        }

        $lifetime = self::lifetime($response->json('expires_in'));

        if (! $response->successful()
            || ! is_string($accessToken) || $accessToken === ''
            || ! is_string($refreshToken) || $refreshToken === ''
            || $lifetime === null) {
            // Never quote this answer: it may hold half a token pair.
            throw new ExactTransportException('Exact answered without a token pair.', $status);
        }

        return new StoredTokens(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: CarbonImmutable::now()->addSeconds($lifetime),
        );
    }

    private static function lifetime(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Exact's own OAuth error, never the raw answer.
     */
    private static function oauthError(Response $response): ?string
    {
        foreach (['error_description', 'error'] as $key) {
            $value = $response->json($key);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    public static function timeout(): int
    {
        $timeout = config('exact.timeout');

        return is_int($timeout) ? $timeout : 30;
    }
}
