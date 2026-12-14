<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Events\ExactDisconnected;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\InMemoryTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\SalesInvoice;

const COORD_BASE = 'https://start.exactonline.nl';

function coordTokens(string $access = 'access', string $refresh = 'refresh', int $secondsLeft = 600): void
{
    app(TokenRepository::class)->store('default', new StoredTokens($access, $refresh, CarbonImmutable::now()->addSeconds($secondsLeft)));
}

function requestLockKey(): string
{
    return 'exact:request:'.ConnectionConfig::fromConfig('default')->sequenceKey();
}

describe('the outbound guard', function (): void {
    beforeEach(function (): void {
        coordTokens();
    });

    it('refuses a raw picqer call to a division that is not allowed', function (): void {
        config()->set('exact.connections.default.allowed_divisions', [1]);
        Http::fake();
        $exact = Exact::connection();

        expect(fn () => $exact->call(function (Connection $picqer): mixed {
            $picqer->setDivision(2);

            return $picqer->get('crm/Accounts');
        }))->toThrow(ExactConfigurationException::class, 'Exact division 2 is not allowed for connection "default".');
        Http::assertNothingSent();
    });

    it('refuses a model call through a picqer connection moved to another division', function (): void {
        config()->set('exact.connections.default.allowed_divisions', [1]);
        Http::fake();
        $exact = Exact::connection();
        $model = $exact->model(SalesInvoice::class);
        $model->connection()->setDivision(3);

        expect(fn () => $exact->call(fn (): mixed => $model->get()))->toThrow(ExactConfigurationException::class, 'Exact division 3');
        Http::assertNothingSent();
    });

    it('checks the division of picqer XML downloads', function (): void {
        config()->set('exact.connections.default.allowed_divisions', [1]);
        Http::fake(['*' => Http::response('<eExact/>', 200)]);
        $exact = Exact::connection();

        $exact->call(fn (Connection $picqer): mixed => $picqer->download('Items'));

        expect(fn () => $exact->call(function (Connection $picqer): mixed {
            $picqer->setDivision(2);

            return $picqer->download('Items');
        }))->toThrow(ExactConfigurationException::class, 'Exact division 2');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '_Division_=1'));
    });

    it('never sends the token to another host', function (): void {
        Http::fake();
        $exact = Exact::connection();

        try {
            $exact->call(fn (Connection $picqer): mixed => $picqer->downloadFile('https://evil.example/docs/file.pdf'));
        } catch (ExactConfigurationException $exception) {
            expect($exception->getMessage())->toBe('Exact connection "default" only calls its own Exact host.')
                ->and($exception->getMessage())->not->toContain('evil.example');
        }

        expect(isset($exception))->toBeTrue();
        Http::assertNothingSent();
    });

    it('refuses an address without a division only when divisions are restricted', function (): void {
        Http::fake(['*' => Http::response('file')]);
        $file = COORD_BASE.'/docs/SysAttachment.aspx?ID=abc';

        Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile($file));
        Http::assertSentCount(1);

        config()->set('exact.connections.default.allowed_divisions', [1]);
        app()->forgetScopedInstances();

        try {
            Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile($file));
        } catch (ExactConfigurationException $exception) {
            expect($exception->getMessage())->toBe('Exact connection "default" restricts divisions and refuses a request that names no division.')
                ->and($exception->getMessage())->not->toContain('SysAttachment')
                ->and($exception->getMessage())->not->toContain('abc');
        }

        expect(isset($exception))->toBeTrue();
        Http::assertSentCount(1);
    });

    it('allows user endpoints that name no division under a strict allow-list', function (): void {
        config()->set('exact.connections.default.division', null);
        config()->set('exact.connections.default.require_allowed_divisions', true);
        Http::fake(['*' => Http::response(['d' => ['results' => []]])]);

        expect(Exact::connection()->get('current/Me'))->toBe([]);
        Http::assertSentCount(1);
    });

    it('does not follow redirects and rejects them', function (): void {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.example/steal'])]);

        expect(fn () => Exact::connection()->get('crm/Accounts'))->toThrow(ExactRejectedException::class);
        Http::assertSentCount(1);
    });
});

describe('one request at a time', function (): void {
    beforeEach(function (): void {
        coordTokens();
    });

    it('waits for another request and fails without sending when the turn never comes', function (): void {
        config()->set('exact.request_wait', 0);
        Http::fake();
        $held = ExactCache::lockProvider()->lock(requestLockKey(), 60);
        $held->get();

        expect(fn () => Exact::connection()->get('crm/Accounts'))
            ->toThrow(ExactTransportException::class, 'this request was not sent');
        Http::assertNothingSent();

        $held->release();
    });

    it('gives the turn back after a successful and after a failed request', function (): void {
        Http::fakeSequence()
            ->push(['d' => ['results' => []]])
            ->push('', 500);

        Exact::connection()->get('crm/Accounts');
        expect(fn () => Exact::connection()->get('crm/Accounts'))->toThrow(ExactTransportException::class);

        $lock = ExactCache::lockProvider()->lock(requestLockKey(), 1);
        expect($lock->get())->toBeTrue();
        $lock->release();
    });

    it('can be turned off', function (): void {
        config()->set('exact.sequential_requests', false);
        config()->set('exact.request_wait', 0);
        Http::fake(['*' => Http::response(['d' => ['results' => []]])]);
        $held = ExactCache::lockProvider()->lock(requestLockKey(), 60);
        $held->get();

        expect(Exact::connection()->get('crm/Accounts'))->toBe([]);

        $held->release();
    });

    it('shares the turn between connections of the same Exact app', function (): void {
        config()->set('exact.connections.second', config('exact.connections.default'));

        expect(ConnectionConfig::fromConfig('second')->sequenceKey())->toBe(ConnectionConfig::fromConfig('default')->sequenceKey());

        config()->set('exact.connections.second.client_id', 'other-app');

        expect(ConnectionConfig::fromConfig('second')->sequenceKey())->not->toBe(ConnectionConfig::fromConfig('default')->sequenceKey());
    });
});

