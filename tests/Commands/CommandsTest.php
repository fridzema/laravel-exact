<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Tests\Support\FailingLockStore;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->originalZone = date_default_timezone_get();
    $this->originalNow = CarbonImmutable::getTestNow();
});

afterEach(function (): void {
    date_default_timezone_set($this->originalZone);
    CarbonImmutable::setTestNow($this->originalNow);
});

function connectDefault(int $secondsLeft = 600): void
{
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addSeconds($secondsLeft)));
}

it('shows the status of a connected connection', function (): void {
    connectDefault();
    Http::fake(['https://start.exactonline.nl/api/v1/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 42]]]])]);

    $exitCode = Artisan::call('exact:status');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toMatch('/Connected\s+\|\s+yes/')
        ->and($output)->toMatch('/Current division in Exact\s+\|\s+42/');
});

it('shows the stored instants in the application timezone with their offset', function (): void {
    config(['app.timezone' => 'Europe/Amsterdam']);
    date_default_timezone_set('Europe/Amsterdam');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC'));
    connectDefault(600);
    Http::fake(['https://start.exactonline.nl/api/v1/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 42]]]])]);

    Artisan::call('exact:status');
    $output = Artisan::output();

    expect($output)->toMatch('/Connected at\s+\|\s+2026-12-14T13:00:00\+01:00/')
        ->and($output)->toMatch('/Token expires\s+\|\s+2026-12-14T13:10:00\+01:00/');
});

it('fails the status of a connection without tokens', function (): void {
    Http::fake();

    $this->artisan('exact:status')
        ->expectsOutputToContain('no')
        ->assertFailed();

    Http::assertNothingSent();
});

it('shows the last error of a disconnected connection', function (): void {
    connectDefault();
    app(TokenRepository::class)->markDisconnected('default', 'invalid_grant');
    Http::fake();

    $this->artisan('exact:status')
        ->expectsOutputToContain('invalid_grant')
        ->assertFailed();
});

function fakeNextTokens(): void
{
    Http::fake(['https://start.exactonline.nl/api/oauth2/token' => Http::response([
        'access_token' => 'next-access', 'refresh_token' => 'next-refresh', 'expires_in' => '600',
    ])]);
}

it('does not refresh a pair that is still valid', function (): void {
    connectDefault(600);
    fakeNextTokens();

    $this->artisan('exact:refresh')
        ->expectsOutputToContain('still valid; nothing to refresh')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('refresh');
});

it('refreshes an expired pair', function (): void {
    connectDefault(5);
    fakeNextTokens();

    $this->artisan('exact:refresh')
        ->expectsOutputToContain('Refreshed')
        ->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh');
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('next-refresh');
});

it('refreshes a valid pair with --force once it is old enough', function (): void {
    connectDefault(600);
    fakeNextTokens();
    $this->travel(571)->seconds();

    $this->artisan('exact:refresh', ['--force' => true])
        ->expectsOutputToContain('Refreshed')
        ->assertSuccessful();

    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('next-refresh');
});

it('explains the 570-second restriction when --force comes too early', function (): void {
    connectDefault(600);
    fakeNextTokens();

    $this->artisan('exact:refresh', ['--force' => true])
        ->expectsOutputToContain('570 seconds')
        ->doesntExpectOutputToContain('still valid')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('refresh');
});

it('fails the refresh when not connected', function (): void {
    Http::fake();

    $this->artisan('exact:refresh')
        ->expectsOutputToContain('not connected')
        ->assertFailed();
});

it('lists divisions', function (): void {
    connectDefault();
    Http::fake(['https://start.exactonline.nl/api/v1/1/system/Divisions*' => Http::response(['d' => ['results' => [
        ['Code' => 1, 'Description' => 'Main'],
        ['Code' => 7, 'Description' => 'Test'],
    ]]])]);

    $this->artisan('exact:divisions')
        ->expectsTable(['Code', 'Description'], [[1, 'Main'], [7, 'Test']])
        ->assertSuccessful();
});

it('lists divisions from the first allowed division when none is configured', function (): void {
    connectDefault();
    config()->set('exact.connections.default.division', null);
    config()->set('exact.connections.default.allowed_divisions', [5]);
    Http::fake(['https://start.exactonline.nl/api/v1/5/system/Divisions*' => Http::response(['d' => ['results' => [
        ['Code' => 5, 'Description' => 'Allowed'],
    ]]])]);

    $this->artisan('exact:divisions')
        ->expectsTable(['Code', 'Description'], [[5, 'Allowed']])
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('refuses to list divisions when require_allowed_divisions leaves none', function (): void {
    connectDefault();
    config()->set('exact.connections.default.require_allowed_divisions', true);
    Http::fake();

    $this->artisan('exact:divisions')
        ->expectsOutputToContain('require_allowed_divisions is on and allowed_divisions is empty')
        ->assertFailed();

    Http::assertNothingSent();
});

it('disconnects after confirmation', function (): void {
    connectDefault();

    $this->artisan('exact:disconnect')
        ->expectsConfirmation('Forget the tokens of Exact connection "default"?', 'no')
        ->assertFailed();
    expect(app(TokenRepository::class)->get('default'))->not->toBeNull();

    $this->artisan('exact:disconnect')
        ->expectsConfirmation('Forget the tokens of Exact connection "default"?', 'yes')
        ->assertSuccessful();
    expect(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('disconnects without asking when forced', function (): void {
    connectDefault();

    $this->artisan('exact:disconnect', ['--force' => true])->assertSuccessful();

    expect(app(TokenRepository::class)->get('default'))->toBeNull();
});

it('keeps the tokens and fails to disconnect when the credential lock backend is down', function (): void {
    connectDefault();
    FailingLockStore::install('disconnect-down', 'exact:refresh:');

    $this->artisan('exact:disconnect', ['--force' => true])
        ->expectsOutputToContain('The tokens could not be coordinated because the lock backend failed.')
        ->assertFailed();

    expect(app(TokenRepository::class)->get('default'))->not->toBeNull();
});
