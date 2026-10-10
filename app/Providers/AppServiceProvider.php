<?php

namespace App\Providers;

use App\Infrastructure\TestDatabaseGuard;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function boot(Application $app): void
    {
        Gate::define('administrative-configuration', fn (User $user) => $user->getAttribute('administrator'));
        foreach (['operator-facts', 'workflow-approval', 'report-correction'] as $ability) {
            Gate::define($ability, fn (User $user) => $user->exists);
        }
        Gate::define('safety-mutation', fn (User $user) => false);
        if ($app->environment('testing')) {
            if ($app->configurationIsCached() || config('database.default') !== 'mariadb') {
                throw new RuntimeException('Tests require uncached MariaDB configuration.');
            }
            $connection = config('database.connections.mariadb');
            TestDatabaseGuard::assertSafe($connection, (string) getenv('TEST_RUN_TOKEN'));
            config(['database.connections' => ['mariadb' => $connection]]);
        }
    }
}
