<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\CredentialLock;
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

        $timeout = config('exact.timeout');

        // Laravel's handler stack (fakes, recorder, global middleware) plus ours, and a
        // timeout: picqer sets none.
        return new Client([
            'handler' => Http::withMiddleware($middleware)->buildHandlerStack(),
            'timeout' => is_int($timeout) ? $timeout : 30,
            'connect_timeout' => 10,
            // A redirect would carry the token to a destination the guard never saw.
            'allow_redirects' => false,
            // Laravel 12's fake and before-sending handlers read these options, which only
            // PendingRequest::send() sets.
            'laravel_data' => [],
            'on_stats' => static function (): void {},
        ]);
    }

    /**
     * The turn of this request, or null when the cache store is down: parallel calls risk
     * a refusal from Exact, an outage of the cache must not stop every call.
     *
     * @throws ExactConfigurationException when the store cannot lock at all
     * @throws ExactTransportException when other requests keep the turn too long; this
     *                                 request was not sent
     */
    private static function waitForTurn(string $sequence): ?Lock
    {
        $lock = ExactCache::lockProvider()->lock("exact:request:{$sequence}", CredentialLock::seconds());
        $wait = config('exact.request_wait');

        try {
            $lock->block(is_int($wait) ? $wait : 60);
        } catch (LockTimeoutException $exception) {
            throw new ExactTransportException('Timed out waiting for other Exact requests to finish; this request was not sent.', 0, $exception, '', RequestOutcome::NotSent);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $lock;
    }
}
