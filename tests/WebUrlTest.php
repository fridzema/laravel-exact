<?php

declare(strict_types=1);

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Facades\Exact;

const INVOICE_ID = '7b22beaa-ece7-4f87-84fe-d021c0506dc3';

it('links a sales invoice or credit note to its page in Exact', function (): void {
    expect(Exact::connection()->salesInvoiceUrl(INVOICE_ID))
        ->toBe('https://start.exactonline.nl/docs/SlsEntrySalesInvoice.aspx?_Division_=1&EntryID='.INVOICE_ID);
});

it('uses the connection base URL and the division it points at', function (): void {
    config()->set('exact.connections.default.base_url', 'https://start.exactonline.be/');

    expect(Exact::connection()->division(7)->salesInvoiceUrl(strtoupper(INVOICE_ID)))
        ->toBe('https://start.exactonline.be/docs/SlsEntrySalesInvoice.aspx?_Division_=7&EntryID='.strtoupper(INVOICE_ID));
});

it('links another page of Exact with its own query', function (): void {
    expect(Exact::connection()->webUrl('XMLUploadBg.aspx', ['Topic' => 'Layouts & more']))
        ->toBe('https://start.exactonline.nl/docs/XMLUploadBg.aspx?_Division_=1&Topic=Layouts%20%26%20more');
});

it('refuses an id that is not a GUID', function (string $id): void {
    Exact::connection()->salesInvoiceUrl($id);
})->with(['26700007', INVOICE_ID.'&x=1', '', INVOICE_ID."\n"])->throws(InvalidArgumentException::class);

it('refuses a page name that could leave the docs folder', function (string $page): void {
    Exact::connection()->webUrl($page);
})->with(['../api/v1/Me', 'https://evil.test/x.aspx', 'Sls.aspx?x=1', 'Page', "Foo.aspx\n"])->throws(InvalidArgumentException::class);

it('refuses a query key that would override the division', function (string $key): void {
    Exact::connection()->webUrl('XMLUploadBg.aspx', [$key => 3]);
})->with(['_division_', '_Division_'])->throws(InvalidArgumentException::class, "The division of a web link is the connection's own.");

it('needs a division', function (): void {
    config()->set('exact.connections.default.division', null);

    Exact::connection()->salesInvoiceUrl(INVOICE_ID);
})->throws(ExactConfigurationException::class);
