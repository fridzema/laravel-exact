<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Events\ExactRateLimited;
use Fridzema\Exact\ExactConnection;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;
use Fridzema\Exact\RateLimits\RateLimitStore;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tests\Support\FailingLockStore;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Picqer\Financials\Exact\Connection;

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
});

/**
 * The Exact app of the default connection, which its counters are kept under.
 */
function rateLimitApp(): string
{
    return ConnectionConfig::fromConfig('default')->sequenceKey();
}

/**
 * What a 429 turns into, answered by the API or, for 'token', by the token endpoint.
 *
 * @param  array<string, string>  $headers
 */
function rateLimitedBy(string $endpoint, array $headers): ?Throwable
{
    if ($endpoint === 'token') {
        app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->subMinute()));
        Http::fake(['https://start.exactonline.nl/api/oauth2/token' => Http::response('', 429, $headers)]);
    } else {
        Http::fake(['*' => Http::response('', 429, $headers)]);
    }

    return thrownBy(fn () => Exact::connection()->get('crm/Accounts'));
}

/**
 * @return array<string, string>
 */
function limitHeaders(int $minuteRemaining, CarbonImmutable $minuteReset, ?int $dailyRemaining = null, ?CarbonImmutable $dailyReset = null): array
{
    $headers = [
        'X-RateLimit-Minutely-Limit' => '60',
        'X-RateLimit-Minutely-Remaining' => (string) $minuteRemaining,
        'X-RateLimit-Minutely-Reset' => (string) $minuteReset->getTimestampMs(),
    ];

    if ($dailyRemaining !== null && $dailyReset !== null) {
        $headers += [
            'X-RateLimit-Limit' => '5000',
            'X-RateLimit-Remaining' => (string) $dailyRemaining,
            'X-RateLimit-Reset' => (string) $dailyReset->getTimestampMs(),
        ];
    }

    return $headers;
}

final class FakeQueuedJob
{
    public ?int $releasedFor = null;

    public function release(int $delay = 0): void
    {
        $this->releasedFor = $delay;
    }
}

it('records limits from successful and failed responses', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    Http::fakeSequence()
        ->push(['d' => ['results' => []]], 200, limitHeaders(59, $now->addSeconds(50), 4999, $now->addHours(6)))
        // The 429 falls in the same minute window, so it carries the same reset.
        ->push('', 429, limitHeaders(0, $now->addSeconds(50)));

    $connection = Exact::connection();
    $connection->call(fn (Connection $picqer): mixed => $picqer->get('crm/Accounts'));

    $limits = $connection->rateLimits();
    expect($limits->minutelyRemaining)->toBe(59)
        ->and($limits->dailyLimit)->toBe(5000)
        ->and($limits->dailyRemaining)->toBe(4999)
        ->and($limits->dailyResetAt?->equalTo($now->addHours(6)))->toBeTrue();

    try {
        $connection->call(fn (Connection $picqer): mixed => $picqer->get('crm/Accounts'));
    } catch (Throwable) {
    }

    $limits = $connection->rateLimits();
    expect($limits->minutelyRemaining)->toBe(0)
        ->and($limits->minutelyResetAt?->equalTo($now->addSeconds(50)))->toBeTrue()
        ->and($limits->dailyRemaining)->toBe(4999);
});

it('keeps limits per division', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    app(RateLimitStore::class)->record(rateLimitApp(), 1, new Response(200, limitHeaders(3, $now->addSeconds(30))));

    expect(Exact::connection()->rateLimits()->minutelyRemaining)->toBe(3)
        ->and(Exact::connection()->division(2)->rateLimits()->minutelyRemaining)->toBeNull();
});

it('releases a job until the minute reset', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    app(RateLimitStore::class)->record(rateLimitApp(), 1, new Response(200, limitHeaders(0, $now->addSeconds(25))));
    $job = new FakeQueuedJob;
    $nextCalled = false;

    RespectExactRateLimits::for('default', 1)->handle($job, function () use (&$nextCalled): void {
        $nextCalled = true;
    });

    expect($job->releasedFor)->toBe(25)
        ->and($nextCalled)->toBeFalse();
});

it('releases a job until the daily reset first', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    app(RateLimitStore::class)->record(rateLimitApp(), 1, new Response(200, limitHeaders(0, $now->addSeconds(25), 0, $now->addHours(2))));
    $job = new FakeQueuedJob;

    RespectExactRateLimits::for('default', 1)->handle($job, fn (): null => null);

    expect($job->releasedFor)->toBe(7200);
});

