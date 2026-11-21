<?php

namespace Tests;

use App\Infrastructure\TestDatabaseGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\ReusesDatabaseSchema;

abstract class TestCase extends BaseTestCase
{
    public static function tearDownAfterClass(): void
    {
        if (! in_array(ReusesDatabaseSchema::class, class_uses_recursive(static::class), true)) {
            RefreshDatabaseState::$migrated = false;
        }
        parent::tearDownAfterClass();
    }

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
