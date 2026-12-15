<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Models\Casts\UtcDateTime;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Fridzema\Exact\Tokens\EloquentTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->originalZone = date_default_timezone_get();
    $this->originalNow = CarbonImmutable::getTestNow();
});

afterEach(function (): void {
    date_default_timezone_set($this->originalZone);
    CarbonImmutable::setTestNow($this->originalNow);
});

it('keeps the expiry instant in any application timezone', function (string $timezone, string $utcNow): void {
    date_default_timezone_set($timezone);
    CarbonImmutable::setTestNow(CarbonImmutable::parse($utcNow, 'UTC'));
    // UTC, exactly as TokenRefresher::persist() builds it from picqer's timestamp
    $expires = CarbonImmutable::createFromTimestamp(CarbonImmutable::now()->getTimestamp() + 600);

    app(TokenRepository::class)->store('default', new StoredTokens('a', 'r', $expires));

    expect(app(TokenRepository::class)->get('default')?->expiresAt->getTimestamp())->toBe($expires->getTimestamp())
        ->and(DB::table('exact_connections')->value('expires_at'))->toBe($expires->utc()->format('Y-m-d H:i:s'));
})->with([
    'amsterdam' => ['Europe/Amsterdam', '2026-12-14 12:00:00'],
    'sao paulo' => ['America/Sao_Paulo', '2026-12-14 12:00:00'],
    'spring forward' => ['Europe/Amsterdam', '2026-03-29 00:55:00'],
    'fall back' => ['Europe/Amsterdam', '2026-10-25 00:55:00'],
]);

it('reuses a token refreshed in a non-UTC application', function (): void {
    date_default_timezone_set('Europe/Amsterdam');
    Http::fake([
        'https://start.exactonline.nl/api/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => '600']),
        'https://start.exactonline.nl/api/v1/1/crm/Accounts*' => Http::response(['d' => ['results' => []]]),
    ]);
    app(TokenRepository::class)->store('default', new StoredTokens('old', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));

    Exact::connection()->get('crm/Accounts');
    Exact::connection()->get('crm/Accounts');

    Http::assertSentCount(3); // one refresh, two reads
});

it('stamps disconnected_at in UTC', function (): void {
    date_default_timezone_set('America/Sao_Paulo');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC'));
    $repository = app(TokenRepository::class);
    $repository->store('default', new StoredTokens('a', 'r', CarbonImmutable::now()->addSeconds(600)));

    $repository->markDisconnected('default', 'boom');

    expect(DB::table('exact_connections')->value('disconnected_at'))->toBe('2026-12-14 12:00:00')
        ->and($repository->get('default')?->disconnectedAt?->getTimestamp())->toBe(CarbonImmutable::now()->getTimestamp());
});

it('reads raw alpha.3 rows as UTC wall clock and tolerates null dates', function (string $raw): void {
    date_default_timezone_set('Europe/Amsterdam');
    DB::table('exact_connections')->insert([
        'name' => 'legacy',
        'access_token' => encrypt('a', false),
        'refresh_token' => encrypt('r', false),
        'expires_at' => $raw,
        'connected_at' => null,
        'refreshed_at' => null,
        'disconnected_at' => null,
    ]);

    $tokens = (new EloquentTokenRepository)->get('legacy');

    expect($tokens?->expiresAt->format('Y-m-d H:i:s'))->toBe($raw)
        ->and($tokens?->expiresAt->getTimezone()->getName())->toBe('UTC')
        ->and($tokens?->expiresAt->getTimestamp())->toBe(CarbonImmutable::parse($raw, 'UTC')->getTimestamp())
        ->and($tokens?->connectedAt)->toBeNull()
        ->and($tokens?->refreshedAt)->toBeNull()
        ->and($tokens?->disconnectedAt)->toBeNull();
})->with([
    'local authorization expiry' => ['2026-12-14 13:10:00'],
    'refresh expiry in utc' => ['2026-12-14 12:10:00'],
    'first 02:30 of the repeated hour' => ['2026-10-25 02:30:00'],
    'second 02:30 of the repeated hour' => ['2026-10-25 03:30:00'],
]);

