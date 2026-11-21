<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase as ApplicationTestCase;

class DatabaseFixtureStateTest extends TestCase
{
    public function test_fixture_class_boundaries_preserve_reusable_schema_and_reset_after_non_reusing_classes(): void
    {
        $reusing = new class('test_reusing') extends ApplicationTestCase
        {
            use ReusesDatabaseSchema;

            public static function rememberPreviousSchema(bool $migrated): void
            {
                RefreshDatabaseState::$migrated = $migrated;
                self::$allTables = ['previous' => [['name' => 'previous_table']]];
            }

            public static function rememberedTables(): array
            {
                return self::$allTables;
            }
        };
        $nonReusing = new class('test_non_reusing') extends ApplicationTestCase {};

        $reusing::rememberPreviousSchema(true);
        $reusing::tearDownAfterClass();
        $reusing::setUpBeforeClass();
        $this->assertTrue(RefreshDatabaseState::$migrated);
        $this->assertNotEmpty($reusing::rememberedTables());

        $nonReusing::tearDownAfterClass();
        $this->assertFalse(RefreshDatabaseState::$migrated);
        $reusing::setUpBeforeClass();
        $this->assertSame([], $reusing::rememberedTables());
    }
}
