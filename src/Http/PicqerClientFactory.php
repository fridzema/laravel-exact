<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Support\ExactCache;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Builds the Guzzle client picqer sends its requests with. It comes from Laravel's HTTP
 * client, so Http::fake(), Http::assertSent() and Http::preventStrayRequests() apply to
 * every Exact call, and $onResponse sees every response, error responses included.
 *
 * Every request first passes $guard, which throws to stop it before it is sent. With a
 * $sequence key, requests that share the key run one at a time across all processes,
 * as Exact requires: it does not allow parallel calls. $onDispatch runs once the request
 * has its turn, immediately before it is handed to the HTTP handler.
 */
final class PicqerClientFactory
{
    /**
     * Seconds Guzzle may take to connect; the lock leases count it too.
     */
    public const int CONNECT_TIMEOUT = 10;

    /**
     * The seconds one request may take, from exact.timeout.
     *
     * @throws ExactConfigurationException when it is not positive
     */
    public static function timeout(): int
    {
        $timeout = config('exact.timeout');
        $timeout = is_int($timeout) ? $timeout : 30;

        if ($timeout <= 0) {
            throw new ExactConfigurationException('exact.timeout must be a positive number of seconds.');
        }

        return $timeout;
    }

    /**
     * The seconds a request waits for its turn, from exact.request_wait. Zero checks for
     * contention without waiting.
     *
     * @throws ExactConfigurationException when it is negative
     */
    public static function requestWait(): int
    {
        $wait = config('exact.request_wait');
        $wait = is_int($wait) ? $wait : 60;

        if ($wait < 0) {
            throw new ExactConfigurationException('exact.request_wait must be zero or more seconds.');
        }

        return $wait;
    }

    /**
     * The request lock outlives a request that takes its full timeout.
     */
    public static function requestLockSeconds(): int
    {
        return self::timeout() + self::CONNECT_TIMEOUT + 15;
    }

    /**
     * @param  callable(ResponseInterface, RequestInterface): void  $onResponse
     * @param  (callable(RequestInterface): void)|null  $guard
     * @param  (callable(RequestInterface): void)|null  $onDispatch
     */
    public function make(callable $onResponse, ?callable $guard = null, ?string $sequence = null, ?callable $onDispatch = null): Client
    {
        $middleware = static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler, $onResponse, $guard, $sequence, $onDispatch): PromiseInterface {
            if ($guard !== null) {
                $guard($request);
            }

            $lock = $sequence === null ? null : self::waitForTurn($sequence);

            try {
                if ($onDispatch !== null) {
                    $onDispatch($request);
                }

                /** @var PromiseInterface $promise */
                $promise = $handler($request, $options);
            } catch (Throwable $exception) {
                rescue(static fn () => $lock?->release(), report: false);

                throw $exception;
            }

            return $promise->then(
                static function (ResponseInterface $response) use ($request, $onResponse, $lock): ResponseInterface {
                    rescue(static fn () => $lock?->release(), report: false);
                    $onResponse($response, $request);

                    return $response;
                },
                static function (mixed $reason) use ($lock): never {
                    rescue(static fn () => $lock?->release(), report: false);

                    throw $reason instanceof Throwable ? $reason : new ExactTransportException('Exact could not be reached.');
                },
            );
        };

        // Laravel's handler stack (fakes, recorder, global middleware) plus ours, and a
        // timeout: picqer sets none.
        return new Client([
            'handler' => Http::withMiddleware($middleware)->buildHandlerStack(),
            'timeout' => self::timeout(),
            'connect_timeout' => self::CONNECT_TIMEOUT,
            // A redirect would carry the token to a destination the guard never saw.
            'allow_redirects' => false,
            // Laravel 12's fake and before-sending handlers read these options, which only
            // PendingRequest::send() sets.
            'laravel_data' => [],
            'on_stats' => static function (): void {},
        ]);
    }

    /**
     * The turn of this request. When the lock backend fails the request is refused: sent
     * without the lock, it could run parallel to another one and draw a refusal from Exact.
     *
     * @throws ExactConfigurationException when the store cannot lock at all
     * @throws ExactTransportException when other requests keep the turn too long, or the
     *                                 lock backend fails; this request was not sent
     */
    private static function waitForTurn(string $sequence): Lock
    {
        try {
            $lock = ExactCache::lockProvider()->lock("exact:request:{$sequence}", self::requestLockSeconds());
            $lock->block(self::requestWait());
        } catch (ExactConfigurationException $exception) {
            throw $exception;
        } catch (LockTimeoutException $exception) {
            throw new ExactTransportException('Timed out waiting for other Exact requests to finish; this request was not sent.', 0, $exception, '', RequestOutcome::NotSent);
        } catch (Throwable $exception) {
            report($exception);

            throw new ExactTransportException('Exact requests could not be coordinated; this request was not sent.', 0, $exception, '', RequestOutcome::NotSent);
        }

        return $lock;
    }
}
