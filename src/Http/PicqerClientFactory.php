<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Builds the Guzzle client picqer sends its requests with. It comes from Laravel's HTTP
 * client, so Http::fake(), Http::assertSent() and Http::preventStrayRequests() apply to
 * every Exact call, and $onResponse sees every response, error responses included.
 */
final class PicqerClientFactory
{
    /**
     * @param  callable(ResponseInterface, RequestInterface): void  $onResponse
     */
    public function make(callable $onResponse): Client
    {
        $middleware = static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler, $onResponse): PromiseInterface {
            /** @var PromiseInterface $promise */
            $promise = $handler($request, $options);

            return $promise->then(static function (ResponseInterface $response) use ($request, $onResponse): ResponseInterface {
                $onResponse($response, $request);

                return $response;
            });
        };

        $timeout = config('exact.timeout');

        // Laravel's handler stack (fakes, recorder, global middleware) plus ours, and a
        // timeout: picqer sets none.
        return new Client([
            'handler' => Http::withMiddleware($middleware)->buildHandlerStack(),
            'timeout' => is_int($timeout) ? $timeout : 30,
            'connect_timeout' => 10,
            // Laravel 12's fake and before-sending handlers read these options, which only
            // PendingRequest::send() sets.
            'laravel_data' => [],
            'on_stats' => static function (): void {},
        ]);
    }
}
