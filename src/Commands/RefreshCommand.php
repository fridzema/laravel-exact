<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactException;
use Illuminate\Console\Command;

/**
 * Refreshes the token pair now. Schedule it (weekly is plenty) so a connection that is
 * rarely used does not lose its refresh token.
 */
final class RefreshCommand extends Command
{
    protected $signature = 'exact:refresh {connection? : The connection name from config/exact.php}';

    protected $description = 'Refresh the Exact tokens of a connection now';

    public function handle(ExactManager $manager): int
    {
        $name = ConnectionArgument::name($this, $manager);

        try {
            $manager->connection($name)->refresh();
        } catch (ExactException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Refreshed the tokens of Exact connection \"{$name}\".");

        return self::SUCCESS;
    }
}
