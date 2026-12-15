<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Tokens\TokenRefresher;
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
        $force = $this->option('force') === true;

        try {
            $refreshed = $manager->connection($name)->refresh($force);
        } catch (ExactException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($refreshed) {
            $this->info("Refreshed the tokens of Exact connection \"{$name}\".");
        } elseif ($force) {
            $seconds = TokenRefresher::MIN_SECONDS_BETWEEN_PAIRS;
            $this->info("No refresh was sent for Exact connection \"{$name}\": Exact only issues a new token pair {$seconds} seconds after the previous one, and an earlier request may be refused. Try again later.");
        } else {
            $this->info("The tokens of Exact connection \"{$name}\" are still valid; nothing to refresh.");
        }

        return self::SUCCESS;
    }
}
