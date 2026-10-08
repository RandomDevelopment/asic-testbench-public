<?php

namespace Tests\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CoordinationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_coordination_tables_migrate_and_rollback(): void
    {
        foreach (['jobs', 'failed_jobs', 'cache', 'cache_locks', 'sessions'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        Artisan::call('migrate:rollback', ['--force' => true]);
        $this->assertFalse(Schema::hasTable('jobs'));
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('sessions'));
    }

    public function test_database_cache_and_owner_checked_lock_recovery(): void
    {
        Cache::store('database')->put('probe', 'persisted', 60);
        $this->assertSame('persisted', Cache::store('database')->get('probe'));
        $first = Cache::store('database')->lock('probe', 30);
        $second = Cache::store('database')->lock('probe', 30);
        $this->assertTrue($first->get());
        $this->assertFalse($second->get());
        $this->assertFalse($second->release());
        DB::table('cache_locks')->update(['expiration' => time() - 1]);
        $this->assertTrue($second->get());
        $this->assertFalse($first->release());
        $this->assertTrue($second->release());
    }
}
