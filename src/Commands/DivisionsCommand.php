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

            foreach ($manager->connection($name)->lazy('system/Divisions', ['$select' => 'Code,Description']) as $division) {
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
