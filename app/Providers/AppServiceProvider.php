<?php

namespace App\Providers;

use App\Infrastructure\TestDatabaseGuard;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->environment('testing')) {
            if ($this->app->configurationIsCached() || config('database.default') !== 'mariadb') {
                throw new RuntimeException('Tests require uncached MariaDB configuration.');
            }
            $connection = config('database.connections.mariadb');
            TestDatabaseGuard::assertSafe($connection, (string) getenv('TEST_RUN_TOKEN'));
            config(['database.connections' => ['mariadb' => $connection]]);
        }
    }
}
