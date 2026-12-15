<?php

declare(strict_types=1);

namespace Fridzema\Exact\Errors;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Http\Endpoint;
use Fridzema\Exact\Http\RequestContext;
use Fridzema\Exact\RateLimits\RateLimitHeaders;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Picqer\Financials\Exact\ApiException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Turns what picqer or Guzzle throws into one of this package's exception types.
 * Exceptions that did not come from talking to Exact are returned unchanged.
 */
final class ErrorTranslator
{
    /**
     * @param  RequestContext|null  $context  the operation that failed, to recognise a
     *                                        failed refresh that names no request
     */
    public function translate(Throwable $exception, string $connection, ?RequestContext $context = null): Throwable
    {
        $own = self::find($exception, ExactException::class);

        if ($own instanceof ExactException) {
            return $own;
        }

        if ($this->failedRefresh($exception, $context)) {
            return $this->fromRefresh($exception, $connection);
        }

        // Messages name no URL and quote no answer: those can hold filters, invoice data
        // or tokens. The previous exception keeps the details for logs.
        if (self::find($exception, ConnectException::class) !== null || self::find($exception, ConnectionException::class) !== null) {
            return new ExactTransportException('Exact could not be reached.', 0, $exception);
        }

        $badResponse = self::find($exception, BadResponseException::class);

        if ($badResponse instanceof BadResponseException) {
            return $this->fromResponse($badResponse->getResponse(), $badResponse->getRequest()->getMethod(), $exception, $connection);
        }

        if (self::find($exception, TransferException::class) !== null) {
            return new ExactTransportException('Exact could not be reached.', 0, $exception);
        }

        if ($exception instanceof ApiException) {
            // picqer could not read Exact's answer: whether the call took effect is unknown.
            return new ExactTransportException('Exact returned an answer that could not be read.', 0, $exception);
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

        return Endpoint::isTokenRequest($badResponse->getRequest())
            && in_array($badResponse->getResponse()->getStatusCode(), [400, 401], true)
            && str_contains(self::body($badResponse->getResponse()), 'invalid_grant');
    }

    /**
     * Whether $exception ended a credential acquisition: the failing request is the token
     * request, or, while the operation acquires credentials, picqer refused a token answer
     * it could not read. picqer acquires credentials before it builds the request that
     * needs them, so that request was not sent.
     */
    private function failedRefresh(Throwable $exception, ?RequestContext $context): bool
    {
        $request = $this->failedRequest($exception);

        if ($request instanceof RequestInterface) {
            return Endpoint::isTokenRequest($request);
        }

        // Not inferred from an unsent request alone: the acquisition must have started.
        return $context?->isRefreshing() === true
            && $exception instanceof ApiException
            && $exception->getPrevious() === null;
    }

    /**
     * The token request and its answer hold credentials, so the result keeps no previous
     * exception and names only the status and a plain OAuth error code.
     */
    private function fromRefresh(Throwable $exception, string $connection): ExactException
    {
        $badResponse = self::find($exception, BadResponseException::class);

        if (! $badResponse instanceof BadResponseException) {
            return new ExactTransportException(
                $this->failedRequest($exception) === null
                    ? "Exact's answer to the token request of connection \"{$connection}\" could not be read; the request was not sent."
                    : "Exact could not be reached to refresh the tokens of connection \"{$connection}\"; the request was not sent.",
                outcome: RequestOutcome::NotSent,
            );
        }

        if ($this->isInvalidGrant($exception)) {
            return new ExactNotConnectedException("Exact no longer accepts the refresh token of connection \"{$connection}\". Run exact:connect.");
        }

        $response = $badResponse->getResponse();
        $status = $response->getStatusCode();

        if ($status === 429) {
            return $this->rateLimited($response, null, RequestOutcome::NotSent);
        }

        $error = self::oauthError($response);

        return new ExactTransportException(
            "Exact answered HTTP {$status}".($error === null ? '' : " ({$error})")." to the token request of connection \"{$connection}\"; the request was not sent.",
            $status,
            outcome: RequestOutcome::NotSent,
        );
    }

    private function fromResponse(ResponseInterface $response, string $method, Throwable $exception, string $connection): ExactException
    {
        $status = $response->getStatusCode();
        $message = self::exactMessage($response);

        if ($status === 401) {
            return new ExactNotConnectedException("Exact refused the access token of connection \"{$connection}\". Run exact:connect.", 401, $exception);
        }

        if ($status === 429) {
            return $this->rateLimited($response, $exception);
        }

        // A 5xx does not prove a write was refused, even with a message: Exact may have
        // stored it. Only a read is safe to call rejected.
        if ($status >= 500 && ($message === null || ! in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true))) {
            return new ExactTransportException(
                $message === null ? "Exact failed with HTTP {$status}." : "Exact failed with HTTP {$status}: {$message}",
                $status,
                $exception,
                $message ?? '',
            );
        }

        if ($message !== null) {
            return new ExactRejectedException("Exact rejected the request (HTTP {$status}): {$message}", $status, $message, $exception);
        }

        $excerpt = self::excerpt(self::body($response));

        return new ExactRejectedException(
            $excerpt === '' ? "Exact rejected the request (HTTP {$status})." : "Exact rejected the request (HTTP {$status}): {$excerpt}",
            $status,
            '',
            $exception,
        );
    }

