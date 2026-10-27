<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_versions')) {
            Schema::create('report_versions', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->unsignedInteger('version');
                $table->string('source_key');
                $table->foreignUlid('supersedes_id')->nullable()->unique()->constrained('report_versions')->restrictOnDelete();
                $table->string('schema_version');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('issued_at', 3);
                $table->unique(['workflow_id', 'version']);
                $table->unique(['workflow_id', 'source_key']);
            });
        }
        if (! Schema::hasTable('report_heads')) {
            Schema::create('report_heads', function (Blueprint $table): void {
                $table->foreignUlid('workflow_id')->primary()->constrained('workflow_runs')->restrictOnDelete();
                $table->foreignUlid('current_id')->nullable()->constrained('report_versions')->restrictOnDelete();
                $table->unsignedBigInteger('safety_sequence')->default(0);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_report_versions_{$operation} BEFORE {$operation} ON report_versions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report versions are immutable'");
        }
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_report_heads BEFORE DELETE ON report_heads FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report history must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER advance_report_heads BEFORE UPDATE ON report_heads FOR EACH ROW BEGIN IF NEW.workflow_id != OLD.workflow_id OR NEW.safety_sequence < OLD.safety_sequence OR NEW.current_id IS NULL OR NOT EXISTS (SELECT 1 FROM report_versions WHERE id = NEW.current_id AND workflow_id = OLD.workflow_id AND supersedes_id <=> OLD.current_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report head must advance to its successor'; END IF; END");
    }

    public function down(): void
    {
        throw new RuntimeException('Issued reports require forward recovery; rollback would destroy history.');
    }
};
