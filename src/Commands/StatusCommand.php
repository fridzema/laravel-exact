<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Carbon\CarbonImmutable;
use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Tokens\TokenRepository;
use Illuminate\Console\Command;

final class StatusCommand extends Command
{
    protected $signature = 'exact:status {connection? : The connection name from config/exact.php}';

    protected $description = 'Show whether an Exact connection works, its token and its rate limits';

    public function handle(ExactManager $manager, TokenRepository $tokens): int
    {
        $name = ConnectionArgument::name($this, $manager);

        try {
            $connection = $manager->connection($name);
        } catch (ExactException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $stored = $tokens->get($name);
        $connected = $stored !== null && ! $stored->isDisconnected();
        $rows = [
            ['Connection', $name],
            ['Connected', $connected ? 'yes' : 'no'],
        ];

        if ($stored !== null) {
            $rows[] = ['Connected at', self::local($stored->connectedAt)];
            $rows[] = ['Last refresh', self::local($stored->refreshedAt)];
            $rows[] = ['Token expires', self::local($stored->expiresAt)];
        }

        if ($stored?->isDisconnected() === true) {
            $rows[] = ['Disconnected at', self::local($stored->disconnectedAt)];
            $rows[] = ['Last error', $stored->lastError ?? '-'];
        }

        $division = $connection->config()->division;

        if ($division !== null) {
            $limits = $connection->rateLimits();
            $rows[] = ['Division', (string) $division];
            $rows[] = ['Minute calls left', $limits->minutelyRemaining === null ? 'unknown' : "{$limits->minutelyRemaining} of {$limits->minutelyLimit}"];
            $rows[] = ['Daily calls left', $limits->dailyRemaining === null ? 'unknown' : "{$limits->dailyRemaining} of {$limits->dailyLimit}"];
        }

        if (! $connected) {
            $this->table(['', ''], $rows);
            $this->error('Not connected. Run exact:connect'.($name === $manager->defaultConnection() ? '' : " {$name}").'.');

            return self::FAILURE;
        }

        try {
            $me = $connection->get('current/Me', ['$select' => 'CurrentDivision']);
            $current = is_array($me[0] ?? null) ? ($me[0]['CurrentDivision'] ?? null) : null;
            $rows[] = ['Current division in Exact', is_scalar($current) ? (string) $current : '-'];
        } catch (ExactException $exception) {
            $this->table(['', ''], $rows);
            $this->error('Exact did not answer: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['', ''], $rows);

        return self::SUCCESS;
    }

    /**
     * Stored instants are UTC; an operator reads them in the application timezone, with
     * the offset, so they cannot be mistaken for a shifted wall clock.
     */
    private static function local(?CarbonImmutable $instant): string
    {
        $timezone = config('app.timezone');

        return $instant?->setTimezone(is_string($timezone) && $timezone !== '' ? $timezone : 'UTC')->toIso8601String() ?? '-';
    }
}
