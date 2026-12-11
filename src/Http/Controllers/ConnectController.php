<?php

declare(strict_types=1);

namespace Fridzema\Exact\Http\Controllers;

use Fridzema\Exact\ConnectionConfig;
use Fridzema\Exact\OAuth\Authorizer;
use Fridzema\Exact\OAuth\OAuthState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Optional browser start of a connection. Registered only when
 * exact.routes.connect.enabled is true, and requires the configured Gate ability.
 */
final class ConnectController
{
    public function __invoke(Request $request, string $connection, OAuthState $states, Authorizer $authorizer): RedirectResponse
    {
        $ability = config('exact.routes.connect.ability');
        Gate::authorize(is_string($ability) ? $ability : 'manage-exact', [$connection]);

        // After the Gate, so only an authorised user can tell which names exist.
        abort_unless(ConnectionConfig::exists($connection), 404);

        $config = ConnectionConfig::fromConfig($connection);

        // Bind the attempt to this browser, so a callback link that leaks cannot be
        // completed in another browser.
        $owner = $request->hasSession() ? OAuthState::sessionOwner($request->session()->getId()) : null;

        return new RedirectResponse($authorizer->url($config, $states->issue($connection, $owner)));
    }
}
