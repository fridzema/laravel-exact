<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Errors\ErrorTranslator;
use Fridzema\Exact\Events\ExactTokenRefreshed;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tests\Support\CommitThenFailRepository;
use Fridzema\Exact\Tokens\ConditionalTokenRepository;
use Fridzema\Exact\Tokens\EloquentTokenRepository;
use Fridzema\Exact\Tokens\InMemoryTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Fridzema\Exact\Tokens\TokenWriter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * A refresh of a pair that expires in 5 s. The fake token endpoint plays another process,
 * which bypasses the credential lock: before Exact answers with new-access/new-refresh,
 * it reconnects, disconnects or records a refusal ($race), or does nothing ('none').
 */
function conditionalPersistRefresh(string $repository, string $race): void
{
    app()->instance(TokenRepository::class, app($repository));
    app()->forgetScopedInstances();
    app(TokenRepository::class)->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));

    Event::fake([ExactTokenRefreshed::class]);
    Http::fake([
        'https://start.exactonline.nl/api/oauth2/token' => function () use ($race) {
            match ($race) {
                'reconnect' => app(TokenRepository::class)->store('default', new StoredTokens('reconnected-access', 'reconnected-refresh', CarbonImmutable::now()->addSeconds(600))),
                'disconnect' => app(TokenRepository::class)->forget('default'),
                'refusal' => app(TokenRepository::class)->markDisconnected('default', 'invalid_grant: Exact no longer accepts the refresh token.'),
                'none' => null,
            };

            return Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']);
        },
        '*' => Http::response(['d' => ['InvoiceID' => 'created']], 201),
    ]);
}

/**
 * The refresh was abandoned: the pending write was never sent, nothing was counted as a
 * refresh, and the late pair is stored nowhere.
 */
function conditionalPersistAssertAbandoned(mixed $exception, string $race): void
{
    expect($exception)->toBeInstanceOf($race === 'reconnect' ? ExactTransportException::class : ExactNotConnectedException::class)
        ->and($exception->outcome())->toBe(RequestOutcome::NotSent);

    foreach (['old-access', 'old-refresh', 'new-access', 'new-refresh', 'reconnected-access', 'reconnected-refresh'] as $token) {
        expect($exception->getMessage())->not->toContain($token);
    }

    // One token request, and no business request.
    expect(collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->url())->all())
        ->toBe(['https://start.exactonline.nl/api/oauth2/token']);
    Event::assertNotDispatched(ExactTokenRefreshed::class);

    $stored = app(TokenRepository::class)->get('default');

    match ($race) {
        'reconnect' => expect($stored?->refreshToken)->toBe('reconnected-refresh')
            ->and($stored?->accessToken)->toBe('reconnected-access')
            ->and($stored?->isDisconnected())->toBeFalse(),
        'disconnect' => expect($stored)->toBeNull(),
        'refusal' => expect($stored?->isDisconnected())->toBeTrue()
            ->and($stored?->refreshToken)->toBe('old-refresh'),
    };
    // Nor is it kept for recovery: neither in the slot of earlier versions nor for its generation.
    expect(ExactCache::store()->get('exact:unsaved-tokens:default'))->toBeNull()
        ->and(ExactCache::store()->get('exact:unsaved-tokens:default:'.hash_hmac('sha256', 'old-refresh', Crypt::getKey())))->toBeNull();
}

/**
 * After the abandoned refresh, $send is the next operation: it starts from what is
 * stored, so it uses the reconnected pair or fails as not connected, and never sends
 * the pair that lost the race.
 */
function conditionalPersistAssertNextOperation(callable $send, string $race): void
{
    $next = rescue($send, fn (Throwable $e): Throwable => $e, false);

    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer new-access'));

    if ($race === 'reconnect') {
        expect($next)->not->toBeInstanceOf(Throwable::class);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v1/1/')
            && $request->hasHeader('Authorization', 'Bearer reconnected-access'));
        // The reconnected pair is fresh: no second token request.
        expect(collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'oauth2/token')))->toHaveCount(1);
    } else {
        expect((new ErrorTranslator)->translate($next, 'default'))->toBeInstanceOf(ExactNotConnectedException::class);
        expect(Http::recorded())->toHaveCount(1);
    }
}

/**
 * @return ConditionalTokenRepository&object{attempts: int}
 */
function conditionalPersistFlakyRepository(int $failures, bool $replaced): ConditionalTokenRepository
{
    return new class($failures, $replaced) implements ConditionalTokenRepository
    {
        public int $attempts = 0;

        public function __construct(private int $failures, private readonly bool $replaced) {}

        public function get(string $name): ?StoredTokens
        {
            return null;
        }

        public function store(string $name, StoredTokens $tokens): void
        {
            $this->attempt();
        }

        public function replace(string $name, string $expectedRefreshToken, StoredTokens $tokens): bool
        {
            $this->attempt();

            return $this->replaced;
        }

        public function markDisconnected(string $name, string $error): void {}

        public function forget(string $name): void {}

        private function attempt(): void
        {
            $this->attempts++;

            if ($this->failures > 0) {
                $this->failures--;

                throw new RuntimeException('Database is down.');
            }
        }
    };
}

dataset('conditional persist repositories', [
    'eloquent' => [EloquentTokenRepository::class],
    'in memory' => [InMemoryTokenRepository::class],
]);

dataset('lost refresh races', [
    'a reconnect' => ['reconnect'],
    'a disconnect' => ['disconnect'],
    'a refused refresh token' => ['refusal'],
]);