it('round-trips both instants of the repeated DST hour for new records', function (int $epoch): void {
    date_default_timezone_set('Europe/Amsterdam');
    $instant = CarbonImmutable::createFromTimestamp($epoch, 'Europe/Amsterdam');
    $record = new ExactConnectionRecord(['name' => 'dst']);
    $record->access_token = 'a';
    $record->refresh_token = 'r';
    $record->expires_at = $instant;
    $record->connected_at = $instant;
    $record->refreshed_at = $instant;
    $record->disconnected_at = $instant;
    $record->save();

    $fresh = ExactConnectionRecord::query()->where('name', 'dst')->firstOrFail();

    expect($fresh->expires_at?->getTimestamp())->toBe($epoch)
        ->and($fresh->connected_at?->getTimestamp())->toBe($epoch)
        ->and($fresh->refreshed_at?->getTimestamp())->toBe($epoch)
        ->and($fresh->disconnected_at?->getTimestamp())->toBe($epoch);
})->with([
    'first pass (CEST)' => [1792888200], // 2026-10-25 00:30 UTC = 02:30 CEST
    'second pass (CET)' => [1792891800], // 2026-10-25 01:30 UTC = 02:30 CET
]);

it('reads stored instants with fractions or an explicit offset', function (string $raw, string $utc): void {
    date_default_timezone_set('Europe/Amsterdam');
    DB::table('exact_connections')->insert([
        'name' => 'raw',
        'access_token' => encrypt('a', false),
        'refresh_token' => encrypt('r', false),
        'expires_at' => $raw,
    ]);

    $tokens = (new EloquentTokenRepository)->get('raw');

    expect($tokens?->expiresAt->getTimestamp())->toBe(CarbonImmutable::parse($utc, 'UTC')->getTimestamp())
        ->and($tokens?->expiresAt->getTimezone()->getName())->toBe('UTC');
})->with([
    'sql server milliseconds' => ['2026-12-14 12:00:00.000', '2026-12-14 12:00:00'],
    'microseconds' => ['2026-12-14 12:00:00.250000', '2026-12-14 12:00:00'],
    'explicit offset' => ['2026-12-14 13:00:00+01:00', '2026-12-14 12:00:00'],
    'explicit utc offset' => ['2026-12-14 12:00:00+00:00', '2026-12-14 12:00:00'],
]);

it('writes and reads instants in the date format of the token connection', function (): void {
    date_default_timezone_set('Europe/Amsterdam');
    $record = new ExactConnectionRecord(['name' => 'sqlsrv']);
    $record->setDateFormat('Y-m-d H:i:s.v'); // SqlServerGrammar::getDateFormat()
    $record->expires_at = CarbonImmutable::parse('2026-12-14 13:00:00', 'Europe/Amsterdam');

    expect($record->getAttributes()['expires_at'])->toBe('2026-12-14 12:00:00.000')
        ->and($record->expires_at?->getTimestamp())->toBe(CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC')->getTimestamp())
        ->and($record->expires_at?->getTimezone()->getName())->toBe('UTC');
});

it('leaves a mutable date it stores untouched', function (): void {
    $mutable = Carbon\Carbon::parse('2026-12-14 13:00:00', 'Europe/Amsterdam');
    $record = new ExactConnectionRecord(['name' => 'mutable']);

    $record->expires_at = $mutable;

    expect($mutable->getTimezone()->getName())->toBe('Europe/Amsterdam')
        ->and($mutable->format('Y-m-d H:i:s'))->toBe('2026-12-14 13:00:00')
        ->and($record->getAttributes()['expires_at'])->toBe('2026-12-14 12:00:00');
});

it('rejects a raw date that is not a string', function (): void {
    expect(fn () => (new UtcDateTime)->get(new ExactConnectionRecord, 'refreshed_at', 1_700_000_000, []))
        ->toThrow(UnexpectedValueException::class);
});
