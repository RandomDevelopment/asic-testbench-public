<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('component_evidence')) {
            Schema::create('component_evidence', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('sample_id')->constrained('telemetry_samples', 'id')->restrictOnDelete();
                $table->foreignUlid('artifact_id')->constrained('telemetry_artifacts')->restrictOnDelete();
                $table->string('schema_version');
                $table->string('parser_version');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->unique(['sample_id', 'parser_version']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_component_evidence_{$operation} BEFORE {$operation} ON component_evidence FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Component evidence is immutable'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('component_evidence');
    }
};
