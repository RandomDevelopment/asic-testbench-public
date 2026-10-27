<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_corrections')) {
            Schema::create('report_corrections', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('workflow_id')->constrained('workflow_runs')->restrictOnDelete();
                $table->foreignUlid('prior_report_id')->unique()->constrained('report_versions')->restrictOnDelete();
                $table->foreignUlid('new_report_id')->unique()->constrained('report_versions')->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_report_corrections_{$operation} BEFORE {$operation} ON report_corrections FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report corrections are immutable'");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Report corrections require forward recovery.');
    }
};
