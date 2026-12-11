<?php

declare(strict_types=1);

namespace Fridzema\Exact\Errors;

use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Turns whatever picqer or Guzzle throws into one of this package's exception types.
 */
final class ErrorTranslator
{
    public function translate(Throwable $exception, string $connection): ExactException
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

        return new ExactException($exception->getMessage(), (int) $exception->getCode(), $exception);
    }

    /**
     * Whether Exact refused the refresh token itself, which means the connection is lost.
     */
    public function isInvalidGrant(Throwable $exception): bool
    {
        $response = self::find($exception, BadResponseException::class);

        if (! $response instanceof BadResponseException) {
            return false;
        }

        $isTokenRequest = str_ends_with($response->getRequest()->getUri()->getPath(), '/oauth2/token');
        $status = $response->getResponse()->getStatusCode();

        return $isTokenRequest
            && in_array($status, [400, 401], true)
            && str_contains((string) $response->getResponse()->getBody(), 'invalid_grant');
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
