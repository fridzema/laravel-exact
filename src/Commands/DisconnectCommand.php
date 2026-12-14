<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactException;
use Fridzema\Exact\Tokens\CredentialLock;
use Fridzema\Exact\Tokens\StoredTokens;
use Fridzema\Exact\Tokens\TokenRecovery;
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

        try {
            // Under the credential lock, so a refresh in flight cannot store its pair again.
            CredentialLock::run($name, static function () use ($tokens, $name): void {
                // The generation of the stored pair is read before the record goes: a pair
                // kept for a refresh of it would otherwise outlive the disconnect. A record
                // that no longer decrypts (APP_KEY changed) has no reachable kept pair, and
                // disconnecting is how it is cleared.
                $current = rescue(static fn (): ?StoredTokens => $tokens->get($name), null, false);
                $tokens->forget($name);

                if ($current !== null) {
                    (new TokenRecovery($tokens))->forget($name, $current->refreshToken);
                }
            });
        } catch (ExactException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Forgot the tokens of Exact connection \"{$name}\". Run exact:connect to connect again.");

        return self::SUCCESS;
    }
}
