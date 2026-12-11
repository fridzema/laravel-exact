# Changelog

All notable changes to `laravel-exact` will be documented in this file.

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
