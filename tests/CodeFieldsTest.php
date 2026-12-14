<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
});

it('trims the padding Exact puts after a code, and leaves other text alone', function (): void {
    Http::fake(['*' => Http::response(['d' => ['results' => [[
        'Code' => '20 ',
        'VATCode' => '2  ',
        'ItemCode' => 'AWF-DESIGN ',
        'Description' => 'BTW 0%  ',
        'Percentage' => 0,
        'Journal' => null,
    ]]]])]);

    expect(Exact::connection()->get('vat/VATCodes'))->toBe([[
        'Code' => '20',
        'VATCode' => '2',
        'ItemCode' => 'AWF-DESIGN',
        'Description' => 'BTW 0%  ',
        'Percentage' => 0,
        'Journal' => null,
    ]]);
});

it('trims codes in expanded rows', function (): void {
    Http::fake(['*' => Http::response(['d' => [
        'InvoiceID' => 'a',
        'SalesInvoiceLines' => ['results' => [['VATCode' => '20 ', 'Description' => 'Line ']]],
    ]])]);

    expect(Exact::connection()->get("salesinvoice/SalesInvoices(guid'a')", ['$expand' => 'SalesInvoiceLines']))->toBe([
        'InvoiceID' => 'a',
        'SalesInvoiceLines' => ['results' => [['VATCode' => '20', 'Description' => 'Line ']]],
    ]);
});

it('trims codes while paging and in the row a post returns', function (): void {
    Http::fakeSequence()
        ->push(['d' => ['results' => [['Code' => '1  ']]]])
        ->push(['d' => ['Code' => '2  ']], 201);

    expect(iterator_to_array(Exact::connection()->lazy('vat/VATCodes'), false))->toBe([['Code' => '1']])
        ->and(Exact::connection()->post('salesinvoice/SalesInvoices', ['Journal' => '70']))->toBe(['Code' => '2']);
});

it('returns codes as Exact sent them when trim_codes is off', function (): void {
    config()->set('exact.trim_codes', false);
    Http::fake(['*' => Http::response(['d' => ['results' => [['VATCode' => '20 ']]]])]);

    expect(Exact::connection()->get('vat/VATCodes'))->toBe([['VATCode' => '20 ']]);
});
