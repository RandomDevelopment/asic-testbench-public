<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('firmware_artifacts')) {
            Schema::create('firmware_artifacts', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->char('sha256', 64)->unique();
                $table->char('release_identity', 64)->unique();
                $table->json('document');
                $table->char('content_hash', 64);
                $table->char('signature', 64);
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at')->useCurrent();
            });
        }
        foreach (['firmware_artifact_revocations', 'firmware_artifact_purges'] as $name) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) use ($name) {
                    $table->ulid('id')->primary();
                    $table->foreignUlid('artifact_id')->unique()->constrained('firmware_artifacts')->restrictOnDelete();
                    $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                    if ($name === 'firmware_artifact_revocations') {
                        $table->string('reason', 500);
                    }
                    $table->timestamp('created_at')->useCurrent();
                });
            }
        }
        foreach (['firmware_artifacts', 'firmware_artifact_revocations', 'firmware_artifact_purges'] as $name) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE OR REPLACE TRIGGER immutable_{$name}_{$operation} BEFORE {$operation} ON {$name} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Firmware catalog history is immutable'");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('firmware_artifact_purges');
        Schema::dropIfExists('firmware_artifact_revocations');
        Schema::dropIfExists('firmware_artifacts');
    }
};
