<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Local workbench only: opens the browser connect route without a login, so a developer
 * can connect a test Exact app with `vendor/bin/testbench serve`. Never copy this into
 * an application.
 */
final class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config()->set('exact.routes.connect.enabled', true);
        config()->set('exact.routes.connect.middleware', ['web']);
    }

    public function boot(): void
    {
        Gate::define('manage-exact', static fn (mixed $user = null): bool => true);
    }
}
