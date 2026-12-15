<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Events\ExactDisconnected;
use Fridzema\Exact\Events\ExactTokenRefreshed;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRefresher;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Connection;

const TOKEN_URL = 'https://start.exactonline.nl/api/oauth2/token';
const ACCOUNTS_URL = 'https://start.exactonline.nl/api/v1/1/crm/Accounts*';

function storeTokens(string $access, string $refresh, int $secondsLeft): void
{
    app(TokenRepository::class)->store('default', new StoredTokens($access, $refresh, CarbonImmutable::now()->addSeconds($secondsLeft)));
}

function fetchAccounts(): mixed
{
    return Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->get('crm/Accounts'));
}

function accountsResponse(): Response|PromiseInterface
{
    return Http::response(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']]]]);
}

it('throws not connected when no tokens are stored', function (): void {
    Http::fake();

    expect(fn () => fetchAccounts())->toThrow(ExactNotConnectedException::class, 'Exact connection "default" is not connected. Run exact:connect.');
    Http::assertNothingSent();
});

it('uses a valid stored token without refreshing', function (): void {
    Http::fake([ACCOUNTS_URL => accountsResponse()]);
    storeTokens('valid-access', 'valid-refresh', 300);

    fetchAccounts();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer valid-access'));
});

it('refreshes an expiring token once and stores the rotated pair', function (): void {
    Event::fake([ExactTokenRefreshed::class]);
    Http::fake([
        TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        ACCOUNTS_URL => accountsResponse(),
    ]);
    storeTokens('old-access', 'old-refresh', 5);

    fetchAccounts();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === TOKEN_URL
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'old-refresh');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts')
        && $request->hasHeader('Authorization', 'Bearer new-access'));
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh')
        ->and(app(TokenRepository::class)->get('default')?->refreshedAt)->not->toBeNull();
    Event::assertDispatched(ExactTokenRefreshed::class, fn (ExactTokenRefreshed $event): bool => $event->connection === 'default');
});

it('dispatches the refresh event after releasing the credential lock', function (): void {
    $lockWasFree = [];
    Event::listen(ExactTokenRefreshed::class, function () use (&$lockWasFree): void {
        $probe = ExactCache::lockProvider()->lock('exact:refresh:default', 1);
        $acquired = $probe->get();
        $lockWasFree[] = $acquired;

        if ($acquired) {
            $probe->release();
        }
    });
    Http::fake([
        TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        ACCOUNTS_URL => accountsResponse(),
    ]);
    storeTokens('old-access', 'old-refresh', 5);

    fetchAccounts();

    expect($lockWasFree)->toBe([true]);
});

it('reports a throwing refresh listener once and keeps the pair and the request', function (): void {
    $handler = Mockery::spy(ExceptionHandler::class);
    app()->instance(ExceptionHandler::class, $handler);
    $calls = 0;
    Event::listen(ExactTokenRefreshed::class, function () use (&$calls): void {
        $calls++;

        throw new RuntimeException('listener failed');
    });
    Http::fake([
        TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        ACCOUNTS_URL => accountsResponse(),
    ]);
    storeTokens('old-access', 'old-refresh', 5);

    fetchAccounts();
    fetchAccounts();

    $handler->shouldHaveReceived('report')->once();
    expect($calls)->toBe(1)
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts')
        && $request->hasHeader('Authorization', 'Bearer new-access'));
    Http::assertSentCount(3);
});

