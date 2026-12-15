# Security

This guide covers how the package protects tokens, the OAuth flow and your administrations, and what you need to set up for it. To report a vulnerability, follow [SECURITY.md](../SECURITY.md).

## Tokens

- Tokens are encrypted at rest with `APP_KEY`. When you rotate `APP_KEY` without `APP_PREVIOUS_KEYS`, stored tokens can no longer be read: connect again.
- Exact allows one active refresh token per app and user. Two apps or environments that share one Exact app and user disconnect each other. Give each environment its own Exact app.

## The OAuth flow

- The `state` is random, works once, is bound to one connection and expires after 10 minutes. It is checked and removed in one step, and a callback for the wrong connection does not use it up.
- A state from the browser start route is also bound to that browser's session, so a leaked callback link cannot be completed elsewhere. The callback route therefore needs session middleware (`web`, the default).
- The browser start route is off by default and needs a Gate ability.

## Division guard

Use `allowed_divisions` to keep a test environment away from production administrations:

```dotenv
EXACT_ALLOWED_DIVISIONS=1234567
EXACT_REQUIRE_ALLOWED_DIVISIONS=true
```

Every request is checked just before it leaves, whoever built it:

- `get()`, `post()`, `put()` and `delete()`;
- `lazy()` and its next-page links;
- picqer models, and the raw picqer connection after `setDivision()`;
- picqer's XML and file downloads, by their `_Division_` parameter.

With a non-empty list or `require_allowed_divisions`, an address that names no division is refused, except `current/` and `system/Users`, which belong to the user. Set `require_allowed_divisions` to make an empty list refuse every division, so a missing setting cannot open every administration.

A refused division in the middle of `lazy()` yields the rows of the current page first and then throws. Guard and paging messages carry no URL.

## Where requests can go

- `base_url` must be `https://host` (a port is allowed) with no path, query, fragment or user info. Plain `http` is accepted only for `127.0.0.1`, `localhost` and `::1`.
- Requests only go to the connection's own Exact host, and redirects are never followed, so the token cannot leave for another address. A 1xx or 3xx answer is a failure, not a success.
- Paths with dot segments or encoded separators (`%2e`, `%2f`, backslashes) and conflicting `_Division_` parameters are refused before sending.
- The legacy `docs/XMLUpload.aspx`, `XMLDownload.aspx` and `SysAttachment.aspx` pages count as division requests only with a `_Division_` parameter. With an allow-list, any other address that names a division, or none, is refused.
- `webUrl()` refuses a `_Division_` query key, because it sets the division itself.

## Logs and listeners

- Exception messages never contain a URL, a filter or a raw Exact answer. [What messages leave out](errors.md#what-messages-leave-out) explains what `getPrevious()` keeps.
- The OAuth code exchange runs through the package's own HTTP client. Laravel's `ResponseReceived` event is not fired for it, so Telescope and similar listeners do not record the token pair.
- `RequestSending` listeners still see the token request body, with the code and the client secret. Do not log request bodies for the token endpoint. See [Telescope and HTTP events](deployment.md#telescope-and-http-events).
