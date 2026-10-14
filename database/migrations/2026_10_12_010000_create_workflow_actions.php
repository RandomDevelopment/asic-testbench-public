<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflow_actions')) {
            Schema::create('workflow_actions', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->unsignedBigInteger('workflow_version');
                $table->string('operation');
                $table->json('input');
                $table->string('request_hash', 64);
                $table->string('idempotency_key', 64);
                $table->uuid('transition_key');
                $table->boolean('mutation');
                $table->string('state')->index();
                $table->unsignedInteger('attempts')->default(0);
                $table->uuid('attempt_token')->nullable();
                $table->timestamp('attempt_deadline_at', 3)->nullable();
                $table->foreignUlid('lease_claim_id')->nullable()->constrained('workflow_lease_claims')->restrictOnDelete();
                $table->unsignedBigInteger('mac_fence')->nullable();
                $table->unsignedBigInteger('slot_fence')->nullable();
                $table->timestamp('due_at', 3)->index();
                $table->timestamp('expires_at', 3);
                $table->timestamp('created_at', 3);
                $table->unique(['workflow_id', 'idempotency_key']);
            });
        }
        if (! Schema::hasTable('workflow_action_results')) {
            Schema::create('workflow_action_results', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('action_id')->constrained('workflow_actions')->restrictOnDelete();
                $table->unsignedInteger('attempt');
                $table->uuid('attempt_token')->nullable();
                $table->string('code');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->unique(['action_id', 'attempt']);
            });
        }
        if (! Schema::hasTable('workflow_action_cancellations')) {
            Schema::create('workflow_action_cancellations', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('action_id')->unique()->constrained('workflow_actions')->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->unsignedInteger('attempt');
                $table->uuid('attempt_token')->nullable();
                $table->timestamp('recorded_at', 3);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_action_results_{$operation} BEFORE {$operation} ON workflow_action_results FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Action evidence is immutable'");
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_action_cancellations_{$operation} BEFORE {$operation} ON workflow_action_cancellations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cancellation evidence is immutable'");
        }
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_workflow_actions BEFORE DELETE ON workflow_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Workflow actions must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER freeze_workflow_action_request BEFORE UPDATE ON workflow_actions FOR EACH ROW BEGIN IF NEW.id != OLD.id OR NEW.workflow_id != OLD.workflow_id OR NEW.workflow_version != OLD.workflow_version OR NEW.operation != OLD.operation OR NEW.input != OLD.input OR NEW.request_hash != OLD.request_hash OR NEW.idempotency_key != OLD.idempotency_key OR NEW.transition_key != OLD.transition_key OR NEW.mutation != OLD.mutation OR NEW.expires_at != OLD.expires_at OR NEW.created_at != OLD.created_at OR NEW.attempts < OLD.attempts THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Action requests and deadlines are immutable'; END IF; END");
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_action_cancellations');
        Schema::dropIfExists('workflow_action_results');
        Schema::dropIfExists('workflow_actions');
    }
};
