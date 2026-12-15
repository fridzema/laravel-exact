# Writes and outcomes

A write to Exact can fail after it has left your server. Then nobody knows whether Exact stored it. This guide shows a write you can always account for: record the attempt, send it once, act on `outcome()`, and reconcile when the outcome is `Unknown`.

The README explains the three outcomes under [Was the request sent?](../README.md#was-the-request-sent). The example below creates a sales invoice for a local order. The same pattern fits any `post()`.

## The rules

1. Record the attempt and a correlation value before you send, and commit them.
2. Send once, then act on `outcome()`.
3. After `Unknown`, never send the write again without a reconciliation. This sample never sends it again automatically.
4. Do not repeat a request that Exact refused, except a 429 after its `retryAt`. Exact limits repeated errors.

## Record the attempt first

Give every write a row in your own database before it leaves. The row holds the body you will send, a correlation value and a status. The example uses an `InvoiceAttempt` model of your own, with these columns:

| Column | Holds |
|---|---|
| `reference` | The correlation value, unique |
| `payload` | The body to send, cast to an array |
| `status` | `pending`, `sending`, `created`, `refused`, `unknown` or `review` |
| `sends` | How often the write was claimed for sending, starting at 0 |
| `exact_id` | The `InvoiceID` once it is known |
| `error` | The last message, for the person who looks at it |

The correlation value goes into a field you set yourself, such as `YourRef` on a sales invoice, where the endpoint lets you filter on it. Check that the filter works in your administration before you rely on it. The value must be:

- **Stable.** One order always gets the same reference, also when it is sent again. A reconciliation then finds every copy.
- **Unique.** No two orders share it.
- **Unmistakable.** Use a prefix that your app owns, so the value never matches an invoice someone made by hand.

```php
use App\Jobs\SendInvoiceToExact;
use App\Models\InvoiceAttempt;

$reference = 'ORD-'.$order->number; // for example ORD-100042

$attempt = InvoiceAttempt::firstOrCreate(['reference' => $reference], [
    'status' => 'pending',
    'sends' => 0,
    'payload' => [
        'OrderedBy' => $customerId, // the Exact account (a GUID)
        'Journal' => $journalCode,  // your sales journal in Exact
        'YourRef' => $reference,
        'SalesInvoiceLines' => [
            ['Item' => $itemId, 'Quantity' => 2],
        ],
    ],
]);

SendInvoiceToExact::dispatch($attempt->id, $division);
```

The stored payload makes every send the same request. The reference travels inside it, so an invoice that Exact stored carries it even when the answer never reaches you.

## Send once and act on the outcome

The job claims the attempt before it sends. The claim moves `pending` to `sending` in one update and is committed before the request leaves. A worker that dies mid-request leaves `sending` behind, and the next run knows the write may have gone out.

```php
namespace App\Jobs;

use App\Models\InvoiceAttempt;
use DateTimeInterface;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SendInvoiceToExact implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $attemptId, public int $division) {}

    public function middleware(): array
    {
        return [RespectExactRateLimits::for('default', $this->division)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(): void
    {
        $attempt = InvoiceAttempt::findOrFail($this->attemptId);

        if ($attempt->status === 'sending') {
            // An earlier run claimed it and never finished: it may have been sent.
            $this->unknown($attempt, 'The run that sent it stopped before it finished.');

            return;
        }

        // Not inside DB::transaction(): the claim must be committed before the request leaves.
        $claimed = InvoiceAttempt::whereKey($attempt->id)
            ->where('status', 'pending')
            ->increment('sends', 1, ['status' => 'sending']);

        if ($claimed !== 1) {
            return; // created, refused, being reconciled, or claimed by another run
        }

        // The claim bypassed the model: reload it, or a later update back to 'pending' is skipped as unchanged.
        $attempt->refresh();

        try {
            $invoice = Exact::connection('default')
                ->division($this->division)
                ->post('salesinvoice/SalesInvoices', $attempt->payload);
        } catch (ExactRateLimitedException $e) {
            // A 429: nothing was stored. Wait for the window, then send it as it is.
            $attempt->update(['status' => 'pending']);
            $this->release($e->retryAt);

            return;
        } catch (ExactException $e) {
            match ($e->outcome()) {
                RequestOutcome::NotSent => $this->notSent($attempt, $e),
                RequestOutcome::Refused => $this->refused($attempt, $e),
                RequestOutcome::Unknown => $this->unknown($attempt, $e->getMessage()),
            };

            return;
        }

        $attempt->update(['status' => 'created', 'exact_id' => $invoice['InvoiceID']]);
    }

    public function failed(?Throwable $e): void
    {
        // Laravel failed the job, also before handle() once retryUntil() has passed.
        $attempt = InvoiceAttempt::find($this->attemptId);

        if ($attempt?->status === 'sending') {
            // A run claimed it and never finished: it may have been sent.
            $this->unknown($attempt, 'The job failed after its claim: '.$e?->getMessage());
        }
    }

    private function notSent(InvoiceAttempt $attempt, ExactException $e): void
    {
        if ($e->getCode() >= 400 && $e->getCode() < 500) {
            // Exact refused the token request, such as invalid_client. Every retry repeats it.
            $attempt->update(['status' => 'pending', 'error' => $e->getMessage()]);
            $this->fail($e);

            return;
        }

        // It never left: nothing exists in Exact. Put it back and send it later.
        $attempt->update(['status' => 'pending']);
        $this->release(60);
    }

    private function refused(InvoiceAttempt $attempt, ExactException $e): void
    {
        // Exact refused it: nothing was stored, and the same request is refused again.
        $attempt->update(['status' => 'refused', 'error' => $e->getMessage()]);
        $this->fail($e);
    }

    private function unknown(InvoiceAttempt $attempt, string $error): void
    {
        // It may have been stored. Never send it again from here: reconcile, later.
        $attempt->update(['status' => 'unknown', 'error' => $error]);
        ReconcileInvoiceAttempt::dispatch($attempt->id, $this->division)->delay(now()->addMinutes(10));
    }
}
```

What each outcome means for the attempt:

- **`NotSent`.** The request never left, so sending it again is safe. Usually the cause passes by itself, such as a request that waited too long for its turn. An `ExactConfigurationException` or an `ExactNotConnectedException` without tokens stays `NotSent` until someone fixes the configuration or runs `exact:connect`. `retryUntil()` bounds the retries. A `NotSent` whose `getCode()` is a 4xx status means Exact refused the token request, for example with `invalid_client` after the client secret changed. Every retry would repeat that refused request, so `notSent()` keeps the attempt `pending` with the error and fails the job. Fix the credentials, then retry the failed job with `php artisan queue:retry`.
- **`Refused`.** Exact answered and stored nothing. Sent again unchanged, the request is refused again, so the job fails instead of retrying. Fix the data, or reconnect after a 401, then set the attempt back to `pending` and dispatch `SendInvoiceToExact` again. A 429 is refused too; the job catches `ExactRateLimitedException` first and waits for `retryAt`.
- **`Unknown`.** The request may have taken effect: a timeout, a 5xx on a write, or an answer that could not be read. The attempt is marked `unknown` and reconciled. It is never sent again from the failed job.

`retryUntil()` is fixed when the job is dispatched. A `NotSent` cause that lasts more than a day, a release that waits for the daily reset, or a worker that dies after the claim close to the deadline can outlast it. Laravel then fails the job before `handle()` runs, and calls `failed()`:

- An attempt still `sending` may have gone out. `failed()` marks it `unknown` and dispatches a reconciliation.
- An attempt still `pending` was never sent. Retry its failed job with `php artisan queue:retry`, which computes `retryUntil()` again.

Keep one write per attempt. In a `call()` callback that makes several writes, `outcome()` describes only the request that failed: the writes before it may have taken effect.

## Reconcile after Unknown

Reconcile some minutes after the failure, not at once: if the request timed out on your side, Exact may still be processing it. Search for the correlation value and count what comes back.

```php
namespace App\Jobs;

use App\Models\InvoiceAttempt;
use DateTimeInterface;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Exceptions\ExactRateLimitedException;
use Fridzema\Exact\Exceptions\RequestOutcome;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;
use Fridzema\Exact\Support\OData;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ReconcileInvoiceAttempt implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $attemptId, public int $division) {}

    public function middleware(): array
    {
        return [RespectExactRateLimits::for('default', $this->division)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }

    public function handle(): void
    {
        $attempt = InvoiceAttempt::findOrFail($this->attemptId);

        if ($attempt->status !== 'unknown') {
            return;
        }

        try {
            $candidates = Exact::connection('default')->division($this->division)->get('salesinvoice/SalesInvoices', [
                '$select' => 'InvoiceID,InvoiceNumber',
                '$filter' => 'YourRef eq '.OData::string($attempt->reference),
            ]);
        } catch (ExactRateLimitedException $e) {
            $this->release($e->retryAt);

            return;
        } catch (ExactException $e) {
            if ($e->outcome() !== RequestOutcome::Refused) {
                throw $e; // Laravel tries again after backoff()
            }

            // Exact refused the search, such as a filter it does not accept. It is refused again.
            $attempt->update(['status' => 'review', 'error' => $e->getMessage()]);
            $this->fail($e);

            return;
        }

        if (count($candidates) === 1) {
            // Stored once: the write succeeded.
            $attempt->update(['status' => 'created', 'exact_id' => $candidates[0]['InvoiceID']]);
        } elseif (count($candidates) > 1) {
            // Stored more than once. Delete nothing automatically: a person decides.
            $ids = implode(', ', array_column($candidates, 'InvoiceID'));
            $attempt->update(['status' => 'review', 'error' => "Exact holds these invoices for this reference: {$ids}"]);
        } else {
            // Not found. A person checks Exact and decides: a duplicate invoice is worse than a manual check.
            // Once you have confirmed the filter, you may resend here instead while sends is below a cap, such as 3. See below.
            $attempt->update(['status' => 'review', 'error' => 'No invoice carries this reference; check Exact before sending it again.']);
        }
    }

    public function failed(?Throwable $e): void
    {
        // No reconciliation follows: a person checks Exact.
        InvoiceAttempt::whereKey($this->attemptId)->where('status', 'unknown')->update([
            'status' => 'review',
            'error' => 'The reconciliation stopped: '.$e?->getMessage(),
        ]);
    }
}
```

The three cases:

- **One candidate.** The write succeeded and only its answer was lost. Record the `InvoiceID` and stop.
- **More than one.** The invoice exists twice: an earlier attempt was sent again by hand, or the reference was not unique. Do not delete one automatically. Hand the `InvoiceID`s to a person.
- **None.** No invoice carries the reference. The write was not stored only if the endpoint filters on that field and the delay was long enough. The sample hands the attempt to a person, who checks Exact. To send it once more, the person sets it back to `pending` and dispatches `SendInvoiceToExact`, under the same reference, so a later reconciliation still finds every copy. Once you have confirmed that your endpoint filters on your correlation field, you may resend automatically in this case: set the attempt back to `pending` and dispatch `SendInvoiceToExact` while `sends` is below a cap, such as 3, and send it to `review` after that. A duplicate invoice is worse than a manual check.

When the search itself fails, the attempt still ends with a status:

- A 429 waits for `retryAt`, as in the send job.
- A refused search, such as a 400 on a filter that Exact does not accept, moves the attempt to `review` and fails the job. Sent again, it is refused again.
- Any other failure is thrown, and Laravel tries again after `backoff()`, until `retryUntil()`.
- When the job fails while the attempt is still `unknown`, `failed()` moves it to `review`.

A failure that carries `exactMessage`, such as a validation message on a 500, is still `Unknown` and still reconciled. Keep the message on the attempt for the person who looks at it.

## Do not probe with errors

Exact limits repeated errors, to about 10 per hour. See Exact's [API limits](https://support.exactonline.com/community/s/article/All-All-DNO-Simulation-gen-apilimits?language=en_GB) for the current rules. Assume that every 4xx answer counts toward it.

- Never let the queue retry a `Refused` write, except a 429 after its `retryAt`. Anything else fails the same way, and every try can count as an error. Fail the job, as `refused()` does above, and fix the data first.
- Reconcile with a `$filter` on a collection: `get()` returns a list of rows, empty when nothing matches. Do not fetch records by their key to see whether they exist. If a missing key answers with a 4xx, every such probe counts.
- Reconcile once per `Unknown`, after a delay. Do not poll in a loop.
- A 401 (`ExactNotConnectedException` with code 401) does not mark the connection disconnected, and the sample does not stop sending: every queued send still makes its request and ends `refused`. Pause your queue or your dispatching until the connection works again.
- The package reads only the minute and daily rate-limit headers, so `rateLimits()` and `RespectExactRateLimits` do not track errors.
