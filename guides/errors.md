# Errors and rate limits

This guide covers what the package throws, what each exception proves about the request, what the OAuth callback answers, and how the rate-limit counters work. The README has the short version under [Errors](../README.md#errors) and [Rate limits](../README.md#rate-limits).

## Exceptions

Every exception extends `Fridzema\Exact\Exceptions\ExactException`.

| Exception | Thrown when | What to do |
|---|---|---|
| `ExactNotConnectedException` | There are no tokens, the connection is disconnected, the refresh token was refused (`invalid_grant`), or Exact answered 401 | Connect again |
| `ExactRejectedException` | Exact refused the request: a 4xx, or a 5xx with an Exact message on a read. Has `$e->status` and `$e->exactMessage` | Fix the request. Nothing was created or changed |
| `ExactTransportException` | See [Transport failures](#transport-failures). Has `$e->exactMessage` | Check `outcome()`. After `Unknown`, check before you retry a write |
| `ExactRateLimitedException` | Exact answered 429. Has `$e->retryAt` and `$e->limit` | Retry after `retryAt` |
| `ExactConfigurationException` | Credentials are missing; `base_url`, `timeout` or `request_wait` is invalid; a division is malformed; a division or address is not allowed; or the cache store cannot lock, or cannot keep the OAuth state or a refreshed pair | Fix the configuration |

### Transport failures

`ExactTransportException` covers every failure that is not a clear answer from Exact:

- a timeout or a connection failure;
- an answer that cannot be read;
- a 5xx without an Exact message;
- **any 5xx on a write**;
- a 1xx or 3xx answer to a write;
- a request that waited too long for its turn or for the token lock, a lock store that fails, or tokens that cannot be stored locally. The message then says that the request was not sent.

### Exact's own message

`$e->exactMessage` is Exact's own message, such as `Verplicht: Artikelgroep`, or empty when Exact sent none. It never contains a page from a proxy or gateway. The status and a short excerpt of such an answer are in `getMessage()`.

Exact sends validation errors as 400 or 500. A 500 on a write is still reported as `ExactTransportException`, because a 5xx does not prove that Exact stored nothing. Show `exactMessage`, and check before you send the write again.

### What messages leave out

Messages never contain a URL, a filter or a raw Exact answer. The original exception, available through `getPrevious()`, keeps those details for your logs.

Failures of the token endpoint are the exception: a refresh (`invalid_grant` included) or the OAuth code exchange. Their request and answer hold credentials, so those exceptions have no previous exception on purpose.

## Was the request sent?

Every package exception has `outcome()`, which returns a `Fridzema\Exact\Exceptions\RequestOutcome`:

| Outcome | Meaning |
|---|---|
| `NotSent` | The request never left. Nothing was created or changed. Sending it again is safe. |
| `Refused` | Exact received the request and refused it (a 4xx, a 429, a 401). Nothing was created or changed. |
| `Unknown` | The request may have taken effect. Check before you send a write again. |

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

- **Only `NotSent` makes it safe to send the same request again as it is.** `Refused` covers validation errors (4xx), a 401 and a 429. Sent again unchanged and at once, such a request is refused again: fix it, reconnect, or wait for `retryAt` first.
- **`outcome()` describes only the request that failed.** When a `call()` callback makes a write and then fails on a second request, the outcome says nothing about the first one. That write may have taken effect.
- **Exceptions that are not this package's**, such as one thrown by your own callback, pass through `call()` unchanged.
- **`NotSent` after a token problem** means that no business request went out. The token request itself may have reached Exact. A credential lock that could not be had in time also reports `NotSent`.
- **`refresh()` makes no business request.** Its "request was not sent" message only means that the refresh was not sent.

[Writes and outcomes](writes-and-outcomes.md) shows a write you can always account for, even after a killed worker.

## What the OAuth callback answers

| Status | Reason |
|---|---|
| 403 | The state is unknown or expired. |
| 400 | Exact sent an `error`, or no `code`. |
| 502 | The state cannot be checked: the lock store fails or cannot hold it. |
| 502 | The code exchange fails: Exact refuses the code, cannot be reached, or answers without a token pair. |
| 502 | The exchange cannot be coordinated: the credential lock or the request turn is not available. |
| 502 | The new pair cannot be stored. |

A storage arrangement that could lose the first pair, such as token writes inside an open transaction, is refused before the code is exchanged. The package then throws `ExactConfigurationException`, which your exception handler renders (500 by default).

## Rate limits

Exact allows a number of calls per minute and per day, per app and division. The package reads the limits from every response, 429s included, and keeps them in the lock store, so every worker sees them.

### When a job is released

`RespectExactRateLimits` releases a job when fewer calls are left than the job needs. The job returns at the daily reset when the day is used up, and otherwise at the minute reset. The middleware never sleeps.

It throws `ExactConfigurationException` when the connection is not configured or its configuration is invalid.

### After a 429

A 429 throws `ExactRateLimitedException` and fires `ExactRateLimited`. Both carry the same two values:

- **`retryAt`** is the later of the window's reset and the `Retry-After` header (seconds or an HTTP-date), also for a 429 from the token endpoint. With neither, it is a minute from now.
- **`limit`** is `daily` when no daily calls are left, `minutely` when the answer has minute headers, and `unknown` when it has neither.

### How calls are counted

- Limits are kept per Exact app (the same base URL and client ID) and division, so the connections of one app share their quota.
- Counters from several answers are merged. A late answer never overwrites newer counters.
- The counters and the event use the division of the request itself, not the connection's default. A call made with `->division(7654321)` is counted against 7654321.
- A call without a division, such as `current/Me`, records no counters and fires the event with `division` null.
- With `sequential_requests` off, each response that carries a division takes a short merge lock instead. It waits up to 2 seconds. When the lock cannot be taken, the counters of that response are skipped and reported.
