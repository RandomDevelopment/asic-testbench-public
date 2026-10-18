<?php

namespace Tests\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class DatabaseFixtureTest extends TestCase
{
    use ReusesDatabaseSchema;

    /** @return array<string, array> */
    private function rows(): array
    {
        $rows = [];
        foreach (DB::connection()->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            $rows[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }
        ksort($rows);

        return $rows;
    }

    public function test_truncation_restores_fresh_data_and_preserves_triggers_constraints_and_commits(): void
    {
        $fresh = $this->rows();
        $this->assertSame([['id' => 1]], $fresh['discovery_registry']);
        $this->assertSame([['id' => 1]], $fresh['identity_registry']);
        $triggers = DB::select('SELECT TRIGGER_NAME, ACTION_STATEMENT, CREATED FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME');
        $this->assertNotEmpty($triggers);
        config(['database.connections.fixture_observer' => config('database.connections.mariadb')]);
        try {
            $observer = DB::connection('fixture_observer');
            foreach (range(1, 2) as $cycle) {
                $site = (string) Str::ulid();
                DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic fixture site']);
                DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => $site, 'name' => 'Synthetic fixture slot']);
                foreach (['discovery_registry', 'identity_registry'] as $table) {
                    DB::table($table)->insert(['id' => 2]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame(1, $observer->table('sites')->where('id', $site)->count());
                $this->truncateDatabaseTables();
                $this->assertSame($fresh, $this->rows());
                $this->assertEquals($triggers, DB::select('SELECT TRIGGER_NAME, ACTION_STATEMENT, CREATED FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME'));
                $this->assertSame(0, $observer->table('sites')->count());
            }
        } finally {
            DB::purge('fixture_observer');
        }
        $this->expectException(QueryException::class);
        DB::table('bench_slots')->insert(['id' => (string) Str::ulid(), 'site_id' => (string) Str::ulid(), 'name' => 'Synthetic missing site']);
    }
}
