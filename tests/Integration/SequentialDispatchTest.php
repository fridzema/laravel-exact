<?php

declare(strict_types=1);

use Fridzema\Exact\Tests\Integration\IntegrationHelpers;

it('lets three workers reach Exact at once without coordination and one at a time with it', function (): void {
    $this->migrateTokenTable();
    $this->storePair('valid-access', 'valid-refresh', 600);
    $this->control('FAKE_EXACT_BUSINESS_DELAY', '1');

    $round = function (bool $coordinated): array {
        $this->clearRequests();
        $this->share(['exact.sequential_requests' => $coordinated]);

        $workers = [$this->artisanWorker('exact:divisions'), $this->artisanWorker('exact:divisions'), $this->artisanWorker('exact:divisions')];
        $this->startTogether(...$workers);
        $this->finish(...$workers);

        foreach ($workers as $worker) {
            $this->expectExitCode($worker, 0);
            expect($worker->getOutput())->toContain('Integration division');
        }

        return $this->requests('/system/Divisions');
    };

    // The control: without coordination the reads overlap at Exact.
    $uncoordinated = $round(false);

    expect($uncoordinated)->toHaveCount(3)
        ->and(IntegrationHelpers::maxConcurrent($uncoordinated))->toBeGreaterThanOrEqual(2);

    $coordinated = $round(true);

    expect($coordinated)->toHaveCount(3)
        ->and(IntegrationHelpers::maxConcurrent($coordinated))->toBe(1)
        ->and($this->tokenRequests())->toBe([]);
})->group('integration');
