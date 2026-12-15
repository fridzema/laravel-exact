# Writes and outcomes

A write to Exact can fail after it has left your server. Then nobody knows whether Exact stored it. This guide shows a write you can always account for: record the attempt, send it once, act on `outcome()`, and reconcile when the outcome is `Unknown`.

The README explains the three outcomes under [Was the request sent?](../README.md#was-the-request-sent). The example below creates a sales invoice for a local order. The same pattern fits any `post()`.

## The rules

1. Record the attempt and a correlation value before you send, and commit them.
2. Send once, then act on `outcome()`.
3. After `Unknown`, reconcile. Never send the write again automatically.
4. Do not repeat a request that Exact refused. Exact limits repeated errors.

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

        try {
            $invoice = Exact::connection()
                ->division($this->division)
                ->post('salesinvoice/SalesInvoices', $attempt->payload);
        } catch (ExactRateLimitedException $e) {
            // A 429: nothing was stored. Wait for the window, then send it as it is.
            $attempt->update(['status' => 'pending']);
            $this->release($e->retryAt);

            return;
        } catch (ExactException $e) {
            match ($e->outcome()) {
                RequestOutcome::NotSent => $this->notSent($attempt),
                RequestOutcome::Refused => $this->refused($attempt, $e),
                RequestOutcome::Unknown => $this->unknown($attempt, $e->getMessage()),
            };

            return;
        }

        $attempt->update(['status' => 'created', 'exact_id' => $invoice['InvoiceID']]);
    }

    private function notSent(InvoiceAttempt $attempt): void
    {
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

- **`NotSent`.** The request never left, so sending it again is safe. Usually the cause passes by itself, such as a request that waited too long for its turn. An `ExactConfigurationException` or an `ExactNotConnectedException` without tokens stays `NotSent` until someone fixes the configuration or runs `exact:connect`. `retryUntil()` bounds the retries.
- **`Refused`.** Exact answered and stored nothing. Sent again unchanged, the request is refused again, so the job fails instead of retrying. Fix the data, or reconnect after a 401, then set the attempt back to `pending`. A 429 is refused too; the job catches `ExactRateLimitedException` first and waits for `retryAt`.
- **`Unknown`.** The request may have taken effect: a timeout, a 5xx on a write, or an answer that could not be read. The attempt is marked `unknown` and reconciled. It is never sent again from the failed job.

Keep one write per attempt. In a `call()` callback that makes several writes, `outcome()` describes only the request that failed: the writes before it may have taken effect.

## Reconcile after Unknown

Reconcile some minutes after the failure, not at once: if the request timed out on your side, Exact may still be processing it. Search for the correlation value and count what comes back.

```php
namespace App\Jobs;

use App\Models\InvoiceAttempt;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Jobs\Middleware\RespectExactRateLimits;
use Fridzema\Exact\Support\OData;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReconcileInvoiceAttempt implements ShouldQueue
{
    use Queueable;

    private const MAX_SENDS = 3;

    public function __construct(public int $attemptId, public int $division) {}

    public function middleware(): array
    {
        return [RespectExactRateLimits::for('default', $this->division)];
    }

    public function handle(): void
    {
        $attempt = InvoiceAttempt::findOrFail($this->attemptId);

        if ($attempt->status !== 'unknown') {
            return;
        }

        $candidates = Exact::connection()->division($this->division)->get('salesinvoice/SalesInvoices', [
            '$select' => 'InvoiceID,InvoiceNumber',
            '$filter' => 'YourRef eq '.OData::string($attempt->reference),
        ]);

        if (count($candidates) === 1) {
            // Stored once: the write succeeded.
            $attempt->update(['status' => 'created', 'exact_id' => $candidates[0]['InvoiceID']]);
        } elseif (count($candidates) > 1) {
            // Stored more than once. Delete nothing automatically: a person decides.
            $ids = implode(', ', array_column($candidates, 'InvoiceID'));
            $attempt->update(['status' => 'review', 'error' => "Exact holds these invoices for this reference: {$ids}"]);
        } elseif ($attempt->sends >= self::MAX_SENDS) {
            // Not stored, but sending keeps ending in Unknown: stop the loop.
            $attempt->update(['status' => 'review']);
        } else {
            // Not stored: sending it again is safe, with the same reference.
            $attempt->update(['status' => 'pending']);
            SendInvoiceToExact::dispatch($attempt->id, $this->division);
        }
    }
}
```

The three cases:

- **One candidate.** The write succeeded and only its answer was lost. Record the `InvoiceID` and stop.
- **More than one.** The invoice exists twice: an earlier attempt was sent again by hand, or the reference was not unique. Do not delete one automatically. Hand the `InvoiceID`s to a person.
- **None.** No invoice carries the reference. Provided the filter works on that field and the delay was long enough, the write was not stored. Only then is a new send safe, under the same reference, so a later reconciliation still finds every copy. Bound it: a write that keeps ending in `Unknown` needs a person, not a loop.

A failure that carries `exactMessage`, such as a validation message on a 500, is still `Unknown` and still reconciled. Keep the message on the attempt for the person who looks at it.

## Do not probe with errors

Exact limits repeated errors, to about 10 per hour. See Exact's [API limits](https://support.exactonline.com/community/s/article/All-All-DNO-Simulation-gen-apilimits?language=en_GB) for the current rules. Assume that every 4xx answer counts toward it.

- Never let the queue retry a `Refused` write. It fails the same way, and every try can count as an error. Fail the job, as `refused()` does above, and fix the data first.
- Reconcile with a `$filter` on a collection: `get()` returns a list of rows, empty when nothing matches. Do not fetch records by their key to see whether they exist. If a missing key answers with a 4xx, every such probe counts.
- Reconcile once per `Unknown`, after a delay. Do not poll in a loop.
- After a 401 (`ExactNotConnectedException`), stop sending until the connection works again.
- The package reads only the minute and daily rate-limit headers, so `rateLimits()` and `RespectExactRateLimits` do not track errors.
