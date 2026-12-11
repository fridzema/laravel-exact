<?php

declare(strict_types=1);

namespace Fridzema\Exact\Errors;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\RateLimits\RateLimitHeaders;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Picqer\Financials\Exact\ApiException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Turns what picqer or Guzzle throws into one of this package's exception types.
 * Exceptions that did not come from talking to Exact are returned unchanged.
 */
final class ErrorTranslator
{
    public function translate(Throwable $exception, string $connection): Throwable
    {
        $own = self::find($exception, ExactException::class);

        if ($own instanceof ExactException) {
            return $own;
        }

        if ($this->isInvalidGrant($exception)) {
            return new ExactNotConnectedException(
                "Exact no longer accepts the refresh token of connection \"{$connection}\". Run exact:connect.",
                0,
                $exception,
            );
        }

        if (self::find($exception, ConnectException::class) !== null || self::find($exception, ConnectionException::class) !== null) {
            return new ExactTransportException('Exact could not be reached: '.$exception->getMessage(), 0, $exception);
        }

        $badResponse = self::find($exception, BadResponseException::class);

        if ($badResponse instanceof BadResponseException) {
            return $this->fromResponse($badResponse->getResponse(), $exception, $connection);
        }

        if (self::find($exception, TransferException::class) !== null) {
            return new ExactTransportException('Exact could not be reached: '.$exception->getMessage(), 0, $exception);
        }

        if ($exception instanceof ApiException) {
            // picqer could not read Exact's answer: whether the call took effect is unknown.
            return new ExactTransportException('Exact returned an answer that could not be read: '.$exception->getMessage(), 0, $exception);
        }

        return $exception;
    }

    /**
     * Whether Exact refused the refresh token itself, which means the connection is lost.
     */
    public function isInvalidGrant(Throwable $exception): bool
    {
        $badResponse = self::find($exception, BadResponseException::class);

        if (! $badResponse instanceof BadResponseException) {
            return false;
        }

        $isTokenRequest = str_ends_with($badResponse->getRequest()->getUri()->getPath(), '/oauth2/token');

        return $isTokenRequest
            && in_array($badResponse->getResponse()->getStatusCode(), [400, 401], true)
            && str_contains(self::body($badResponse->getResponse()), 'invalid_grant');
    }

    private function fromResponse(ResponseInterface $response, Throwable $exception, string $connection): ExactException
    {
        $status = $response->getStatusCode();
        $message = self::exactMessage($response);

        if ($status === 401) {
            return new ExactNotConnectedException("Exact refused the access token of connection \"{$connection}\". Run exact:connect.", 401, $exception);
        }

        if ($status === 429) {
            return $this->rateLimited($response, $exception);
        }

        if ($message !== null) {
            return new ExactRejectedException("Exact rejected the request (HTTP {$status}): {$message}", $status, $message, $exception);
        }

        if ($status < 500) {
            $body = mb_substr(trim(strip_tags(self::body($response))), 0, 500);

            return new ExactRejectedException("Exact rejected the request (HTTP {$status}).", $status, $body, $exception);
        }

        return new ExactTransportException("Exact failed with HTTP {$status}; the outcome is unknown.", $status, $exception);
    }

    private function rateLimited(ResponseInterface $response, Throwable $exception): ExactRateLimitedException
    {
        $daily = RateLimitHeaders::daily($response);
        $minutely = RateLimitHeaders::minutely($response);

        if ($daily !== null && $daily['remaining'] === 0) {
            $retryAt = RateLimitHeaders::moment($daily['reset']);

            return new ExactRateLimitedException("Exact's daily limit is used up until {$retryAt->toIso8601String()}.", $retryAt, 'daily', $exception);
        }

        $retryAt = $minutely === null ? CarbonImmutable::now()->addMinute() : RateLimitHeaders::moment($minutely['reset']);

        return new ExactRateLimitedException("Exact's minute limit is used up until {$retryAt->toIso8601String()}.", $retryAt, 'minutely', $exception);
    }

    private static function exactMessage(ResponseInterface $response): ?string
    {
        $decoded = json_decode(self::body($response), true);
        $message = is_array($decoded) && is_array($decoded['error'] ?? null) && is_array($decoded['error']['message'] ?? null)
            ? ($decoded['error']['message']['value'] ?? null)
            : null;

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    private static function body(ResponseInterface $response): string
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return (string) $body;
    }

    /**
     * @template T of Throwable
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private static function find(Throwable $exception, string $class): ?Throwable
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof $class) {
                return $current;
            }
        }

        return null;
    }
}
