<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactException;
use Illuminate\Console\Command;

final class DivisionsCommand extends Command
{
    protected $signature = 'exact:divisions {connection? : The connection name from config/exact.php}';

    protected $description = 'List the Exact divisions the connected user can reach';

    public function handle(ExactManager $manager): int
    {
        $name = ConnectionArgument::name($this, $manager);

        try {
            $rows = [];

            $connection = $manager->connection($name);
            $config = $connection->config();

            // The list needs a division in its URL: the configured one, else the first
            // allowed one, else the user's current division in Exact.
            if ($config->division === null && $config->allowedDivisions !== []) {
                $connection = $connection->division($config->allowedDivisions[0]);
            } elseif ($config->division === null) {
                $me = $connection->get('current/Me', ['$select' => 'CurrentDivision']);
                $current = is_array($me[0] ?? null) ? ($me[0]['CurrentDivision'] ?? null) : null;
                $connection = $connection->division(is_numeric($current) ? (int) $current : 0);
            }

            foreach ($connection->lazy('system/Divisions', ['$select' => 'Code,Description']) as $division) {
                if (is_array($division)) {
                    $rows[] = [$division['Code'] ?? '', $division['Description'] ?? ''];
                }
            }
        } catch (ExactException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Code', 'Description'], $rows);

        return self::SUCCESS;
    }
}
