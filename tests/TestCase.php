<?php

namespace Tests;

use App\Infrastructure\TestDatabaseGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        if (! $app->environment('testing') || $app->configurationIsCached()) {
            throw new \RuntimeException('Tests require uncached testing configuration.');
        }
        TestDatabaseGuard::assertSafe(
            $app['config']->get('database.connections.mariadb'),
            (string) getenv('TEST_RUN_TOKEN')
        );

        return $app;
    }
}
