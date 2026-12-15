<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Commands\ConnectCommand;
use Fridzema\Exact\Commands\DisconnectCommand;
use Fridzema\Exact\Commands\DivisionsCommand;
use Fridzema\Exact\Commands\DoctorCommand;
use Fridzema\Exact\Commands\RefreshCommand;
use Fridzema\Exact\Commands\StatusCommand;
use Fridzema\Exact\Exceptions\ExactConfigurationException;
use Fridzema\Exact\Tokens\TokenRepository;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class ExactServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-exact')
            ->hasConfigFile('exact')
            ->hasMigration('create_exact_connections_table')
            ->hasCommands([
                ConnectCommand::class,
                StatusCommand::class,
                RefreshCommand::class,
                DivisionsCommand::class,
                DisconnectCommand::class,
                DoctorCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(ExactManager::class);

        $this->app->bind(TokenRepository::class, static function (): TokenRepository {
            $class = config('exact.token_repository');

            $repository = is_string($class) && class_exists($class) ? app()->make($class) : null;

            if (! $repository instanceof TokenRepository) {
                throw new ExactConfigurationException('exact.token_repository must name a class implementing '.TokenRepository::class.'.');
            }

            return $repository;
        });
    }

    public function packageBooted(): void
    {
        ExactRoutes::register();
    }
}