it('releases a job that needs more calls than remain', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    app(RateLimitStore::class)->record(rateLimitApp(), 1, new Response(200, limitHeaders(4, $now->addSeconds(10))));
    $job = new FakeQueuedJob;

    RespectExactRateLimits::for('default', 1, expectedCalls: 5)->handle($job, fn (): null => null);

    expect($job->releasedFor)->toBe(10);
});

it('passes a job through when limits are unknown or reset', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    $passed = 0;
    $next = function () use (&$passed): void {
        $passed++;
    };

    RespectExactRateLimits::for('default', 1)->handle(new FakeQueuedJob, $next);

    app(RateLimitStore::class)->record(rateLimitApp(), 1, new Response(200, limitHeaders(0, $now->subSecond())));
    RespectExactRateLimits::for('default', 1)->handle(new FakeQueuedJob, $next);

    expect($passed)->toBe(2);
});

it('refuses a job for a connection that is not configured', function (): void {
    $nextCalled = false;

    $thrown = thrownBy(fn () => RespectExactRateLimits::for('missing', 1)->handle(new FakeQueuedJob, function () use (&$nextCalled): void {
        $nextCalled = true;
    }));

    expect($thrown)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($nextCalled)->toBeFalse();
});

it('still returns the answer when the rate limits cannot be stored', function (): void {
    config()->set('cache.stores.broken', ['driver' => 'database', 'table' => 'missing_cache_table', 'lock_table' => 'missing_lock_table']);
    config()->set('exact.lock_store', 'broken');
    // A failing lock backend now refuses the request; this test is about the limit store.
    config()->set('exact.sequential_requests', false);
    app()->forgetScopedInstances();
    Http::fake(['*' => Http::response(['d' => ['results' => [['ID' => 'a']]]], 200, limitHeaders(5, CarbonImmutable::now()->addSeconds(30)))]);

    expect(Exact::connection()->get('crm/Accounts'))->toBe([['ID' => 'a']]);
});

it('attributes a rate-limited request to the division it was sent to', function (): void {
    Event::fake([ExactRateLimited::class]);
    Http::fakeSequence()->push('', 429)->push('', 429);

    $connection = Exact::connection();

    foreach (['current/Me', 'https://start.exactonline.nl/api/v1/2/crm/Accounts'] as $path) {
        try {
            $connection->call(fn (Connection $picqer): mixed => $picqer->get($path));
        } catch (ExactRateLimitedException) {
        }
    }

    expect(Event::dispatched(ExactRateLimited::class)->map(fn (array $arguments): ?int => $arguments[0]->division)->all())->toBe([null, 2]);
});

it('fires ExactRateLimited once for a rate-limited get() inside call()', function (): void {
    Event::fake([ExactRateLimited::class]);
    Http::fake(['*' => Http::response('', 429)]);
    $connection = Exact::connection();

    expect(fn () => $connection->call(fn (): array => $connection->get('crm/Accounts')))
        ->toThrow(ExactRateLimitedException::class);

    Event::assertDispatchedTimes(ExactRateLimited::class, 1);
});

it('fires ExactRateLimited once when the consumer wraps the rate-limit exception', function (): void {
    Event::fake([ExactRateLimited::class]);
    Http::fake(['*' => Http::response('', 429)]);
    $connection = Exact::connection();

    expect(fn () => $connection->call(function () use ($connection): array {
        try {
            return $connection->get('crm/Accounts');
        } catch (ExactRateLimitedException $inner) {
            throw new RuntimeException('wrapped', 0, $inner);
        }
    }))->toThrow(ExactRateLimitedException::class);

    Event::assertDispatchedTimes(ExactRateLimited::class, 1);
});

it('fires ExactRateLimited once when the token endpoint answers 429', function (Closure $request): void {
    Event::fake([ExactRateLimited::class]);
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->subMinute()));
    Http::fake(['https://start.exactonline.nl/api/oauth2/token' => Http::response('', 429)]);
    $connection = Exact::connection();

    $exception = null;

    try {
        $request($connection);
    } catch (ExactRateLimitedException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception?->outcome())->toBe(RequestOutcome::NotSent);
    Event::assertDispatchedTimes(ExactRateLimited::class, 1);
    expect(Event::dispatched(ExactRateLimited::class)->map(fn (array $arguments): ?int => $arguments[0]->division)->all())->toBe([null]);
})->with([
    'plain' => [fn (ExactConnection $connection): array => $connection->get('crm/Accounts')],
    'nested in call()' => [fn (ExactConnection $connection): mixed => $connection->call(fn (): array => $connection->get('crm/Accounts'))],
]);

