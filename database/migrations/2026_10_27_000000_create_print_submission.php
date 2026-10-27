<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('printers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('backend');
            $table->string('uri', 1024);
            $table->string('credential_ref')->nullable();
            $table->string('replay_scenario');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at', 3);
        });
        Schema::create('printer_checks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('printer_id')->constrained('printers')->restrictOnDelete();
            $table->longText('document');
            $table->string('content_hash', 64);
            $table->timestamp('recorded_at', 3);
            $table->index(['printer_id', 'recorded_at']);
        });
        Schema::create('print_jobs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('printer_id')->constrained('printers')->restrictOnDelete();
            $table->foreignUlid('artifact_id')->nullable()->constrained('report_artifacts')->restrictOnDelete();
            $table->string('document_hash', 64);
            $table->unsignedInteger('byte_count');
            $table->string('request_key', 64)->unique();
            $table->string('kind');
            $table->string('state')->index();
            $table->string('reason');
            $table->unsignedInteger('external_job_id')->nullable();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('requested_at', 3);
            $table->timestamp('submission_deadline', 3)->nullable();
            $table->timestamp('updated_at', 3);
        });
        Schema::create('print_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('print_job_id')->constrained('print_jobs')->restrictOnDelete();
            $table->longText('document');
            $table->string('content_hash', 64);
            $table->timestamp('recorded_at', 3);
            $table->index(['print_job_id', 'id']);
        });
        $unchanged = [];
        foreach (['id', 'printer_id', 'artifact_id', 'document_hash', 'byte_count', 'request_key', 'kind', 'requested_by', 'requested_at'] as $column) {
            $unchanged[] = "(OLD.{$column} <=> NEW.{$column})";
        }
        $unchanged = implode(' AND ', $unchanged);
        DB::unprepared("CREATE TRIGGER protect_print_jobs_update BEFORE UPDATE ON print_jobs FOR EACH ROW BEGIN IF NOT ({$unchanged}) OR NOT ((OLD.state = 'requested' AND NEW.state = 'submitting') OR (OLD.state = 'submitting' AND NEW.state IN ('accepted', 'failed', 'unknown'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid print history transition'; END IF; END");
        DB::unprepared("CREATE TRIGGER protect_print_jobs_delete BEFORE DELETE ON print_jobs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Print history is retained'");
        foreach (['printers', 'printer_checks', 'print_events'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE TRIGGER immutable_{$table}_{$operation} BEFORE {$operation} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Print history is immutable'");
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Print history requires forward recovery.');
    }
};
