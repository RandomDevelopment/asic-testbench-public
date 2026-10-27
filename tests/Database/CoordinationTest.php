<?php

namespace Tests\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoordinationProbe;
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
        Artisan::call('migrate:fresh', ['--force' => true, '--path' => 'database/migrations/2026_10_08_000002_create_coordination_tables.php']);
        foreach (['jobs', 'failed_jobs', 'cache', 'cache_locks', 'sessions'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        Artisan::call('migrate:rollback', ['--force' => true]);
        $this->assertFalse(Schema::hasTable('jobs'));
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('sessions'));
    }

    public function test_partial_coordination_migration_preserves_existing_jobs(): void
    {
        $migration = require database_path('migrations/2026_10_08_000002_create_coordination_tables.php');
        foreach (['sessions', 'cache_locks', 'cache', 'failed_jobs'] as $table) {
            Schema::drop($table);
        }
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => 'synthetic-preserved', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        $migration->up();
        $this->assertSame('synthetic-preserved', DB::table('jobs')->value('payload'));
        foreach (['jobs', 'failed_jobs', 'cache', 'cache_locks', 'sessions'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    public function test_database_cache_and_owner_checked_lock_recovery(): void
    {
        Cache::store('database')->put('probe', 'persisted', 60);
        $this->assertSame('persisted', Cache::store('database')->get('probe'));
        $first = Cache::store('database')->lock('probe', 30);
        $second = Cache::store('database')->lock('probe', 30);
        $this->assertTrue($first->get());
        $this->assertFalse($second->get());
        $this->assertTrue($first->refresh(60));
        $this->assertFalse($second->release());
        DB::table('cache_locks')->update(['expiration' => time() - 1]);
        $this->assertFalse($first->refresh(60));
        $this->assertTrue($second->get());
        $this->assertFalse($first->release());
        $this->assertTrue($second->release());
    }

    public function test_duplicate_dispatch_restart_retry_and_queue_reconstruction(): void
    {
        Schema::create('coordination_probes', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->boolean('completed')->default(false);
            $table->integer('effects')->default(0);
        });
        config(['queue.default' => 'database']);
        DB::table('coordination_probes')->insert(['id' => 'synthetic']);
        CoordinationProbe::dispatch('synthetic');
        CoordinationProbe::dispatch('synthetic');
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
        // Another worker invocation must observe the committed effect.
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame(1, DB::table('coordination_probes')->value('effects'), Artisan::output().' '.json_encode(DB::table('failed_jobs')->pluck('exception')));
        CoordinationProbe::dispatch('synthetic', true);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
        }
        $this->assertSame(1, DB::table('failed_jobs')->count());
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->assertSame(1, DB::table('jobs')->count());
        DB::table('jobs')->delete();
        DB::table('coordination_probes')->insert(['id' => 'recovered']);
        foreach (DB::table('coordination_probes')->where('completed', false)->pluck('id') as $id) {
            CoordinationProbe::dispatch($id);
        }
        // Simulate death after reservation. retry_after permits a new worker to take it.
        DB::table('jobs')->update(['reserved_at' => time() - 91, 'attempts' => 1]);
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('coordination_probes')->where('id', 'recovered')->value('effects'));
    }

    public function test_sessions_persist_through_a_new_handler(): void
    {
        config(['session.driver' => 'database']);
        $handler = app('session')->driver('database')->getHandler();
        $handler->write('synthetic-session', 'synthetic-value');
        app('session')->forgetDrivers();
        $this->assertSame('synthetic-value', app('session')->driver('database')->getHandler()->read('synthetic-session'));
    }
}
