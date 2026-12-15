# Deployment

This guide covers the setup around the package in production: where locks and tokens live, how queue workers and Horizon behave, what Telescope and HTTP listeners see, and how many connections you need. [What the package guarantees](#what-the-package-guarantees) explains the coordination. The rest of this guide shows the configuration that keeps it.

After every change below, run `php artisan exact:doctor` with the same environment as your workers. See [Check the setup](#check-the-setup).

## What the package guarantees

Exact does not allow parallel calls, and it rotates the refresh token on every refresh. The package coordinates both through `lock_store`.

### One call at a time

Every request of one Exact app (the same base URL and client ID) waits for the one before it, across connections, web requests, commands and queue workers. The OAuth code exchange takes its turn too.

- The lock is held for a single HTTP request only, never across a `lazy()` loop or your callback.
- A request that waits longer than `request_wait` seconds (default 60) fails with `ExactTransportException` and is not sent. The same happens when the lock store errors: the request is refused rather than sent without its turn.
- `timeout` must be above 0 and `request_wait` 0 or more. Otherwise the request is refused with `ExactConfigurationException` before it is sent.
- `EXACT_SEQUENTIAL_REQUESTS=false` turns this off, for when you coordinate calls yourself. The request lock is then skipped, and rate-limit counters are merged under a short lock of their own; see [How calls are counted](errors.md#how-calls-are-counted).

### One credential change at a time

A refresh, the OAuth callback that stores a new connection and `exact:disconnect` share one lock per connection. The lock is held for the whole refresh, from the token request to the write.

- A refused refresh token marks the connection disconnected and fires `ExactDisconnected`. It is never retried in silence.
- A refused refresh only marks the connection disconnected when the stored pair is still the one that was refused. A late failure never undoes a reconnect.
- A refreshed pair is stored only while the connection still holds the refresh token it started from. A late refresh cannot undo a reconnect or a disconnect.

### A refreshed pair is not lost silently

Exact invalidates the old refresh token the moment it issues a new one. If storing the new pair fails, the package keeps it encrypted in the cache for up to 30 days, under a key derived from the replaced refresh token and `APP_KEY`. The next refresh stores it, unless the connection was reconnected or disconnected in the meantime.

- Recovery depends on that cache entry surviving, and on every process sharing the cache.
- Rotating `APP_KEY` strands kept pairs until they expire.
- If the cache fails too, the next call reports `invalid_grant` and the connection needs `exact:connect`.
- When the cache cannot keep a pair whose write joins an open transaction on the token connection, the write goes ahead but is durable only once that transaction commits. If it rolls back, the package reports an `ExactTransportException` that says reconnection may be required.

## One lock store for every process

`lock_store` (`EXACT_LOCK_STORE`) names the cache store the package coordinates through. When it is unset, the package uses your default cache store (`CACHE_STORE`). The store holds:

- the request turn: one Exact call at a time per Exact app;
- the credential lock: one refresh, connect or disconnect at a time per connection;
- the rate-limit counters, per Exact app and division;
- the OAuth `state` of a connect attempt, for 10 minutes;
- a refreshed pair that could not be stored, for up to 30 days.

Every process that calls Exact must reach the same store: web servers, queue workers, the scheduler and Artisan commands.

| Store | Use |
|---|---|
| `redis`, `memcached` | Shared by every server. The simplest choice. |
| `database` | Shared by every server, if its locks stay outside your transactions. See below. |
| `file` | One server only. `exact:doctor` warns. |
| `array` | Tests only. `exact:doctor` warns, and `exact:connect` and the connect route refuse it outside tests. |

```dotenv
EXACT_LOCK_STORE=redis
```

Two things lose what the store holds, kept pairs included:

- `php artisan cache:clear` on that store. Do not run it in a deploy script while workers call Exact.
- An eviction policy that drops keys under memory pressure. Give the store memory to spare.

## Locks outside your transactions

A `database` store takes its locks on its `lock_connection`, else its `connection`, else your default connection. Other processes cannot see a lock taken inside an open transaction. So while that connection is inside a transaction, every Exact request is refused with `ExactConfigurationException` before it is sent, unless `sequential_requests` is off. A refresh is refused too.

A refresh whose token write would join an open transaction is also refused while the store's own connection is inside a transaction, because the kept pair would roll back with it. Outside a transaction, a `database` store is never refused.

Laravel's default `CACHE_STORE=database` with `EXACT_LOCK_STORE` unset is such a store: every Exact call inside `DB::transaction()` is refused. Pick one of these:

1. Use redis: `EXACT_LOCK_STORE=redis`.
2. Give the package a `database` store on a connection of its own. The `exact` database connection is described under [The token connection](#the-token-connection):

    ```php
    // config/cache.php, under 'stores'
    'exact' => [
        'driver' => 'database',
        'connection' => 'exact',
        'table' => 'cache',
        'lock_connection' => 'exact',
        'lock_table' => 'cache_locks',
    ],
    ```

    ```dotenv
    EXACT_LOCK_STORE=exact
    ```

3. Move the Exact calls out of the transaction. An Exact write does not roll back with your transaction anyway.

## The token connection

`EXACT_DB_CONNECTION` (`database_connection`) names the database connection of the `exact_connections` table. Give it a connection entry of its own, with the same database and credentials as your main connection. Token writes then commit on their own, and a rollback in your code cannot undo a refreshed pair.

```php
// config/database.php, under 'connections'
'exact' => [
    'driver' => 'mysql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '3306'),
    'database' => env('DB_DATABASE', 'laravel'),
    'username' => env('DB_USERNAME', 'root'),
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'timezone' => '+00:00', // MySQL and MariaDB: the package writes UTC
],
```

```dotenv
EXACT_DB_CONNECTION=exact
```

- It must be a writer.
- Set it before `php artisan migrate`: the published migration creates the table on this connection. An existing table does not move by itself; the [upgrade notes](../UPGRADING.md#from-alpha3-to-alpha4) describe the move (step 5).
- On MySQL and MariaDB its session must run in UTC, as above: the package writes UTC wall clocks, and `timestamp` columns convert from the session time zone. `exact:doctor` checks this.
- Every process must use the same value.

Without it (null, the default) the tokens use your default connection. A token write inside an open transaction is then refused, unless an independent shared store keeps the pair. The OAuth callback refuses to store a first pair inside a transaction.

## Queues and Horizon

Exact allows one call at a time per app. More workers do not make more calls: they wait for their turn. Put the jobs that call Exact on a queue of their own, with few processes.

```php
// config/horizon.php, in your environment's supervisors
'exact' => [
    'connection' => 'redis',
    'queue' => ['exact'],
    'maxProcesses' => 2,
    'timeout' => 240,
],
```

```php
// config/queue.php, under 'connections'
'redis' => [
    // ...
    'retry_after' => 300, // above the job timeout of 240
],
```

- **Timeouts.** Each call can wait up to `request_wait` seconds (default 60) for its turn and then take up to `timeout` seconds (default 30). A call that first refreshes the token takes longer. With the defaults it can take about 200 seconds: 20 for the credential lock, 60 + 30 for the token request and 60 + 30 for the call itself. That is far more than the 60 seconds `queue:work` allows by default. Give Exact jobs a timeout of about 240 seconds, as above. A job killed mid-request leaves a write with an unknown outcome.
- **`retry_after`.** The queue connection's `retry_after` must exceed the job timeout. Otherwise a second worker starts a job that is still running, and a write can go out twice. Laravel's default for Redis is 90 (`REDIS_QUEUE_RETRY_AFTER`), which is too low. It applies to every queue on that connection: give the Exact queue a connection of its own if your other jobs need a lower value.
- **Rate limits.** Add `RespectExactRateLimits` to every job that calls Exact. It releases the job until the limit resets, and each release counts as an attempt: give such jobs `retryUntil()` instead of a small `$tries`. See [Rate limits](errors.md#rate-limits).
- **Writes.** Record each write before it is sent and reconcile when its outcome is unknown. [writes-and-outcomes.md](writes-and-outcomes.md) shows a job that survives a killed worker.
- **State.** The manager is bound as a scoped instance, under Octane too: each request and each queued job starts with fresh connections, and nothing about one connection leaks into another. Tokens are read from storage before every call, so all workers see a refresh by one of them.

## Keep the connection alive

Exact rotates the refresh token on every refresh, and an unused refresh token eventually expires. Refresh on a schedule so a quiet connection stays connected:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('exact:refresh')->weekly();
```

- `exact:refresh` only asks Exact for a new pair when the access token has expired. When another worker refreshed a moment ago, it reports that the tokens are still valid and sends nothing.
- `exact:refresh --force` refreshes early, but never within 570 seconds of the previous pair (30 seconds before its expiry). Exact only issues a new pair after that, and an earlier request may be refused and may cost the refresh token. Within that window `--force` sends nothing, says so and exits 0.
- In code, `$exact->refresh()` returns whether it stored a new pair. `refresh(force: true)` follows the same floor.
- Listen to `ExactDisconnected` to tell someone to run `exact:connect` again.

## Telescope and HTTP events

Exact calls run through Laravel's HTTP client stack: `Http::fake()`, `Http::assertSent()`, `Http::preventStrayRequests()` and global HTTP middleware apply to every call, token requests included.

- `RequestSending` fires for every Exact request. `ResponseReceived` and `ConnectionFailed` do not: Laravel fires those only for requests sent with `Http::get()`, `Http::post()` and the like, and the package sends through picqer.
- Telescope's HTTP client watcher records `ResponseReceived` and `ConnectionFailed`, so it shows no Exact calls and no token answers.
- A `RequestSending` listener or a global request middleware sees each request in full: the `Authorization` header with the access token, and for `/api/oauth2/token` the refresh token, the authorization code and the client secret in the body. Log the method and the path at most. Never log headers or bodies.
- Package exceptions never carry a URL, a filter or a raw Exact answer in their message. The previous exception keeps the details for your logs, and can hold the request URL with its `$filter` and Exact's answer. An error tracker that records previous exceptions stores them. Failures of the token endpoint have no previous exception.
- The package's events (`ExactConnected`, `ExactTokenRefreshed`, `ExactDisconnected`, `ExactRateLimited`) carry the connection name. `ExactDisconnected` adds the reason, and `ExactRateLimited` the division, `retryAt` and `limit`. No event carries a token. Listen to `ExactDisconnected` and `ExactRateLimited` for alerts.

## One Exact app and user per connection

A connection is one Exact app (its client ID) and one Exact user (the person who approved it). Exact keeps one refresh token per app and user, and every refresh invalidates the previous one. Two connections with the same app and user invalidate each other.

Reach another administration of the same app and user with `->division()`, not with a second connection:

```php
use Fridzema\Exact\Facades\Exact;

$exact = Exact::connection(); // one connection, one refresh token

$first = $exact->division(1234567)->get('crm/Accounts', ['$select' => 'ID,Name']);
$second = $exact->division(7654321)->get('crm/Accounts', ['$select' => 'ID,Name']);
```

- `division()` returns a new `ExactConnection` for the same tokens, locks and request turn.
- `get()`, `lazy()`, `post()`, `put()`, `delete()` and `refresh()` use a private picqer client for the connection and, for writes, its division. A client you keep from `picqer()`, `call()` or `model()` is separate: fetch a fresh one after a refresh.
- Connections of one Exact app share the request turn and the rate-limit counters, whatever their names.
- Give every environment its own Exact app. A staging server that shares the production app and user disconnects production. Use `allowed_divisions` to keep it away from production administrations; see [Division guard](security.md#division-guard).
- `exact:doctor` warns when two connections share `base_url` and `client_id`. That is only right when they are signed in as different Exact users.

## Custom token repositories

`token_repository` in `config/exact.php` names the class that stores the tokens. The default is `EloquentTokenRepository`. A custom class implements `Fridzema\Exact\Tokens\TokenRepository`, and should implement `ConditionalTokenRepository`:

```php
namespace App\Exact;

use Fridzema\Exact\Tokens\ConditionalTokenRepository;
use Fridzema\Exact\Tokens\StoredTokens;

final class KeyValueTokenRepository implements ConditionalTokenRepository
{
    public function get(string $name): ?StoredTokens
    {
        // Read from storage on every call, never from memory: another worker may have refreshed.
    }

    public function store(string $name, StoredTokens $tokens): void
    {
        // Encrypt. Durable when this returns, outside any transaction a caller can roll back.
        // Set connectedAt the first time and refreshedAt after that; clear a disconnected state.
    }

    public function replace(string $name, string $expectedRefreshToken, StoredTokens $tokens): bool
    {
        // Atomically: store only while a connected record holds $expectedRefreshToken.
        // Return false when the record is missing, disconnected or holds another refresh token.
    }

    public function markDisconnected(string $name, string $error): void
    {
        // Record that the tokens no longer work, so calls stop before reaching Exact.
    }

    public function forget(string $name): void
    {
        // Remove the connection.
    }
}
```

- The package holds its locks around every `store()`, `markDisconnected()` and `forget()` that changes credentials. Your class does not lock for that.
- The package cannot see your class's transactions. A `store()` that only becomes durable when someone else commits can lose a refreshed pair.
- A class that implements only `TokenRepository` stores unconditionally: a refresh that loses a race with a reconnect or a disconnect overwrites it. `replace()` prevents that.
- `StoredTokens` instants are `CarbonImmutable` in UTC. Store them as UTC.
- `EloquentTokenRepository` and `InMemoryTokenRepository` in `src/Tokens/` are working examples.
- `exact:doctor` skips its table and timezone checks for a custom class. It reports `[ok]` when the class implements `ConditionalTokenRepository` and `[warn]` when it does not.

## Check the setup

`php artisan exact:doctor` prints one `[ok]`, `[warn]` or `[fail]` line per check and exits 1 when any check fails. It checks:

- every connection's configuration, and connections that share an Exact app;
- the lock store: it takes and releases a test lock, warns for `file` and `array`, and for a `database` store checks that its connections are not your default connection and not inside a transaction;
- the token connection, the `exact_connections` table and, on MySQL and MariaDB, the session timezone;
- the token repository;
- the stored tokens of every connection.

Run it on a server after each deploy, with the environment of your workers, not of your laptop. Without `--online` it sends nothing to Exact. `--online` also asks Exact for `current/Me` on every connected connection. It never prints a token or a response body.

## Tests

A test suite that uses `RefreshDatabase` runs each test inside a transaction. With `CACHE_STORE=database` and no `EXACT_LOCK_STORE`, the lock store's connection is inside that transaction, so every Exact call in a test is refused with `ExactConfigurationException` before it is sent. `Exact::fake()` and `Http::fake()` do not change that.

Use the array store in tests:

```xml
<!-- phpunit.xml -->
<env name="EXACT_LOCK_STORE" value="array"/>
```

The array store is accepted in tests, the connect flow included. A suite with a separate token connection must migrate that connection too. See [Testing your app](../README.md#testing-your-app).
