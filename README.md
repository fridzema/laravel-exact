# Exact Online for Laravel

Connect a Laravel app to [Exact Online](https://www.exact.com/) with safe OAuth, encrypted tokens, one token refresh at a time, clear exceptions and rate limits that never block a worker. Every API endpoint stays reachable through the ~400 entity models of [`picqer/exact-php-client`](https://github.com/picqer/exact-php-client), which this package uses underneath.

> Status: 0.x. The API can still change before 1.0.

## Why this package

| | |
|---|---|
| **Safe connect** | A one-time OAuth `state` per attempt. Only the CLI, or an authorised user on an opt-in route, can start a connection. |
| **Safe tokens** | Encrypted at rest with `APP_KEY`. Refresh, reconnect and disconnect share one lock, so they never overlap, even with many workers. A refused refresh token marks the connection disconnected and fires an event; it is never retried in silence. |
| **One call at a time** | Exact forbids parallel calls. The requests of one Exact app wait for each other across every web and queue process. |
| **Division guard** | With an allow-list, every outgoing request is checked, including picqer models and downloads. Redirects are never followed. |
| **Every endpoint** | picqer models, raw `get`/`post`/`put`/`delete`, and `lazy()` that pages through `__next`. |
| **Clear errors** | Five exception types instead of one. |
| **Rate limits** | Read from every response, 429s included. A queue middleware releases jobs until the reset. Nothing calls `sleep()`. |
| **Plain Laravel tests** | `Http::fake()` and `Http::assertSent()` see every Exact call. `Exact::fake()` skips token handling. |
| **Octane and queues** | No state is shared between requests or jobs. |

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- A cache store that every web and queue process shares, for the OAuth state, the refresh lock and the rate limits: redis, database or memcached. A file store only works on a single server. The array store only works in tests: `exact:connect` and the connect route refuse it elsewhere.

## Install

```bash
composer require fridzema/laravel-exact:^0.1@alpha -W
php artisan vendor:publish --tag=exact-config
php artisan vendor:publish --tag=exact-migrations
php artisan migrate
```

`-W` lets Composer move Guzzle back to 7.x: `picqer/exact-php-client` does not support Guzzle 8 yet, which new Laravel apps install by default.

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
# Optional: with true, an empty EXACT_ALLOWED_DIVISIONS refuses every division instead of none.
EXACT_REQUIRE_ALLOWED_DIVISIONS=true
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
// model() and picqer() throw ExactNotConnectedException when the connection has no usable tokens.
$invoices = $exact->call(fn () => $exact->model(SalesInvoice::class)->filter("InvoiceNumber eq 1001"));

// Anything else picqer offers
$exact->call(fn (\Picqer\Financials\Exact\Connection $picqer) => $picqer->download('Items'));

$exact->rateLimits(); // last known minute and daily limits of this division

// "Open in Exact" links for a person signed in to Exact, built from base_url and the division
$exact->salesInvoiceUrl($invoiceId);                       // a sales invoice or credit note (InvoiceID)
$exact->webUrl('XMLUploadBg.aspx', ['Topic' => 'Layouts']); // any other page of the web app
```

Exact pads some codes with spaces up to their field width: VAT code 20 comes back as `"20 "`. `get()`, `lazy()`, `post()` and `put()` remove the trailing spaces of every field named `Code` or ending in `Code` (`VATCode`, `ItemCode`, ...), in expanded rows too. Set `trim_codes` (`EXACT_TRIM_CODES`) to `false` to get Exact's values unchanged. Picqer models are not changed.

`php artisan exact:divisions` lists the divisions the connected user can reach.

## Errors

Every exception extends `Fridzema\Exact\Exceptions\ExactException`.

| Exception | When | What to do |
|---|---|---|
| `ExactNotConnectedException` | No tokens, disconnected, refresh token refused (`invalid_grant`), or a 401 | Connect again |
| `ExactRejectedException` | Exact refused the request: a 4xx, or a 5xx with an Exact message on a read. `$e->status`, `$e->exactMessage` | Fix the request; nothing was created or changed |
| `ExactTransportException` | Timeout, connection failure, an answer that cannot be read, a 5xx without a message, or **any 5xx on a write**. `$e->exactMessage`. Also when a request waited too long for its turn or for the token lock; the message then says it was not sent | The outcome is unknown: check before retrying a write |
| `ExactRateLimitedException` | 429. `$e->retryAt`, `$e->limit` (`minutely` or `daily`) | Retry after `retryAt` |
| `ExactConfigurationException` | Missing credentials, a malformed division, a division that is not allowed, a cache store that cannot lock or keep the OAuth state | Fix the configuration |

`$e->exactMessage` is Exact's own message, such as `Verplicht: Artikelgroep`, or empty when Exact sent none. It never contains a page from a proxy or gateway; the status and a short excerpt of such an answer are in `getMessage()`. Exact sends validation errors as 400 or 500. A 500 on a write is still reported as `ExactTransportException`, because a 5xx does not prove that Exact stored nothing; show `exactMessage` and check before sending the write again.

Messages never contain a URL, a filter or a raw Exact answer. The original exception, available through `getPrevious()`, keeps the details for your logs.

## Rate limits

Exact allows a number of calls per minute and per day, per division. The package reads the limits from every response and keeps them in the cache, so every worker sees them. Add the job middleware to jobs that call Exact:

```php
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;

public function middleware(): array
{
    return [RespectExactRateLimits::for('default', $this->division, expectedCalls: 3)];
}
```

When fewer calls are left than the job needs, the job is released until the limit resets (the daily reset when the day is used up, otherwise the minute reset). A 429 throws `ExactRateLimitedException` and fires `ExactRateLimited`; its `division` is null for a call without a division, such as `current/Me`.

## Many workers

Exact does not allow parallel calls, and it rotates the refresh token on every refresh. The package coordinates both through `lock_store`, which every process must share:

- **One call at a time.** Every request of one Exact app (the same base URL and client ID) waits for the one before it, across connections, web requests, commands and queue workers. A request that waits longer than `request_wait` seconds (default 60) fails with `ExactTransportException` and is not sent. The lock is held for a single HTTP request only, never across a `lazy()` loop or your callback. Turn it off with `EXACT_SEQUENTIAL_REQUESTS=false` if you coordinate calls yourself.
- **One credential change at a time.** A refresh, the OAuth callback storing a new connection and `exact:disconnect` share one lock per connection. A refused refresh only marks the connection disconnected when the stored pair is still the one that was refused, so a reconnect is never undone by a late failure.
- **A refreshed pair is never lost silently.** Exact invalidates the old refresh token the moment it issues a new one. If storing the new pair fails three times, it is kept encrypted in the cache and stored on the next refresh, unless the connection was reconnected or disconnected in the meantime. If the cache fails too, the next call reports `invalid_grant` and the connection needs `exact:connect`.

A custom `TokenRepository` takes part automatically: the package holds the locks around every call to `store()`, `markDisconnected()` and `forget()` that changes credentials. Its `get()` must read from storage every time, not from memory.

## Keep the connection alive

Exact rotates the refresh token on every refresh, and an unused refresh token eventually expires. Refresh on a schedule so a quiet connection stays connected:

```php
// routes/console.php
Schedule::command('exact:refresh')->weekly();
```

`exact:refresh` only asks Exact for a new pair when the access token has expired. When another worker refreshed a moment ago, it reports that the tokens are still valid and sends nothing. `exact:refresh --force` always refreshes. In code, `$exact->refresh()` returns whether it stored a new pair.

Listen to `ExactDisconnected` to tell someone to run `exact:connect` again.

## Events

| Event | Fired when |
|---|---|
| `ExactConnected` | The callback stored a new token pair |
| `ExactTokenRefreshed` | A refresh stored a new token pair |
| `ExactDisconnected` | Exact refused the refresh token |
| `ExactRateLimited` | Exact answered 429 (`division` is null for calls without one) |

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

`ExactResponse` also has `single($row)`, `page($rows, next: $url)` for `Http::fakeSequence()`, and `rateLimited($resetAt)`.

## Octane and queues

The manager is bound as a scoped instance: each request and each queued job starts with fresh connections, and nothing about one connection leaks into another. Tokens are read from storage before every call, so a refresh by one worker is seen by all others.

## Security

- Tokens are encrypted with `APP_KEY`. When you rotate `APP_KEY` without `APP_PREVIOUS_KEYS`, stored tokens can no longer be read: connect again.
- The OAuth `state` is random, works once, is bound to one connection and expires after 10 minutes. It is checked and removed in one step, and a callback for the wrong connection does not use it up. A state from the browser start route is also bound to that browser's session, so a leaked callback link cannot be completed elsewhere. The callback route therefore needs session middleware (`web`, the default).
- The browser start route is off by default and needs a Gate ability.
- Exact allows one active refresh token per app and user. Two apps or environments sharing one Exact app and user will disconnect each other: give each environment its own Exact app.
- Use `allowed_divisions` to keep a test environment away from production administrations. Every request is checked just before it leaves, whoever built it: `get`/`post`/`put`/`delete`, `lazy()` and its next-page links, picqer models, the raw picqer connection after `setDivision()`, and picqer's XML and file downloads (by their `_Division_` parameter). With a non-empty list or `require_allowed_divisions`, an address that names no division is refused, except `current/` and `system/Users`, which belong to the user. Set `require_allowed_divisions` to make an empty list refuse every division, so a missing setting cannot open every administration.
- Requests only go to the connection's own Exact host, and redirects are never followed, so the token cannot leave for another address.
- The OAuth code exchange does not fire Laravel's `ResponseReceived` event, so Telescope and similar listeners do not record the token pair. `RequestSending` listeners still see the token request body (code and client secret): do not log request bodies for the token endpoint.

Report security issues as described in [SECURITY.md](SECURITY.md).

## Develop the package

```bash
composer test      # Pest
composer analyse   # PHPStan level 10
composer format    # Pint
composer mutate    # mutation testing
```

Releases are cut by hand: add a `## vX.Y.Z - YYYY-MM-DD` section to `CHANGELOG.md` on `main`, then run the **Release** workflow with that version. It checks that exact commit (validate, audit, style, PHPStan, tests), tags it, verifies the tag, and publishes the changelog section as the release notes. CI never commits.

To try a real connection locally, copy `workbench/.env.example` to `workbench/.env`, fill in a **test** Exact app, then run `vendor/bin/testbench migrate` and `vendor/bin/testbench serve`. The workbench opens the connect route without a login; it is for local use only.

## Credits

- Built on [picqer/exact-php-client](https://github.com/picqer/exact-php-client).
- Started from [spatie/package-skeleton-laravel](https://github.com/spatie/package-skeleton-laravel).

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
