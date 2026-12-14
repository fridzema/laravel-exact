<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Connection;

const ISOLATION_API = 'https://start.exactonline.nl/api/v1';

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
    config()->set('exact.connections.default.allowed_divisions', [1]);
});

it('refuses a path that climbs out of the allowed division before sending', function (): void {
    Http::fake();

    expect(fn () => Exact::connection()->get('../999/salesinvoice/SalesInvoices'))
        ->toThrow(ExactConfigurationException::class);
    Http::assertNothingSent();
});

it('refuses encoded separators and conflicting divisions from a raw picqer call', function (string $path): void {
    Http::fake();

    expect(fn () => Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->get($path)))
        ->toThrow(ExactConfigurationException::class);
    Http::assertNothingSent();
})->with([
    'encoded dots' => [ISOLATION_API.'/1/%2e%2e/999/x'],
    'encoded slash' => [ISOLATION_API.'/1%2F999/x'],
    'division parameter' => [ISOLATION_API.'/1/crm/Accounts?_Division_=999'],
]);

it('refuses an address picqer cannot place under a restricted allow-list', function (): void {
    Http::fake();

    expect(fn () => Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile('https://start.exactonline.nl/docs/Unknown.aspx?_Division_=1')))
        ->toThrow(ExactConfigurationException::class, 'names no division');
    Http::assertNothingSent();
});

it('allows a file address that names an allowed division, however the parameter is written', function (): void {
    Http::fake(['*' => Http::response('file')]);

    Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile('https://start.exactonline.nl/docs/SysAttachment.aspx?ID=a&_division_=1'));

    Http::assertSentCount(1);
});

it('refuses a file address that hides a second division', function (): void {
    Http::fake();

    expect(fn () => Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile('https://start.exactonline.nl/docs/SysAttachment.aspx?_Division_=1&.Division.=2')))
        ->toThrow(ExactConfigurationException::class, 'conflicting divisions');
    Http::assertNothingSent();
});

it('follows a continuation inside the allowed division', function (): void {
    $next = ISOLATION_API.'/beta/1/crm/Accounts?$skiptoken=x';
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'c']]]]);

    $rows = iterator_to_array(Exact::connection()->lazy('beta/{division}/crm/Accounts'), false);

    expect($rows)->toBe([['ID' => 'a'], ['ID' => 'b'], ['ID' => 'c']]);
    Http::assertSent(fn (Request $request): bool => $request->url() === $next);
});

it('yields a page before it refuses the continuation, and the refusal names no address', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']], '__next' => ISOLATION_API.'/beta/2/crm/Accounts?$skiptoken=x']])
        ->push(['d' => ['results' => [['ID' => 'z']]]]);

    $yielded = [];
    $message = null;

    try {
        foreach (Exact::connection()->lazy('beta/{division}/crm/Accounts') as $row) {
            $yielded[] = $row;
        }
    } catch (ExactConfigurationException $exception) {
        $message = $exception->getMessage();
    }

    expect($yielded)->toBe([['ID' => 'a'], ['ID' => 'b']])
        ->and($message)->toBeString()
        ->and($message)->not->toContain('skiptoken')
        ->and($message)->not->toContain('start.exactonline')
        ->and($message)->not->toContain('/api/');
    Http::assertSentCount(1);
});

it('refuses a continuation to another host without naming it', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => 'https://evil.example/api/v1/1/crm/Accounts?$skiptoken=x']]);

    $yielded = [];
    $message = null;

    try {
        foreach (Exact::connection()->lazy('crm/Accounts') as $row) {
            $yielded[] = $row;
        }
    } catch (ExactConfigurationException $exception) {
        $message = $exception->getMessage();
    }

    expect($yielded)->toBe([['ID' => 'a']])
        ->and($message)->toBeString()
        ->and($message)->not->toContain('evil.example');
});

it('refuses a continuation that climbs out of the division', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => ISOLATION_API.'/1/../2/crm/Accounts?$skiptoken=x']]);

    expect(fn () => iterator_to_array(Exact::connection()->lazy('crm/Accounts')))
        ->toThrow(ExactConfigurationException::class);
    Http::assertSentCount(1);
});

it('still stops a repeated continuation after yielding the page that carried it', function (): void {
    $next = ISOLATION_API.'/1/crm/Accounts?$skiptoken=2';
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'b']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'c']]]]);

    $yielded = [];

    try {
        foreach (Exact::connection()->lazy('crm/Accounts') as $row) {
            $yielded[] = $row;
        }
    } catch (Throwable $exception) {
        expect($exception->getMessage())->toBe('Exact sent the same next-page link twice.');
    }

    expect($yielded)->toBe([['ID' => 'a'], ['ID' => 'b']]);
    Http::assertSentCount(2);
});

it('treats an explicit default https port as the configured host', function (): void {
    config()->set('exact.connections.default.base_url', 'https://start.exactonline.nl:443');
    Http::fake(['*' => Http::response('file')]);

    Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile('https://start.exactonline.nl/docs/SysAttachment.aspx?_Division_=1'));

    Http::assertSentCount(1);
});
