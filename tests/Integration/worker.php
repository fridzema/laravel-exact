<?php

declare(strict_types=1);

/*
 * A worker process of the integration suite, such as
 *
 *     php tests/Integration/worker.php exact:refresh
 *
 * It boots a Testbench application with the run's configuration (EXACT_IT_CONFIG), checks
 * that it talks to Postgres in UTC sessions and to Redis, waits at the start barrier and
 * runs one artisan command: the package's own, or a test-only it:replace / it:reconnect.
 * The exit code is the command's: Kernel::handle() reports a command that threw as 1
 * itself. 70 means something outside the command failed, an exception that escaped the
 * kernel.
 */

use Fridzema\Exact\Tests\Integration\IntegrationHelpers;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../../vendor/autoload.php';

$app = IntegrationHelpers::bootWorker();
$kernel = $app->make(Kernel::class);
IntegrationHelpers::registerWorkerCommands($kernel);

$input = new ArgvInput;

try {
    $status = $kernel->handle($input, new ConsoleOutput);
    $kernel->terminate($input, $status);
} catch (Throwable $exception) {
    fwrite(STDERR, (string) $exception);
    $status = 70;
}

exit($status);
