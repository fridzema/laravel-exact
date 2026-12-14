<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Http\PicqerClientFactory;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\Http;

it('holds the credential lock for the wait, the timeouts and the storage of one refresh', function (): void {
    expect(CredentialLock::seconds())->toBe(130)
        ->and(PicqerClientFactory::requestLockSeconds())->toBe(55);

    config()->set('exact.timeout', 10);
    config()->set('exact.request_wait', 5);

    expect(CredentialLock::seconds())->toBe(55)
        ->and(PicqerClientFactory::requestLockSeconds())->toBe(35);
});

it('refuses a nonpositive timeout before anything is sent', function (int $timeout): void {
    app(TokenRepository::class)->store('default', new StoredTokens('a', 'r', CarbonImmutable::now()->addSeconds(600)));
    config()->set('exact.timeout', $timeout);
    Http::fake();

    $e = rescue(fn () => Exact::connection()->get('crm/Accounts'), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent);
    Http::assertNothingSent();
})->with([0, -5]);

it('refuses a negative request wait before anything is sent', function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('a', 'r', CarbonImmutable::now()->addSeconds(600)));
    config()->set('exact.request_wait', -1);
    Http::fake();

    $e = rescue(fn () => Exact::connection()->get('crm/Accounts'), fn (Throwable $e) => $e, false);

    expect($e)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($e->outcome())->toBe(RequestOutcome::NotSent);
    Http::assertNothingSent();
});

it('accepts a zero request wait', function (): void {
    config()->set('exact.request_wait', 0);

    expect(CredentialLock::seconds())->toBe(70);
});
