<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Picqer\Financials\Exact\ApiException;
use Picqer\Financials\Exact\Connection;

const OUTCOME_TOKEN_URL = 'https://start.exactonline.nl/api/oauth2/token';

function outcomeTokens(int $secondsLeft): void
{
    app(TokenRepository::class)->store('default', new StoredTokens('old', 'old-refresh', CarbonImmutable::now()->addSeconds($secondsLeft)));
}

/**
 * A refused token answer whose description quotes the refresh token.
 */
function outcomeTokenRefusal(): PromiseInterface
{
    return Http::response(['error' => 'invalid_request', 'error_description' => 'refresh token old-refresh is malformed'], 400);
}

function outcomeBusinessPosts(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), 'SalesInvoices'))->count();
}

beforeEach(function (): void {
    $this->originalNow = CarbonImmutable::getTestNow();
});

afterEach(function (): void {
    Sleep::fake(false);
    Carbon::setTestNow($this->originalNow);
    CarbonImmutable::setTestNow($this->originalNow);
});

it('reports a write as not sent when the token refresh fails first', function (): void {
    Http::fake(['https://start.exactonline.nl/api/oauth2/token' => Http::response(['error' => 'invalid_request'], 400)]);
    app(TokenRepository::class)->store('default', new StoredTokens('old', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent)
        ->and($e->getMessage())->toContain('invalid_request')
        ->and($e->getPrevious())->toBeNull();
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'SalesInvoices'));
});

it('reports a 500 on a post as unknown', function (): void {
    outcomeTokens(600);
    Http::fake(['*' => Http::response('', 500)]);

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::Unknown);
});

it('reports a 400 on a post as refused', function (): void {
    outcomeTokens(600);
    Http::fake(['*' => Http::response(['error' => ['code' => '', 'message' => ['lang' => '', 'value' => 'Ongeldige waarde']]], 400)]);

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactRejectedException::class)
        ->and($e->outcome())->toBe(RequestOutcome::Refused);
});

it('reports a request lock timeout as not sent', function (): void {
    outcomeTokens(600);
    config()->set('exact.request_wait', 0);
    Http::fake();
    $held = ExactCache::lockProvider()->lock('exact:request:'.ConnectionConfig::fromConfig('default')->sequenceKey(), 60);
    $held->get();

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);
    $held->release();

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent);
    Http::assertNothingSent();
});

it('reports a credential lock timeout as not sent', function (): void {
    Sleep::fake(syncWithCarbon: true);
    outcomeTokens(5);
    Http::fake();
    $held = ExactCache::lockProvider()->lock('exact:refresh:default', 600);
    $held->get();

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);
    $held->release();

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent);
    Http::assertNothingSent();
});

it('reports only the failing request of a callback', function (): void {
    outcomeTokens(600);
    Http::fake(['*' => Http::response(['d' => ['ID' => 'a']], 201)]);
    $held = ExactCache::lockProvider()->lock('exact:request:'.ConnectionConfig::fromConfig('default')->sequenceKey(), 60);

    $e = rescue(fn () => Exact::connection()->call(function (Connection $picqer) use ($held): mixed {
        $picqer->post('salesinvoice/SalesInvoices', '{}');

        config()->set('exact.request_wait', 0);
        $held->get();

        return $picqer->post('salesinvoice/SalesInvoices', '{}');
    }), fn (Throwable $e) => $e, false);
    $held->release();

    // The first write went out; the outcome describes the second only.
    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent);
    Http::assertSentCount(1);
});

it('reports a token failure after an earlier write in the callback as not sent', function (): void {
    outcomeTokens(600);
    Http::fake([
        OUTCOME_TOKEN_URL => outcomeTokenRefusal(),
        '*' => Http::response(['d' => ['ID' => 'a']], 201),
    ]);

    $e = rescue(fn () => Exact::connection()->call(function (Connection $picqer): mixed {
        $picqer->post('salesinvoice/SalesInvoices', '{}');

        outcomeTokens(5);
        $picqer->setTokenExpires(0);

        return $picqer->post('salesinvoice/SalesInvoices', '{}');
    }), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent)
        ->and($e->getMessage())->toContain('400')->toContain('invalid_request')->not->toContain('old-refresh')->not->toContain('malformed')
        ->and($e->exactMessage)->toBe('')
        ->and($e->getPrevious())->toBeNull()
        ->and(outcomeBusinessPosts())->toBe(1);
    Http::assertSent(fn (Request $r): bool => $r->url() === OUTCOME_TOKEN_URL);
});

it('reports an unreadable token answer after an earlier write in the callback as not sent', function (): void {
    outcomeTokens(600);
    Http::fake([
        OUTCOME_TOKEN_URL => Http::response('access_token=new-secret-access', 200),
        '*' => Http::response(['d' => ['ID' => 'a']], 201),
    ]);

    $e = rescue(fn () => Exact::connection()->call(function (Connection $picqer): mixed {
        $picqer->post('salesinvoice/SalesInvoices', '{}');

        outcomeTokens(5);
        $picqer->setTokenExpires(0);

        return $picqer->post('salesinvoice/SalesInvoices', '{}');
    }), fn (Throwable $e) => $e, false);

    // The first write was dispatched; the refresh for the second starts a new request.
    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent)
        ->and($e->getMessage())->not->toContain('new-secret-access')
        ->and($e->getPrevious())->toBeNull()
        ->and(outcomeBusinessPosts())->toBe(1);
});

