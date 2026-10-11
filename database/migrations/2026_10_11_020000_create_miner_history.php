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
        if (! Schema::hasTable('miner_observations')) {
            Schema::create('miner_observations', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('miner_id')->constrained('miners')->restrictOnDelete();
                $table->foreignUlid('chassis_id')->constrained('chassis')->restrictOnDelete();
                $table->foreignUlid('controller_id')->constrained('controllers')->restrictOnDelete();
                $table->foreignUlid('decision_id')->unique()->constrained('identity_decisions')->restrictOnDelete();
                $table->foreignUlid('bench_slot_id')->nullable()->constrained('bench_slots')->restrictOnDelete();
                foreach (['model', 'mac_address', 'serial_number', 'controller_identifier', 'firmware_family', 'firmware_version'] as $field) {
                    $table->string($field, 80)->nullable();
                }
                $table->json('board_identifiers')->nullable();
                $table->string('ip_address', 15);
                $table->string('source');
                $table->string('confidence');
                $table->string('parser_version');
                $table->string('schema_version');
                $table->json('artifact');
                $table->timestamp('observed_at', 3);
                $table->timestamp('recorded_at', 3);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_miner_observations_{$operation} BEFORE {$operation} ON miner_observations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Miner history is immutable'");
        }
        foreach (DB::table('identity_decisions')->whereNotNull('miner_id')->orderBy('sequence')->cursor() as $decision) {
            app(MinerHistory::class)->capture($decision->id, backfill: true);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('miner_observations');
    }
};
