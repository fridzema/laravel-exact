<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Events\ExactConnected;
use Fridzema\Exact\ExactRoutes;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\OAuth\Authorizer;
use Fridzema\Exact\OAuth\OAuthState;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tests\Support\FailingLockStore;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

function fakeTokenEndpoint(): void
{
    Http::fake(['https://start.exactonline.nl/api/oauth2/token' => Http::response([
        'access_token' => 'new-access',
        'refresh_token' => 'new-refresh',
        'expires_in' => '600',
        'token_type' => 'bearer',
    ])]);
}

function enableConnectRoute(): void
{
    config()->set('exact.routes.connect.enabled', true);
    ExactRoutes::register();
}

it('rejects a callback without state, with a reused state, or with an expired state', function (): void {
    fakeTokenEndpoint();

    $this->get('/exact/callback/default?code=abc')->assertForbidden();

    $state = app(OAuthState::class)->issue('default');
    $this->get("/exact/callback/default?code=abc&state={$state}")->assertOk();
    $this->get("/exact/callback/default?code=abc&state={$state}")->assertForbidden();

    $expired = app(OAuthState::class)->issue('default');
    $this->travel(11)->minutes();
    $this->get("/exact/callback/default?code=abc&state={$expired}")->assertForbidden();
});

it('rejects a state issued for another connection', function (): void {
    fakeTokenEndpoint();
    $state = app(OAuthState::class)->issue('other');

    $this->get("/exact/callback/default?code=abc&state={$state}")->assertForbidden();

    expect(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('stores tokens and fires ExactConnected on a valid callback', function (): void {
    Event::fake([ExactConnected::class]);
    fakeTokenEndpoint();
    $state = app(OAuthState::class)->issue('default');

    $this->get("/exact/callback/default?code=abc&state={$state}")
        ->assertOk()
        ->assertSee('Connected to Exact');

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
    Event::assertDispatched(ExactConnected::class, fn (ExactConnected $event): bool => $event->connection === 'default');
    Http::assertSent(fn (Request $request): bool => $request->isForm()
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'abc'
        && $request['redirect_uri'] === 'https://app.test/exact/callback/default'
        && $request['client_id'] === 'client-id'
        && $request['client_secret'] === 'client-secret');
});

it('answers 400 and stores nothing when Exact returns error=access_denied', function (): void {
    Http::fake();
    $state = app(OAuthState::class)->issue('default');

    $this->get("/exact/callback/default?error=access_denied&state={$state}")
        ->assertStatus(400)
        ->assertSee('access_denied');

    expect(app(TokenRepository::class)->get('default'))->toBeNull()
        ->and(app(OAuthState::class)->pull($state, 'default'))->toBeFalse();
    Http::assertNothingSent();
});

it('answers 502 when Exact refuses the code', function (): void {
    Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Code expired'], 400)]);
    $state = app(OAuthState::class)->issue('default');

    $this->get("/exact/callback/default?code=abc&state={$state}")
        ->assertStatus(502)
        ->assertSee('Code expired');

    expect(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('answers 502 without showing a partial token pair', function (): void {
    Http::fake(['*' => Http::response(['access_token' => 'secret-access-token'])]);
    $state = app(OAuthState::class)->issue('default');

    $response = $this->get("/exact/callback/default?code=abc&state={$state}")->assertStatus(502);

    expect($response->getContent())->toBe('Exact answered without a token pair.')
        ->and(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('answers 502 with a neutral message when the token endpoint fails', function (): void {
    Http::fake(['*' => Http::response('<html>Bad gateway</html>', 502)]);
    $state = app(OAuthState::class)->issue('default');

    $response = $this->get("/exact/callback/default?code=abc&state={$state}")->assertStatus(502);

    expect($response->getContent())->toBe('Exact failed with HTTP 502.');
});

it('does not quote a token endpoint answer without an OAuth error', function (): void {
    Http::fake(['*' => Http::response('<html>Secret page</html>', 403)]);
    $state = app(OAuthState::class)->issue('default');

    $response = $this->get("/exact/callback/default?code=abc&state={$state}")->assertStatus(502);

    expect($response->getContent())->toBe('Exact did not connect (HTTP 403).');
});

it('redirects to after_connect_redirect when set', function (): void {
    fakeTokenEndpoint();
    config()->set('exact.routes.after_connect_redirect', '/settings/exact');
    $state = app(OAuthState::class)->issue('default');

    $this->get("/exact/callback/default?code=abc&state={$state}")->assertRedirect('/settings/exact');
});

it('hides the start route unless enabled', function (): void {
    $this->actingAs(new User)->get('/exact/connect/default')->assertNotFound();
});

it('requires the gate on the start route', function (): void {
    enableConnectRoute();
    $user = new User;

    $this->actingAs($user)->get('/exact/connect/default')->assertForbidden();

    Gate::define('manage-exact', fn (User $user): bool => true);
    $response = $this->actingAs($user)->get('/exact/connect/default')->assertRedirect();

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith('https://start.exactonline.nl/api/oauth2/auth?')
        ->and($location)->toContain('client_id=client-id')
        ->and($location)->toContain('redirect_uri=https%3A%2F%2Fapp.test%2Fexact%2Fcallback%2Fdefault');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect(app(OAuthState::class)->pull((string) $query['state'], 'default', OAuthState::sessionOwner(session()->getId())))->toBeTrue();
});

it('binds a browser-started state to the session that started it', function (): void {
    enableConnectRoute();
    fakeTokenEndpoint();
    Gate::define('manage-exact', fn (User $user): bool => true);

    $location = (string) $this->actingAs(new User)->get('/exact/connect/default')->headers->get('Location');
    $session = session()->getId();
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $state = (string) $query['state'];

    expect(app(OAuthState::class)->pull($state, 'default'))->toBeFalse()
        ->and(app(OAuthState::class)->pull($state, 'default', OAuthState::sessionOwner('another-browser')))->toBeFalse();

    $this->get("/exact/callback/default?code=abc&state={$state}")->assertForbidden();
    $this->withCookie((string) config('session.cookie'), $session)
        ->get("/exact/callback/default?code=abc&state={$state}")
        ->assertOk();
});

it('does not use up a state on a callback for another connection', function (): void {
    fakeTokenEndpoint();
    $state = app(OAuthState::class)->issue('default');

    $this->get("/exact/callback/other?code=abc&state={$state}")->assertForbidden();
    $this->get("/exact/callback/default?code=abc&state={$state}")->assertOk();
});

it('lets only one of two simultaneous callbacks use a state', function (): void {
    $state = app(OAuthState::class)->issue('default');
    $held = ExactCache::lockProvider()->lock('exact:oauth-state:'.hash('sha256', $state).':lock', 10);
    $held->get();

    expect(app(OAuthState::class)->pull($state, 'default'))->toBeFalse();

    $held->release();

    expect(app(OAuthState::class)->pull($state, 'default'))->toBeTrue();
});

it('answers 404 on the start route for an unknown connection, after the gate', function (): void {
    enableConnectRoute();
    $user = new User;

    $this->actingAs($user)->get('/exact/connect/missing')->assertForbidden();

    Gate::define('manage-exact', fn (User $user): bool => true);

    $this->actingAs($user)->get('/exact/connect/missing')->assertNotFound();
    $this->actingAs($user)->get('/exact/connect/default.client_id')->assertNotFound();
});

it('fails the connect command clearly when the cache store cannot keep the state', function (): void {
    config()->set('cache.stores.nolock', ['driver' => 'null']);
    config()->set('exact.lock_store', 'nolock');

    $this->artisan('exact:connect')
        ->expectsOutputToContain('The cache store "nolock" cannot hold locks; set exact.lock_store.')
        ->assertFailed();
});

it('refuses the array store for connecting outside tests', function (): void {
    $this->app['env'] = 'production';

    $this->artisan('exact:connect')
        ->expectsOutputToContain('forgets the connect link when this process ends')
        ->assertFailed();
});

it('prints a connect URL with a fresh state', function (): void {
    $this->artisan('exact:connect')
        ->expectsOutputToContain('https://start.exactonline.nl/api/oauth2/auth?')
        ->assertSuccessful();
});

it('makes the printed state usable once', function (): void {
    Artisan::call('exact:connect', ['connection' => 'default']);
    preg_match('/state=([A-Za-z0-9]+)/', Artisan::output(), $match);

    expect(app(OAuthState::class)->pull($match[1], 'default'))->toBeTrue()
        ->and(app(OAuthState::class)->pull($match[1], 'default'))->toBeFalse();
});

it('fails the connect command when credentials are missing', function (): void {
    config()->set('exact.connections.default.client_id', null);

    $this->artisan('exact:connect')
        ->expectsOutputToContain('needs client_id, client_secret and redirect_uri')
        ->assertFailed();
});

/**
 * @return array{string, string} the callback address and the secrets that must never leak
 */
function connectLeakState(): array
{
    $state = app(OAuthState::class)->issue('default');

    return ["/exact/callback/default?code=secret-code&state={$state}", ['secret-code', 'client-secret', 'new-access', 'new-refresh']];
}

function connectAssertSanitized(mixed $response, array $secrets): void
{
    expect(app(TokenRepository::class)->get('default'))->toBeNull();

    $response->assertStatus(502);

    foreach ($secrets as $secret) {
        expect((string) $response->getContent())->not->toContain($secret);
    }
}

/**
 * Runs the exchange itself and checks the thrown exception and its whole chain.
 */
function connectAssertExchangeSanitized(string $class, string $message): void
{
    $secrets = ['secret-code', 'client-secret', 'new-access', 'new-refresh', 'grant_type'];

    try {
        app(Authorizer::class)->exchange(ConnectionConfig::fromConfig('default'), 'secret-code');
        test()->fail('Expected the exchange to fail.');
    } catch (Throwable $exception) {
        expect($exception)->toBeInstanceOf($class)
            ->and($exception->getMessage())->toContain($message);

        for ($link = $exception; $link !== null; $link = $link->getPrevious()) {
            foreach ($secrets as $secret) {
                expect($link->getMessage())->not->toContain($secret);
            }
        }
    }
}

it('does not fire ResponseReceived for the token exchange', function (): void {
    $seen = false;
    Event::listen(ResponseReceived::class, function () use (&$seen): void {
        $seen = true;
    });
    fakeTokenEndpoint();
    [$url] = connectLeakState();

    $this->get($url)->assertOk();

    expect($seen)->toBeFalse()
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
    Http::assertSentCount(1);
});

it('answers a sanitized 502 when the token endpoint cannot be reached', function (): void {
    Http::fake(fn () => throw new ConnectException('cURL error 28: https://x/token?code=secret-code client_secret=client-secret', new PsrRequest('POST', 'https://x/token')));
    [$url, $secrets] = connectLeakState();

    connectAssertSanitized($this->get($url), $secrets);
});

function connectUseRequestLockFailure(): void
{
    // Only the request turn fails; the credential lock around the exchange still works.
    Cache::extend('connect-failing', static fn (): Repository => new Repository(new class extends ArrayStore
    {
        /**
         * @param  string  $name
         * @param  int  $seconds
         * @param  string|null  $owner
         */
        public function lock($name, $seconds = 0, $owner = null): ArrayLock
        {
            return str_starts_with($name, 'exact:request:')
                ? (new FailingLockStore)->lock($name, $seconds, $owner)
                : parent::lock($name, $seconds, $owner);
        }
    }));
    config()->set('cache.stores.connect-failing', ['driver' => 'connect-failing']);
    config()->set('exact.lock_store', 'connect-failing');
}

it('answers a sanitized 502 when the request lock is unavailable', function (): void {
    connectUseRequestLockFailure();
    fakeTokenEndpoint();
    [$url, $secrets] = connectLeakState();

    connectAssertSanitized($this->get($url), $secrets);
    Http::assertNothingSent();
});

it('still exchanges the code when sequential requests are off', function (): void {
    connectUseRequestLockFailure();
    config()->set('exact.sequential_requests', false);
    fakeTokenEndpoint();
    [$url] = connectLeakState();

    $this->get($url)->assertOk();

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
});

it('answers a sanitized 502 for a rejected status', function (): void {
    Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'access_token' => 'new-access'], 400)]);
    [$url, $secrets] = connectLeakState();

    connectAssertSanitized($this->get($url), $secrets);
});

it('answers a sanitized 502 for a malformed success body', function (): void {
    Http::fake(['*' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh'])]);
    [$url, $secrets] = connectLeakState();

    connectAssertSanitized($this->get($url), $secrets);
});

it('fails closed with a 502 when the lock backend is down for the whole callback', function (): void {
    fakeTokenEndpoint();
    [$url] = connectLeakState();
    Cache::extend('connect-down', static fn (): Repository => new Repository(new FailingLockStore));
    config()->set('cache.stores.connect-down', ['driver' => 'connect-down']);
    config()->set('exact.lock_store', 'connect-down');

    $response = $this->get($url)->assertStatus(502);

    expect(app(TokenRepository::class)->get('default'))->toBeNull();
    foreach (['secret-code', preg_replace('/^.*state=/', '', $url)] as $secret) {
        expect((string) $response->getContent())->not->toContain($secret);
    }
    Http::assertNothingSent();
});

it('throws sanitized exchange exceptions without secrets in the chain', function (): void {
    $mode = 'unreachable';
    Http::fake(function () use (&$mode) {
        return match ($mode) {
            'unreachable' => throw new ConnectException('cURL error 28: https://x/token?code=secret-code client_secret=client-secret', new PsrRequest('POST', 'https://x/token')),
            'rejected' => Http::response(['error' => 'invalid_grant', 'access_token' => 'new-access'], 400),
            default => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh']),
        };
    });
    connectAssertExchangeSanitized(ExactTransportException::class, 'Exact could not be reached.');

    $mode = 'rejected';
    connectAssertExchangeSanitized(ExactRejectedException::class, 'invalid_grant');

    $mode = 'malformed';
    connectAssertExchangeSanitized(ExactTransportException::class, 'Exact answered without a token pair.');

    connectUseRequestLockFailure();
    connectAssertExchangeSanitized(ExactTransportException::class, 'could not be coordinated');
});

it('does not turn a non-transport error into a connection failure', function (): void {
    Http::fake(fn () => throw new LogicException('bug in a fake'));

    expect(fn () => app(Authorizer::class)->exchange(ConnectionConfig::fromConfig('default'), 'abc'))
        ->toThrow(LogicException::class, 'bug in a fake');
});

function connectUseRefreshLockFailure(): void
{
    Cache::extend('connect-refresh-failing', static fn (): Repository => new Repository(new class extends ArrayStore
    {
        /**
         * @param  string  $name
         * @param  int  $seconds
         * @param  string|null  $owner
         */
        public function lock($name, $seconds = 0, $owner = null): ArrayLock
        {
            return str_starts_with($name, 'exact:refresh:')
                ? (new FailingLockStore)->lock($name, $seconds, $owner)
                : parent::lock($name, $seconds, $owner);
        }
    }));
    config()->set('cache.stores.connect-refresh-failing', ['driver' => 'connect-refresh-failing']);
    config()->set('exact.lock_store', 'connect-refresh-failing');
}

it('refuses a token refresh with a fixed message when the credential lock backend fails', function (): void {
    connectUseRefreshLockFailure();
    Http::fake();
    app(TokenRepository::class)->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));

    try {
        Exact::connection()->get('crm/Accounts');
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->outcome())->toBe(RequestOutcome::NotSent)
            ->and($exception->getMessage())->toBe('The tokens could not be coordinated because the lock backend failed.')
            ->and($exception->getPrevious())->toBeNull();
    }

    Http::assertNothingSent();
});

it('lets a lock configuration error through the credential lock', function (): void {
    config()->set('cache.stores.nolock', ['driver' => 'null']);
    config()->set('exact.lock_store', 'nolock');

    expect(fn () => CredentialLock::acquire('default'))->toThrow(ExactConfigurationException::class);
});
