<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('discovery_registry')) {
            Schema::create('discovery_registry', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
            });
        }
        DB::table('discovery_registry')->insertOrIgnore(['id' => 1]);
        if (! Schema::hasTable('discovery_runs')) {
            Schema::create('discovery_runs', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('scope', 64);
                $table->json('addresses');
                $table->unsignedInteger('timeout_ms');
                $table->unsignedInteger('processed')->default(0);
                $table->string('state')->default('pending')->index();
                $table->string('contract_version');
                $table->string('agent_version');
                $table->string('parser_version')->nullable();
                $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('requested_at', 3);
                $table->timestamp('started_at', 3)->nullable();
                $table->timestamp('deadline_at', 3)->nullable();
                $table->timestamp('finished_at', 3)->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('cancelled_at', 3)->nullable();
            });
        }
        if (! Schema::hasTable('discovery_candidates')) {
            Schema::create('discovery_candidates', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('run_id')->constrained('discovery_runs')->restrictOnDelete();
                $table->string('address', 15);
                $table->uuid('correlation_id');
                $table->json('observation');
                $table->json('artifact');
                $table->unsignedInteger('replay_time_ms');
                $table->timestamp('recorded_at', 3);
                $table->unique(['run_id', 'address']);
            });
        }
        if (! Schema::hasTable('discovery_errors')) {
            Schema::create('discovery_errors', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('run_id')->constrained('discovery_runs')->restrictOnDelete();
                $table->string('address', 15);
                $table->uuid('correlation_id');
                $table->string('code');
                $table->timestamp('recorded_at', 3);
                $table->unique(['run_id', 'address']);
            });
        }
        foreach (['discovery_candidates', 'discovery_errors'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE OR REPLACE TRIGGER immutable_{$table}_{$operation} BEFORE {$operation} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Discovery evidence is immutable'");
            }
        }
        $parserGuard = Schema::hasColumn('discovery_runs', 'parser_version') ? ' OR NOT (OLD.parser_version <=> NEW.parser_version)' : '';
        DB::unprepared("CREATE OR REPLACE TRIGGER immutable_discovery_scope BEFORE UPDATE ON discovery_runs FOR EACH ROW BEGIN IF NOT (OLD.scope <=> NEW.scope) OR NOT (OLD.addresses <=> NEW.addresses) OR OLD.timeout_ms != NEW.timeout_ms OR OLD.requested_by != NEW.requested_by OR OLD.contract_version != NEW.contract_version OR OLD.agent_version != NEW.agent_version{$parserGuard} OR OLD.requested_at != NEW.requested_at OR OLD.state NOT IN ('pending', 'running') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Discovery scope and terminal runs are immutable'; END IF; END");
    }

    public function down(): void
    {
        Schema::dropIfExists('discovery_errors');
        Schema::dropIfExists('discovery_candidates');
        Schema::dropIfExists('discovery_runs');
        Schema::dropIfExists('discovery_registry');
    }
};