it('stores a refreshed pair over the pair it replaced', function (string $repository): void {
    conditionalPersistRefresh($repository, 'none');

    expect(Exact::connection()->post('salesinvoice/SalesInvoices', ['Journal' => '70']))->toBe(['InvoiceID' => 'created']);

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh')
        ->and(app(TokenRepository::class)->get('default')?->refreshedAt)->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'salesinvoice/SalesInvoices')
        && $request->hasHeader('Authorization', 'Bearer new-access'));
    Event::assertDispatched(ExactTokenRefreshed::class);
})->with('conditional persist repositories');

it('sends with a refreshed pair that a retried write finds already stored', function (string $repository): void {
    conditionalPersistRefresh($repository, 'none');
    $repository = new CommitThenFailRepository(app(TokenRepository::class));
    app()->instance(TokenRepository::class, $repository);
    app()->forgetScopedInstances();

    expect(Exact::connection()->post('salesinvoice/SalesInvoices', ['Journal' => '70']))->toBe(['InvoiceID' => 'created']);

    expect($repository->replaces)->toBe(2)
        ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('new-refresh');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'salesinvoice/SalesInvoices')
        && $request->hasHeader('Authorization', 'Bearer new-access'));
    Event::assertDispatched(ExactTokenRefreshed::class);
})->with('conditional persist repositories');

it('abandons a refresh that lost its race and does not send the pending write', function (string $repository, string $race): void {
    conditionalPersistRefresh($repository, $race);

    $thrown = rescue(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Journal' => '70']), fn (Throwable $e): Throwable => $e, false);

    conditionalPersistAssertAbandoned($thrown, $race);
    conditionalPersistAssertNextOperation(fn () => Exact::connection()->post('salesinvoice/SalesInvoices', ['Journal' => '70']), $race);
})->with('conditional persist repositories')->with('lost refresh races');

it('leaves a retained raw client without the pair that lost the race', function (string $repository, string $race): void {
    conditionalPersistRefresh($repository, $race);
    $raw = Exact::connection()->picqer();

    $thrown = rescue(fn () => $raw->post('salesinvoice/SalesInvoices', '{"Journal":"70"}'), fn (Throwable $e): Throwable => $e, false);

    // picqer wraps what its token callbacks throw; the translator hands it back unchanged.
    expect($thrown)->toBeInstanceOf(Throwable::class);
    conditionalPersistAssertAbandoned((new ErrorTranslator)->translate($thrown, 'default'), $race);
    expect($raw->getAccessToken())->toBeNull()
        ->and($raw->getRefreshToken())->toBeNull()
        ->and($raw->getTokenExpires())->toBe(0);

    conditionalPersistAssertNextOperation(fn () => $raw->post('salesinvoice/SalesInvoices', '{"Journal":"70"}'), $race);
})->with('conditional persist repositories')->with('lost refresh races');

it('sends no token request when the pair it would refresh is gone', function (string $repository): void {
    conditionalPersistRefresh($repository, 'none');
    $raw = Exact::connection()->picqer();
    app(TokenRepository::class)->forget('default');

    $thrown = rescue(fn () => $raw->post('salesinvoice/SalesInvoices', '{"Journal":"70"}'), fn (Throwable $e): Throwable => $e, false);

    expect((new ErrorTranslator)->translate($thrown, 'default'))->toBeInstanceOf(ExactNotConnectedException::class);
    Http::assertNothingSent();
})->with('conditional persist repositories');

it('retries a thrown replacement up to three attempts and never a refused one', function (): void {
    $pair = new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(600));

    $refused = conditionalPersistFlakyRepository(failures: 0, replaced: false);
    expect(TokenWriter::replace($refused, 'default', 'expected', $pair))->toBeFalse()
        ->and($refused->attempts)->toBe(1);

    $recovers = conditionalPersistFlakyRepository(failures: 2, replaced: true);
    expect(TokenWriter::replace($recovers, 'default', 'expected', $pair))->toBeTrue()
        ->and($recovers->attempts)->toBe(3);

    $down = conditionalPersistFlakyRepository(failures: 3, replaced: true);
    expect(fn () => TokenWriter::replace($down, 'default', 'expected', $pair))->toThrow(RuntimeException::class, 'Database is down.')
        ->and($down->attempts)->toBe(3);
});

it('stores with the same retries, and replaces through store() on a plain repository', function (): void {
    $pair = new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(600));

    $recovers = conditionalPersistFlakyRepository(failures: 2, replaced: false);
    TokenWriter::store($recovers, 'default', $pair);
    expect($recovers->attempts)->toBe(3);

    $down = conditionalPersistFlakyRepository(failures: 3, replaced: false);
    expect(fn () => TokenWriter::store($down, 'default', $pair))->toThrow(RuntimeException::class, 'Database is down.')
        ->and($down->attempts)->toBe(3);

    // A repository that cannot replace conditionally keeps its unconditional store.
    $plain = new class implements TokenRepository
    {
        public ?StoredTokens $stored = null;

        public function get(string $name): ?StoredTokens
        {
            return $this->stored;
        }

        public function store(string $name, StoredTokens $tokens): void
        {
            $this->stored = $tokens;
        }

        public function markDisconnected(string $name, string $error): void {}

        public function forget(string $name): void
        {
            $this->stored = null;
        }
    };
    $plain->store('default', new StoredTokens('other-access', 'other-refresh', CarbonImmutable::now()->addSeconds(600)));

    expect(TokenWriter::replace($plain, 'default', 'expected', $pair))->toBeTrue()
        ->and($plain->stored)->toBe($pair);
});
