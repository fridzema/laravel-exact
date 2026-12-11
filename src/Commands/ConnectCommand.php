<?php

declare(strict_types=1);

namespace Fridzema\Exact\Commands;

use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\ExactManager;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\OAuth\Authorizer;
use Fridzema\Exact\OAuth\OAuthState;
use Illuminate\Console\Command;

final class ConnectCommand extends Command
{
    protected $signature = 'exact:connect {connection? : The connection name from config/exact.php}';

    protected $description = 'Print the Exact Online address that connects this app to Exact';

    public function handle(ExactManager $manager, OAuthState $states, Authorizer $authorizer): int
    {
        $name = ConnectionArgument::name($this, $manager);

        try {
            $config = ConnectionConfig::fromConfig($name);
            $state = $states->issue($name);
        } catch (ExactConfigurationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Open this address, sign in to Exact and approve the app (valid for '.OAuthState::MINUTES.' minutes):');
        $this->line($authorizer->url($config, $state));

        return self::SUCCESS;
    }
}
