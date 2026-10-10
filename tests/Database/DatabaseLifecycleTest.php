<?php

namespace Tests\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseLifecycleTest extends TestCase
{
    public function test_migrations_reset_and_transaction_rollback_are_isolated(): void
    {
        $options = ['--path' => 'tests/Fixtures/migrations', '--force' => true];
        $this->assertSame(0, Artisan::call('migrate', $options));
        $this->assertTrue(Schema::hasTable('foundation_probe'));
        DB::beginTransaction();
        DB::table('foundation_probe')->insert(['note' => null]);
        $this->assertSame(1, DB::table('foundation_probe')->count());
        DB::rollBack();
        $this->assertSame(0, DB::table('foundation_probe')->count());
        $this->assertSame(0, Artisan::call('migrate', $options));
        $this->assertSame(0, Artisan::call('migrate:rollback', $options));
        $this->assertFalse(Schema::hasTable('foundation_probe'));
        $this->assertSame(0, Artisan::call('migrate', $options));
        $this->assertSame(0, DB::table('foundation_probe')->count());
        $this->assertSame(0, Artisan::call('migrate:rollback', $options));
    }

    public function test_database_user_has_only_literal_disposable_database_grants(): void
    {
        $grants = DB::select('SHOW GRANTS');
        $database = config('database.connections.mariadb.database');
        $this->assertMatchesRegularExpression('/^tbtest[a-f0-9]{12}$/', $database);
        foreach ($grants as $grant) {
            $statement = array_values((array) $grant)[0];
            if (str_starts_with($statement, 'GRANT USAGE ON *.*')) {
                continue;
            }
            $this->assertStringContainsString('ON `'.$database.'`.* TO', $statement);
            $this->assertStringNotContainsString('WITH GRANT OPTION', $statement);
        }
        $this->assertSame($database, DB::selectOne('SELECT DATABASE() AS name')->name);
    }
}
