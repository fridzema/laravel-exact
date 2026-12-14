<?php

declare(strict_types=1);

use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Http\Endpoint;
use Fridzema\Exact\Http\EndpointKind;
use Fridzema\Exact\Http\PicqerClientFactory;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\Me;
use Picqer\Financials\Exact\SalesInvoice;
use Picqer\Financials\Exact\SystemUser;

const ENDPOINT_BASE = 'https://start.exactonline.nl';

it('classifies an address', function (string $address, EndpointKind $kind, ?int $division): void {
    $endpoint = Endpoint::parse(new Uri(ENDPOINT_BASE.$address));

    expect($endpoint->kind)->toBe($kind)
        ->and($endpoint->division)->toBe($division);
})->with([
    'token' => ['/api/oauth2/token', EndpointKind::Token, null],
    'current user' => ['/api/v1/current/Me', EndpointKind::User, null],
    'system users' => ['/api/v1/system/Users', EndpointKind::User, null],
    'one system user' => ["/api/v1/system/Users(guid'a')", EndpointKind::User, null],
    'system users path' => ['/api/v1/system/Users/x', EndpointKind::User, null],
    'rest' => ['/api/v1/1/crm/Accounts', EndpointKind::Rest, 1],
    'rest without a resource' => ['/api/v1/12', EndpointKind::Rest, 12],
    'rest, nine digits' => ['/api/v1/123456789/crm/Accounts', EndpointKind::Rest, 123456789],
    'rest, ten digits' => ['/api/v1/1234567890/crm/Accounts', EndpointKind::Other, null],
    'beta' => ['/api/v1/beta/7/crm/Accounts', EndpointKind::Beta, 7],
    'beta without a division' => ['/api/v1/beta/crm/Accounts', EndpointKind::Other, null],
    'xml download' => ['/docs/XMLDownload.aspx?Topic=Items&_Division_=5', EndpointKind::Legacy, 5],
    'xml upload' => ['/docs/XMLUpload.aspx?Topic=Items&_division_=5', EndpointKind::Legacy, 5],
    'attachment' => ['/docs/SysAttachment.aspx?ID=abc&_Division_=3', EndpointKind::Legacy, 3],
    'equivalent duplicates' => ['/docs/XMLDownload.aspx?_Division_=5&.Division.=5&%5Fdivision%5F=05', EndpointKind::Legacy, 5],
    'legacy without a division' => ['/docs/SysAttachment.aspx?ID=abc', EndpointKind::Other, null],
    'unknown path with a division' => ['/docs/Other.aspx?_Division_=5', EndpointKind::Other, null],
    'unknown path with a conflicting division' => ['/docs/Other.aspx?_Division_=5&_Division_=6', EndpointKind::Other, null],
    'unknown api path' => ['/api/v2/1/crm/Accounts', EndpointKind::Other, null],
    'legitimate encoded OData argument' => ["/api/v1/1/crm/Accounts?\$filter=Name%20eq%20'A%2FB'", EndpointKind::Rest, 1],
    'division parameter equal to the path' => ['/api/v1/1/crm/Accounts?_Division_=1', EndpointKind::Rest, 1],
    'default https port' => [':443/api/v1/1/crm/Accounts', EndpointKind::Rest, 1],
]);

it('refuses an address that could name another destination', function (string $address, string $message): void {
    expect(fn () => Endpoint::parse(new Uri(ENDPOINT_BASE.$address)))
        ->toThrow(ExactConfigurationException::class, $message);
})->with([
    'dot segments' => ['/api/v1/1/../999/x', 'dot segments or encoded separators'],
    'encoded dot segments' => ['/api/v1/1/%2e%2e/999/x', 'dot segments or encoded separators'],
    'mixed case encoded dots' => ['/api/v1/1/.%2E/x', 'dot segments or encoded separators'],
    'dot segments after current' => ['/api/v1/current/../999/x', 'dot segments or encoded separators'],
    'encoded slash' => ['/api/v1/1%2F999/x', 'dot segments or encoded separators'],
    'lower case encoded slash' => ['/api/v1/1%2f999/x', 'dot segments or encoded separators'],
    'backslash' => ['/api/v1/1\\x', 'dot segments or encoded separators'],
    'encoded backslash' => ['/api/v1/1%5Cx', 'dot segments or encoded separators'],
    'single dot segment' => ['/api/v1/1/./crm/Accounts', 'dot segments or encoded separators'],
    'trailing dot segments' => ['/api/v1/1/..', 'dot segments or encoded separators'],
    'two divisions' => ['/docs/SysAttachment.aspx?_DIVISION_=1&_Division_=2', 'conflicting divisions'],
    'two divisions, mangled name' => ['/docs/SysAttachment.aspx?_Division_=1&.Division.=999', 'conflicting divisions'],
    'two divisions, encoded name' => ['/docs/XMLDownload.aspx?_Division_=1&%5FDivision%5F=2', 'conflicting divisions'],
    'a division that is not a number' => ['/docs/XMLDownload.aspx?_Division_=abc', 'conflicting divisions'],
    'an empty division' => ['/docs/XMLDownload.aspx?_Division_=', 'conflicting divisions'],
    'a division with a trailing newline' => ['/docs/XMLDownload.aspx?_Division_=1%0A', 'conflicting divisions'],
    'path and query disagree' => ['/api/v1/1/crm/Accounts?_Division_=2', 'conflicting divisions'],
    'beta path and query disagree' => ['/api/v1/beta/1/crm/Accounts?.division.=2', 'conflicting divisions'],
]);

