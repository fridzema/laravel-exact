<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Console\Command;

final class DisconnectCommand extends Command
{
    protected $signature = 'exact:disconnect
        {connection? : The connection name from config/exact.php}
        {--force : Do not ask for confirmation}';

    protected $description = 'Forget the stored Exact tokens of a connection';

    public function handle(ExactManager $manager, TokenRepository $tokens): int
    {
        $name = ConnectionArgument::name($this, $manager);

        if ($this->option('force') !== true && ! $this->confirm("Forget the tokens of Exact connection \"{$name}\"?")) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        $tokens->forget($name);
        $this->info("Forgot the tokens of Exact connection \"{$name}\". Run exact:connect to connect again.");

        return self::SUCCESS;
    }
}
