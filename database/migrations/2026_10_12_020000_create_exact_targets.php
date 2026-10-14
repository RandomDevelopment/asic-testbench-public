<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('target_manifests')) {
            Schema::create('target_manifests', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->uuid('idempotency_key')->unique();
                $table->json('document');
                $table->text('encrypted_payload');
                $table->string('signature', 64);
                $table->timestamp('created_at', 3);
            });
        }
        if (! Schema::hasTable('target_attempts')) {
            Schema::create('target_attempts', function (Blueprint $table): void {
                $table->foreignUlid('manifest_id')->primary()->constrained('target_manifests')->restrictOnDelete();
                $table->string('state');
                $table->string('code')->nullable();
                $table->uuid('job_id');
                $table->timestamp('started_at', 3);
                $table->timestamp('deadline_at', 3);
                $table->timestamp('finished_at', 3)->nullable();
            });
        }
        if (! Schema::hasTable('target_evidence')) {
            Schema::create('target_evidence', function (Blueprint $table): void {
                $table->bigIncrements('sequence');
                $table->ulid('id')->unique();
                $table->foreignUlid('manifest_id')->constrained('target_manifests')->restrictOnDelete();
                $table->string('phase');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
            });
        }
        if (! Schema::hasTable('target_read_artifacts')) {
            Schema::create('target_read_artifacts', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->uuid('correlation_id');
                $table->string('operation');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
            });
        }
        if (! Schema::hasTable('replay_target_states')) {
            Schema::create('replay_target_states', function (Blueprint $table): void {
                $table->foreignUlid('workflow_id')->primary()->constrained('workflow_runs')->restrictOnDelete();
                $table->json('state');
            });
        }
        if (! Schema::hasTable('replay_mutation_effects')) {
            Schema::create('replay_mutation_effects', function (Blueprint $table): void {
                $table->foreignUlid('manifest_id')->primary()->constrained('target_manifests')->restrictOnDelete();
                $table->json('receipt');
                $table->timestamp('recorded_at', 3);
            });
        }
        foreach (['target_manifests', 'target_evidence', 'target_read_artifacts', 'replay_mutation_effects'] as $name) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE OR REPLACE TRIGGER immutable_{$name}_{$operation} BEFORE {$operation} ON {$name} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Exact-target evidence is immutable'");
            }
        }
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_target_attempts BEFORE DELETE ON target_attempts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Target attempts must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER freeze_target_attempts BEFORE UPDATE ON target_attempts FOR EACH ROW BEGIN IF NEW.manifest_id != OLD.manifest_id OR NEW.job_id != OLD.job_id OR NEW.started_at != OLD.started_at OR NEW.deadline_at != OLD.deadline_at OR OLD.state != 'running' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Attempt identity and terminal outcomes are immutable'; END IF; END");
    }

    public function down(): void
    {
        foreach (['replay_mutation_effects', 'replay_target_states', 'target_read_artifacts', 'target_evidence', 'target_attempts', 'target_manifests'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
