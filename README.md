# Exact Online for Laravel

Connect a Laravel app to [Exact Online](https://www.exact.com/) with safe OAuth, encrypted tokens, one token refresh at a time, clear exceptions and rate limits that never block a worker. Every API endpoint stays reachable through the ~400 entity models of [`picqer/exact-php-client`](https://github.com/picqer/exact-php-client), which this package uses underneath.

> Status: 0.x. The API can still change before 1.0; [Compatibility](#compatibility) says how.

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
- Laravel 12.77+ or 13.46+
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
php artisan exact:status             # connected? token times (app timezone, with offset), rate limits
```

Open the printed address, sign in to Exact and approve the app. Exact sends the browser back to the callback route, which stores the tokens and fires `ExactConnected`. The address works once and for 10 minutes.

The callback answers 403 for an unknown or expired state and 400 when Exact sends an `error` or no `code`. It answers 502 when the state cannot be checked (the lock store fails or cannot hold it), when the code exchange fails (Exact refuses the code, cannot be reached or answers without a token pair), when the exchange cannot be coordinated (the credential lock or the request turn) and when the new pair cannot be stored. A storage arrangement that could lose the first pair, such as token writes inside an open transaction, is refused before the code is exchanged with `ExactConfigurationException`: a configuration error, which your exception handler renders (500 by default).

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
use Fridzema\Exact\Support\OData;
use Picqer\Financials\Exact\SalesInvoice;

$exact = Exact::connection();                          // default connection and division
$exact = Exact::connection('main')->division(7654321); // another connection or division

// Raw calls: always a list of rows for a collection, one row for an entity
$accounts = $exact->get('crm/Accounts', ['$select' => 'ID,Name', '$filter' => "Code eq '1001'"]);
$account = $exact->get("crm/Accounts(guid'00000000-0000-0000-0000-000000000000')");
$created = $exact->post('crm/Accounts', ['Name' => 'Example Ltd']);
$exact->put("crm/Accounts(guid'…')", ['Name' => 'Example Ltd.']);
$exact->delete("crm/Accounts(guid'…')");

// Values pasted into a $filter go through OData: string() quotes and escapes, guid() validates
$contacts = $exact->get('crm/Contacts', [
    '$filter' => 'LastName eq '.OData::string($lastName).' and Account eq '.OData::guid($accountId),
]);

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

Use one connection per Exact app and user, and `->division()` for another administration of the same app and user. Do not point two connections at the same Exact app and user: they share one refresh token, and each refresh invalidates the other's copy. A division is a request-time choice; the connection's tokens, locks and request sequence stay the same. `get`, `lazy()`, `post`, `put`, `delete` and `refresh()` use a private client for the connection and, for writes, its division. A picqer client you keep from `picqer()`, `call()` or `model()` does not receive the pair that `refresh()` stores until its own token expires or reloads: fetch a fresh one after a refresh.

Exact pads some codes with spaces up to their field width: VAT code 20 comes back as `"20 "`. `get()`, `lazy()`, `post()` and `put()` remove the trailing spaces of every field named `Code` or ending in `Code` (`VATCode`, `ItemCode`, ...), in expanded rows too. Set `trim_codes` (`EXACT_TRIM_CODES`) to `false` to get Exact's values unchanged. Picqer models are not changed.

`php artisan exact:divisions` lists the divisions the connected user can reach.

## Errors

Every exception extends `Fridzema\Exact\Exceptions\ExactException`.

| Exception | When | What to do |
|---|---|---|
| `ExactNotConnectedException` | No tokens, disconnected, refresh token refused (`invalid_grant`), or a 401 | Connect again |
| `ExactRejectedException` | Exact refused the request: a 4xx, or a 5xx with an Exact message on a read. `$e->status`, `$e->exactMessage` | Fix the request; nothing was created or changed |
| `ExactTransportException` | Timeout, connection failure, an answer that cannot be read, a 5xx without a message, **any 5xx on a write**, or a 1xx or 3xx answer to a write. `$e->exactMessage`. Also when a request waited too long for its turn or for the token lock, when the lock store fails, or when tokens cannot be stored locally; the message then says it was not sent | Check `outcome()`. `Unknown`: check before retrying a write |
| `ExactRateLimitedException` | 429. `$e->retryAt`, `$e->limit` (`minutely`, `daily` or `unknown`) | Retry after `retryAt` |
| `ExactConfigurationException` | Missing credentials, an invalid `base_url`, `timeout` or `request_wait`, a malformed division, a division or address that is not allowed, a cache store that cannot lock or keep the OAuth state or a refreshed pair | Fix the configuration |

`$e->exactMessage` is Exact's own message, such as `Verplicht: Artikelgroep`, or empty when Exact sent none. It never contains a page from a proxy or gateway; the status and a short excerpt of such an answer are in `getMessage()`. Exact sends validation errors as 400 or 500. A 500 on a write is still reported as `ExactTransportException`, because a 5xx does not prove that Exact stored nothing; show `exactMessage` and check before sending the write again.

Messages never contain a URL, a filter or a raw Exact answer. The original exception, available through `getPrevious()`, keeps the details for your logs, except for failures of the token endpoint (a refresh, `invalid_grant` included, or the OAuth code exchange): their request and answer hold credentials, so those exceptions have no previous exception on purpose.

### Was the request sent?

Every package exception has `outcome()`, which returns a `Fridzema\Exact\Exceptions\RequestOutcome`:

| Outcome | Meaning |
|---|---|
| `NotSent` | The request never left: nothing was created or changed. Sending it again is safe. |
| `Refused` | Exact received the request and refused it (a 4xx, a 429, a 401). Nothing was created or changed. |
| `Unknown` | The request may have taken effect. Check before sending a write again. |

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

Only `NotSent` makes it safe to send the same request again as it is. `Refused` covers validation errors (4xx), a 401 and a 429: sent again unchanged and at once, the request is refused again, so fix it, reconnect, or wait for `retryAt` first.

`outcome()` describes only the request that failed. In a `call()` callback that made a write and then failed on a second request, it says nothing about the first one: that write may have taken effect. Exceptions that are not this package's, such as one thrown by your own callback, pass through `call()` unchanged.

`NotSent` after a token problem means no business request went out; the token request itself may have reached Exact. A credential lock that could not be had in time also reports `NotSent`. `refresh()` makes no business request, so its "request was not sent" message only means the refresh was not sent.

[guides/writes-and-outcomes.md](guides/writes-and-outcomes.md) shows a write you can always account for: an attempt recorded before sending, a job that acts on each outcome, and a reconciliation after `Unknown`, a killed worker included.

## Rate limits

Exact allows a number of calls per minute and per day, per app and division. The package reads the limits from every response and keeps them in the cache, so every worker sees them. Add the job middleware to jobs that call Exact:

```php
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;

public function middleware(): array
{
    return [RespectExactRateLimits::for('default', $this->division, expectedCalls: 3)];
}
```

When fewer calls are left than the job needs, the job is released until the limit resets (the daily reset when the day is used up, otherwise the minute reset). A 429 throws `ExactRateLimitedException` and fires `ExactRateLimited`. `retryAt` is the later of the window's reset and the `Retry-After` header (seconds or an HTTP-date), also for a 429 from the token endpoint; with neither it is a minute from now. `$e->limit` is `daily` when no daily calls are left, `minutely` when the answer has minute headers, and `unknown` when it has neither. `RespectExactRateLimits` throws `ExactConfigurationException` when the connection is not configured or its configuration is invalid.

Limits are kept per Exact app (the same base URL and client ID) and division, so connections of one app share their quota. Counters from several answers are merged: a late answer never overwrites newer counters. The counters and the event use the division of the request itself, not the connection's default: a call made with `->division(7654321)` is counted against 7654321. A call without a division, such as `current/Me`, records no counters and fires the event with `division` null.

## Many workers

Exact does not allow parallel calls, and it rotates the refresh token on every refresh. The package coordinates both through `lock_store`, which every process must share:

- **One call at a time.** Every request of one Exact app (the same base URL and client ID) waits for the one before it, across connections, web requests, commands and queue workers. A request that waits longer than `request_wait` seconds (default 60) fails with `ExactTransportException` and is not sent. The same happens when the lock store errors: the request is refused rather than sent without its turn. The lock is held for a single HTTP request only, never across a `lazy()` loop or your callback. The OAuth code exchange takes its turn too. `timeout` must be above 0 and `request_wait` 0 or more, or the request is refused with `ExactConfigurationException` before it is sent. Turn it off with `EXACT_SEQUENTIAL_REQUESTS=false` if you coordinate calls yourself; the request lock is then skipped. Each response that carries a division then takes a short rate-limit merge lock instead: it waits up to 2 seconds, and when it cannot be taken the response's counters are skipped and reported.
- **One credential change at a time.** A refresh, the OAuth callback storing a new connection and `exact:disconnect` share one lock per connection. A refused refresh only marks the connection disconnected when the stored pair is still the one that was refused, so a reconnect is never undone by a late failure.
- **A refreshed pair is only replaced over the pair it refreshed.** The package stores it only while the connection still holds the refresh token it started from, so a late refresh cannot undo a reconnect or a disconnect. The credential lock is held for the whole refresh, from the token request to the write.
- **A refreshed pair is not lost silently.** Exact invalidates the old refresh token the moment it issues a new one. If storing the new pair fails, it is kept encrypted in the cache for up to 30 days, under a key derived from the replaced refresh token and `APP_KEY`, and stored on the next refresh, unless the connection was reconnected or disconnected in the meantime. Recovery therefore depends on that cache entry surviving and on every process sharing the cache. Rotating `APP_KEY` strands kept pairs until they expire. If the cache fails too, the next call reports `invalid_grant` and the connection needs `exact:connect`. When the cache cannot keep a pair whose write joins an open transaction on the token connection, the write goes ahead but is durable only once that transaction commits: if it rolls back, the package reports an `ExactTransportException` that says reconnection may be required.

Two settings matter for this:

- **`lock_store` must be shared by every process** (redis, memcached or database) and must not take its locks inside your own database transactions. A `database` store is refused only while a transaction is open, never outside one. While its lock connection (`lock_connection`, else `connection`, else the default connection) is inside an open transaction, every Exact request is refused with `ExactConfigurationException` before it is sent (unless `sequential_requests` is off), and so is a refresh: other processes cannot see a lock taken there. A refresh whose token write would join an open transaction is also refused while the store's own connection is inside a transaction, because the kept pair would roll back with it. Laravel's default `CACHE_STORE=database` with `EXACT_LOCK_STORE` unset is such a store: use redis, or give the store a `lock_connection` outside your transactions.
- **`EXACT_DB_CONNECTION`** (`database_connection`) names the database connection of the `exact_connections` table. Add a separate entry to `config/database.php` with the same credentials as your main connection, so token writes commit on their own and a rollback in your code cannot undo a refreshed pair. It must be a writer. Run the migration with the same value set. With the default (null) the tokens use your default connection, and a token write inside an open transaction is refused unless an independent shared store keeps the pair. The OAuth callback refuses to store a first pair inside a transaction. On MySQL and MariaDB the token connection's session must use UTC (`'timezone' => '+00:00'` on that connection): the package writes UTC wall clocks, and `timestamp` columns convert from the session time zone.

A custom `TokenRepository` takes part automatically: the package holds the locks around every call to `store()`, `markDisconnected()` and `forget()` that changes credentials. Its `get()` must read from storage every time, not from memory. A repository that only implements `TokenRepository` stores unconditionally: implement `Fridzema\Exact\Tokens\ConditionalTokenRepository` (`replace()`) to get the atomic replacement above. The package cannot see the transactions of a custom repository, so its `store()` must be durable when it returns and must not run inside a transaction the caller can roll back. `exact:doctor` skips its table and timezone checks for a custom repository and reports `[ok]` when it implements `ConditionalTokenRepository`, or `[warn]` that it stores unconditionally when it does not.

Run `php artisan exact:doctor` to check this setup. It prints one `[ok]`, `[warn]` or `[fail]` line per check (connections, lock store, token storage, stored tokens, connections that share an Exact app) and exits 1 when any check fails. `--online` also asks Exact for `current/Me` on every connected connection; without it nothing is sent. It never prints a token or a response body.

[guides/deployment.md](guides/deployment.md) shows the configuration: a redis or database lock store, the token connection, queues and Horizon.

## Keep the connection alive

Exact rotates the refresh token on every refresh, and an unused refresh token eventually expires. Refresh on a schedule so a quiet connection stays connected:

```php
// routes/console.php
Schedule::command('exact:refresh')->weekly();
```

`exact:refresh` only asks Exact for a new pair when the access token has expired. When another worker refreshed a moment ago, it reports that the tokens are still valid and sends nothing. `exact:refresh --force` refreshes early, but never within 570 seconds of the previous pair (30 seconds before its expiry): Exact only issues a new pair after that, and an earlier request may be refused and may cost the refresh token. Within that window `--force` sends nothing, says so and exits 0. In code, `$exact->refresh()` returns whether it stored a new pair; `refresh(force: true)` follows the same floor.

Listen to `ExactDisconnected` to tell someone to run `exact:connect` again.

## Events

| Event | Fired when |
|---|---|
| `ExactConnected` | The callback stored a new token pair |
| `ExactTokenRefreshed` | A refresh stored a new token pair. It fires after the credential lock is released; a listener that throws is reported, not thrown |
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
- `base_url` must be `https://host` (a port is allowed) with no path, query, fragment or user info. Plain `http` is accepted only for `127.0.0.1`, `localhost` and `::1`.
- Requests only go to the connection's own Exact host, and redirects are never followed, so the token cannot leave for another address. A 1xx or 3xx answer is a failure, not a success.
- Paths with dot segments or encoded separators (`%2e`, `%2f`, backslashes) and conflicting `_Division_` parameters are refused before sending. The legacy `docs/XMLUpload.aspx`, `XMLDownload.aspx` and `SysAttachment.aspx` pages count as division requests only with a `_Division_` parameter. With an allow-list, any other address that names a division, or none, is refused. `webUrl()` refuses a `_Division_` query key, because it sets the division itself.
- Guard and paging messages carry no URL, so a refused division in the middle of `lazy()` yields the rows of the current page first and then throws a message without an address.
- The OAuth code exchange runs through the package's own HTTP client, so Laravel's `ResponseReceived` event is not fired for it and Telescope and similar listeners do not record the token pair. `RequestSending` listeners still see the token request body (code and client secret): do not log request bodies for the token endpoint.

Report security issues as described in [SECURITY.md](SECURITY.md).

## Guides

- [Writes and outcomes](guides/writes-and-outcomes.md): record a write before it is sent, act on `outcome()`, and reconcile after `Unknown`.
- [Deployment](guides/deployment.md): the lock store, the token connection, queues and Horizon, Telescope, one connection per Exact app and user, custom token repositories, `exact:doctor` and tests.
- [Upgrading](UPGRADING.md): the steps from one release to the next.

## Compatibility

The package is in beta. Its public API is what this README documents:

- the `Exact` facade and the `ExactConnection` methods;
- the types they return: `ConnectionConfig` from `config()`, `RateLimits` from `rateLimits()` and `InMemoryTokenRepository` from `Exact::fake()`;
- the exceptions, their documented properties and `outcome()`, and `RequestOutcome`;
- the events;
- `TokenRepository` and `ConditionalTokenRepository`, with the `StoredTokens` they exchange, and `EloquentTokenRepository`, the default in the published config;
- `RespectExactRateLimits` and `RateLimitStore`;
- `OData`;
- `ExactResponse`, for your tests;
- the route names `exact.connect` and `exact.callback`, and the callback path `/{routes.prefix}/callback/{connection}`: every app registered at Exact has it as its redirect URI;
- the commands;
- the config keys and their environment variables;
- the columns of the `exact_connections` table.

What each `RequestOutcome` case means, as [Was the request sent?](#was-the-request-sent) describes it, is part of that API. A failure that starts to report another outcome is a breaking change.

Classes and methods marked `@internal`, and classes this README does not name, carry no promise. They can change in any release.

Raw picqer clients from `picqer()`, `call()` and `model()` carry picqer's guarantees only, for the `picqer/exact-php-client` versions that `composer.json` allows. Wrap their calls in `call()` to get this package's exceptions and their `outcome()`. A raw client does not receive a pair that the wrapper's `refresh()` stores until its own token expires or reloads: fetch a fresh one after a refresh.

During the beta, a breaking change comes only with a line under "Changed (may break …)" in [CHANGELOG.md](CHANGELOG.md). [UPGRADING.md](UPGRADING.md) has the steps. Semantic versioning applies from 1.0.

## Develop the package

```bash
composer test      # Pest, without the integration group
composer test:integration  # Redis and Postgres tests; needs both services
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
