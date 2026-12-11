<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\Tokens\EloquentTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\DB;

function storedTokens(string $access = 'plain-access', string $refresh = 'plain-refresh'): StoredTokens
{
    return new StoredTokens($access, $refresh, CarbonImmutable::now()->addMinutes(10));
}

it('binds the configured repository', function (): void {
    expect(app(TokenRepository::class))->toBeInstanceOf(EloquentTokenRepository::class);
});

it('stores tokens encrypted', function (): void {
    app(TokenRepository::class)->store('default', storedTokens());

    expect(DB::table('exact_connections')->value('access_token'))->not->toBe('plain-access')
        ->and(DB::table('exact_connections')->value('refresh_token'))->not->toBe('plain-refresh')
        ->and(ExactConnectionRecord::query()->firstOrFail()->access_token)->toBe('plain-access');

    $tokens = app(TokenRepository::class)->get('default');
    expect($tokens?->accessToken)->toBe('plain-access')
        ->and($tokens?->refreshToken)->toBe('plain-refresh')
        ->and($tokens?->connectedAt)->not->toBeNull()
        ->and($tokens?->refreshedAt)->toBeNull();
});

it('sets refreshed_at on a later store and keeps connected_at', function (): void {
    $repository = app(TokenRepository::class);
    $repository->store('default', storedTokens());
    $connectedAt = $repository->get('default')?->connectedAt;

    $this->travel(5)->minutes();
    $repository->store('default', storedTokens('next-access', 'next-refresh'));

    $tokens = $repository->get('default');
    expect($tokens?->accessToken)->toBe('next-access')
        ->and($tokens?->connectedAt?->equalTo($connectedAt))->toBeTrue()
        ->and($tokens?->refreshedAt)->not->toBeNull();
});

it('marks and clears disconnected', function (): void {
    $repository = app(TokenRepository::class);
    $repository->store('default', storedTokens());

    $repository->markDisconnected('default', 'invalid_grant');
    expect($repository->get('default')?->disconnectedAt)->not->toBeNull()
        ->and($repository->get('default')?->lastError)->toBe('invalid_grant');

    $repository->store('default', storedTokens());
    expect($repository->get('default')?->disconnectedAt)->toBeNull()
        ->and($repository->get('default')?->lastError)->toBeNull();
});

it('forgets a connection', function (): void {
    $repository = app(TokenRepository::class);
    $repository->store('default', storedTokens());

    $repository->forget('default');

    expect($repository->get('default'))->toBeNull();
});
