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
            $table->foreignUlid('bench_slot_id')->nullable()->constrained('bench_slots')->restrictOnDelete();
            $table->foreignUlid('bench_profile_id')->nullable()->constrained('profile_versions')->restrictOnDelete();
            $table->foreignUlid('bench_claim_id')->nullable()->constrained('workflow_lease_claims')->restrictOnDelete();
            $table->string('mac', 17)->nullable()->index();
            $table->string('serial', 80)->nullable()->index();
            $table->string('stage', 32)->nullable();
            $table->json('bench_context')->nullable();
            $table->json('bench_progress')->nullable();
            $table->timestamp('due_at', 6)->nullable()->index();
            $table->uuid('step_token')->nullable();
            $table->boolean('print_ready')->default(false);
        });

        Schema::table('workflow_lease_claims', function (Blueprint $table): void {
            $table->ulid('miner_id')->nullable()->change();
        });
        DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_claim_identity BEFORE UPDATE ON workflow_lease_claims FOR EACH ROW BEGIN IF NEW.id != OLD.id OR NEW.workflow_id != OLD.workflow_id OR NOT (NEW.miner_id <=> OLD.miner_id) OR NEW.slot_id != OLD.slot_id OR NEW.mac_address != OLD.mac_address OR NEW.mac_fence != OLD.mac_fence OR NEW.slot_fence != OLD.slot_fence OR NEW.actor_id != OLD.actor_id OR NEW.acquired_at != OLD.acquired_at THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lease ownership is immutable'; END IF; END");
        DB::unprepared("CREATE TRIGGER protect_bench_report BEFORE UPDATE ON observation_runs FOR EACH ROW BEGIN IF OLD.bench_slot_id IS NOT NULL AND (NOT (OLD.bench_slot_id <=> NEW.bench_slot_id) OR NOT (OLD.address <=> NEW.address) OR NOT (OLD.bench_profile_id <=> NEW.bench_profile_id) OR NOT (OLD.user_id <=> NEW.user_id) OR NOT (OLD.started_at <=> NEW.started_at) OR NOT (OLD.duration_seconds <=> NEW.duration_seconds) OR (OLD.mac IS NOT NULL AND (NOT (OLD.mac <=> NEW.mac) OR NOT (OLD.serial <=> NEW.serial) OR NOT (OLD.bench_context <=> NEW.bench_context))) OR (OLD.report IS NOT NULL AND NOT (OLD.report <=> NEW.report))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bench test identity and reports are immutable'; END IF; END");
    }

    public function down(): void
    {
        throw new RuntimeException('MegaMiner bench test history requires forward recovery.');
    }
};
