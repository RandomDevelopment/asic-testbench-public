<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('discovery_runs', 'parser_version')) {
            Schema::table('discovery_runs', function (Blueprint $table): void {
                $table->string('parser_version')->nullable();
            });
        }
        (require database_path('migrations/2026_10_11_000000_create_discovery.php'))->up();
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS immutable_discovery_scope');
        if (Schema::hasColumn('discovery_runs', 'parser_version')) {
            Schema::table('discovery_runs', function (Blueprint $table): void {
                $table->dropColumn('parser_version');
            });
        }
        (require database_path('migrations/2026_10_11_000000_create_discovery.php'))->up();
    }
};
