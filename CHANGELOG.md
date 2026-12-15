# Changelog

All notable changes to `laravel-exact` will be documented in this file.

## v0.1.0-beta.1 - 2026-12-15

### Added

- `Fridzema\Exact\Support\OData` for values pasted into a `$filter`, since Exact has no parameter binding. `OData::string()` wraps a value in single quotes and doubles each single quote. `OData::guid()` returns a `guid'…'` literal for a canonical GUID and throws `InvalidArgumentException` for anything else.
- `guides/writes-and-outcomes.md`: record an attempt and a correlation value before a write, act on `outcome()`, reconcile after `Unknown` (no, one or several matches), and avoid repeated errors that count toward Exact's error limit.
- `guides/deployment.md`: the lock store topology, the token database connection, queues and Horizon, Telescope and HTTP events, one Exact app and user per connection, custom token repositories, `exact:doctor`, and `RefreshDatabase` in tests.
- `UPGRADING.md`: the steps from alpha.3 to alpha.4, from alpha.4 to alpha.5 and from alpha.5 to beta.1.
- A compatibility policy in the README: what the public API is, what raw picqer access guarantees, and how breaking changes are announced during the beta.

## v0.1.0-alpha.5 - 2026-12-15

### Changed (may break code written against alpha.4)

- `ExactTokenRefreshed` now fires after the credential lock is released, still before the waiting request is sent. A listener that throws is reported, not thrown, so it can no longer fail the refresh or the request.
- `RateLimitStore::record()` and `get()` take the Exact app (`ConnectionConfig::sequenceKey()`, the base URL plus client ID) and the division, and the cache key is `exact:rate-limits:{app}:{division}`. Connections of the same app now share quota. Counters kept by alpha.4 are ignored and expire within a day.
- `ExactRateLimitedException::$limit` and `ExactRateLimited::$limit` can be `'unknown'`: a 429 without rate-limit headers used to be reported as `'minutely'`. A `Retry-After` header on a 429, in seconds or as an HTTP-date, is honoured, also on the token endpoint: `retryAt` is the later of the window's reset and `Retry-After`. For `'unknown'` there is no window: `retryAt` is `Retry-After`, or 60 seconds from now without it.
- `RespectExactRateLimits` throws `ExactConfigurationException` for a connection that is not configured or whose configuration is invalid. It used to pass the job through without throttling.

### Added

- `php artisan exact:doctor` checks the configuration, the lock store, the token storage and the stored tokens, and prints one `[ok]`, `[warn]` or `[fail]` line per check. It exits 1 when any line is a fail. With `--online` it also asks Exact for `current/Me` on every connected connection; without it nothing is sent. For a custom `TokenRepository` it skips the table and timezone checks and reports `[ok]` when the repository implements `ConditionalTokenRepository`, else `[warn]`. It never prints a token, an authorization code, a response body or the stored last error.
- Rate-limit counters are merged monotonically: an answer that arrives late can no longer overwrite newer counters. With `sequential_requests` off, each merge takes its own short rate-limit merge lock and waits up to 2 seconds for it. A merge that cannot take it in time, or whose `database` lock store would take it inside an open transaction, is skipped and reported.

## v0.1.0-alpha.4 - 2026-12-15

### Changed (may break code written against alpha.3)

