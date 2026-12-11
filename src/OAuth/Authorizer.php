<?php

declare(strict_types=1);

namespace Fridzema\Exact\OAuth;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Tokens\StoredTokens;
use Illuminate\Http\Client\ConnectionException;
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
     * @throws ExactTransportException when Exact cannot be reached
     */
    public function exchange(ConnectionConfig $config, string $code): StoredTokens
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(self::timeout())
                ->post($config->baseUrl.'/api/oauth2/token', [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $config->redirectUri,
                    'client_id' => $config->clientId,
                    'client_secret' => $config->clientSecret,
                ]);
        } catch (ConnectionException $exception) {
            throw new ExactTransportException('Exact could not be reached: '.$exception->getMessage(), 0, $exception);
        }

        $accessToken = $response->json('access_token');
        $refreshToken = $response->json('refresh_token');

        if ($response->failed() || ! is_string($accessToken) || ! is_string($refreshToken)) {
            $description = $response->json('error_description') ?? $response->json('error') ?? $response->body();
            $description = is_string($description) ? $description : 'no tokens returned';

            throw new ExactRejectedException("Exact did not connect: {$description}", $response->status(), $description);
        }

        $expiresIn = $response->json('expires_in');

        return new StoredTokens(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: CarbonImmutable::now()->addSeconds(is_numeric($expiresIn) ? (int) $expiresIn : 600),
        );
    }

    public static function timeout(): int
    {
        $timeout = config('exact.timeout');

        return is_int($timeout) ? $timeout : 30;
    }
}
