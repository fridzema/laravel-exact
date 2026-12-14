<?php

declare(strict_types=1);

use Fridzema\Exact\Exceptions\ExactNotConnectedException;
use Fridzema\Exact\Exceptions\ExactTransportException;
use Fridzema\Exact\Models\ExactConnectionRecord;
use Symfony\Component\Process\Process;

it('refreshes once when three workers find the same expiring pair', function (): void {
    $this->migrateTokenTable();
    $this->storePair('old-access', 'old-refresh', 5);
    // The winner holds the credential lock for a second; the others queue behind it.
    $this->control('FAKE_EXACT_TOKEN_DELAY', '1');

    $workers = [$this->artisanWorker('exact:refresh'), $this->artisanWorker('exact:refresh'), $this->artisanWorker('exact:refresh')];
    $this->startTogether(...$workers);
    $this->finish(...$workers);

    foreach ($workers as $worker) {
        $this->expectExitCode($worker, 0);
    }

    $outputs = array_map(static fn (Process $worker): string => $worker->getOutput(), $workers);

    expect($this->tokenRequests())->toHaveCount(1)
        ->and($this->tokenRequests('refresh_token'))->toHaveCount(1)
        ->and($this->tokenRequests()[0]['refresh_token'])->toBe(hash('sha256', 'old-refresh'))
        ->and($this->storedPair()?->refreshToken)->toBe('refreshed-refresh-1')
        ->and(array_filter($outputs, static fn (string $output): bool => str_contains($output, 'Refreshed the tokens')))->toHaveCount(1)
        ->and(array_filter($outputs, static fn (string $output): bool => str_contains($output, 'still valid')))->toHaveCount(2)
        ->and($this->keptPairs())->toBe([]);
})->group('integration');

it('leaves no connection when exact:disconnect meets a slow refresh in another process', function (): void {
    $this->migrateTokenTable();
    $this->storePair('old-access', 'old-refresh', 5);
    // Exact answers the refresh only once the disconnect is under way.
    $this->control('FAKE_EXACT_TOKEN_HOLD', '1');

    $refresh = $this->artisanWorker('exact:refresh');
    $this->startTogether($refresh);
    // The refresh holds the credential lock while Exact takes its time to answer.
    $this->waitForTokenArrivals(1);

    $disconnect = $this->artisanWorker('exact:disconnect', '--force');
    $this->startTogether($disconnect);
    // Booted and released a second ago, it would long be done if it did not wait.
    usleep(1_000_000);

    expect($disconnect->isRunning())->toBeTrue();

    $this->control('FAKE_EXACT_TOKEN_RELEASE', '1');
    $this->finish($refresh, $disconnect);

    $this->expectExitCode($refresh, 0);
    $this->expectExitCode($disconnect, 0);

    // The refresh stored its pair over the old one (exit 0): the disconnect waited for the lock.
    expect($refresh->getOutput())->toContain('Refreshed the tokens')
        ->and($disconnect->getOutput())->toContain('Forgot the tokens')
        ->and(ExactConnectionRecord::query()->where('name', 'default')->exists())->toBeFalse()
        ->and($this->tokenRequests('refresh_token'))->toHaveCount(1)
        ->and($this->keptPairs())->toBe([]);
})->group('integration');

it('sends no invoice when its refresh loses the lease to a second worker', function (string $winner): void {
    $this->migrateTokenTable();
    $this->storePair('old-access', 'old-refresh', 5);
    $this->control('FAKE_EXACT_TOKEN_HOLD', '1');

    $invoice = $this->invoiceWorker();
    $this->startTogether($invoice);
    // The invoice worker's refresh is dispatched and held at the fake server's barrier.
    $this->waitForTokenArrivals(1);
    $this->expireLeases();

    $second = $winner === 'disconnect' ? $this->artisanWorker('exact:disconnect', '--force') : $this->artisanWorker('it:reconnect');
    $this->startTogether($second);
    $this->finish($second);

    // The second worker took the lock and committed while the first still waits.
    $this->expectExitCode($second, 0);
    expect($invoice->isRunning())->toBeTrue();

    $winning = $this->storedPair();

    if ($winner === 'disconnect') {
        expect($winning)->toBeNull();
    } else {
        expect($winning?->refreshToken)->toBe('connected-refresh-1');
    }

    $this->control('FAKE_EXACT_TOKEN_RELEASE', '1');
    $this->finish($invoice);
    $this->expectExitCode($invoice, 0);

    /** @var array{sent: bool, exception: ?string, outcome: ?string, message: ?string} $result */
    $result = json_decode(trim($invoice->getOutput()), true, 512, JSON_THROW_ON_ERROR);
    $after = $this->storedPair();

    expect($result['sent'])->toBeFalse()
        ->and($result['outcome'])->toBe('not_sent')
        ->and($result['exception'])->toBe($winner === 'disconnect' ? ExactNotConnectedException::class : ExactTransportException::class)
        ->and($result['message'])->not->toContain('-access')->not->toContain('-refresh')
        ->and($this->requests('/salesinvoice/SalesInvoices'))->toBe([])
        // Exact did answer the late refresh; its pair is neither stored nor kept.
        ->and($this->tokenRequests('refresh_token'))->toHaveCount(1)
        ->and($this->keptPairs())->toBe([]);

    if ($winner === 'disconnect') {
        expect($after)->toBeNull();
    } else {
        expect($after?->refreshToken)->toBe('connected-refresh-1')
            ->and($after?->accessToken)->toBe('connected-access-1')
            ->and($after?->isDisconnected())->toBeFalse();
    }
})->with(['reconnect', 'disconnect'])->group('integration');
