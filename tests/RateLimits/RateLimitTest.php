<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Events\ExactRateLimited;
use Fridzema\Exact\ExactConnection;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;
use Fridzema\Exact\RateLimits\RateLimitStore;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Connection;

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
});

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
        ->push('', 429, limitHeaders(0, $now->addSeconds(30)));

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
        ->and($limits->minutelyResetAt?->equalTo($now->addSeconds(30)))->toBeTrue()
        ->and($limits->dailyRemaining)->toBe(4999);
});

it('keeps limits per division', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    app(RateLimitStore::class)->record('default', 1, new Response(200, limitHeaders(3, $now->addSeconds(30))));

    expect(Exact::connection()->rateLimits()->minutelyRemaining)->toBe(3)
        ->and(Exact::connection()->division(2)->rateLimits()->minutelyRemaining)->toBeNull();
});

it('releases a job until the minute reset', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    app(RateLimitStore::class)->record('default', 1, new Response(200, limitHeaders(0, $now->addSeconds(25))));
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
    app(RateLimitStore::class)->record('default', 1, new Response(200, limitHeaders(0, $now->addSeconds(25), 0, $now->addHours(2))));
    $job = new FakeQueuedJob;

    RespectExactRateLimits::for('default', 1)->handle($job, fn (): null => null);

    expect($job->releasedFor)->toBe(7200);
});

it('releases a job that needs more calls than remain', function (): void {
    $now = CarbonImmutable::now()->startOfSecond();
    $this->travelTo($now);
    app(RateLimitStore::class)->record('default', 1, new Response(200, limitHeaders(4, $now->addSeconds(10))));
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

    app(RateLimitStore::class)->record('default', 1, new Response(200, limitHeaders(0, $now->subSecond())));
    RespectExactRateLimits::for('default', 1)->handle(new FakeQueuedJob, $next);

    expect($passed)->toBe(2);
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