it('records no counters for a request without a division', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    Http::fakeSequence()->push(['d' => []], 200, limitHeaders(59, $now->addSeconds(50)));

    Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->get('current/Me'));

    expect(Exact::connection()->rateLimits()->minutelyRemaining)->toBeNull();
});

it('shares the counters between connections of the same Exact app', function (): void {
    config()->set('exact.connections.second', config('exact.connections.default'));
    config()->set('exact.connections.other-app', config('exact.connections.default'));
    config()->set('exact.connections.other-app.client_id', 'other-app');
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    Http::fake(['*' => Http::response(['d' => ['results' => []]], 200, limitHeaders(7, $now->addSeconds(20)))]);
    $job = new FakeQueuedJob;

    Exact::connection()->get('crm/Accounts');
    RespectExactRateLimits::for('second', 1, expectedCalls: 8)->handle($job, fn (): null => null);

    expect(Exact::connection('second')->rateLimits()->minutelyRemaining)->toBe(7)
        ->and($job->releasedFor)->toBe(20)
        ->and(Exact::connection('other-app')->rateLimits()->minutelyRemaining)->toBeNull();
});

it('keeps the smaller remaining count of one window', function (): void {
    $reset = CarbonImmutable::now()->addSeconds(30)->startOfSecond();
    $store = app(RateLimitStore::class);

    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(10, $reset)));
    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(20, $reset)));

    expect($store->get(rateLimitApp(), 1)->minutelyRemaining)->toBe(10);
});

it('replaces a window with a newer one', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $store = app(RateLimitStore::class);

    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(3, $now->addSeconds(10))));
    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(59, $now->addSeconds(70))));

    $limits = $store->get(rateLimitApp(), 1);
    expect($limits->minutelyRemaining)->toBe(59)
        ->and($limits->minutelyResetAt?->equalTo($now->addSeconds(70)))->toBeTrue();
});

it('keeps a later known exhaustion against a late answer from an earlier window', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $store = app(RateLimitStore::class);

    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(0, $now->addSeconds(70))));
    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(40, $now->addSeconds(10))));

    $limits = $store->get(rateLimitApp(), 1);
    expect($limits->minutelyRemaining)->toBe(0)
        ->and($limits->minutelyResetAt?->equalTo($now->addSeconds(70)))->toBeTrue();
});

it('merges an observation after a concurrent merge when requests run in parallel', function (): void {
    config()->set('exact.sequential_requests', false);
    Sleep::fake();
    $reset = CarbonImmutable::now()->addSeconds(30)->startOfSecond();
    $store = app(RateLimitStore::class);
    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(10, $reset)));

    // Another worker holds the merge lock with remaining 4; it finishes while this one waits.
    $other = ExactCache::lockProvider()->lock('exact:rate-limits-lock:'.rateLimitApp().':1', 5);
    $other->get();
    Sleep::whenFakingSleep(function () use ($other, $store, $reset): void {
        if ($other->release()) {
            $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(4, $reset)));
        }
    });

    $store->record(rateLimitApp(), 1, new Response(200, limitHeaders(5, $reset)));

    expect($store->get(rateLimitApp(), 1)->minutelyRemaining)->toBe(4);
    Sleep::assertSleptTimes(1);
});

it('skips and reports an observation it cannot merge when requests run in parallel', function (Closure $breakMergeLock, string $reported): void {
    config()->set('exact.sequential_requests', false);
    $breakMergeLock();
    Exceptions::fake();
    Http::fake(['*' => Http::response(['d' => ['results' => [['ID' => 'a']]]], 200, limitHeaders(5, CarbonImmutable::now()->addSeconds(30)))]);

    expect(Exact::connection()->get('crm/Accounts'))->toBe([['ID' => 'a']])
        ->and(Exact::connection()->rateLimits()->minutelyRemaining)->toBeNull();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported($reported);
})->with([
    'lock backend down' => [fn () => FailingLockStore::install('rate-limits-failing', 'exact:rate-limits-lock:'), RuntimeException::class],
    'lock kept by another merge' => [function (): void {
        Sleep::fake(syncWithCarbon: true);
        ExactCache::lockProvider()->lock('exact:rate-limits-lock:'.rateLimitApp().':1', 60)->get();
    }, LockTimeoutException::class],
]);

