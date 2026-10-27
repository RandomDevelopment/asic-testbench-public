<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bench_assignment_events')) {
            Schema::create('bench_assignment_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->unsignedBigInteger('sequence')->unique();
                $table->foreignUlid('slot_id')->constrained('bench_slots')->restrictOnDelete();
                $table->foreignUlid('miner_id')->constrained('miners')->restrictOnDelete();
                $table->foreignUlid('decision_id')->nullable()->constrained('identity_decisions')->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->string('action');
                $table->string('reason', 1000);
                $table->timestamp('recorded_at', 3);
                $table->index(['slot_id', 'sequence']);
            });
        }
        DB::statement('ALTER TABLE bench_assignment_events MODIFY sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_bench_assignments_{$operation} BEFORE {$operation} ON bench_assignment_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bench association history is immutable'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bench_assignment_events');
    }
};
