<?php

declare(strict_types=1);

namespace Fridzema\Exact\Tests;

use Fridzema\Exact\ExactServiceProvider;
use Illuminate\Database\Migrations\Migration;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ExactServiceProvider::class,
        ];
    }

    protected function defineDatabaseMigrations(): void
    {
        /** @var Migration&object{up: callable} $migration */
        $migration = include __DIR__.'/../database/migrations/create_exact_connections_table.php.stub';
        $migration->up();
    }

    public function getEnvironmentSetUp($app): void
    {
        config()->set('database.default', 'testing');
        config()->set('cache.default', 'array');
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('exact.connections.default', [
            'base_url' => 'https://start.exactonline.nl',
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect_uri' => 'https://app.test/exact/callback/default',
            'division' => 1,
            'allowed_divisions' => [],
        ]);
    }
}