- `ExactTransportException` has a fifth constructor parameter, `RequestOutcome $outcome` (default `Unknown`). Code that constructs the exception keeps working. The exception is now also thrown for local storage failures, such as a cancelled token save.
- `base_url` must be `https://host[:port]` without a path, query, fragment or user info. Plain `http` is only accepted for `127.0.0.1`, `localhost` and `::1`. A misconfigured value throws `ExactConfigurationException`.
- The division guard refuses paths with dot segments or encoded separators (`%2e`, `%2f`, backslashes) and conflicting `_Division_` parameters before sending. The legacy pages `docs/XMLUpload.aspx`, `XMLDownload.aspx` and `SysAttachment.aspx` count as division requests only with a `_Division_` parameter; with an allow-list, any other address that names no division stays refused, "Other" ones included. Guard and paging messages no longer contain a URL. `lazy()` yields the rows of a page before it validates the next link.
- `ExactRateLimited::$division` and the stored rate-limit counters use the division of the request itself, not the connection's default. A request without a division (such as `current/Me`) records no counters and fires the event with `division` null.
- `exact.timeout` of 0 or less, or `exact.request_wait` below 0, throws `ExactConfigurationException` before sending. The connect timeout is fixed at 10 seconds. The credential lease is `request_wait + timeout + 10 + 30` seconds and the request lock `timeout + 10 + 15` seconds: leases are longer than in alpha.3.
- Coordination fails closed. When the lock store errors, the request is refused with `ExactTransportException` (`outcome()` is `NotSent`) instead of being sent without its turn. `sequential_requests=false` still skips the lock.
- A refreshed pair is stored only over the pair it replaced. A refresh that loses a race with a reconnect or a disconnect no longer overwrites it. The default `EloquentTokenRepository` does this atomically. A custom repository that implements only `TokenRepository` still stores unconditionally: implement `ConditionalTokenRepository::replace()` to get the guarantee.
- A refreshed pair that cannot be stored is kept encrypted in the cache for up to 30 days, under an HMAC of the replaced refresh token keyed with `APP_KEY`. Recovery depends on cache retention and on a cache every process shares; rotating `APP_KEY` strands kept pairs until they expire.
- A refresh whose token write would join the caller's open database transaction is refused before any token request when the pair could be lost with it: when the cache that keeps the pair is a `database` store whose connection is inside a transaction, or the `array` store outside unit tests. With a store outside the transaction, such as redis, the refresh goes ahead and the pair stays kept until the token connection commits. A `database` store whose lock connection is inside an open transaction is refused too (see below). The OAuth callback refuses to store a first pair inside a transaction. Set `EXACT_DB_CONNECTION` or use a redis lock store. Test suites that use `RefreshDatabase` or an in-memory database with a separate token connection must migrate that connection too.
- The wrapper operations (`get`, `lazy`, `post`, `put`, `delete`, `refresh`) use a private picqer client, and writes use the connection's division. A picqer client you kept from `picqer()`, `call()` or `model()` does not receive the pair `refresh()` stores until its own token expires or reloads.
- A forced refresh (`refresh(force: true)`, `exact:refresh --force`) is suppressed until strictly after 570 seconds from issuance (30 seconds before the expiry). `exact:refresh --force` then explains the 570-second rule and exits 0.
- 1xx and 3xx answers are no longer success. A GET or HEAD throws `ExactRejectedException`, a write throws `ExactTransportException` with outcome `Unknown`, and a token request is `NotSent`. The OAuth exchange also rejects a missing or invalid `expires_in` (it used to fall back to 600) and an empty or 204 token answer.
- `webUrl()` refuses any `_Division_` query key, in any case, and the page and GUID checks no longer accept a trailing newline.
- The OAuth code exchange runs through the package's own HTTP client: no `ResponseReceived` event, and it takes its turn in the request sequence. The callback answers 502 when the state cannot be checked, when the exchange fails (Exact refuses the code, cannot be reached or answers without a token pair), when it cannot be coordinated (the credential lock or the request turn) and when the new pair cannot be stored. A storage arrangement that could lose the first pair is refused before the exchange with `ExactConfigurationException`, a configuration error (500 by default).
- Token instants are stored in UTC in any application timezone. alpha.3 stored the authorization expiry in local time, the refreshed expiry in UTC and the lifecycle fields in local time; the model now reads every value as UTC (see the upgrade notes).
- `composer test` excludes the `integration` group.
- Every request that takes its turn in the request sequence is refused with `ExactConfigurationException` (`outcome()` `NotSent`) before anything is sent while the `database` lock store's lock connection (`lock_connection`, else `connection`, else the default connection) is inside an open transaction: other processes cannot see a lock taken there. alpha.3 sent such requests. This hits Laravel's default `CACHE_STORE=database` with `EXACT_LOCK_STORE` unset inside `DB::transaction()` on every call, not only when a token is refreshed. `sequential_requests=false` skips the check with the lock.
- A 4xx answer from the token endpoint during a refresh, other than `invalid_grant` and 429, throws `ExactTransportException` with outcome `NotSent`. alpha.3 threw `ExactRejectedException`, or `ExactNotConnectedException` for a 401. A 429 still throws `ExactRateLimitedException`, now with outcome `NotSent`.
- Exceptions for a failed token request, `ExactNotConnectedException` for `invalid_grant` included, no longer carry a previous exception: the request and its answer hold credentials.
- `StoredTokens` and `ExactConnectionRecord` instants (`expiresAt`, `connectedAt`, `refreshedAt`, `disconnectedAt` and their columns) come back as `CarbonImmutable` in the UTC timezone instead of the application timezone. The instants are the same; formatting one without `setTimezone()` shows UTC. `exact:status` prints them as ISO-8601 with the offset, in `app.timezone`.
- The package now requires Laravel 12.77 or 13.46 and later, the versions its CI tests. Before, a `database` lock store failed on Laravel 12.0–12.21.

