<?php

namespace Tests\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CoreSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true, '--path' => 'database/migrations/2026_10_08_010000_create_core_records.php']);
    }

    public function test_sites_have_named_slots_and_miners_keep_unknown_facts(): void
    {
        $site = (string) Str::ulid();
        $miner = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic bench', 'timezone' => 'UTC']);
        DB::table('miners')->insert(['id' => $miner]);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => $site,
            'name' => 'Slot 1', 'active_miner_id' => $miner]);
        $this->assertSame($miner, DB::table('bench_slots')->value('active_miner_id'));
        $this->assertNull(DB::table('miners')->value('model'));
        $this->assertFalse(Schema::hasColumn('miners', 'ip'));
        $this->assertFalse(Schema::hasColumn('miners', 'mac'));
    }

    public function test_migration_rollback_and_clean_rebuild(): void
    {
        $this->assertTrue(Schema::hasTable('sites'));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));
        foreach (['sites', 'bench_slots', 'miners'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertTrue(Schema::hasTable('bench_slots'));
    }

    public function test_retry_after_partial_creation_preserves_existing_records(): void
    {
        Artisan::call('migrate:rollback', ['--force' => true]);
        $migration = require database_path('migrations/2026_10_08_010000_create_core_records.php');
        $migration->up();
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Migration recovery probe']);
        Schema::drop('bench_slots');
        DB::table('migrations')->where('migration', '2026_10_08_010000_create_core_records')->delete();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame('Migration recovery probe', DB::table('sites')->where('id', $site)->value('name'));
        $this->assertTrue(Schema::hasTable('bench_slots'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    public function test_orphan_slots_are_rejected(): void
    {
        $this->assertTrue(Schema::hasTable('bench_slots'));
        $this->expectException(QueryException::class);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => (string) Str::ulid(), 'name' => 'Orphan']);
    }

    public function test_slot_names_are_unique_within_site(): void
    {
        $site = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic bench', 'timezone' => 'UTC']);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => $site, 'name' => 'Slot 1']);
        $this->expectException(QueryException::class);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => $site, 'name' => 'Slot 1']);
    }

    public function test_one_miner_cannot_be_active_in_two_slots(): void
    {
        $site = (string) Str::ulid();
        $miner = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic bench', 'timezone' => 'UTC']);
        DB::table('miners')->insert(['id' => $miner]);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => $site, 'name' => 'Slot 1', 'active_miner_id' => $miner]);
        $this->expectException(QueryException::class);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => $site, 'name' => 'Slot 2', 'active_miner_id' => $miner]);
    }
}
