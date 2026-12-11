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

        /** @var Client $client */
        $client = Http::withMiddleware($middleware)->buildClient();

        return $client;
    }
}
