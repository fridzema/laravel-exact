<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ExactConnection;
use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\Http;

function connectManagerDefault(): void
{
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
}

it('resolves the default connection and its division', function (): void {
    $connection = Exact::connection();

    expect($connection)->toBeInstanceOf(ExactConnection::class)
        ->and($connection->name())->toBe('default')
        ->and($connection->divisionNumber())->toBe(1)
        ->and($connection->division(7)->divisionNumber())->toBe(7);
});

it('throws for an unknown connection', function (): void {
    Exact::connection('missing');
})->throws(ExactConfigurationException::class, 'Exact connection "missing" is not configured.');

it('throws when credentials are missing', function (): void {
    config()->set('exact.connections.default.client_secret', null);

    Exact::connection();
})->throws(ExactConfigurationException::class, 'Exact connection "default" needs client_id, client_secret and redirect_uri.');

it('throws when no division is known', function (): void {
    config()->set('exact.connections.default.division', null);

    Exact::connection()->divisionNumber();
})->throws(ExactConfigurationException::class, 'Exact connection "default" has no division; pass one with ->division().');

it('refuses a division outside allowed_divisions before any request', function (): void {
    Http::fake();
    config()->set('exact.connections.default.allowed_divisions', [1, 2]);

    expect(fn () => Exact::connection()->division(3))
        ->toThrow(ExactConfigurationException::class, 'Exact division 3 is not allowed for connection "default".');
    Http::assertNothingSent();
});

it('refuses a configured default division outside allowed_divisions', function (): void {
    config()->set('exact.connections.default.allowed_divisions', [2]);

    Exact::connection();
})->throws(ExactConfigurationException::class, 'Exact division 1 is not allowed for connection "default".');

it('accepts any division when allowed_divisions is empty', function (): void {
    expect(Exact::connection()->division(123456)->divisionNumber())->toBe(123456);
});

it('configures picqer from the connection config', function (): void {
    connectManagerDefault();
    $picqer = Exact::connection()->division(5)->picqer();

    expect($picqer->getDivision())->toBe(5)
        ->and($picqer->getAuthUrl())->toStartWith('https://start.exactonline.nl/api/oauth2/auth?client_id=client-id&redirect_uri=');
});

it('refuses picqer access without usable tokens', function (): void {
    expect(fn () => Exact::connection()->picqer())->toThrow(ExactNotConnectedException::class);

    connectManagerDefault();
    app(TokenRepository::class)->markDisconnected('default', 'invalid_grant');

    expect(fn () => Exact::connection()->picqer())->toThrow(ExactNotConnectedException::class);
});

it('gives each scope its own picqer connection', function (): void {
    connectManagerDefault();
    $first = app(ExactManager::class)->connection()->picqer();
    expect(app(ExactManager::class)->connection()->picqer())->toBe($first);

    app()->forgetScopedInstances();

    expect(app(ExactManager::class)->connection()->picqer())->not->toBe($first);
});

it('gives each scope its own connection through the facade', function (): void {
    $first = Exact::connection();
    app()->forgetScopedInstances();

    expect(Exact::connection())->not->toBe($first);
});
