<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tests\Support\FailingLockStore;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds(600)));
    Cache::extend('failing', static fn (): Repository => new Repository(new FailingLockStore));
    config()->set('cache.stores.failing', ['driver' => 'failing']);
    config()->set('exact.lock_store', 'failing');
    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);
});

it('refuses to send when the lock backend fails', function (): void {
    try {
        Exact::connection()->get('crm/Accounts');
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->outcome())->toBe(RequestOutcome::NotSent)
            ->and($exception->getMessage())->toBe('Exact requests could not be coordinated; this request was not sent.')
            ->and($exception->getPrevious()?->getMessage())->toBe('lock backend down');
    }

    Http::assertNothingSent();
});

it('sends without the lock when sequential requests are off', function (): void {
    config()->set('exact.sequential_requests', false);

    Exact::connection()->get('crm/Accounts');

    Http::assertSentCount(1);
});

it('keeps a configuration error from the lock store unwrapped', function (): void {
    config()->set('exact.lock_store', 'null');
    config()->set('cache.stores.null', ['driver' => 'null']);

    expect(fn () => Exact::connection()->get('crm/Accounts'))->toThrow(ExactConfigurationException::class);
    Http::assertNothingSent();
});
