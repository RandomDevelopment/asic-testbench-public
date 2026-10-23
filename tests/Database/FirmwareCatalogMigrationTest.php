<?php

namespace Tests\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FirmwareCatalogMigrationTest extends TestCase
{
    public function test_catalog_migration_repeats_rolls_back_and_rebuilds(): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);
        $migration = require database_path('migrations/2026_10_22_000001_create_firmware_catalog.php');
        $migration->up();
        $migration->up();
        foreach (['firmware_artifacts', 'firmware_artifact_revocations', 'firmware_artifact_purges'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $migration->down();
        $this->assertFalse(Schema::hasTable('firmware_artifacts'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('firmware_artifacts'));
        $this->assertNotEmpty(Schema::getForeignKeys('firmware_artifact_revocations'));
    }
}
