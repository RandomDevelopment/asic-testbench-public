<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->foreignUlid('parent_id')->nullable()->constrained('print_jobs')->restrictOnDelete();
            $table->unsignedSmallInteger('copies')->default(1);
            $table->string('policy')->default('explicit-pdf-1.0');
            $table->timestamp('completion_deadline', 3)->nullable();
            $table->timestamp('poll_after', 3)->nullable()->index();
            $table->uuid('poll_token')->nullable();
            $table->timestamp('poll_deadline', 3)->nullable();
        });
        Schema::create('print_raw_responses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->longText('payload');
            $table->string('content_hash', 64);
            $table->unsignedInteger('byte_count');
            $table->timestamp('created_at', 3);
        });
        Schema::create('print_observations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('print_job_id')->constrained('print_jobs')->restrictOnDelete();
            $table->foreignUlid('raw_response_id')->nullable()->constrained('print_raw_responses')->restrictOnDelete();
            $table->longText('document');
            $table->string('content_hash', 64);
            $table->timestamp('recorded_at', 3);
            $table->index(['print_job_id', 'id']);
        });
        foreach (['UPDATE', 'DELETE'] as $operation) {
            foreach (['print_observations', 'print_raw_responses'] as $table) {
                DB::unprepared("CREATE TRIGGER immutable_{$table}_{$operation} BEFORE {$operation} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Print evidence is immutable'");
            }
        }
        $unchanged = [];
        foreach (['id', 'printer_id', 'artifact_id', 'document_hash', 'byte_count', 'request_key', 'kind', 'requested_by', 'requested_at', 'parent_id', 'copies', 'policy'] as $column) {
            $unchanged[] = "(OLD.{$column} <=> NEW.{$column})";
        }
        $unchanged = implode(' AND ', $unchanged);
        DB::unprepared('DROP TRIGGER protect_print_jobs_update');
        DB::unprepared("CREATE TRIGGER protect_print_jobs_update BEFORE UPDATE ON print_jobs FOR EACH ROW BEGIN IF NOT ({$unchanged}) OR NOT ((OLD.state = 'requested' AND NEW.state = 'submitting') OR (OLD.state = 'submitting' AND NEW.state IN ('accepted', 'failed', 'unknown')) OR (OLD.state IN ('accepted','processing','unknown','timed_out') AND NEW.state IN ('accepted','processing','completed','failed','canceled','unknown','timed_out','manually_confirmed')) OR (OLD.state IN ('failed','canceled') AND NEW.state = 'manually_confirmed')) OR (OLD.external_job_id IS NOT NULL AND NOT (OLD.external_job_id <=> NEW.external_job_id)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid print history transition'; END IF; END");
        DB::table('print_jobs')->whereIn('state', ['accepted', 'unknown'])->update(['completion_deadline' => DB::raw('DATE_ADD(requested_at, INTERVAL 30 MINUTE)')]);
    }

    public function down(): void
    {
        throw new RuntimeException('Print history requires forward recovery.');
    }
};