it('skips and reports an observation whose merge lock would be taken inside a transaction', function (): void {
    config()->set('exact.sequential_requests', false);
    Schema::create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config()->set('cache.stores.rate-limits-db', ['driver' => 'database', 'connection' => 'testing', 'table' => 'cache', 'lock_table' => 'cache_locks']);
    config()->set('exact.lock_store', 'rate-limits-db');
    Exceptions::fake();
    Http::fake(['*' => Http::response(['d' => ['results' => [['ID' => 'a']]]], 200, limitHeaders(5, CarbonImmutable::now()->addSeconds(30)))]);

    $rows = DB::transaction(fn (): array => Exact::connection()->get('crm/Accounts'));

    expect($rows)->toBe([['ID' => 'a']])
        ->and(Exact::connection()->rateLimits()->minutelyRemaining)->toBeNull();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(ExactConfigurationException::class);
});

it('takes no merge lock while requests run one at a time', function (): void {
    FailingLockStore::install('rate-limits-failing', 'exact:rate-limits-lock:');
    Exceptions::fake();
    Http::fake(['*' => Http::response(['d' => ['results' => []]], 200, limitHeaders(5, CarbonImmutable::now()->addSeconds(30)))]);

    Exact::connection()->get('crm/Accounts');

    expect(Exact::connection()->rateLimits()->minutelyRemaining)->toBe(5);
    Exceptions::assertNothingReported();
});

it('retries a 429 after its Retry-After', function (string $endpoint, RequestOutcome $outcome, Closure $retryAfter): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    $at = $now->addSeconds(120);

    $exception = rateLimitedBy($endpoint, ['Retry-After' => $retryAfter($at)]);

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->limit)->toBe('unknown')
        ->and($exception->retryAt->equalTo($at))->toBeTrue()
        ->and($exception->outcome())->toBe($outcome)
        ->and($exception->getMessage())->toBe("Exact refused the request for its rate limit until {$at->toIso8601String()}.");
})->with([
    'from the API' => ['api', RequestOutcome::Refused],
    'from the token endpoint' => ['token', RequestOutcome::NotSent],
])->with([
    'in seconds' => [fn (CarbonImmutable $at): string => '120'],
    'as an HTTP-date' => [fn (CarbonImmutable $at): string => $at->utc()->format('D, d M Y H:i:s \G\M\T')],
]);

it('retries a 429 at the later of its window reset and Retry-After', function (Closure $headers, string $limit, int $seconds): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);

    $exception = rateLimitedBy('api', $headers($now));

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->limit)->toBe($limit)
        ->and($exception->retryAt->equalTo($now->addSeconds($seconds)))->toBeTrue();
})->with([
    'a later daily reset' => [fn (CarbonImmutable $now): array => limitHeaders(12, $now->addSeconds(40), 0, $now->addHours(2)) + ['Retry-After' => '30'], 'daily', 7200],
    'a later minute reset' => [fn (CarbonImmutable $now): array => limitHeaders(0, $now->addSeconds(50)) + ['Retry-After' => '10'], 'minutely', 50],
    'a later Retry-After' => [fn (CarbonImmutable $now): array => limitHeaders(0, $now->addSeconds(20)) + ['Retry-After' => '90'], 'minutely', 90],
]);

it('retries a 429 without a usable limit header after a minute', function (array $headers): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);

    $exception = rateLimitedBy('api', $headers);

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->limit)->toBe('unknown')
        ->and($exception->retryAt->equalTo($now->addMinute()))->toBeTrue();
})->with([
    'no headers' => [[]],
    'an unreadable Retry-After' => [['Retry-After' => 'soon']],
]);

it('caps a Retry-After too large for a date', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);

    $exception = rateLimitedBy('api', ['Retry-After' => '99999999999999999999']);

    expect($exception)->toBeInstanceOf(ExactRateLimitedException::class)
        ->and($exception->retryAt->equalTo($now->addSeconds(2_147_483_648)))->toBeTrue();
});
