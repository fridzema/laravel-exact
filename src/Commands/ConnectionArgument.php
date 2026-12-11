<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Illuminate\Console\Command;

/**
 * The {connection?} argument shared by the exact:* commands.
 */
final class ConnectionArgument
{
    public static function name(Command $command, ExactManager $manager): string
    {
        $name = $command->argument('connection');

        return is_string($name) && $name !== '' ? $name : $manager->defaultConnection();
    }
}
