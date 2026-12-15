<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Events\ExactTokenRefreshed;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\OAuth\OAuthState;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function statusTokens(int $secondsLeft = 600): void
{
    app(TokenRepository::class)->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds($secondsLeft)));
}

describe('non-2xx answers are not results', function (): void {
    beforeEach(function (): void {
        statusTokens();
    });

    it('treats a 307 with a JSON body on a write as unknown', function (): void {
        Http::fake(['*' => Http::response(['d' => ['ID' => 'x']], 307)]);

        try {
            Exact::connection()->post('crm/Accounts', ['Name' => 'A']);
        } catch (ExactTransportException $exception) {
            expect($exception->outcome())->toBe(RequestOutcome::Unknown)
                ->and($exception->getMessage())->not->toContain('"ID"');
        }

        expect(isset($exception))->toBeTrue();
        Http::assertSentCount(1);
    });

    it('rejects a 302 with a JSON body on a read', function (): void {
        Http::fake(['*' => Http::response(['d' => ['results' => [['ID' => 'x']]]], 302)]);

        try {
            Exact::connection()->get('crm/Accounts');
        } catch (ExactRejectedException $exception) {
            expect($exception->status)->toBe(302);
        }

        expect(isset($exception))->toBeTrue();
        Http::assertSentCount(1);
    });

    it('still accepts a 204 on a put', function (): void {
        Http::fake(['*' => Http::response('', 204)]);

        expect(Exact::connection()->put('crm/Accounts(guid\'a\')', ['Name' => 'A']))->toBe([]);
    });

    it('gives the turn back after a rejected redirect', function (): void {
        Http::fake(['*' => Http::response(['d' => []], 302)]);

        try {
            Exact::connection()->post('crm/Accounts', []);
        } catch (ExactTransportException) {
        }

        $lock = ExactCache::lockProvider()->lock('exact:request:'.ConnectionConfig::fromConfig('default')->sequenceKey(), 1);
        expect($lock->get())->toBeTrue();
        $lock->release();
    });
});

describe('malformed 2xx token answers', function (): void {
    $malformed = [
        'missing refresh token' => [['access_token' => 'new-access', 'expires_in' => '600']],
        'empty access token' => [['access_token' => '', 'refresh_token' => 'new-refresh', 'expires_in' => '600']],
        'array refresh token' => [['access_token' => 'new-access', 'refresh_token' => ['x'], 'expires_in' => '600']],
        'missing lifetime' => [['access_token' => 'new-access', 'refresh_token' => 'new-refresh']],
        'zero lifetime' => [['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 0]],
        'negative lifetime' => [['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '-5']],
        'text lifetime' => [['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 'soon']],
    ];

    it('refuses to refresh with one, installing nothing and dispatching nothing', function (array $body): void {
        Event::fake([ExactTokenRefreshed::class]);
        statusTokens(5);
        Http::fake([
            'https://start.exactonline.nl/api/oauth2/token' => Http::response($body),
            '*' => Http::response(['d' => ['results' => []]]),
        ]);

        try {
            Exact::connection()->get('crm/Accounts');
        } catch (ExactTransportException $exception) {
            expect($exception->outcome())->toBe(RequestOutcome::NotSent)
                ->and($exception->getMessage())->not->toContain('new-access')
                ->and($exception->getMessage())->not->toContain('new-refresh');
        }

        expect(isset($exception))->toBeTrue()
            ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('old-refresh');
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts'));
        Event::assertNotDispatched(ExactTokenRefreshed::class);
    })->with($malformed);

    it('refuses to connect with one and stores nothing', function (array $body): void {
        Http::fake(['*' => Http::response($body)]);
        $state = app(OAuthState::class)->issue('default');

        $response = $this->get("/exact/callback/default?code=abc&state={$state}")->assertStatus(502);

        expect($response->getContent())->not->toContain('new-access')
            ->and(app(TokenRepository::class)->get('default'))->toBeNull();
    })->with($malformed);

    it('refuses a redirect from the token endpoint during a refresh before any write goes out', function (): void {
        Event::fake([ExactTokenRefreshed::class]);
        statusTokens(5);
        Http::fake([
            'https://start.exactonline.nl/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600'], 302),
            '*' => Http::response(['d' => ['ID' => 'x']]),
        ]);

        try {
            Exact::connection()->post('crm/Accounts', ['Name' => 'A']);
        } catch (ExactTransportException $exception) {
            expect($exception->outcome())->toBe(RequestOutcome::NotSent)
                ->and($exception->getMessage())->toBe('Exact answered HTTP 302 to a token request.');

            for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
                expect($e->getMessage())->not->toContain('new-access')->not->toContain('new-refresh');
            }
        }

        expect(isset($exception))->toBeTrue()
            ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('old-refresh');
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts'));
        Event::assertNotDispatched(ExactTokenRefreshed::class);
    });

    it('answers 502 and stores nothing for a 302 with a token-shaped body', function (): void {
        Http::fake(['*' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600'], 302)]);
        $state = app(OAuthState::class)->issue('default');

        $this->get("/exact/callback/default?code=abc&state={$state}")->assertStatus(502);

        expect(app(TokenRepository::class)->get('default'))->toBeNull();
    });
});