it('restores the outer frame after a nested call fails at its token refresh', function (): void {
    outcomeTokens(600);
    Http::fake(function (Request $request) {
        if ($request->url() === OUTCOME_TOKEN_URL) {
            return outcomeTokenRefusal();
        }

        return $request->method() === 'POST' ? Http::response(['d' => ['ID' => 'a']], 201) : Http::response('not json', 200);
    });
    $exact = Exact::connection();
    $inner = null;

    $outer = rescue(function () use ($exact, &$inner): mixed {
        return $exact->call(function (Connection $picqer) use ($exact, &$inner): mixed {
            $picqer->post('salesinvoice/SalesInvoices', '{}');

            try {
                return $picqer->get('salesinvoice/SalesInvoices');
            } catch (ApiException $unreadable) {
                // Clean up through a nested call whose refresh fails, then report the original.
                outcomeTokens(5);
                $inner = rescue(fn () => $exact->post('salesinvoice/SalesInvoices', ['Description' => 'undo']), fn (Throwable $e) => $e, false);

                throw $unreadable;
            }
        });
    }, fn (Throwable $e) => $e, false);

    expect($inner)->toBeInstanceOf(ExactTransportException::class)
        ->and($inner->outcome())->toBe(RequestOutcome::NotSent)
        ->and($inner->getMessage())->toContain('invalid_request')->not->toContain('old-refresh')
        ->and($inner->getPrevious())->toBeNull()
        // The GET reached Exact: the nested refresh must not make it look unsent.
        ->and($outer)->toBeInstanceOf(ExactTransportException::class)
        ->and($outer->getMessage())->toBe('Exact returned an answer that could not be read.')
        ->and($outer->outcome())->toBe(RequestOutcome::Unknown)
        ->and(outcomeBusinessPosts())->toBe(1);
});

it('reports an unreadable token answer as not sent without quoting it', function (): void {
    outcomeTokens(5);
    Http::fake([OUTCOME_TOKEN_URL => Http::response('access_token=new-secret-access', 200)]);

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent)
        ->and($e->getMessage())->not->toContain('new-secret-access')
        ->and($e->getPrevious())->toBeNull()
        ->and(outcomeBusinessPosts())->toBe(0);
});

it('reports an unreadable answer to a write after a refresh as unknown', function (): void {
    outcomeTokens(5);
    Http::fake([
        OUTCOME_TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        '*' => Http::response('not json', 201),
    ]);

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::Unknown)
        ->and(outcomeBusinessPosts())->toBe(1);
});

it('keeps only a plain OAuth error code from a token answer', function (mixed $body, string $expected): void {
    outcomeTokens(5);
    Http::fake([OUTCOME_TOKEN_URL => Http::response($body, 400)]);

    $e = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent)
        ->and($e->getMessage())->toContain($expected)->not->toContain('old-refresh')
        ->and($e->getPrevious())->toBeNull();
})->with([
    'code and description' => [['error' => 'invalid_client', 'error_description' => 'client old-refresh unknown'], 'HTTP 400 (invalid_client) to the token request'],
    'code with other characters' => [['error' => 'bad old-refresh'], 'HTTP 400 to the token request'],
    'code too long' => [['error' => str_repeat('a', 65)], 'HTTP 400 to the token request'],
    'not json' => ['refresh_token=old-refresh', 'HTTP 400 to the token request'],
]);

it('sends the write when the credential lock cannot be released after a refresh', function (): void {
    // The credential lock cannot be released; it expires on its own.
    Cache::extend('outcome-sticky', fn () => Cache::repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null)
        {
            return new class($this, $name, $seconds, $owner) extends ArrayLock
            {
                public function release()
                {
                    return str_starts_with($this->name, 'exact:refresh:')
                        ? throw new RuntimeException('The lock store went away.')
                        : parent::release();
                }
            };
        }
    }));
    config()->set('cache.stores.outcome-sticky', ['driver' => 'outcome-sticky']);
    config()->set('exact.lock_store', 'outcome-sticky');
    outcomeTokens(5);
    Http::fake([
        OUTCOME_TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        '*' => Http::response(['d' => ['ID' => 'a']], 201),
    ]);

    expect(Exact::connection()->post('salesinvoice/SalesInvoices', ['Description' => 'x']))->toBe(['ID' => 'a'])
        ->and(outcomeBusinessPosts())->toBe(1)
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
});

it('runs the dispatch hook after the guard and the turn, just before the handler', function (): void {
    $steps = [];
    Http::fake(function () use (&$steps) {
        $steps[] = 'handler';

        return Http::response(['d' => ['results' => []]]);
    });
    $client = (new PicqerClientFactory)->make(
        static function (): void {},
        function () use (&$steps): void {
            $steps[] = 'guard';
        },
        'outcome-sequence',
        function () use (&$steps): void {
            $steps[] = 'dispatch';
        },
    );

    $client->get('https://start.exactonline.nl/api/v1/1/crm/Accounts');

    expect($steps)->toBe(['guard', 'dispatch', 'handler']);
});

it('does not run the dispatch hook when the turn never comes', function (): void {
    config()->set('exact.request_wait', 0);
    Http::fake();
    $held = ExactCache::lockProvider()->lock('exact:request:outcome-sequence', 60);
    $held->get();
    $dispatched = false;
    $client = (new PicqerClientFactory)->make(static function (): void {}, null, 'outcome-sequence', function () use (&$dispatched): void {
        $dispatched = true;
    });

    $e = rescue(fn () => $client->get('https://start.exactonline.nl/api/v1/1/crm/Accounts'), fn (Throwable $e) => $e, false);
    $held->release();

    expect($e)->toBeInstanceOf(ExactTransportException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent)
        ->and($dispatched)->toBeFalse();
    Http::assertNothingSent();
});
