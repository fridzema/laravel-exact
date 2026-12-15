<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Account;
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

/**
 * Read $rows until it ends or throws.
 *
 * @param  iterable<mixed>  $rows
 * @return array{yielded: list<mixed>, thrown: ?Throwable}
 */
function isolationDrain(iterable $rows): array
{
    $yielded = [];

    $thrown = thrownBy(function () use ($rows, &$yielded): void {
        foreach ($rows as $row) {
            $yielded[] = $row;
        }
    });

    return ['yielded' => $yielded, 'thrown' => $thrown];
}

it('yields a page before it refuses the continuation, and the refusal names no address', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']], '__next' => ISOLATION_API.'/beta/2/crm/Accounts?$skiptoken=x']])
        ->push(['d' => ['results' => [['ID' => 'z']]]]);

    ['yielded' => $yielded, 'thrown' => $thrown] = isolationDrain(Exact::connection()->lazy('beta/{division}/crm/Accounts'));
    $message = $thrown?->getMessage();

    expect($yielded)->toBe([['ID' => 'a'], ['ID' => 'b']])
        ->and($thrown)->toBeInstanceOf(ExactConfigurationException::class)
        ->and($message)->toBeString()
        ->and($message)->not->toContain('skiptoken')
        ->and($message)->not->toContain('start.exactonline')
        ->and($message)->not->toContain('/api/');
    Http::assertSentCount(1);
});

it('refuses a continuation to another host without naming it', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => 'https://evil.example/api/v1/1/crm/Accounts?$skiptoken=x']]);

    ['yielded' => $yielded, 'thrown' => $thrown] = isolationDrain(Exact::connection()->lazy('crm/Accounts'));
    $message = $thrown?->getMessage();

    expect($yielded)->toBe([['ID' => 'a']])
        ->and($thrown)->toBeInstanceOf(ExactConfigurationException::class)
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

    ['yielded' => $yielded, 'thrown' => $thrown] = isolationDrain(Exact::connection()->lazy('crm/Accounts'));

    expect($thrown?->getMessage())->toBe('Exact sent the same next-page link twice.')
        ->and($yielded)->toBe([['ID' => 'a'], ['ID' => 'b']]);
    Http::assertSentCount(2);
});

it('treats an explicit default https port as the configured host', function (): void {
    config()->set('exact.connections.default.base_url', 'https://start.exactonline.nl:443');
    Http::fake(['*' => Http::response('file')]);

    Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->downloadFile('https://start.exactonline.nl/docs/SysAttachment.aspx?_Division_=1'));

    Http::assertSentCount(1);
});

describe('wrapper writes stay in the connection division', function (): void {
    $guid = "crm/Accounts(guid'11111111-1111-1111-1111-111111111111')";

    $writes = [
        'post' => fn () => Exact::connection()->post('crm/Accounts', ['Name' => 'Example']),
        'put' => fn () => Exact::connection()->put($guid, ['Name' => 'Example']),
        'delete' => fn () => Exact::connection()->delete($guid),
        'beta post' => fn () => Exact::connection()->post('beta/{division}/crm/Accounts', ['Name' => 'Example']),
    ];

    $redirects = [
        'picqer()' => fn () => Exact::connection()->picqer()->setDivision(2),
        'call()' => fn () => Exact::connection()->call(fn (Connection $picqer) => $picqer->setDivision(2)),
        'model()' => fn () => Exact::connection()->model(Account::class)->connection()->setDivision(2),
    ];

    foreach ([[], [1, 2]] as $allowed) {
        foreach ($redirects as $redirect => $mutate) {
            foreach ($writes as $write => $send) {
                it('keeps '.$write.' in division 1 after '.$redirect.' moved the exposed client, allowed '.json_encode($allowed), function () use ($allowed, $mutate, $send): void {
                    config()->set('exact.connections.default.allowed_divisions', $allowed);
                    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);

                    $mutate();
                    $send();

                    Http::assertSent(fn (Request $request): bool => preg_match('#/api/v1/(beta/)?1/crm/Accounts#', $request->url()) === 1);
                });
            }
        }
    }

    it('keeps reads on the wrapper client in their own division', function (): void {
        config()->set('exact.connections.default.allowed_divisions', []);
        Http::fake(['*' => Http::response(['d' => ['results' => []]])]);

        Exact::connection()->picqer()->setDivision(2);
        Exact::connection()->get('crm/Accounts');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v1/1/crm/Accounts'));
    });

    it('reports a stale replacement on the wrapper client and keeps the lost pair off both clients', function (): void {
        app(TokenRepository::class)->store('default', new StoredTokens('old-access', 'old-refresh', CarbonImmutable::now()->addSeconds(5)));

        Http::fake([
            'https://start.exactonline.nl/api/oauth2/token' => function () {
                // A reconnect stores its pair while the replacement is on its way.
                app(TokenRepository::class)->store('default', new StoredTokens('late-access', 'late-refresh', CarbonImmutable::now()->addMinutes(10)));

                return Http::response(['access_token' => 'fresh-access', 'refresh_token' => 'fresh-refresh', 'expires_in' => '600']);
            },
            '*' => Http::response(['d' => ['results' => []]]),
        ]);
        $exposed = Exact::connection()->picqer();

        $outcome = null;

        try {
            Exact::connection()->post('crm/Accounts', ['Name' => 'Example']);
        } catch (ExactException $exception) {
            $outcome = $exception->outcome();
        }

        expect($outcome)->toBe(RequestOutcome::NotSent)
            ->and($exposed->getAccessToken())->not->toBe('fresh-access')
            ->and($exposed->getRefreshToken())->not->toBe('fresh-refresh')
            ->and(app(TokenRepository::class)->get('default')?->refreshToken)->toBe('late-refresh');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/crm/Accounts'));

        // Each client picks up the pair that won the race on its next use.
        Exact::connection()->call(fn (Connection $picqer): mixed => $picqer->get(ISOLATION_API.'/1/crm/Accounts'));
        Exact::connection()->post('crm/Accounts', ['Name' => 'Example']);

        $sent = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/crm/Accounts'));
        expect($sent)->toHaveCount(2);

        foreach ($sent as [$request]) {
            expect($request->header('Authorization'))->toBe(['Bearer late-access']);
        }

        Http::assertNotSent(fn (Request $request): bool => in_array('Bearer fresh-access', $request->header('Authorization'), true));
    });
});
