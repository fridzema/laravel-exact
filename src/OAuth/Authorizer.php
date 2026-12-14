<?php

declare(strict_types=1);

namespace Fridzema\Exact\OAuth;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Tokens\StoredTokens;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * The two OAuth steps of connecting: the address where the Exact user approves the app,
 * and exchanging the code Exact returns for a token pair.
 */
final class Authorizer
{
    public function __construct(private readonly PicqerClientFactory $clients) {}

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
        // The package's own client, not Http::post(): that would fire ResponseReceived with
        // the token pair in it, which Telescope and similar listeners record.
        $client = $this->clients->make(
            static function (): void {},
            null,
            config('exact.sequential_requests', true) === false ? null : $config->sequenceKey(),
        );

        try {
            $response = self::post($client, $config, $code);
        } catch (ExactException|GuzzleException $exception) {
            // Raised by the client's own middleware: the request was refused or the answer was unusable.
            if ($exception instanceof ExactTransportException) {
                $status = $exception->getCode();

                // Never quote or chain this: it may hold half a token pair.
                throw $status >= 200 && $status < 300
                    ? new ExactTransportException('Exact answered without a token pair.', $status)
                    : $exception;
            }

            if ($exception instanceof ExactException) {
                throw $exception;
            }

            // A transfer failure only: any other error is a bug and propagates as it is.
            // Guzzle's message can carry the request address and body, so it is not chained.
            throw new ExactTransportException('Exact could not be reached.');
        }

        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);
        $data = is_array($data) ? $data : [];

        if ($status < 200 || $status >= 300) {
            $error = self::oauthError($data);

            if ($status >= 500) {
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

        $accessToken = $data['access_token'] ?? null;
        $refreshToken = $data['refresh_token'] ?? null;
        $lifetime = self::lifetime($data['expires_in'] ?? null);

        if (! is_string($accessToken) || $accessToken === ''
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

    /**
     * @throws GuzzleException when Exact cannot be reached
     */
    private static function post(Client $client, ConnectionConfig $config, string $code): ResponseInterface
    {
        return $client->post($config->baseUrl.'/api/oauth2/token', [
            'form_params' => [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $config->redirectUri,
                'client_id' => $config->clientId,
                'client_secret' => $config->clientSecret,
            ],
            'http_errors' => false,
            'headers' => ['Accept' => 'application/json'],
        ]);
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
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function oauthError(array $data): ?string
    {
        foreach (['error_description', 'error'] as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