    /**
     * A 429 from the API or from the token endpoint. It names the window that is used up
     * when its headers show one, and retries no sooner than Retry-After allows.
     */
    private function rateLimited(ResponseInterface $response, ?Throwable $exception, RequestOutcome $outcome = RequestOutcome::Refused): ExactRateLimitedException
    {
        $daily = RateLimitHeaders::daily($response);
        $minutely = RateLimitHeaders::minutely($response);
        $retryAfter = RateLimitHeaders::retryAfter($response);

        if ($daily !== null && $daily['remaining'] === 0) {
            $retryAt = self::later(RateLimitHeaders::moment($daily['reset']), $retryAfter);

            return new ExactRateLimitedException("Exact's daily limit is used up until {$retryAt->toIso8601String()}.", $retryAt, 'daily', $exception, $outcome);
        }

        if ($minutely !== null) {
            $retryAt = self::later(RateLimitHeaders::moment($minutely['reset']), $retryAfter);

            return new ExactRateLimitedException("Exact's minute limit is used up until {$retryAt->toIso8601String()}.", $retryAt, 'minutely', $exception, $outcome);
        }

        $retryAt = $retryAfter ?? CarbonImmutable::now()->addMinute();

        return new ExactRateLimitedException("Exact refused the request for its rate limit until {$retryAt->toIso8601String()}.", $retryAt, 'unknown', $exception, $outcome);
    }

    /**
     * The window's reset, unless Retry-After asks to wait longer.
     */
    private static function later(CarbonImmutable $reset, ?CarbonImmutable $retryAfter): CarbonImmutable
    {
        return $retryAfter !== null && $retryAfter->greaterThan($reset) ? $retryAfter : $reset;
    }

    /**
     * The OAuth error code of a token answer, such as invalid_request, when it is a plain
     * identifier. Anything else in the answer may hold a credential.
     */
    private static function oauthError(ResponseInterface $response): ?string
    {
        $decoded = json_decode(self::body($response), true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        return is_string($error) && preg_match('/^[A-Za-z_]{1,64}\z/', $error) === 1 ? $error : null;
    }

    private static function exactMessage(ResponseInterface $response): ?string
    {
        $decoded = json_decode(self::body($response), true);
        $message = is_array($decoded) && is_array($decoded['error'] ?? null) && is_array($decoded['error']['message'] ?? null)
            ? ($decoded['error']['message']['value'] ?? null)
            : null;

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    /**
     * A short plain-text excerpt of an answer that is not Exact's JSON, such as the HTML
     * page of a gateway, for the exception message.
     */
    private static function excerpt(string $body): string
    {
        $text = (string) preg_replace(['#<(script|style)\b[^>]*>.*?</\1\s*>#is', '#<[^>]*>#'], ' ', $body);
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));

        return mb_strlen($text) > 200 ? rtrim(mb_substr($text, 0, 200)).'…' : $text;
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
     * The request the first Guzzle transfer error in the chain was about, if it holds one.
     */
    public function failedRequest(Throwable $exception): ?RequestInterface
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RequestException || $current instanceof ConnectException) {
                return $current->getRequest();
            }
        }

        return null;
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
