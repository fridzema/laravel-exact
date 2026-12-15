# Upgrading

Upgrade one release at a time. From an older alpha, work through the sections in order. [CHANGELOG.md](CHANGELOG.md) lists every change; this file lists what to do.

## From alpha.3 to alpha.4

alpha.4 changes how tokens are stored, locked and timestamped. Its "Changed (may break code written against alpha.3)" list in [CHANGELOG.md](CHANGELOG.md) covers the code changes.

alpha.4 requires Laravel 12.77+ or 13.46+. On an older Laravel, `composer update fridzema/laravel-exact` cannot move `laravel/framework` and can leave the package at the old version. Upgrade Laravel first, or update with `-W` (`composer update fridzema/laravel-exact -W`). Then confirm the installed versions with `composer show fridzema/laravel-exact` and `php artisan --version`.

These are its upgrade steps, as the CHANGELOG states them:

1. Pause queue workers and scheduled calls to Exact (`exact:refresh` included) for the duration of the upgrade.
2. Back up the `exact_connections` table, securely: it holds encrypted tokens and is only readable with your `APP_KEY`.
3. Update the package and merge the newly published config: `php artisan vendor:publish --tag=exact-config` (review the diff, do not overwrite blindly). Check that `base_url` is `https://host` without a path.
4. Verify the actual connections your processes use: the database connection that writes tokens, the cache store that holds recovery data and the one that holds the locks. They must be shared by every process; the lock store must not run inside your own transactions. With `EXACT_LOCK_STORE` unset and `CACHE_STORE=database` (Laravel's default), every Exact call made inside `DB::transaction()` is now refused with `ExactConfigurationException`: set `EXACT_LOCK_STORE=redis`, give the database cache store a `lock_connection` outside your transactions, or move the calls out of the transaction. On MySQL and MariaDB, set the session of the token connection to UTC (`'timezone' => '+00:00'` on that connection in `config/database.php`): `timestamp` columns convert between the session time zone and UTC, and the package writes UTC wall clocks. Values written while the session used another zone read back shifted once the session is UTC; treat them like the local values in step 6.
5. An existing migration does not rerun. If you keep the table where it is, nothing changes. If you move it to `EXACT_DB_CONNECTION`, create the table on the destination explicitly first (publish the migration again and run it with the new value set, or create the schema by hand), copy the encrypted rows with the same `APP_KEY`, compare row counts, check that each row decrypts, and keep the old table as a rollback copy until the connection works.
6. Timestamps. alpha.3 stored the authorization expiry in local time, the refreshed expiry in UTC and `connected_at`, `refreshed_at` and `disconnected_at` in local time. The new cast reads all of them as UTC. If the application timezone is UTC, nothing shifts. For any other timezone, reauthorize the affected connections during maintenance (`exact:disconnect`, then `exact:connect`) unless you know the origin and offset of every value. Where you do, convert local values to UTC once and leave UTC instants untouched. Recreate records you cannot classify via disconnect and connect, after confirming that access is wanted. Do not use a forced refresh as a migration: it only refreshes outside the 570-second window and changes none of the lifecycle fields. The tested cases include the repeated hour of a daylight-saving fall-back (both 02:30 instants), the spring-forward gap and future-dated expiries.
7. Before you resume workers, check for each connection: `php artisan exact:status` (expiry and connection status; times are shown in `app.timezone` with their offset) and one read, such as `php artisan exact:divisions`.

## From alpha.4 to alpha.5

alpha.5 has no new migration and no new config keys.

1. Update the package: `composer update fridzema/laravel-exact -W`. Then confirm the installed version with `composer show fridzema/laravel-exact`.
2. Check your `ExactTokenRefreshed` listeners. The event now fires after the credential lock is released, still before the waiting request is sent. A listener that throws is reported, not thrown, so it can no longer fail the refresh or the request. A check that relied on failing them must move elsewhere.
3. Handle `'unknown'` wherever you read `ExactRateLimitedException::$limit` or `ExactRateLimited::$limit`. A 429 without rate-limit headers used to be reported as `'minutely'`. A `Retry-After` header on a 429, in seconds or as an HTTP-date, is now honoured, also on the token endpoint: `retryAt` is the later of the window's reset and `Retry-After`. For `'unknown'` there is no window: `retryAt` is `Retry-After`, or 60 seconds from now without it.
4. If you call `RateLimitStore::record()` or `get()` yourself, pass the Exact app (`ConnectionConfig::sequenceKey()`, the base URL plus client ID) and the division. Connections of the same app now share quota. Counters kept by alpha.4 are ignored and expire within a day.
5. With `EXACT_SEQUENTIAL_REQUESTS=false`, every response that carries a division now takes a short rate-limit merge lock. It waits up to 2 seconds; when the lock cannot be taken, the merge is skipped and reported.
6. Check the connection names you pass to `RespectExactRateLimits::for()`. A connection that is not configured, or whose configuration is invalid, now throws `ExactConfigurationException`. It used to pass the job through without throttling.
7. Run `php artisan exact:doctor`, new in alpha.5, and fix every `[fail]` line.

## From alpha.5 to beta.1

beta.1 only adds. Nothing in it breaks code written against alpha.5.

1. Update the package: `composer update fridzema/laravel-exact -W`. A `^0.1@alpha` constraint already allows beta.1. Then confirm the installed version with `composer show fridzema/laravel-exact`.
2. Optional: build `$filter` values with `OData::string()` and `OData::guid()` instead of quoting them by hand. `guid()` throws `InvalidArgumentException` for anything but a canonical GUID.
3. Read [Compatibility](README.md#compatibility). During the beta, a breaking change comes only with a "Changed (may break …)" line in the CHANGELOG.
4. Compare your writes with [guides/writes-and-outcomes.md](guides/writes-and-outcomes.md) and your setup with [guides/deployment.md](guides/deployment.md). Then run `php artisan exact:doctor`.
