# Exact Online for Laravel

Connect a Laravel app to [Exact Online](https://www.exact.com/) with safe OAuth, encrypted tokens, one token refresh at a time, clear exceptions and rate limits that never block a worker. Every API endpoint stays reachable through the ~400 entity models of [`picqer/exact-php-client`](https://github.com/picqer/exact-php-client), which this package uses underneath.

> Status: 0.x. The API can still change before 1.0.

## Why this package

| | |
|---|---|
| **Safe connect** | A one-time OAuth `state` per attempt. Only the CLI, or an authorised user on an opt-in route, can start a connection. |
| **Safe tokens** | Encrypted at rest with `APP_KEY`. Refreshed once under a cache lock, even with many workers. A refused refresh token marks the connection disconnected and fires an event; it is never retried in silence. |
| **Every endpoint** | picqer models, raw `get`/`post`/`put`/`delete`, and `lazy()` that pages through `__next`. |
| **Clear errors** | Five exception types instead of one. |
| **Rate limits** | Read from every response, 429s included. A queue middleware releases jobs until the reset. Nothing calls `sleep()`. |
| **Plain Laravel tests** | `Http::fake()` and `Http::assertSent()` see every Exact call. `Exact::fake()` skips token handling. |
| **Octane and queues** | No state is shared between requests or jobs. |

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- A cache store with atomic locks (redis, database, file, array…) for the refresh lock

## Install

```bash
composer require fridzema/laravel-exact
php artisan vendor:publish --tag=exact-config
php artisan vendor:publish --tag=exact-migrations
php artisan migrate
```

## Register an Exact app

1. In the [Exact App Center](https://apps.exactonline.com/), register an app.
2. Set its redirect URI to the callback route of the connection, for the default connection: `https://your-app.example/exact/callback/default` (`route('exact.callback', 'default')`).
3. Put the credentials in `.env`:

```dotenv
EXACT_CLIENT_ID=
EXACT_CLIENT_SECRET=
EXACT_REDIRECT_URI=https://your-app.example/exact/callback/default
EXACT_DIVISION=1234567
# Optional, comma-separated: refuse every other division before a request is sent.
EXACT_ALLOWED_DIVISIONS=1234567
```

Exact Online in another country uses another base URL, such as `https://start.exactonline.be`; set `EXACT_BASE_URL`.

More connections (other Exact apps or users) go in `config/exact.php` under `connections`.

## Connect

From the command line:

```bash
php artisan exact:connect            # prints the address to open
php artisan exact:status             # connected? token, last refresh, rate limits
```

Open the printed address, sign in to Exact and approve the app. Exact sends the browser back to the callback route, which stores the tokens and fires `ExactConnected`. The address works once and for 10 minutes.

Or from the browser, with the optional start route. It is off by default; turn it on and say who may use it:

```php
// config/exact.php
'routes' => [
    'connect' => ['enabled' => true, 'middleware' => ['web', 'auth'], 'ability' => 'manage-exact'],
    'after_connect_redirect' => '/settings/exact',
],

// AppServiceProvider::boot()
Gate::define('manage-exact', fn (User $user) => $user->isAdmin());
```

Then send an authorised user to `route('exact.connect', 'default')`.

## Use it

```php
use Fridzema\Exact\Facades\Exact;
use Picqer\Financials\Exact\SalesInvoice;

$exact = Exact::connection();                          // default connection and division
$exact = Exact::connection('main')->division(7654321); // another connection or division

// Raw calls: always a list of rows for a collection, one row for an entity
$accounts = $exact->get('crm/Accounts', ['$select' => 'ID,Name', '$filter' => "Code eq '1001'"]);
$account = $exact->get("crm/Accounts(guid'00000000-0000-0000-0000-000000000000')");
$created = $exact->post('crm/Accounts', ['Name' => 'Example Ltd']);
$exact->put("crm/Accounts(guid'…')", ['Name' => 'Example Ltd.']);
$exact->delete("crm/Accounts(guid'…')");

// Every page of a collection, one row at a time
foreach ($exact->lazy('logistics/Items', ['$select' => 'Code,Description']) as $item) {
    // ...
}

// picqer models. Wrap model calls in call() to get this package's exceptions.
$invoices = $exact->call(fn () => $exact->model(SalesInvoice::class)->filter("InvoiceNumber eq 1001"));

// Anything else picqer offers
$exact->call(fn (\Picqer\Financials\Exact\Connection $picqer) => $picqer->download('Items'));

$exact->rateLimits(); // last known minute and daily limits of this division
```

`php artisan exact:divisions` lists the divisions the connected user can reach.

## Errors

Every exception extends `Fridzema\Exact\Exceptions\ExactException`.

| Exception | When | What to do |
|---|---|---|
| `ExactNotConnectedException` | No tokens, disconnected, refresh token refused (`invalid_grant`), or a 401 | Connect again |
| `ExactRejectedException` | Exact refused the request: any status with an Exact message (validation errors come as 400 **or** 500), or a 4xx without one. `$e->status`, `$e->exactMessage` | Fix the request; nothing was created |
| `ExactTransportException` | Timeout, connection failure, or a 5xx without a message | The outcome is unknown: check before retrying a write |
| `ExactRateLimitedException` | 429. `$e->retryAt`, `$e->limit` (`minutely` or `daily`) | Retry after `retryAt` |
| `ExactConfigurationException` | Missing credentials, a division that is not allowed, a lock store without locks | Fix the configuration |

## Rate limits

Exact allows a number of calls per minute and per day, per division. The package reads the limits from every response and keeps them in the cache, so every worker sees them. Add the job middleware to jobs that call Exact:

```php
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;

public function middleware(): array
{
    return [RespectExactRateLimits::for('default', $this->division, expectedCalls: 3)];
}
```

When fewer calls are left than the job needs, the job is released until the limit resets (the daily reset when the day is used up, otherwise the minute reset). A 429 throws `ExactRateLimitedException` and fires `ExactRateLimited`.

## Keep the connection alive

Exact rotates the refresh token on every refresh, and an unused refresh token eventually expires. Refresh on a schedule so a quiet connection stays connected:

```php
// routes/console.php
Schedule::command('exact:refresh')->weekly();
```

Listen to `ExactDisconnected` to tell someone to run `exact:connect` again.

## Events

| Event | Fired when |
|---|---|
| `ExactConnected` | The callback stored a new token pair |
| `ExactTokenRefreshed` | A refresh stored a new token pair |
| `ExactDisconnected` | Exact refused the refresh token |
| `ExactRateLimited` | Exact answered 429 |

## Testing your app

```php
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Testing\ExactResponse;
use Illuminate\Support\Facades\Http;

Exact::fake(); // connected with a fake token: no token requests

Http::fake([
    '*/crm/Accounts*' => ExactResponse::results([['ID' => 'a', 'Name' => 'Example Ltd']]),
    '*/logistics/Items*' => ExactResponse::error('Verplicht: Artikelgroep', 500),
]);

// ... run your code ...

Http::assertSent(fn ($request) => str_contains($request->url(), 'crm/Accounts'));
```

`ExactResponse` also has `single($row)`, `page($rows, next: $url)` for `Http::fakeSequence()`, and `rateLimited($resetAt)`.

## Octane and queues

The manager is bound as a scoped instance: each request and each queued job starts with fresh connections, and nothing about one connection leaks into another. Tokens are read from storage before every call, so a refresh by one worker is seen by all others.

## Security

- Tokens are encrypted with `APP_KEY`. When you rotate `APP_KEY` without `APP_PREVIOUS_KEYS`, stored tokens can no longer be read: connect again.
- The OAuth `state` is random, works once, is bound to one connection and expires after 10 minutes.
- The browser start route is off by default and needs a Gate ability.
- Exact allows one active refresh token per app and user. Two apps or environments sharing one Exact app and user will disconnect each other: give each environment its own Exact app.
- Use `allowed_divisions` to keep a test environment away from production administrations.

Report security issues as described in [SECURITY.md](SECURITY.md).

## Develop the package

```bash
composer test      # Pest
composer analyse   # PHPStan level 10
composer format    # Pint
composer mutate    # mutation testing
```

To try a real connection locally, copy `workbench/.env.example` to `workbench/.env`, fill in a **test** Exact app, then run `vendor/bin/testbench migrate` and `vendor/bin/testbench serve`. The workbench opens the connect route without a login; it is for local use only.

## Credits

- Built on [picqer/exact-php-client](https://github.com/picqer/exact-php-client).
- Started from [spatie/package-skeleton-laravel](https://github.com/spatie/package-skeleton-laravel).

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
