<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discovery_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('processed')->default(0)->change();
            $table->foreignUlid('resumed_from')->nullable()->unique()->constrained('discovery_runs')->restrictOnDelete();
            $table->unsignedBigInteger('previously_found')->default(0);
        });
        Schema::create('discovery_lanes', function (Blueprint $table): void {
            $table->foreignUlid('run_id')->constrained('discovery_runs')->restrictOnDelete();
            $table->unsignedTinyInteger('lane');
            $table->unsignedBigInteger('next_offset');
            $table->unsignedBigInteger('end_offset');
            $table->primary(['run_id', 'lane']);
        });
        DB::unprepared("CREATE TRIGGER immutable_discovery_continuation BEFORE UPDATE ON discovery_runs FOR EACH ROW BEGIN IF NOT (OLD.resumed_from <=> NEW.resumed_from) OR OLD.previously_found != NEW.previously_found THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Discovery continuation is immutable'; END IF; END");
    }

    public function down(): void
    {
        if (DB::table('discovery_runs')->whereIn('state', ['pending', 'running'])->whereNotNull('cancelled_at')->exists()) {
            throw new RuntimeException('Finish the pending discovery cancellation before downgrading.');
        }
        if (DB::table('discovery_runs')->whereNotNull('resumed_from')->orWhere('processed', '>', 4294967295)->exists()
            || DB::table('discovery_lanes')->join('discovery_runs', 'discovery_runs.id', '=', 'discovery_lanes.run_id')
                ->whereColumn('next_offset', '<', 'end_offset')->whereColumn('next_offset', '<', 'processed')->exists()) {
            throw new RuntimeException('Discovery history requires the lane schema. Restore a pre-upgrade backup to downgrade.');
        }
        DB::unprepared('DROP TRIGGER IF EXISTS immutable_discovery_continuation');
        Schema::dropIfExists('discovery_lanes');
        Schema::table('discovery_runs', function (Blueprint $table): void {
            $table->dropForeign(['resumed_from']);
            $table->dropUnique(['resumed_from']);
            $table->dropColumn(['resumed_from', 'previously_found']);
            $table->unsignedInteger('processed')->default(0)->change();
        });
    }
};
