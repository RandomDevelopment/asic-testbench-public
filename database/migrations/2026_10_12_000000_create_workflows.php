<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflow_runs')) {
            Schema::create('workflow_runs', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('miner_id')->constrained('miners')->restrictOnDelete();
                $table->foreignUlid('chassis_id')->constrained('chassis')->restrictOnDelete();
                $table->foreignUlid('slot_id')->constrained('bench_slots')->restrictOnDelete();
                $table->foreignUlid('profile_version_id')->constrained('profile_versions')->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->uuid('idempotency_key')->unique();
                $table->string('schema_version');
                $table->json('target_snapshot');
                $table->json('target_manifest')->nullable();
                $table->foreignUlid('lease_claim_id')->constrained('workflow_lease_claims')->restrictOnDelete();
                $table->unsignedBigInteger('mac_fence');
                $table->unsignedBigInteger('slot_fence');
                $table->unsignedBigInteger('version')->default(1);
                $table->string('state')->index();
                $table->string('outcome')->nullable();
                $table->string('safety_state')->default('pending');
                $table->timestamp('created_at', 3);
                $table->timestamp('updated_at', 3);
                $table->timestamp('result_at', 3)->nullable();
                $table->timestamp('completed_at', 3)->nullable();
            });
        }
        if (! Schema::hasTable('workflow_events')) {
            Schema::create('workflow_events', function (Blueprint $table): void {
                $table->bigIncrements('sequence');
                $table->ulid('id')->unique();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->uuid('idempotency_key');
                $table->string('request_hash', 64);
                $table->boolean('accepted');
                $table->string('from_state');
                $table->string('to_state');
                $table->unsignedBigInteger('version');
                $table->string('reason');
                $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->uuid('job_id')->nullable();
                $table->json('evidence');
                $table->timestamp('recorded_at', 3);
                $table->index(['workflow_id', 'idempotency_key']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_events_{$operation} BEFORE {$operation} ON workflow_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Workflow events are immutable'");
        }
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_workflow_runs BEFORE DELETE ON workflow_runs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Workflow history must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER freeze_workflow_context BEFORE UPDATE ON workflow_runs FOR EACH ROW BEGIN IF NEW.id != OLD.id OR NEW.miner_id != OLD.miner_id OR NEW.chassis_id != OLD.chassis_id OR NEW.slot_id != OLD.slot_id OR NEW.profile_version_id != OLD.profile_version_id OR NEW.actor_id != OLD.actor_id OR NEW.idempotency_key != OLD.idempotency_key OR NEW.schema_version != OLD.schema_version OR NEW.target_snapshot != OLD.target_snapshot OR NEW.created_at != OLD.created_at OR (OLD.outcome IS NOT NULL AND (NOT (NEW.outcome <=> OLD.outcome) OR NOT (NEW.result_at <=> OLD.result_at))) OR (OLD.target_manifest IS NOT NULL AND NOT (NEW.target_manifest <=> OLD.target_manifest)) OR OLD.completed_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Workflow context and frozen results are immutable'; END IF; END");
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_events');
        Schema::dropIfExists('workflow_runs');
    }
};
