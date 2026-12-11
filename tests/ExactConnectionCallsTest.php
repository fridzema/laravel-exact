<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use GuzzleHttp\Client;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\SalesInvoice;

const API = 'https://start.exactonline.nl/api/v1';

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
});

it('returns a list for a collection with one result', function (): void {
    Http::fake([API.'/1/crm/Accounts*' => Http::response(['d' => ['results' => [['ID' => 'a', 'Name' => 'One']]]])]);

    expect(Exact::connection()->get('crm/Accounts'))->toBe([['ID' => 'a', 'Name' => 'One']]);
});

it('returns an empty list for an empty collection', function (): void {
    Http::fake([API.'/1/crm/Accounts*' => Http::response(['d' => ['results' => []]])]);

    expect(Exact::connection()->get('crm/Accounts'))->toBe([]);
});

it('returns one row for an entity', function (): void {
    Http::fake([API.'/1/crm/Accounts*' => Http::response(['d' => ['ID' => 'a', 'Name' => 'One']])]);

    expect(Exact::connection()->get("crm/Accounts(guid'a')"))->toBe(['ID' => 'a', 'Name' => 'One']);
});

it('sends the query and the division in the URL', function (): void {
    Http::fake(['*' => Http::response(['d' => ['results' => []]])]);

    Exact::connection()->division(7)->get('crm/Accounts', ['$select' => 'ID,Name', '$filter' => "Code eq '1'"]);

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), API.'/7/crm/Accounts?')
            && $query === ['$select' => 'ID,Name', '$filter' => "Code eq '1'"]
            && $request->hasHeader('Authorization', 'Bearer access');
    });
});

it('calls current/ paths without a division', function (): void {
    config()->set('exact.connections.default.division', null);
    Http::fake([API.'/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 9]]]])]);

    expect(Exact::connection()->get('current/Me'))->toBe([['CurrentDivision' => 9]]);
});

it('pages through __next', function (): void {
    $next = API."/1/crm/Accounts?\$skiptoken=guid'b'";
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'c']]]]);

    $rows = iterator_to_array(Exact::connection()->lazy('crm/Accounts', ['$select' => 'ID']), false);

    expect($rows)->toBe([['ID' => 'a'], ['ID' => 'b'], ['ID' => 'c']]);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === $next);
});

it('keeps every row when the pages are collected with their keys', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a'], ['ID' => 'b']], '__next' => API.'/1/crm/Accounts?$skiptoken=2']])
        ->push(['d' => ['results' => [['ID' => 'c']], '__next' => API.'/1/crm/Accounts?$skiptoken=3']])
        ->push(['d' => ['results' => [['ID' => 'd'], ['ID' => 'e']]]]);

    expect(iterator_to_array(Exact::connection()->lazy('crm/Accounts')))
        ->toBe([['ID' => 'a'], ['ID' => 'b'], ['ID' => 'c'], ['ID' => 'd'], ['ID' => 'e']]);
});

it('ends paging on a 204 even though picqer still holds the earlier link', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => API.'/1/crm/Accounts?$skiptoken=2']])
        ->push('', 204);

    expect(iterator_to_array(Exact::connection()->lazy('crm/Accounts')))->toBe([['ID' => 'a']]);
    Http::assertSentCount(2);
});

it('ends paging on an empty collection', function (): void {
    Http::fake([API.'/1/crm/Accounts*' => Http::response(['d' => ['results' => []]])]);

    expect(iterator_to_array(Exact::connection()->lazy('crm/Accounts')))->toBe([]);
});

it('refuses a page that is not a collection', function (): void {
    Http::fake([API.'/1/crm/Accounts*' => Http::response(['d' => ['ID' => 'a', 'Name' => 'One']])]);

    expect(fn () => iterator_to_array(Exact::connection()->lazy('crm/Accounts')))
        ->toThrow(ExactTransportException::class, 'Exact answered a page request with something other than a collection.');
});

it('stops when Exact repeats a next-page link', function (): void {
    $next = API.'/1/crm/Accounts?$skiptoken=2';
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'b']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'c']]]]);

    expect(fn () => iterator_to_array(Exact::connection()->lazy('crm/Accounts')))
        ->toThrow(ExactTransportException::class, 'Exact sent the same next-page link twice.');
    Http::assertSentCount(2);
});

it('refuses a next-page link to another host or a division that is not allowed', function (string $next): void {
    config()->set('exact.connections.default.allowed_divisions', [1]);
    Http::fakeSequence()
        ->push(['d' => ['results' => [['ID' => 'a']], '__next' => $next]])
        ->push(['d' => ['results' => [['ID' => 'b']]]]);

    expect(fn () => iterator_to_array(Exact::connection()->lazy('crm/Accounts')))
        ->toThrow(ExactConfigurationException::class);
    Http::assertSentCount(1);
})->with([
    'other division' => API.'/2/crm/Accounts?$skiptoken=2',
    'other host' => 'https://evil.example/api/v1/1/crm/Accounts?$skiptoken=2',
]);

it('sends JSON bodies on post and put and returns the row', function (): void {
    Http::fake([
        API.'/1/crm/Accounts' => Http::response(['d' => ['ID' => 'new', 'Name' => 'Acme']], 201),
        API."/1/crm/Accounts(guid'new')" => Http::response('', 204),
    ]);
    $exact = Exact::connection();

    expect($exact->post('crm/Accounts', ['Name' => 'Acme']))->toBe(['ID' => 'new', 'Name' => 'Acme'])
        ->and($exact->put("crm/Accounts(guid'new')", ['Name' => 'Acme BV']))->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === API.'/1/crm/Accounts' && $request->body() === '{"Name":"Acme"}');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->body() === '{"Name":"Acme BV"}');
});

it('deletes', function (): void {
    Http::fake(['*' => Http::response('', 204)]);

    Exact::connection()->delete("crm/Accounts(guid'a')");

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === API."/1/crm/Accounts(guid'a')");
});

it('returns a picqer model bound to the connection', function (): void {
    $model = Exact::connection()->division(3)->model(SalesInvoice::class);

    expect($model)->toBeInstanceOf(SalesInvoice::class)
        ->and($model->connection()->getDivision())->toBe(3);
});

it('refuses picqer access without a division', function (): void {
    config()->set('exact.connections.default.division', null);

    expect(fn () => Exact::connection()->picqer())->toThrow(ExactConfigurationException::class);
});

it('never lets picqer sleep and applies the configured timeout', function (): void {
    config()->set('exact.timeout', 12);
    $picqer = Exact::connection()->picqer();

    $wait = new ReflectionProperty(Connection::class, 'waitOnMinutelyRateLimitHit');
    $client = (new ReflectionProperty(Connection::class, 'client'))->getValue($picqer);

    expect($wait->getValue($picqer))->toBeFalse()
        ->and($client)->toBeInstanceOf(Client::class)
        ->and($client->getConfig('timeout'))->toBe(12);
});

arch('src never exits, sleeps or sends headers')
    ->expect('Fridzema\Exact')
    ->not->toUse(['exit', 'die', 'sleep', 'usleep', 'header']);

it('never calls picqer connect or redirectForAuthorization', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../src'));

    foreach ($files as $file) {
        if ($file->isFile()) {
            $code = (string) file_get_contents($file->getPathname());
            expect($code)->not->toContain('->connect(')
                ->and($code)->not->toContain('redirectForAuthorization');
        }
    }
});
