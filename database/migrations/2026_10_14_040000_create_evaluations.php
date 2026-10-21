<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('test_evaluations')) {
            Schema::create('test_evaluations', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->foreignUlid('action_id')->constrained('workflow_actions')->restrictOnDelete();
                $table->foreignUlid('profile_version_id')->constrained('profile_versions')->restrictOnDelete();
                $table->unsignedBigInteger('workflow_version');
                $table->string('phase');
                $table->string('evaluator_version');
                $table->string('outcome')->nullable();
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->unique(['action_id', 'phase', 'evaluator_version']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_test_evaluations_{$operation} BEFORE {$operation} ON test_evaluations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evaluation evidence is immutable'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('test_evaluations');
    }
};
