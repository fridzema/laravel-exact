<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Errors\ErrorTranslator;
use Fridzema\Exact\Events\ExactRateLimited;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Http\RequestContext;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Request;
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
function failWith(int $status, array|string $body = '', array $headers = [], string $method = 'GET'): Throwable
{
    Http::fake(['*' => Http::response($body, $status, $headers)]);

    try {
        Exact::connection()->call(fn (Connection $picqer): mixed => match ($method) {
            'POST' => $picqer->post('crm/Accounts', '{}'),
            'PUT' => $picqer->put("crm/Accounts(guid'a')", '{}'),
            'DELETE' => $picqer->delete("crm/Accounts(guid'a')"),
            default => $picqer->get('crm/Accounts'),
        });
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
        ->and($exception->outcome())->toBe(RequestOutcome::Refused)
        ->and($exception->getPrevious())->toBeInstanceOf(ApiException::class);
});

it('turns a 500 with a message on a read into Rejected', function (): void {
    $exception = failWith(500, exactError('Verplicht: Artikelgroep'));

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->status)->toBe(500)
        ->and($exception->exactMessage)->toBe('Verplicht: Artikelgroep');
});

it('turns a 5xx with a message on a write into Transport that keeps the message', function (string $method): void {
    $exception = failWith(500, exactError('Verplicht: Artikelgroep'), method: $method);

    expect($exception)->toBeInstanceOf(ExactTransportException::class)
        ->and($exception->getMessage())->toBe('Exact failed with HTTP 500: Verplicht: Artikelgroep')
        ->and($exception->exactMessage)->toBe('Verplicht: Artikelgroep')
        ->and($exception->getCode())->toBe(500)
        ->and($exception->outcome())->toBe(RequestOutcome::Unknown);
})->with(['POST', 'PUT', 'DELETE']);

it('turns a 4xx with a message on a write into Rejected', function (): void {
    $exception = failWith(400, exactError('Ongeldige waarde'), method: 'POST');

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->exactMessage)->toBe('Ongeldige waarde');
});

it('turns a 404 without a message into Rejected', function (): void {
    $exception = failWith(404);

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->status)->toBe(404)
        ->and($exception->exactMessage)->toBe('')
        ->and($exception->getMessage())->toBe('Exact rejected the request (HTTP 404).');
});

it('keeps a gateway page out of exactMessage and puts a plain excerpt in the message', function (): void {
    $page = '<html><head><style>body { color: red; }</style><script>var x = 1;</script></head>'
        .'<body><h1>403   Forbidden</h1><p>Request blocked by the firewall.</p></body></html>';

    $exception = failWith(403, $page);

    expect($exception)->toBeInstanceOf(ExactRejectedException::class)
        ->and($exception->exactMessage)->toBe('')
        ->and($exception->getMessage())->toBe('Exact rejected the request (HTTP 403): 403 Forbidden Request blocked by the firewall.');
});

it('caps the excerpt of a long answer', function (): void {
    $exception = failWith(400, str_repeat('word ', 100));

    expect(mb_strlen($exception->getMessage()))->toBeLessThan(260)
        ->and($exception->getMessage())->toEndWith('…');
});

it('turns a 500 without a message into Transport with a neutral message', function (): void {
    $exception = failWith(500, '<html>Server error</html>');

    expect($exception)->toBeInstanceOf(ExactTransportException::class)
        ->and($exception->getMessage())->toBe('Exact failed with HTTP 500.')
        ->and($exception->exactMessage)->toBe('');
});

it('turns a connection failure into Transport without naming the URL', function (): void {
    Http::fake(['*' => Http::failedConnection('timed out')]);

    try {
        Exact::connection()->get('crm/Accounts', ['$filter' => "Name eq 'Secret Customer'"]);
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->getMessage())->toBe('Exact could not be reached.');
    }
});

it('turns a failure without an answer, such as a TLS error, into Transport without naming the URL', function (): void {
    Http::fake(fn (Request $request) => Create::rejectionFor(new RequestException('cURL error 60: SSL certificate problem for '.$request->url(), $request->toPsrRequest())));

    try {
        Exact::connection()->get('crm/Accounts', ['$filter' => "Name eq 'Secret Customer'"]);
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->getMessage())->toBe('Exact could not be reached.');
    }
});

