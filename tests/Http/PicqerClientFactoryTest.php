<?php

declare(strict_types=1);

use Fridzema\Exact\Http\PicqerClientFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\ApiException;
use Picqer\Financials\Exact\Connection;
use Psr\Http\Message\ResponseInterface;

function picqerConnection(?callable $onResponse = null): Connection
{
    $connection = new Connection;
    $connection->setAccessToken('t');
    $connection->setRefreshToken('r');
    $connection->setTokenExpires(time() + 600);
    $connection->setDivision(1);
    $connection->setClient((new PicqerClientFactory)->make($onResponse ?? static function (): void {}));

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
