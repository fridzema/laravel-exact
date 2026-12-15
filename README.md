# Exact Online for Laravel

[![Latest version](https://img.shields.io/packagist/v/fridzema/laravel-exact?include_prereleases&label=version)](https://packagist.org/packages/fridzema/laravel-exact)
[![Tests](https://img.shields.io/github/actions/workflow/status/fridzema/laravel-exact/run-tests.yml?branch=main&label=tests)](https://github.com/fridzema/laravel-exact/actions/workflows/run-tests.yml)
[![PHPStan](https://img.shields.io/github/actions/workflow/status/fridzema/laravel-exact/phpstan.yml?branch=main&label=phpstan)](https://github.com/fridzema/laravel-exact/actions/workflows/phpstan.yml)
[![PHP version](https://img.shields.io/packagist/dependency-v/fridzema/laravel-exact/php)](composer.json)
[![License](https://img.shields.io/packagist/l/fridzema/laravel-exact)](LICENSE.md)

Connect a Laravel app to the [Exact Online](https://www.exact.com/) API. This package handles the parts that go wrong in production: the OAuth flow, token refreshes across many workers, rate limits, and knowing whether a failed write reached Exact. It builds on [picqer/exact-php-client](https://github.com/picqer/exact-php-client), so its 400+ entity models stay available.

```php
use Fridzema\Exact\Facades\Exact;

$accounts = Exact::connection()->get('crm/Accounts', ['$select' => 'ID,Name']);
```

> **Beta.** The API can still change before 1.0. See [Compatibility](#compatibility).

## Features

- **Safe OAuth.** Each attempt uses a one-time `state`. Only the command line, or an authorised user on an opt-in route, can start a connection.
- **Encrypted tokens, one refresh at a time.** Refresh, reconnect and disconnect share one lock, so they never overlap, even with many workers.
- **Sequential requests.** Exact forbids parallel calls. The requests of one Exact app wait for each other across every web and queue process.
- **Rate limits.** Limits are read from every response. A job middleware releases jobs until the reset instead of sleeping.
- **Clear errors.** Five exception types, each with an `outcome()` that says whether the request was sent.
- **Division guard.** An optional allow-list is checked before every request, picqer models and downloads included.
- **Every endpoint.** Use raw calls, lazy pagination or picqer's models.
- **Testable.** `Http::fake()` and `Http::assertSent()` see every Exact call, and `Exact::fake()` skips token handling.

## Requirements

| Laravel | PHP versions tested |
|---|---|
| 13.46 or later | 8.3, 8.4, 8.5, 8.6 |
| 12.77 or later | 8.3, 8.4, 8.5 |

You also need a cache store that every web and queue process shares: redis, memcached or database. A file store only works on a single server, and the array store only works in tests.

## Installation

```bash
composer require fridzema/laravel-exact:^0.1@beta -W
php artisan vendor:publish --tag=exact-config
php artisan vendor:publish --tag=exact-migrations
php artisan migrate
```

`-W` lets Composer move Guzzle back to 7.x. New Laravel apps install Guzzle 8, which `picqer/exact-php-client` does not support yet.

## Quick start

1. Register an app in the [Exact App Center](https://apps.exactonline.com/). Set its redirect URI to `https://your-app.example/exact/callback/default`, the address of `route('exact.callback', 'default')`.

2. Add the credentials to `.env`:

    ```dotenv
    EXACT_CLIENT_ID=
    EXACT_CLIENT_SECRET=
    EXACT_REDIRECT_URI=https://your-app.example/exact/callback/default
    EXACT_DIVISION=1234567
    ```

    Outside the Netherlands, also set `EXACT_BASE_URL`, for example `https://start.exactonline.be`.

3. Connect. Open the address the first command prints, sign in to Exact and approve the app. The address works once, for 10 minutes.

    ```bash
    php artisan exact:connect
    php artisan exact:status
    ```

4. Make your first call:

    ```php
    use Fridzema\Exact\Facades\Exact;

    [$me] = Exact::connection()->get('current/Me', ['$select' => 'FullName,CurrentDivision']);
    ```

### Connect from the browser

An optional route lets an authorised user start the connection. It is off by default:

```php
// config/exact.php
'routes' => [
    // ...
    'connect' => ['enabled' => true, 'middleware' => ['web', 'auth'], 'ability' => 'manage-exact'],
    'after_connect_redirect' => '/settings/exact',
],
```

```php
// AppServiceProvider::boot()
use App\Models\User;
use Illuminate\Support\Facades\Gate;

Gate::define('manage-exact', fn (User $user) => $user->isAdmin());
```

Then send the user to `route('exact.connect', 'default')`.

## Usage

The examples below start from a connection:

```php
use Fridzema\Exact\Facades\Exact;

$exact = Exact::connection();
```

### Read

A collection returns a list of rows. An entity returns one row.

```php
$accounts = $exact->get('crm/Accounts', ['$select' => 'ID,Name', '$top' => 10]);
$account = $exact->get("crm/Accounts(guid'00000000-0000-0000-0000-000000000000')");
```

`lazy()` follows every page of a collection and yields one row at a time:

```php
foreach ($exact->lazy('logistics/Items', ['$select' => 'Code,Description']) as $item) {
    // ...
}
```

Exact pads some codes with spaces. Raw calls and `lazy()` trim every field named `Code` or ending in `Code`, in expanded rows too, so `"20 "` becomes `"20"`. Set `EXACT_TRIM_CODES=false` to keep Exact's values. picqer models are not changed.

### Filter

Exact has no parameter binding. Pass values through `OData`: `string()` quotes and escapes, `guid()` validates.

```php
use Fridzema\Exact\Support\OData;

$contacts = $exact->get('crm/Contacts', [
    '$filter' => 'LastName eq '.OData::string($lastName).' and Account eq '.OData::guid($accountId),
]);
```

### Write

```php
$created = $exact->post('crm/Accounts', ['Name' => 'Example Ltd']);

$exact->put("crm/Accounts(guid'{$created['ID']}')", ['Name' => 'Example Ltd.']);
$exact->delete("crm/Accounts(guid'{$created['ID']}')");
```

A failed write may still have reached Exact. Read [Errors](#errors) before you retry one.

### picqer models

Wrap model calls in `call()` to get this package's exceptions:

```php
use Picqer\Financials\Exact\Connection;
use Picqer\Financials\Exact\SalesInvoice;

$invoices = $exact->call(fn () => $exact->model(SalesInvoice::class)->filter('InvoiceNumber eq 1001'));

$exact->call(fn (Connection $picqer) => $picqer->download('Items'));
```

`model()` and `picqer()` throw `ExactNotConnectedException` when the connection has no usable tokens. Do not keep a picqer client after `$exact->refresh()`: it does not receive the new token pair until its own token expires or reloads.

### Connections and divisions

A connection is one Exact app and one Exact user. Use `division()` for another administration of the same app and user:

```php
$other = Exact::connection()->division(7654321);
$second = Exact::connection('second');
```

Add connections in `config/exact.php`. Do not point two connections at the same app and user: they share one refresh token, and each refresh invalidates the other's copy.

### Links to Exact

These build "Open in Exact" links from the base URL and the division, for someone who is signed in to Exact:

```php
$exact->salesInvoiceUrl($invoiceId);                        // a sales invoice or credit note
$exact->webUrl('XMLUploadBg.aspx', ['Topic' => 'Layouts']); // any other page
```

### Artisan commands

| Command | What it does |
|---|---|
| `exact:connect` | Prints the address that connects the app |
| `exact:status` | Shows the connection, token times (app timezone) and rate limits |
| `exact:divisions` | Lists the divisions the connected user can reach |
| `exact:refresh` | Refreshes the tokens when they have expired |
| `exact:disconnect` | Removes the stored tokens |
| `exact:doctor` | Checks the configuration, lock store and token storage |

All except `exact:doctor` accept a connection name.

## Configuration

The settings live in `config/exact.php`. Each connection has its own:

| Variable | Default | Purpose |
|---|---|---|
| `EXACT_BASE_URL` | `https://start.exactonline.nl` | Exact Online address for your country |
| `EXACT_CLIENT_ID`, `EXACT_CLIENT_SECRET` | none | Credentials of the Exact app |
| `EXACT_REDIRECT_URI` | none | Callback address registered at Exact |
| `EXACT_DIVISION` | none | Division used without `division()` |
| `EXACT_ALLOWED_DIVISIONS` | empty | Comma-separated allow-list; any other division is refused |
| `EXACT_REQUIRE_ALLOWED_DIVISIONS` | `false` | Makes an empty allow-list refuse every division |

These apply to the whole package:

| Variable or key | Default | Purpose |
|---|---|---|
| `EXACT_CONNECTION` | `default` | Connection used when you pass no name |
| `EXACT_LOCK_STORE` | default cache store | Cache store for locks, OAuth state and rate limits |
| `EXACT_DB_CONNECTION` | default connection | Database connection of the token table |
| `EXACT_SEQUENTIAL_REQUESTS` | `true` | One request at a time per Exact app |
| `EXACT_TRIM_CODES` | `true` | Trims padded code fields |
| `timeout` | `30` | Seconds before a request times out |
| `request_wait` | `60` | Seconds a request waits for its turn |
| `token_repository` | `EloquentTokenRepository` | Class that stores the tokens |
| `routes` | prefix `exact` | Callback and connect routes |

## Errors

Every exception extends `Fridzema\Exact\Exceptions\ExactException`.

| Exception | Meaning | What to do |
|---|---|---|
| `ExactNotConnectedException` | No usable tokens, or a 401 | Connect again |
| `ExactRejectedException` | Exact refused the request; see `$e->exactMessage` | Fix the request; nothing was changed |
| `ExactTransportException` | Timeout, connection failure, unreadable answer, or any 5xx on a write | Check `outcome()` |
| `ExactRateLimitedException` | 429 | Retry after `$e->retryAt` |
| `ExactConfigurationException` | Invalid or unsafe setup, or a division that is not allowed | Fix the configuration |

`outcome()` tells you whether it is safe to send a request again:

```php
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\RequestOutcome;

try {
    $exact->post('crm/Accounts', ['Name' => 'Example Ltd']);
} catch (ExactException $e) {
    match ($e->outcome()) {
        RequestOutcome::NotSent => $this->retryLater(),              // never left: safe to send again
        RequestOutcome::Refused => $this->handleRejection($e),       // nothing changed: fix it, reconnect or wait
        RequestOutcome::Unknown => $this->checkWhetherItWasStored(), // may have taken effect
    };
}
```

[Errors and rate limits](guides/errors.md) has the exact rules. [Writes and outcomes](guides/writes-and-outcomes.md) shows a write you can always account for.

## Rate limits

Exact limits calls per minute and per day, for each app and division. Add the middleware to jobs that call Exact:

```php
namespace App\Jobs;

use DateTimeInterface;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncItems implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $division) {}

    public function middleware(): array
    {
        return [RespectExactRateLimits::for('default', $this->division, expectedCalls: 3)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(): void
    {
        $exact = Exact::connection()->division($this->division);

        foreach ($exact->lazy('logistics/Items', ['$select' => 'Code,Description']) as $item) {
            // ...
        }
    }
}
```

When fewer calls are left than the job expects, the job is released until the limit resets. Each release counts as an attempt, so use `retryUntil()` instead of a small `$tries`. `$exact->rateLimits()` returns the last known limits of a division.

## Production

Before you go live:

1. **Share the lock store.** Set `EXACT_LOCK_STORE` to a store that every process reaches, such as redis. Laravel's default `database` store makes the package refuse Exact calls inside your own database transactions.
2. **Separate the token connection.** Point `EXACT_DB_CONNECTION` at its own database connection, so a rollback in your code cannot undo a refreshed token pair. Set it before you migrate.
3. **Check the setup.** Run `php artisan exact:doctor` with the environment of your workers. It exits 1 when a check fails. Add `--online` to also call Exact.

Octane and queue workers need no extra setup: each request and each job starts with fresh connections.

[Deployment](guides/deployment.md) has the full configuration, queue timeouts and Horizon included.

### Keep the connection alive

An unused refresh token eventually expires. Refresh on a schedule so a quiet connection stays connected:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('exact:refresh')->weekly();
```

Listen to `ExactDisconnected` to tell someone to connect again.

## Events

The events are in `Fridzema\Exact\Events`.

| Event | Fired when | Properties |
|---|---|---|
| `ExactConnected` | The callback stored a new token pair | `connection` |
| `ExactTokenRefreshed` | A refresh stored a new token pair | `connection` |
| `ExactDisconnected` | Exact refused the refresh token | `connection`, `reason` |
| `ExactRateLimited` | Exact answered 429 | `connection`, `division` (null for calls without one), `retryAt`, `limit` |

`ExactTokenRefreshed` fires after the credential lock is released. A listener that throws is reported, not thrown.

## Testing your app

```php
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Testing\ExactResponse;
use Illuminate\Support\Facades\Http;

Exact::fake(); // connected with a fake token: no token requests

Http::fake([
    '*/crm/Accounts*' => ExactResponse::results([['ID' => 'a', 'Name' => 'Example Ltd']]),
    '*/logistics/Items*' => ExactResponse::error('Verplicht: Artikelgroep'), // 400: ExactRejectedException
]);

// ... run your code ...

Http::assertSent(fn ($request) => str_contains($request->url(), 'crm/Accounts'));
```

`ExactResponse` also has `single($row)`, `page($rows, next: $url)` for `Http::fakeSequence()`, and `rateLimited($resetAt)`. Set `EXACT_LOCK_STORE=array` in `phpunit.xml` when your tests combine `RefreshDatabase` with a `database` cache store.

## Security

- Tokens are encrypted with `APP_KEY`. After a key rotation without `APP_PREVIOUS_KEYS`, connect again.
- Give each environment its own Exact app. Environments that share an app and user disconnect each other.
- Set `EXACT_ALLOWED_DIVISIONS` to keep a test environment away from production administrations.
- Requests only go to the connection's own Exact host, and redirects are never followed.
- Exception messages never contain a URL, a filter or a raw Exact answer.

[Security](guides/security.md) explains each protection and its limits. Report vulnerabilities as described in [SECURITY.md](SECURITY.md), not in a public issue.

## Documentation

| Document | Covers |
|---|---|
| [Errors and rate limits](guides/errors.md) | What each exception proves, callback answers, how limits are counted |
| [Writes and outcomes](guides/writes-and-outcomes.md) | Recording a write, acting on `outcome()`, reconciling after `Unknown` |
| [Deployment](guides/deployment.md) | Lock store, token connection, queues, Horizon, custom token repositories |
| [Security](guides/security.md) | Tokens, OAuth, the division guard, logs and listeners |
| [Upgrading](UPGRADING.md) | Steps from one release to the next |
| [Changelog](CHANGELOG.md) | What changed in each release |

## Compatibility

The package is in beta. During the beta, a breaking change comes only with a line under "Changed (may break …)" in the [changelog](CHANGELOG.md), and [UPGRADING.md](UPGRADING.md) has the steps. Semantic versioning applies from 1.0.

The public API is what this README and the guides document:

- the `Exact` facade and the `ExactConnection` methods;
- the types they return: `ConnectionConfig` from `config()`, `RateLimits` from `rateLimits()` and `InMemoryTokenRepository` from `Exact::fake()`;
- the exceptions, their documented properties and `outcome()`, and what each `RequestOutcome` case means: a failure that starts to report another outcome is a breaking change;
- the events;
- `TokenRepository` and `ConditionalTokenRepository`, with the `StoredTokens` they exchange, and `EloquentTokenRepository`;
- `RespectExactRateLimits` and `RateLimitStore`;
- `OData`, and `ExactResponse` for your tests;
- the route names `exact.connect` and `exact.callback`, and the callback path `/{routes.prefix}/callback/{connection}`, which every app registered at Exact has as its redirect URI;
- the commands, the config keys and their environment variables;
- the columns of the `exact_connections` table.

Classes and methods marked `@internal`, and classes that neither this README nor the guides name, can change in any release. Raw picqer clients from `picqer()`, `call()` and `model()` carry picqer's guarantees only, for the versions that `composer.json` allows.

## Contributing

Contributions are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) covers the setup, the checks and pull requests.

```bash
composer test      # Pest
composer analyse   # PHPStan, level 10
composer format    # Pint
```

## Credits

- [Robert Fridzema](https://github.com/fridzema)
- Built on [picqer/exact-php-client](https://github.com/picqer/exact-php-client)
- Started from [spatie/package-skeleton-laravel](https://github.com/spatie/package-skeleton-laravel)

This is an independent open-source package, not affiliated with or endorsed by Exact.

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
