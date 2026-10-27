<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_artifacts')) {
            Schema::create('report_artifacts', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('report_version_id')->constrained('report_versions')->restrictOnDelete();
                $table->string('audience');
                $table->string('format');
                $table->string('template_version');
                $table->string('snapshot_sha256', 64);
                $table->string('content_hash', 64);
                $table->unsignedInteger('byte_count');
                $table->longText('payload');
                $table->timestamp('created_at', 3);
                $table->unique(['report_version_id', 'audience', 'format']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_report_artifacts_{$operation} BEFORE {$operation} ON report_artifacts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Report artifacts are immutable'");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Issued artifacts require forward recovery.');
    }
};
