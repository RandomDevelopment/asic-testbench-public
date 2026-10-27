<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

trait ReusesDatabaseSchema
{
    use DatabaseTruncation;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        RefreshDatabaseState::$migrated = false;
        static::$allTables = [];
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        static::$allTables = [];
        parent::tearDownAfterClass();
    }

    protected function afterTruncatingDatabase(): void
    {
        // These lock rows are seeded by migrations, so truncation must restore them.
        foreach (['discovery_registry', 'identity_registry', 'appliance_control'] as $table) {
            DB::table($table)->insert(['id' => 1]);
        }
    }
}
