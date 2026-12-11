# Security Policy

## Reporting a vulnerability

Please do not open a public issue. Report vulnerabilities privately through
[GitHub security advisories](https://github.com/fridzema/laravel-exact/security/advisories/new).
You will get a reply within a few working days.

## How this package handles secrets

- Exact access and refresh tokens are stored with Laravel's `encrypted` cast, so they are
  encrypted with your `APP_KEY`. Rotating `APP_KEY` makes the stored tokens unreadable:
  reconnect with `php artisan exact:connect` afterwards.
- The OAuth `state` is random, single use and expires after 10 minutes.
- The optional web route that starts a connection is off by default and requires a Gate
  ability when enabled. The callback only accepts a valid `state`.
- Exact allows one active refresh token per app and user. Do not connect the same Exact
  user and app from two environments: the second connection disconnects the first.
