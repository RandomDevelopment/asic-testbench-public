<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReusesDatabaseSchema;

class DatabaseFixtureStateTest extends TestCase
{
    public function test_fixture_class_boundaries_clear_shared_migration_and_table_state(): void
    {
        $fixture = new class('test_fixture') extends TestCase
        {
            use ReusesDatabaseSchema;

            public static function rememberPreviousSchema(): void
            {
                RefreshDatabaseState::$migrated = true;
                self::$allTables = ['previous' => [['name' => 'previous_table']]];
            }

            public static function rememberedTables(): array
            {
                return self::$allTables;
            }
        };
        foreach (['setUpBeforeClass', 'tearDownAfterClass'] as $hook) {
            $fixture::rememberPreviousSchema();
            $fixture::$hook();
            $this->assertFalse(RefreshDatabaseState::$migrated);
            $this->assertSame([], $fixture::rememberedTables());
        }
    }
}