### Added

- `ExactException::outcome()` returning `Fridzema\Exact\Exceptions\RequestOutcome` (`NotSent`, `Refused`, `Unknown`): whether the failing request was sent. It describes only that request.
- `Fridzema\Exact\Tokens\ConditionalTokenRepository` with `replace($name, $expectedRefreshToken, $tokens)`, implemented by `EloquentTokenRepository` and `InMemoryTokenRepository`.
- `EXACT_DB_CONNECTION` (`database_connection`): the database connection of the `exact_connections` table. The published migration honours it.
- `composer test:integration`: Redis and Postgres tests, run in CI as a separate job.
- CI tests PHP 8.6 with Laravel 13. Laravel 12 is tested on PHP 8.3 to 8.5: its own code raises PHP 8.6 deprecations.

### Fixed

- A refresh keeps the credential lock from the token request to the write.
- `exact:disconnect` removes a connection whose stored tokens no longer decrypt, for example after an `APP_KEY` change. Other calls on such a connection still fail with Laravel's `DecryptException` until it is disconnected and connected again.
- Chained refreshed pairs are recovered in order.
- A rate-limited `get()` inside `call()` fires `ExactRateLimited` once, not twice.

### Upgrade from alpha.3

1. Pause queue workers and scheduled calls to Exact (`exact:refresh` included) for the duration of the upgrade.
2. Back up the `exact_connections` table, securely: it holds encrypted tokens and is only readable with your `APP_KEY`.
3. Update the package and merge the newly published config: `php artisan vendor:publish --tag=exact-config` (review the diff, do not overwrite blindly). Check that `base_url` is `https://host` without a path.
4. Verify the actual connections your processes use: the database connection that writes tokens, the cache store that holds recovery data and the one that holds the locks. They must be shared by every process; the lock store must not run inside your own transactions. With `EXACT_LOCK_STORE` unset and `CACHE_STORE=database` (Laravel's default), every Exact call made inside `DB::transaction()` is now refused with `ExactConfigurationException`: set `EXACT_LOCK_STORE=redis`, give the database cache store a `lock_connection` outside your transactions, or move the calls out of the transaction. On MySQL and MariaDB, set the session of the token connection to UTC (`'timezone' => '+00:00'` on that connection in `config/database.php`): `timestamp` columns convert between the session time zone and UTC, and the package writes UTC wall clocks. Values written while the session used another zone read back shifted once the session is UTC; treat them like the local values in step 6.
5. An existing migration does not rerun. If you keep the table where it is, nothing changes. If you move it to `EXACT_DB_CONNECTION`, create the table on the destination explicitly first (publish the migration again and run it with the new value set, or create the schema by hand), copy the encrypted rows with the same `APP_KEY`, compare row counts, check that each row decrypts, and keep the old table as a rollback copy until the connection works.
6. Timestamps. alpha.3 stored the authorization expiry in local time, the refreshed expiry in UTC and `connected_at`, `refreshed_at` and `disconnected_at` in local time. The new cast reads all of them as UTC. If the application timezone is UTC, nothing shifts. For any other timezone, reauthorize the affected connections during maintenance (`exact:disconnect`, then `exact:connect`) unless you know the origin and offset of every value. Where you do, convert local values to UTC once and leave UTC instants untouched. Recreate records you cannot classify via disconnect and connect, after confirming that access is wanted. Do not use a forced refresh as a migration: it only refreshes outside the 570-second window and changes none of the lifecycle fields. The tested cases include the repeated hour of a daylight-saving fall-back (both 02:30 instants), the spring-forward gap and future-dated expiries.
7. Before you resume workers, check for each connection: `php artisan exact:status` (expiry and connection status; times are shown in `app.timezone` with their offset) and one read, such as `php artisan exact:divisions`.

## v0.1.0-alpha.3 - 2026-12-14

### Changed (may break code written against alpha.2)

- `get()`, `lazy()`, `post()` and `put()` remove the trailing spaces Exact pads codes with (`"20 "` becomes `"20"`) in every field named `Code` or ending in `Code`, in expanded rows too. Set `trim_codes` to `false` for the old behaviour.

### Added

- `ExactConnection::salesInvoiceUrl($invoiceId)`: the page of a sales invoice or credit note in Exact's web app (`docs/SlsEntrySalesInvoice.aspx`; `SlsInvoice.aspx` answers 404), for "Open in Exact" links.
- `ExactConnection::webUrl($page, $query)`: any other page of the web app in the connection's division.

## v0.1.0-alpha.2 - 2026-12-11

### Changed (may break code written against alpha.1)

- A 5xx on a write (POST, PUT, DELETE) throws `ExactTransportException` instead of `ExactRejectedException`: a 5xx does not prove nothing was stored. Exact's message stays available as `$e->exactMessage`.
- `ExactRejectedException::$exactMessage` holds only Exact's own message, or is empty. A gateway or proxy page goes into `getMessage()` as a short excerpt.
- Exception messages no longer contain URLs, filters or raw answers.
- `ExactConnection::refresh()` only refreshes an expired access token and returns whether it stored a new pair; pass `force: true` for the old behaviour. `exact:refresh` gained `--force`.
- `ExactRateLimited::$division` is `?int`: null for calls without a division.
- `picqer()` and `model()` throw `ExactNotConnectedException` when there are no usable tokens.
- Malformed `division`, `allowed_divisions` or `require_allowed_divisions` values throw `ExactConfigurationException` instead of being read loosely.
- `OAuthState` stores the connection and an optional owner instead of a plain string; states issued by alpha.1 are refused after the upgrade.

### Added

- `require_allowed_divisions`: an empty `allowed_divisions` then refuses every division.
- Every outgoing request is checked against the connection's host and allowed divisions, including picqer models, the raw picqer connection and XML/file downloads. Redirects are not followed.
- Requests of one Exact app run one at a time across processes (`sequential_requests`, `request_wait`).
- Refresh, reconnect and disconnect share one credential lock. A refused refresh only disconnects the pair it refused. A refreshed pair that cannot be stored is kept in the cache and stored on the next refresh.
- OAuth states are checked and removed atomically, survive a callback for the wrong connection, and are bound to the browser session when started from the connect route.
- CI: composer audit, a read-only style check, an install into a fresh Laravel app, and a manual release workflow that tags the commit it tested.

### Fixed

- Installing into a new Laravel app failed on Guzzle 8: the README now installs with `-W`, which moves Guzzle to 7.x as `picqer/exact-php-client` requires.

- `lazy()` collected with `iterator_to_array()` lost rows: every page restarted the keys at zero. Paging also stops on a repeated next-page link, a page that is not a collection, a next-page link to another host or division, and no longer follows a stale link after a 204.
- The connect route answered 500 instead of 404 for an unknown connection.
- A cache store that cannot keep the OAuth state (null, or array outside tests) failed with a misleading 403 at the callback; `exact:connect` and the connect route now fail with a configuration error.
- `exact:divisions` failed when no division was configured and the user's current division was not in `allowed_divisions`.
- A connection name with a dot could reach nested configuration.

## v0.1.0-alpha.1 - 2026-12-11

First version.

- Named connections with a default division and an optional division allow-list.
- OAuth connect via `exact:connect` or an opt-in, Gate-protected route; one-time `state`.
- Tokens encrypted in the `exact_connections` table; refreshed once under a cache lock; `invalid_grant` marks the connection disconnected.
- `get`, `post`, `put`, `delete`, `lazy()` paging and picqer models on every connection.
- Five exception types; rate limits tracked from every response; `RespectExactRateLimits` job middleware.
- Commands: `exact:connect`, `exact:status`, `exact:refresh`, `exact:divisions`, `exact:disconnect`.
- Events: `ExactConnected`, `ExactTokenRefreshed`, `ExactDisconnected`, `ExactRateLimited`.
- Testing helpers: `Exact::fake()` and `ExactResponse`.