it('keeps the address out of a refusal', function (): void {
    try {
        Endpoint::parse(new Uri(ENDPOINT_BASE.'/api/v1/1/../secret-999/x?skiptoken=abc'));
    } catch (ExactConfigurationException $exception) {
        expect($exception->getMessage())->not->toContain('secret')
            ->and($exception->getMessage())->not->toContain('skiptoken')
            ->and($exception->getMessage())->not->toContain('start.exactonline');

        return;
    }

    $this->fail('The address was accepted.');
});

describe('the routes picqer builds', function (): void {
    /**
     * Every request picqer sends for its own endpoints, caught before it leaves.
     *
     * @return list<Request>
     */
    function endpointSent(callable $run): array
    {
        Http::fake([
            '*/api/oauth2/token' => Http::response(['access_token' => 'n', 'refresh_token' => 'n', 'expires_in' => 600]),
            '*' => Http::response(['d' => ['results' => []]]),
        ]);

        $connection = new Connection;
        $connection->setBaseUrl(ENDPOINT_BASE);
        $connection->setAccessToken('t');
        $connection->setRefreshToken('r');
        $connection->setTokenExpires(time() + 600);
        $connection->setDivision(7);
        $connection->setClient((new PicqerClientFactory)->make(static function (): void {}));

        try {
            $run($connection);
        } catch (Throwable) {
            // Only the requests matter here, not how picqer reads the fake answers.
        }

        return array_map(static fn (array $pair): Request => $pair[0], Http::recorded()->all());
    }

    it('classifies model requests', function (): void {
        $sent = endpointSent(fn (Connection $connection): mixed => (new SalesInvoice($connection))->get());

        $endpoint = Endpoint::parse(new Uri($sent[0]->url()));

        expect($endpoint->kind)->toBe(EndpointKind::Rest)
            ->and($endpoint->division)->toBe(7);
    });

    it('classifies current/Me', function (): void {
        $sent = endpointSent(fn (Connection $connection): mixed => (new Me($connection))->get());

        expect(Endpoint::parse(new Uri($sent[0]->url()))->kind)->toBe(EndpointKind::User);
    });

    it('classifies system/Users', function (): void {
        $sent = endpointSent(fn (Connection $connection): mixed => (new SystemUser($connection))->get());

        $endpoint = Endpoint::parse(new Uri($sent[0]->url()));

        expect($endpoint->kind)->toBe(EndpointKind::User)
            ->and($endpoint->division)->toBeNull();
    });

    it('classifies beta endpoints', function (): void {
        $sent = endpointSent(fn (Connection $connection): mixed => $connection->get('beta/{division}/crm/Accounts'));

        $endpoint = Endpoint::parse(new Uri($sent[0]->url()));

        expect($endpoint->kind)->toBe(EndpointKind::Beta)
            ->and($endpoint->division)->toBe(7);
    });

    it('classifies XML downloads', function (): void {
        $sent = endpointSent(fn (Connection $connection): mixed => $connection->download('Items'));

        $endpoint = Endpoint::parse(new Uri($sent[0]->url()));

        expect($endpoint->kind)->toBe(EndpointKind::Legacy)
            ->and($endpoint->division)->toBe(7);
    });

    it('classifies XML uploads', function (): void {
        $sent = endpointSent(fn (Connection $connection): mixed => $connection->upload('Items', '<eExact/>'));

        $endpoint = Endpoint::parse(new Uri($sent[0]->url()));

        expect($endpoint->kind)->toBe(EndpointKind::Legacy)
            ->and($endpoint->division)->toBe(7);
    });

    it('classifies the token request', function (): void {
        $sent = endpointSent(function (Connection $connection): void {
            $connection->setTokenExpires(time() - 100);
            $connection->setExactClientId('id');
            $connection->setExactClientSecret('secret');
            $connection->get('crm/Accounts');
        });

        $kinds = array_map(static fn (Request $request): EndpointKind => Endpoint::parse(new Uri($request->url()))->kind, $sent);

        expect($kinds)->toContain(EndpointKind::Token);
    });
});
