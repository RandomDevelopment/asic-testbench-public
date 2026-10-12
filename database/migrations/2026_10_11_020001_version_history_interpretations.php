<?php

use App\Application\MinerHistory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('miner_observations', 'miner_observations_decision_version_unique')) {
            Schema::table('miner_observations', function (Blueprint $table): void {
                $table->unique(['decision_id', 'schema_version'], 'miner_observations_decision_version_unique');
            });
        }
        if (Schema::hasIndex('miner_observations', 'miner_observations_decision_id_unique')) {
            Schema::table('miner_observations', function (Blueprint $table): void {
                $table->dropUnique('miner_observations_decision_id_unique');
            });
        }
        foreach (DB::table('identity_decisions')->whereNotNull('miner_id')->orderBy('sequence')->cursor() as $decision) {
            app(MinerHistory::class)->capture($decision->id, backfill: true);
        }
    }

    public function down(): void
    {
        // Restoring legacy uniqueness fails safely when multiple interpretations exist.
        if (! Schema::hasIndex('miner_observations', 'miner_observations_decision_id_unique')) {
            Schema::table('miner_observations', function (Blueprint $table): void {
                $table->unique('decision_id');
            });
        }
        if (Schema::hasIndex('miner_observations', 'miner_observations_decision_version_unique')) {
            Schema::table('miner_observations', function (Blueprint $table): void {
                $table->dropUnique('miner_observations_decision_version_unique');
            });
        }
    }
};