it('turns an unreadable answer into Transport without quoting it', function (): void {
    Http::fake(['*' => Http::response('not json: Secret Customer', 200)]);

    try {
        Exact::connection()->get('crm/Accounts');
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->getMessage())->toBe('Exact returned an answer that could not be read.');
    }
});

it('turns a 401 into NotConnected', function (): void {
    $exception = failWith(401);

    expect($exception)->toBeInstanceOf(ExactNotConnectedException::class)
        ->and($exception->getCode())->toBe(401)
        ->and($exception->outcome())->toBe(RequestOutcome::Refused);
});

it('turns a token invalid_grant into NotConnected without the token answer', function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(5)));
    Http::fake(['*/api/oauth2/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'refresh token refresh was revoked'], 400)]);

    $exception = thrownBy(fn () => Exact::connection()->post('crm/Accounts', ['Name' => 'x']));

    expect($exception)->toBeInstanceOf(ExactNotConnectedException::class)
        ->and($exception->getCode())->toBe(0)
        ->and($exception->outcome())->toBe(RequestOutcome::NotSent)
        ->and($exception->getMessage())->not->toContain('revoked')
        ->and($exception->getPrevious())->toBeNull();
    Http::assertSentCount(1);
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
        ->and($exception->getCode())->toBe(429)
        ->and($exception->outcome())->toBe(RequestOutcome::Refused);
    Event::assertDispatched(ExactRateLimited::class, fn (ExactRateLimited $event): bool => $event->connection === 'default'
        && $event->division === 1
        && $event->limit === 'minutely');
});

it('turns a token 429 into RateLimited for a request that was not sent', function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(5)));
    $reset = CarbonImmutable::now()->addSeconds(40)->startOfSecond();
    Http::fake(['*/api/oauth2/token' => Http::response(['error' => 'too_many_requests', 'error_description' => 'refresh token refresh'], 429, [
        'X-RateLimit-Minutely-Limit' => '60',
        'X-RateLimit-Minutely-Remaining' => '0',
        'X-RateLimit-Minutely-Reset' => (string) $reset->getTimestampMs(),
    ])]);

    $exception = thrownBy(fn () => Exact::connection()->post('crm/Accounts', ['Name' => 'x']));

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->limit)->toBe('minutely')
        ->and($exception->retryAt->equalTo($reset))->toBeTrue()
        ->and($exception->outcome())->toBe(RequestOutcome::NotSent)
        ->and($exception->getPrevious())->toBeNull();
    Http::assertSentCount(1);
});

it('fires ExactRateLimited for a call without a division', function (): void {
    Event::fake([ExactRateLimited::class]);
    config()->set('exact.connections.default.division', null);
    Http::fake(['*' => Http::response('', 429)]);

    expect(fn () => Exact::connection()->get('current/Me'))->toThrow(ExactRateLimitedException::class);

    Event::assertDispatched(ExactRateLimited::class, fn (ExactRateLimited $event): bool => $event->division === null);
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

it('leaves exceptions from the caller untouched after a refresh', function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(5)));
    Http::fake(['*/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600'])]);

    expect(fn () => Exact::connection()->call(function (Connection $picqer): never {
        $picqer->checkOrAcquireAccessToken();

        throw new LogicException('mine');
    }))->toThrow(LogicException::class, 'mine');
    Http::assertSentCount(1);
});

// picqer reports a token answer it cannot read as an ApiException without a previous
// exception. The package refuses such answers first, so this checks the translator's
// own rule in case picqer ever reports one.
it('turns a token answer picqer could not read into NotSent without quoting it', function (): void {
    $context = new RequestContext;
    $context->refreshing();

    $translated = (new ErrorTranslator)->translate(new ApiException('Could not acquire tokens, json decode failed. Got response: secret-token-body'), 'default', $context);

    expect($translated)->toBeInstanceOf(ExactTransportException::class)
        ->and($translated->getMessage())->toBe('Exact\'s answer to the token request of connection "default" could not be read; the request was not sent.')
        ->and($translated->getPrevious())->toBeNull()
        ->and($translated->outcome())->toBe(RequestOutcome::NotSent);
});
