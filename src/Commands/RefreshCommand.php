<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactException;
use Illuminate\Console\Command;

/**
 * Refreshes the token pair when the access token has expired, or always with --force.
 * Schedule it (weekly is plenty) so a connection that is rarely used does not lose its
 * refresh token.
 */
final class RefreshCommand extends Command
{
    protected $signature = 'exact:refresh
        {connection? : The connection name from config/exact.php}
        {--force : Refresh even when the access token is still valid}';

    protected $description = 'Refresh the Exact tokens of a connection when they have expired';

    public function handle(ExactManager $manager): int
    {
        $name = ConnectionArgument::name($this, $manager);

        try {
            $refreshed = $manager->connection($name)->refresh($this->option('force') === true);
        } catch (ExactException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($refreshed
            ? "Refreshed the tokens of Exact connection \"{$name}\"."
            : "The tokens of Exact connection \"{$name}\" are still valid; nothing to refresh.");

        return self::SUCCESS;
    }
}
