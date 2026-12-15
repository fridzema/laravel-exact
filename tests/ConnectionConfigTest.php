<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const CONFIG_API = 'https://start.exactonline.nl/api/v1';

it('reads divisions given as numbers or digit strings', function (): void {
    config()->set('exact.connections.default.division', ' 7 ');
    config()->set('exact.connections.default.allowed_divisions', ['7', 8, ' 9']);

    $config = ConnectionConfig::fromConfig('default');

    expect($config->division)->toBe(7)
        ->and($config->allowedDivisions)->toBe([7, 8, 9]);
});

it('treats a missing or null allowed_divisions as unrestricted', function (mixed $value): void {
    config()->set('exact.connections.default.allowed_divisions', $value);

    $config = ConnectionConfig::fromConfig('default');

    expect($config->allowedDivisions)->toBe([])
        ->and($config->allows(123456))->toBeTrue();
})->with(['null' => [null], 'empty list' => [[]]]);

it('refuses an allowed_divisions that is not a list', function (mixed $value): void {
    config()->set('exact.connections.default.allowed_divisions', $value);

    ConnectionConfig::fromConfig('default');
})->with(['1,2', 1, true])->throws(ExactConfigurationException::class, 'allowed_divisions must be a list of division numbers.');

it('refuses an allowed division that is not a division number', function (mixed $value): void {
    config()->set('exact.connections.default.allowed_divisions', [1, $value]);

    ConnectionConfig::fromConfig('default');
})->with(['abc', '', 0, -5, '1.5', [[1]]])->throws(ExactConfigurationException::class, 'is not a division number.');

it('refuses a division that is not a division number', function (mixed $value): void {
    config()->set('exact.connections.default.division', $value);

    ConnectionConfig::fromConfig('default');
})->with(['abc', 0, '12a', 1.5])->throws(ExactConfigurationException::class, 'is not a division number.');

it('reads require_allowed_divisions as a boolean', function (mixed $value, bool $expected): void {
    config()->set('exact.connections.default.require_allowed_divisions', $value);

    expect(ConnectionConfig::fromConfig('default')->requireAllowedDivisions)->toBe($expected);
})->with([
    [null, false],
    [false, false],
    [true, true],
    ['true', true],
    ['1', true],
    ['false', false],
]);

it('refuses a require_allowed_divisions that is not a boolean', function (): void {
    config()->set('exact.connections.default.require_allowed_divisions', 'sometimes');

    ConnectionConfig::fromConfig('default');
})->throws(ExactConfigurationException::class, 'require_allowed_divisions must be true or false.');

it('looks a connection name up as a key, not as a dotted path', function (): void {
    expect(ConnectionConfig::exists('default'))->toBeTrue()
        ->and(ConnectionConfig::exists('missing'))->toBeFalse()
        ->and(ConnectionConfig::exists('default.allowed_divisions'))->toBeFalse()
        ->and(fn () => ConnectionConfig::fromConfig('default.allowed_divisions'))
        ->toThrow(ExactConfigurationException::class, 'is not configured.');
});

describe('require_allowed_divisions', function (): void {
    beforeEach(function (): void {
        config()->set('exact.connections.default.require_allowed_divisions', true);
        app(TokenRepository::class)->store('default', new StoredTokens('access', 'refresh', CarbonImmutable::now()->addMinutes(10)));
    });

    it('refuses every division when allowed_divisions is empty', function (): void {
        Http::fake();

        expect(fn () => Exact::connection())
            ->toThrow(ExactConfigurationException::class, 'Exact division 1 is not allowed for connection "default". require_allowed_divisions is on and allowed_divisions is empty.');

        config()->set('exact.connections.default.division', null);

        expect(fn () => Exact::connection()->division(7))->toThrow(ExactConfigurationException::class, 'require_allowed_divisions is on')
            ->and(fn () => Exact::connection()->get(CONFIG_API.'/7/crm/Accounts'))->toThrow(ExactConfigurationException::class, 'require_allowed_divisions is on');
        Http::assertNothingSent();
    });

    it('still calls current/ paths, which name no division', function (): void {
        config()->set('exact.connections.default.division', null);
        Http::fake([CONFIG_API.'/current/Me*' => Http::response(['d' => ['results' => [['CurrentDivision' => 9]]]])]);

        expect(Exact::connection()->get('current/Me'))->toBe([['CurrentDivision' => 9]]);
    });

    it('allows only the listed divisions', function (): void {
        config()->set('exact.connections.default.allowed_divisions', [1]);
        Http::fake(['*' => Http::response(['d' => ['results' => []]])]);

        expect(Exact::connection()->get('crm/Accounts'))->toBe([])
            ->and(fn () => Exact::connection()->division(2))->toThrow(ExactConfigurationException::class, 'Exact division 2 is not allowed for connection "default".')
            ->and(fn () => Exact::connection()->get(CONFIG_API.'/2/crm/Accounts'))->toThrow(ExactConfigurationException::class);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), CONFIG_API.'/1/crm/Accounts'));
    });

    it('fails the status command with the reason', function (): void {
        Http::fake();

        $this->artisan('exact:status')
            ->expectsOutputToContain('require_allowed_divisions is on and allowed_divisions is empty')
            ->assertFailed();
        Http::assertNothingSent();
    });
});

it('accepts an https base_url without a path', function (string $baseUrl, string $expected): void {
    config()->set('exact.connections.default.base_url', $baseUrl);

    expect(ConnectionConfig::fromConfig('default')->baseUrl)->toBe($expected);
})->with([
    'host' => ['https://start.exactonline.nl', 'https://start.exactonline.nl'],
    'trailing slash' => ['https://start.exactonline.be/', 'https://start.exactonline.be'],
    'port' => ['https://start.exactonline.nl:8443', 'https://start.exactonline.nl:8443'],
    'loopback address' => ['http://127.0.0.1:8791', 'http://127.0.0.1:8791'],
    'localhost' => ['http://localhost', 'http://localhost'],
    'IPv6 loopback' => ['http://[::1]:8791', 'http://[::1]:8791'],
    'empty, as EXACT_BASE_URL= gives' => ['', 'https://start.exactonline.nl'],
]);

it('refuses a base_url that is not an https host', function (string $baseUrl): void {
    config()->set('exact.connections.default.base_url', $baseUrl);

    expect(fn () => ConnectionConfig::fromConfig('default'))
        ->toThrow(ExactConfigurationException::class, 'Exact connection "default" needs an https base_url without a path.');
})->with([
    'plain http' => ['http://start.exactonline.nl'],
    'a path' => ['https://start.exactonline.nl/sub'],
    'a query' => ['https://start.exactonline.nl?a=b'],
    'a fragment' => ['https://start.exactonline.nl#a'],
    'user info' => ['https://user:pass@start.exactonline.nl'],
    'another scheme' => ['ftp://start.exactonline.nl'],
    'no scheme' => ['start.exactonline.nl'],
    'no host' => ['https://'],
]);
