<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http\Controllers;

use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\OAuth\Authorizer;
use Fridzema\Exact\OAuth\OAuthState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Optional browser start of a connection. Registered only when
 * exact.routes.connect.enabled is true, and requires the configured Gate ability.
 */
final class ConnectController
{
    public function __invoke(string $connection, OAuthState $states, Authorizer $authorizer): RedirectResponse
    {
        $ability = config('exact.routes.connect.ability');
        Gate::authorize(is_string($ability) ? $ability : 'manage-exact', [$connection]);

        $config = ConnectionConfig::fromConfig($connection);

        return new RedirectResponse($authorizer->url($config, $states->issue($connection)));
    }
}