describe('credential changes', function (): void {
    it('does not mark a pair lost when the stored pair changed after the refused refresh', function (): void {
        Event::fake([ExactDisconnected::class]);
        coordTokens('old-access', 'old-refresh', 5);
        Http::fake([COORD_BASE.'/api/oauth2/token' => function () {
            // A reconnect stored a new pair while the refused request was on its way.
            coordTokens('new-access', 'new-refresh', 600);

            return Http::response(['error' => 'invalid_grant'], 400);
        }]);

        expect(fn () => Exact::connection()->get('crm/Accounts'))->toThrow(ExactNotConnectedException::class);

        expect(app(TokenRepository::class)->get('default')?->isDisconnected())->toBeFalse()
            ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
        Event::assertNotDispatched(ExactDisconnected::class);
    });

    it('retries storing a refreshed pair', function (): void {
        $tokens = flakyTokens(failures: 0);
        $tokens->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));
        $tokens->failures = 2;
        Http::fake([
            COORD_BASE.'/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
            '*' => Http::response(['d' => ['results' => []]]),
        ]);

        expect(Exact::connection()->get('crm/Accounts'))->toBe([])
            ->and($tokens->get('default')?->refreshToken)->toBe('new-refresh');
    });

    it('keeps a refreshed pair it cannot store and stores it on the next refresh', function (): void {
        $tokens = flakyTokens(failures: 0);
        $tokens->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));
        $tokens->failures = 3;
        Http::fake([
            COORD_BASE.'/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
            '*' => Http::response(['d' => ['results' => []]]),
        ]);

        expect(fn () => Exact::connection()->get('crm/Accounts'))
            ->toThrow(ExactTransportException::class, 'The pair is kept and will be stored on the next call.');
        expect($tokens->get('default')?->refreshToken)->toBe('old-refresh');

        app()->forgetScopedInstances();

        expect(Exact::connection()->get('crm/Accounts'))->toBe([])
            ->and($tokens->get('default')?->refreshToken)->toBe('new-refresh');
        // One token request in total: the old refresh token was never sent again.
        Http::assertSent(fn (Request $request): bool => $request->url() === COORD_BASE.'/api/oauth2/token');
        expect(collect(Http::recorded())->filter(fn (array $pair): bool => $pair[0]->url() === COORD_BASE.'/api/oauth2/token'))->toHaveCount(1);
    });

    it('does not restore a kept pair over a reconnect', function (): void {
        $tokens = flakyTokens(failures: 0);
        $tokens->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));
        $tokens->failures = 3;
        Http::fake([
            COORD_BASE.'/api/oauth2/token' => Http::response(['access_token' => 'next-access', 'refresh_token' => 'next-refresh', 'expires_in' => '600']),
            '*' => Http::response(['d' => ['results' => []]]),
        ]);

        expect(fn () => Exact::connection()->get('crm/Accounts'))->toThrow(ExactTransportException::class);

        // The operator reconnects; its access token is already about to expire.
        $tokens->store('default', new StoredTokens('reconnect-access', 'reconnect-refresh', CarbonImmutable::now()->addSeconds(5)));
        app()->forgetScopedInstances();

        Exact::connection()->get('crm/Accounts');

        Http::assertSent(fn (Request $request): bool => $request->url() === COORD_BASE.'/api/oauth2/token' && $request['refresh_token'] === 'reconnect-refresh');
        expect($tokens->get('default')?->refreshToken)->toBe('next-refresh');
    });
});

/**
 * A token repository whose store() fails the next $failures times.
 */
function flakyTokens(int $failures): object
{
    $repository = new class extends InMemoryTokenRepositoryProxy {};
    $repository->failures = $failures;
    app()->instance(TokenRepository::class, $repository);
    app()->forgetScopedInstances();

    return $repository;
}

abstract class InMemoryTokenRepositoryProxy implements TokenRepository
{
    public int $failures = 0;

    private InMemoryTokenRepository $inner;

    public function __construct()
    {
        $this->inner = new InMemoryTokenRepository;
    }

    public function get(string $name): ?StoredTokens
    {
        return $this->inner->get($name);
    }

    public function store(string $name, StoredTokens $tokens): void
    {
        if ($this->failures > 0) {
            $this->failures--;

            throw new RuntimeException('Database is down.');
        }

        $this->inner->store($name, $tokens);
    }

    public function markDisconnected(string $name, string $error): void
    {
        $this->inner->markDisconnected($name, $error);
    }

    public function forget(string $name): void
    {
        $this->inner->forget($name);
    }
}
