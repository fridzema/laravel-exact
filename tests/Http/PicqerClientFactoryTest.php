<?php

declare(strict_types=1);

use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Support\ExactCache;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\ApiException;
use Picqer\Financials\Exact\Connection;
use Psr\Http\Message\ResponseInterface;

function picqerConnection(?callable $onResponse = null, ?string $sequence = null): Connection
{
    $connection = new Connection;
    $connection->setAccessToken('t');
    $connection->setRefreshToken('r');
    $connection->setTokenExpires(time() + 600);
    $connection->setDivision(1);
    $connection->setClient((new PicqerClientFactory)->make($onResponse ?? static function (): void {}, sequence: $sequence));

    return $connection;
}

it('lets Http::fake answer picqer calls', function (): void {
    Http::fake(['*/api/v1/1/crm/Accounts*' => Http::response(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']]]])]);

    $rows = picqerConnection()->get('crm/Accounts');

    expect($rows)->toHaveCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts')
        && $request->hasHeader('Authorization', 'Bearer t'));
});

it('turns a faked 4xx into picqer ApiException with the status code', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => ['value' => 'Nope']]], 400)]);

    expect(fn () => picqerConnection()->get('crm/Accounts'))
        ->toThrow(function (ApiException $exception): void {
            expect($exception->getCode())->toBe(400)
                ->and($exception->getMessage())->toContain('Nope');
        });
});

it('calls the response callback for error responses', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => ['value' => 'Too many']]], 429, [
        'X-RateLimit-Minutely-Remaining' => '0',
        'X-RateLimit-Minutely-Reset' => '1796995162783',
    ])]);
    $seen = [];
    $connection = picqerConnection(function (ResponseInterface $response) use (&$seen): void {
        $seen[] = [$response->getStatusCode(), $response->getHeaderLine('X-RateLimit-Minutely-Reset')];
    });

    expect(fn () => $connection->get('crm/Accounts'))->toThrow(ApiException::class);
    expect($seen)->toBe([[429, '1796995162783']])
        ->and($connection->getMinutelyLimitReset())->toBe(1796995162783);
});

it('calls the response callback while the request still holds its turn', function (): void {
    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);
    $turn = fn (): bool => ExactCache::lockProvider()->lock('exact:request:factory-test', 1)->get();
    $turnFree = [];
    $connection = picqerConnection(function () use ($turn, &$turnFree): void {
        $turnFree[] = $turn();
    }, 'factory-test');

    $connection->get('crm/Accounts');

    expect($turnFree)->toBe([false])
        ->and($turn())->toBeTrue();
});

it('gives the turn back when the response callback throws', function (): void {
    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);
    $connection = picqerConnection(static function (): never {
        throw new RuntimeException('callback failed');
    }, 'factory-test');

    expect(fn () => $connection->get('crm/Accounts'))->toThrow(ApiException::class, 'callback failed')
        ->and(ExactCache::lockProvider()->lock('exact:request:factory-test', 1)->get())->toBeTrue();
});

// Under Http::fake() a failed request reaches the middleware as a thrown exception.
// Guzzle's curl handler rejects the promise instead, so this test makes a real
// connection to a closed local port, which is refused at once.
it('gives the turn back when the connection is refused', function (): void {
    $connection = picqerConnection(sequence: 'factory-test');
    $connection->setBaseUrl('http://127.0.0.1:1');

    expect(fn () => $connection->get('crm/Accounts'))->toThrow(ApiException::class)
        ->and(ExactCache::lockProvider()->lock('exact:request:factory-test', 1)->get())->toBeTrue();
});
