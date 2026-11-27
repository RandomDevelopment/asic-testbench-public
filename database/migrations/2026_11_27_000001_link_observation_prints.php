<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('observation_runs', function (Blueprint $table): void {
            $table->longText('print_pdf')->nullable();
        });
        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->foreignUlid('observation_run_id')->nullable()->constrained('observation_runs')->restrictOnDelete();
        });
        DB::unprepared("CREATE TRIGGER protect_print_observation_update BEFORE UPDATE ON print_jobs FOR EACH ROW BEGIN IF NOT (OLD.observation_run_id <=> NEW.observation_run_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Print observation identity is immutable'; END IF; END");
        DB::unprepared("CREATE TRIGGER protect_observation_pdf_update BEFORE UPDATE ON observation_runs FOR EACH ROW BEGIN IF OLD.print_pdf IS NOT NULL AND NOT (OLD.print_pdf <=> NEW.print_pdf) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation print document is immutable'; END IF; END");
    }

    public function down(): void
    {
        throw new RuntimeException('Observation print history requires forward recovery.');
    }
};
