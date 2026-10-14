<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telemetry_artifacts')) {
            Schema::create('telemetry_artifacts', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->foreignUlid('action_id')->constrained('workflow_actions')->restrictOnDelete();
                $table->string('source_class');
                $table->string('agent_version');
                $table->unsignedBigInteger('source_at_ms');
                $table->timestamp('collected_at', 3);
                $table->binary('raw');
                $table->string('content_hash', 64);
                $table->json('provenance');
                $table->unique('action_id');
            });
        }
        if (! Schema::hasTable('telemetry_samples')) {
            Schema::create('telemetry_samples', function (Blueprint $table): void {
                $table->bigIncrements('sequence');
                $table->ulid('id')->unique();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->foreignUlid('action_id')->constrained('workflow_actions')->restrictOnDelete();
                $table->unsignedBigInteger('workflow_version');
                $table->foreignUlid('profile_version_id')->constrained('profile_versions')->restrictOnDelete();
                $table->foreignUlid('artifact_id')->constrained('telemetry_artifacts')->restrictOnDelete();
                $table->unsignedBigInteger('source_at_ms');
                $table->unsignedBigInteger('scheduled_at_ms');
                $table->string('schema_version');
                $table->string('parser_version');
                $table->string('ordering');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->unique(['artifact_id', 'parser_version', 'schema_version'], 'telemetry_artifact_parser_schema_unique');
            });
        }
        DB::statement('ALTER TABLE telemetry_artifacts MODIFY raw MEDIUMBLOB NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS telemetry_samples_action_id_index ON telemetry_samples (action_id)');
        DB::statement('ALTER TABLE telemetry_samples DROP INDEX IF EXISTS telemetry_samples_action_id_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS telemetry_artifact_parser_schema_unique ON telemetry_samples (artifact_id, parser_version, schema_version)');
        foreach (['telemetry_artifacts', 'telemetry_samples'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE OR REPLACE TRIGGER immutable_{$table}_{$operation} BEFORE {$operation} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Telemetry evidence is immutable'");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telemetry_samples');
        Schema::dropIfExists('telemetry_artifacts');
    }
};
