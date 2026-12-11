<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Events\ExactRateLimited;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\ApiException;
use Picqer\Financials\Exact\Connection;

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
});

/**
 * @param  array<string, mixed>|string  $body
 * @param  array<string, string>  $headers
 */
function failWith(int $status, array|string $body = '', array $headers = []): Throwable
{
    Http::fake(['*' => Http::response($body, $status, $headers)]);

    try {
        Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->get('crm/Accounts'));
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new RuntimeException('The call did not fail.');
}

/**
 * @return array<string, mixed>
 */
function exactError(string $message): array
{
    return ['error' => ['code' => '', 'message' => ['lang' => '', 'value' => $message]]];
}

it('turns a 400 with a message into Rejected', function (): void {
    $exception = failWith(400, exactError('Ongeldige waarde'));

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->status)->toBe(400)
        ->and($exception->exactMessage)->toBe('Ongeldige waarde')
        ->and($exception->getPrevious())->toBeInstanceOf(ApiException::class);
});

it('turns a 500 with a message into Rejected', function (): void {
    $exception = failWith(500, exactError('Verplicht: Artikelgroep'));

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->status)->toBe(500)
        ->and($exception->exactMessage)->toBe('Verplicht: Artikelgroep');
});

it('turns a 404 without a message into Rejected', function (): void {
    $exception = failWith(404);

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->status)->toBe(404);
});

it('turns a 500 without a message into Transport', function (): void {
    expect(failWith(500, '<html>Server error</html>'))->toBeInstanceOf(ExactTransportException::class);
});

it('turns a connection failure into Transport', function (): void {
    Http::fake(['*' => Http::failedConnection('timed out')]);

    expect(fn () => Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->get('crm/Accounts')))
        ->toThrow(ExactTransportException::class);
});

it('turns a 401 into NotConnected', function (): void {
    expect(failWith(401))->toBeInstanceOf(ExactNotConnectedException::class);
});

it('turns a minute 429 without daily headers into a minutely RateLimited', function (): void {
    Event::fake([ExactRateLimited::class]);
    $reset = CarbonImmutable::now()->addSeconds(40)->startOfSecond();

    $exception = failWith(429, '', [
        'X-RateLimit-Minutely-Limit' => '60',
        'X-RateLimit-Minutely-Remaining' => '0',
        'X-RateLimit-Minutely-Reset' => (string) $reset->getTimestampMs(),
    ]);

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->limit)->toBe('minutely')
        ->and($exception->retryAt->equalTo($reset))->toBeTrue()
        ->and($exception->getCode())->toBe(429);
    Event::assertDispatched(ExactRateLimited::class, fn (ExactRateLimited $event): bool => $event->connection === 'default'
        && $event->division === 1
        && $event->limit === 'minutely');
});

it('turns a 429 with the daily limit used up into a daily RateLimited', function (): void {
    $minuteReset = CarbonImmutable::now()->addSeconds(40)->startOfSecond();
    $dailyReset = CarbonImmutable::now()->addHours(5)->startOfSecond();

    $exception = failWith(429, '', [
        'X-RateLimit-Minutely-Limit' => '60',
        'X-RateLimit-Minutely-Remaining' => '12',
        'X-RateLimit-Minutely-Reset' => (string) $minuteReset->getTimestampMs(),
        'X-RateLimit-Limit' => '5000',
        'X-RateLimit-Remaining' => '0',
        'X-RateLimit-Reset' => (string) $dailyReset->getTimestampMs(),
    ]);

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->limit)->toBe('daily')
        ->and($exception->retryAt->equalTo($dailyReset))->toBeTrue();
});

it('leaves exceptions from the caller untouched', function (): void {
    Http::fake();

    expect(fn () => Exact::connection()->call(fn (): never => throw new LogicException('mine')))
        ->toThrow(LogicException::class, 'mine');
});
