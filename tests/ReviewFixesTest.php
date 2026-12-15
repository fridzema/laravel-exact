<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Support\ExactCache;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRefresher;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
});

it('refuses an absolute URL on another host', function (): void {
    Http::fake();

    expect(fn () => Exact::connection()->get('https://evil.example/api/v1/1/crm/Accounts'))
        ->toThrow(ExactConfigurationException::class);
    Http::assertNothingSent();
});

it('refuses an absolute URL that cannot be parsed, without naming it', function (): void {
    Http::fake();

    expect(fn () => Exact::connection()->get('https://start.exactonline.nl:99999/api/v1/1/crm/Accounts'))
        ->toThrow(ExactConfigurationException::class, 'Exact connection "default" only calls URLs under its own Exact API.');
    Http::assertNothingSent();
});

it('refuses an absolute URL for a division outside allowed_divisions', function (): void {
    config()->set('exact.connections.default.allowed_divisions', [1]);
    Http::fake();

    expect(fn () => Exact::connection()->get('https://start.exactonline.nl/api/v1/999/crm/Accounts'))
        ->toThrow(ExactConfigurationException::class, 'Exact division 999 is not allowed');
    Http::assertNothingSent();
});

it('accepts an absolute URL for an allowed division', function (): void {
    config()->set('exact.connections.default.allowed_divisions', [1]);
    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);

    expect(Exact::connection()->get('https://start.exactonline.nl/api/v1/1/crm/Accounts'))->toBe([]);
});

it('holds the refresh lock for longer than a token request may take', function (): void {
    config()->set('exact.timeout', 60);
    $refresher = new TokenRefresher('default', app(TokenRepository::class));
    $refresher->lock(Exact::connection()->picqer());

    $this->travel(65)->seconds();

    expect(ExactCache::store()->getStore()->lock('exact:refresh:default', 1)->get())->toBeFalse();
});

it('translates a transfer error without a response during refresh', function (): void {
    Http::fake(fn (Request $request) => throw new RequestException('Connection reset', $request->toPsrRequest()));
    // Old enough for Exact to accept a forced refresh.
    $this->travel(571)->seconds();

    expect(fn () => Exact::connection()->refresh(force: true))->toThrow(ExactTransportException::class);
});

it('lists divisions when no division is configured', function (): void {
    config()->set('exact.connections.default.division', null);
    Http::fake([
        'https://start.exactonline.nl/api/v1/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 42]]]]),
        'https://start.exactonline.nl/api/v1/42/system/Divisions*' => Http::response(['d' => ['results' => [['Code' => 42, 'Description' => 'Main']]]]),
    ]);

    $this->artisan('exact:divisions')
        ->expectsTable(['Code', 'Description'], [[42, 'Main']])
        ->assertSuccessful();
});
