# Changelog

All notable changes to `laravel-exact` will be documented in this file.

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
