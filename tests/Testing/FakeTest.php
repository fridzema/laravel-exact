<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\ExactRejectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Testing\ExactResponse;
use Fridzema\Exact\Tokens\InMemoryTokenRepository;
use Illuminate\Support\Facades\Http;

it('lets an app test Exact code with Exact::fake and Http::fake only', function (): void {
    config()->set('exact.connections.default', []);
    Exact::fake();
    Http::fake(['*/crm/Accounts*' => ExactResponse::results([['ID' => 'a', 'Name' => 'One']])]);

    expect(Exact::connection()->get('crm/Accounts'))->toBe([['ID' => 'a', 'Name' => 'One']]);
    Http::assertSentCount(1);
});

it('fakes several connections and keeps a configured division', function (): void {
    config()->set('exact.connections.second', ['division' => 9]);
    Exact::fake(['default', 'second']);
    Http::fake(['*' => ExactResponse::single(['ID' => 'x'])]);

    expect(Exact::connection('second')->divisionNumber())->toBe(9)
        ->and(Exact::connection('second')->get("crm/Accounts(guid'x')"))->toBe(['ID' => 'x']);
});

it('pages fake results', function (): void {
    Exact::fake();
    Http::fakeSequence()
        ->push(...ExactResponse::page([['ID' => 'a']], next: 'https://start.exactonline.nl/api/v1/1/crm/Accounts?$skiptoken=1'))
        ->push(...ExactResponse::page([['ID' => 'b']]));

    expect(iterator_to_array(Exact::connection()->lazy('crm/Accounts'), false))->toBe([['ID' => 'a'], ['ID' => 'b']]);
});

it('builds an error response that maps to ExactRejectedException', function (): void {
    Exact::fake();
    Http::fake(['*' => ExactResponse::error('Verplicht: Artikelgroep')]);

    expect(fn () => Exact::connection()->post('logistics/Items', ['Code' => 'X']))
        ->toThrow(ExactRejectedException::class, 'Verplicht: Artikelgroep');
});

it('builds a 500 error response that maps a write to ExactTransportException with the message', function (): void {
    Exact::fake();
    Http::fake(['*' => ExactResponse::error('Verplicht: Artikelgroep', 500)]);

    try {
        Exact::connection()->post('logistics/Items', ['Code' => 'X']);
        $this->fail('Expected a transport exception.');
    } catch (ExactTransportException $exception) {
        expect($exception->exactMessage)->toBe('Verplicht: Artikelgroep');
    }
});

it('builds a rate-limited response that maps to ExactRateLimitedException', function (): void {
    Exact::fake();
    $reset = CarbonImmutable::now()->addSeconds(30)->startOfSecond();
    Http::fake(['*' => ExactResponse::rateLimited($reset)]);

    try {
        Exact::connection()->get('crm/Accounts');
        $this->fail('Expected a rate-limit exception.');
    } catch (ExactRateLimitedException $exception) {
        expect($exception->limit)->toBe('minutely')
            ->and($exception->retryAt->equalTo($reset))->toBeTrue();
    }
});

it('does not create a record when a connection it does not hold is marked disconnected', function (): void {
    $tokens = new InMemoryTokenRepository;

    $tokens->markDisconnected('unknown', 'invalid_grant');

    expect($tokens->get('unknown'))->toBeNull();
});
