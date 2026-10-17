<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('test_timing_events')) {
            Schema::create('test_timing_events', function (Blueprint $table): void {
                $table->bigIncrements('sequence');
                $table->ulid('id')->unique();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->unsignedBigInteger('workflow_version');
                $table->foreignUlid('profile_version_id')->constrained('profile_versions')->restrictOnDelete();
                $table->string('idempotency_key', 64);
                $table->unsignedBigInteger('source_at_ms');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->unique(['workflow_id', 'idempotency_key']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_test_timing_events_{$operation} BEFORE {$operation} ON test_timing_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Timing evidence is immutable'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('test_timing_events');
    }
};
