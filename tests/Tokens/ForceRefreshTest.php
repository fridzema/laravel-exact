<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRecovery;
use Fridzema\Exact\Tokens\TokenRefresher;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function forceStore(int $secondsLeft = 600, string $refresh = 'refresh'): void
{
    app(TokenRepository::class)->store('default', new StoredTokens('access', $refresh, CarbonImmutable::now()->addSeconds($secondsLeft)));
}

function forceFake(): void
{
    Http::fake([
        'https://start.exactonline.nl/api/oauth2/token' => Http::response(['access_token' => 'next-access', 'refresh_token' => 'next-refresh', 'expires_in' => '600']),
        'https://start.exactonline.nl/api/v1/1/crm/Accounts*' => Http::response(['d' => ['results' => []]]),
    ]);
}

function forceTokenRequests(): int
{
    return collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'oauth2/token'))->count();
}

// The clock is not moved back: picqer decides "expired" with PHP's native time(), so a
// stored pair must also be unexpired on the real clock. Tests only travel forward.
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::now()->startOfSecond());
});

it('keeps the floor at 570 seconds', function (): void {
    expect(TokenRefresher::MIN_SECONDS_BETWEEN_PAIRS)->toBe(570);
});

it('does not force a refresh right after a pair was stored', function (): void {
    forceStore();
    forceFake();

    expect(Exact::connection()->refresh(force: true))->toBeFalse();

    Http::assertNothingSent();
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('refresh');
});

it('forces a refresh only strictly after 570 seconds', function (int $age, bool $refreshes): void {
    forceStore();
    forceFake();
    $this->travel($age)->seconds();

    expect(Exact::connection()->refresh(force: true))->toBe($refreshes)
        ->and(forceTokenRequests())->toBe($refreshes ? 1 : 0);
})->with([
    'at 569 seconds' => [569, false],
    'at 570 seconds' => [570, false],
    'at 571 seconds' => [571, true],
]);

it('declines early forcing when the stored lifetime is unknown', function (): void {
    forceStore(3600);
    forceFake();
    $this->travel(2000)->seconds();

    expect(Exact::connection()->refresh(force: true))->toBeFalse();

    Http::assertNothingSent();
});

it('ignores audit dates that are missing or in the future', function (): void {
    forceStore();
    forceFake();
    ExactConnectionRecord::query()->where('connection', 'default')->update([
        'refreshed_at' => CarbonImmutable::now()->addDay(),
        'connected_at' => null,
    ]);

    expect(Exact::connection()->refresh(force: true))->toBeFalse();
    Http::assertNothingSent();

    $this->travel(571)->seconds();

    expect(Exact::connection()->refresh(force: true))->toBeTrue();
});

it('refreshes an expired pair although it was saved just now', function (): void {
    forceStore(-5);
    forceFake();
    ExactConnectionRecord::query()->where('connection', 'default')->update(['refreshed_at' => CarbonImmutable::now()]);

    expect(Exact::connection()->refresh(force: true))->toBeTrue();

    expect(forceTokenRequests())->toBe(1);
});

it('keeps the original expiry of a recovered pair when deciding', function (): void {
    forceStore(5, 'old-refresh');
    forceFake();
    (new TokenRecovery(app(TokenRepository::class)))->remember('default', 'old-refresh', new StoredTokens('kept-access', 'kept-refresh', CarbonImmutable::now()->addSeconds(600)));

    expect(Exact::connection()->refresh(force: true))->toBeFalse();

    Http::assertNothingSent();
    expect(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('kept-refresh');

    $this->travel(571)->seconds();

    expect(Exact::connection()->refresh(force: true))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'oauth2/token') && $request['refresh_token'] === 'kept-refresh');
});

it('does not leave a suppressed force pending for the next request', function (): void {
    forceStore();
    forceFake();

    expect(Exact::connection()->refresh(force: true))->toBeFalse();

    Exact::connection()->get('crm/Accounts');

    expect(forceTokenRequests())->toBe(0);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'crm/Accounts') && ($request->header('Authorization')[0] ?? null) === 'Bearer access');
});
