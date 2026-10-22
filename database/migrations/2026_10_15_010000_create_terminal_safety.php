<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('terminal_safety_requests')) {
            Schema::create('terminal_safety_requests', function (Blueprint $table): void {
                $table->foreignUlid('workflow_id')->primary()->constrained('workflow_runs')->restrictOnDelete();
                $table->string('schema_version');
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->string('state')->index();
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('attempt_limit')->default(3);
                $table->uuid('attempt_token')->nullable();
                $table->foreignUlid('manifest_id')->nullable()->constrained('target_manifests')->restrictOnDelete();
                $table->unsignedBigInteger('workflow_version')->nullable();
                $table->timestamp('due_at', 3);
                $table->timestamp('expires_at', 3);
                $table->timestamp('deadline_at', 3)->nullable();
                $table->timestamp('requested_at', 3);
                $table->timestamp('updated_at', 3);
            });
        }
        if (! Schema::hasTable('terminal_safety_events')) {
            Schema::create('terminal_safety_events', function (Blueprint $table): void {
                $table->bigIncrements('sequence');
                $table->ulid('id')->unique();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->unsignedInteger('attempt');
                $table->uuid('attempt_token')->nullable();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->foreignUlid('manifest_id')->nullable()->constrained('target_manifests')->restrictOnDelete();
                $table->string('state');
                $table->string('reason');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->index(['workflow_id', 'sequence']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_terminal_safety_events_{$operation} BEFORE {$operation} ON terminal_safety_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Terminal safety evidence is immutable'");
        }
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_terminal_safety_requests BEFORE DELETE ON terminal_safety_requests FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Terminal safety requests must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER freeze_terminal_safety_requests BEFORE UPDATE ON terminal_safety_requests FOR EACH ROW BEGIN IF NEW.workflow_id != OLD.workflow_id OR NEW.schema_version != OLD.schema_version OR NEW.requested_at != OLD.requested_at OR OLD.state = 'verified_stopped' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Terminal safety identity and completion are immutable'; END IF; END");
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_safety_events');
        Schema::dropIfExists('terminal_safety_requests');
    }
};
