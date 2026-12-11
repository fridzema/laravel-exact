<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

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

it('forces a refresh', function (): void {
    connectDefault(600);
    Http::fake(['https://start.exactonline.nl/api/oauth2/token' => Http::response([
        'access_token' => 'next-access', 'refresh_token' => 'next-refresh', 'expires_in' => '600',
    ])]);

    $this->artisan('exact:refresh')
        ->expectsOutputToContain('Refreshed')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh');
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('next-refresh');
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
