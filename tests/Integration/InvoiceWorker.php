<?php

declare(strict_types=1);

/*
 * The dedicated worker of the lease-loss scenario:
 *
 *     php tests/Integration/InvoiceWorker.php
 *
 * It boots like worker.php, waits at the start barrier, posts one sales invoice through
 * Exact::connection()->post() and prints the result as one JSON line:
 * {"sent": bool, "exception": class|null, "outcome": "not_sent"|"refused"|"unknown"|null,
 * "message": string|null}. Exit code 0 means the call ran to a result, a row or an
 * ExactException; anything else is a harness failure.
 */

use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Facades\Exact;
use Fridzema\Exact\Tests\Integration\IntegrationHelpers;

require __DIR__.'/../../vendor/autoload.php';

IntegrationHelpers::bootWorker();

try {
    Exact::connection()->post('salesinvoice/SalesInvoices', [
        'OrderedBy' => '00000000-0000-0000-0000-000000000001',
        'SalesInvoiceLines' => [['Item' => '00000000-0000-0000-0000-000000000002', 'Quantity' => 1]],
    ]);

    $result = ['sent' => true, 'exception' => null, 'outcome' => null, 'message' => null];
} catch (ExactException $exception) {
    $result = ['sent' => false, 'exception' => $exception::class, 'outcome' => $exception->outcome()->value, 'message' => $exception->getMessage()];
} catch (Throwable $exception) {
    fwrite(STDERR, (string) $exception);

    exit(70);
}

fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES).PHP_EOL);

exit(0);
