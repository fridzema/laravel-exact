<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class ExactServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-exact')
            ->hasConfigFile('exact');
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(ExactManager::class);
    }
}