it('skips the token request when another worker already refreshed', function (): void {
    Http::fake([ACCOUNTS_URL => accountsResponse()]);
    storeTokens('old-access', 'old-refresh', 5);
    $connection = Exact::connection();
    $connection->picqer();

    // Another worker refreshes while this one still holds the expiring pair in memory.
    storeTokens('fresh-access', 'fresh-refresh', 600);
    $connection->call(fn (Connection $picqer): mixed => $picqer->get('crm/Accounts'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer fresh-access'));
});

it('marks the connection disconnected on invalid_grant', function (): void {
    Event::fake([ExactDisconnected::class]);
    Http::fake([TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
    storeTokens('old-access', 'dead-refresh', 5);

    expect(fn () => fetchAccounts())->toThrow(ExactNotConnectedException::class);

    expect(app(TokenRepository::class)->get('default')?->disconnectedAt)->not->toBeNull()
        ->and(app(TokenRepository::class)->get('default')?->lastError)->toContain('invalid_grant');
    Event::assertDispatched(ExactDisconnected::class, fn (ExactDisconnected $event): bool => $event->connection === 'default');

    expect(fn () => fetchAccounts())->toThrow(ExactNotConnectedException::class);
    Http::assertSentCount(1);
});

it('keeps the stored tokens when the refresh times out', function (): void {
    Http::fake([TOKEN_URL => Http::failedConnection('timed out')]);
    storeTokens('old-access', 'old-refresh', 5);

    expect(fn () => fetchAccounts())->toThrow(ExactTransportException::class);

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('old-refresh')
        ->and(app(TokenRepository::class)->get('default')?->disconnectedAt)->toBeNull();
});

it('fails clearly when the lock store cannot lock', function (): void {
    Http::fake();
    config()->set('cache.stores.nolock', ['driver' => 'null']);
    config()->set('exact.lock_store', 'nolock');
    storeTokens('old-access', 'old-refresh', 5);

    expect(fn () => fetchAccounts())->toThrow(ExactConfigurationException::class, 'The cache store "nolock" cannot hold locks; set exact.lock_store.');
    Http::assertNothingSent();
});

it('reloads under the lock so a worker holding a stale pair makes no token request', function (): void {
    Http::fake();
    storeTokens('stale-access', 'stale-refresh', 5);
    $picqer = Exact::connection()->picqer();

    // Another worker refreshed after this one loaded its pair, while it waited for the lock.
    storeTokens('fresh-access', 'fresh-refresh', 600);
    $picqer->checkOrAcquireAccessToken();

    Http::assertNothingSent();
    expect($picqer->getAccessToken())->toBe('fresh-access');
});

it('two workers with an expiring pair make exactly one token request', function (): void {
    Http::fake([
        TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        ACCOUNTS_URL => accountsResponse(),
    ]);
    storeTokens('old-access', 'old-refresh', 5);
    $first = Exact::connection()->picqer();
    app()->forgetScopedInstances();
    $second = Exact::connection()->picqer();

    $first->checkOrAcquireAccessToken();
    $second->checkOrAcquireAccessToken();

    Http::assertSentCount(1);
    expect($second->getAccessToken())->toBe('new-access');
});

it('stops the waiting request when picqer holds no token pair to store', function (): void {
    storeTokens('old-access', 'old-refresh', 600);
    $picqer = new Connection;
    $picqer->setTokenExpires(time() + 600);

    $thrown = thrownBy(fn () => (new TokenRefresher('default', app(TokenRepository::class)))->persist($picqer));

    expect($thrown)->toBeInstanceOf(ExactTransportException::class)
        ->and($thrown->outcome())->toBe(RequestOutcome::NotSent)
        ->and($picqer->getTokenExpires())->toBe(0)
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('old-refresh');
});

it('refuses an unreadable token answer without quoting it or sending the request', function (): void {
    storeTokens('old-access', 'old-refresh', 5);
    Http::fake([TOKEN_URL => Http::response('not json: secret-token-body', 200)]);

    try {
        fetchAccounts();
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->outcome())->toBe(RequestOutcome::NotSent)
            ->and($exception->getMessage())->toBe('Exact answered a token request without a usable token pair.')
            ->and((string) $exception)->not->toContain('secret-token-body');
    }

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('old-refresh');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts'));
});

it('stores no pair that picqer received without loading the stored pair first', function (): void {
    storeTokens('stored-access', 'stored-refresh', 600);
    $picqer = new Connection;
    $picqer->setAccessToken('stray-access');
    $picqer->setRefreshToken('stray-refresh');
    $picqer->setTokenExpires(time() + 600);

    expect(fn () => (new TokenRefresher('default', app(TokenRepository::class)))->persist($picqer))
        ->toThrow(ExactTransportException::class, 'was connected again while its tokens were being refreshed');
    expect($picqer->getAccessToken())->toBeNull()
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('stored-refresh');
});
