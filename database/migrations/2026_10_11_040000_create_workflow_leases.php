<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflow_lease_claims')) {
            Schema::create('workflow_lease_claims', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('workflow_id')->index();
                $table->foreignUlid('miner_id')->constrained('miners')->restrictOnDelete();
                $table->foreignUlid('slot_id')->constrained('bench_slots')->restrictOnDelete();
                $table->string('mac_address', 17);
                $table->unsignedBigInteger('mac_fence');
                $table->unsignedBigInteger('slot_fence');
                $table->string('state')->index();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->timestamp('acquired_at', 3);
                $table->timestamp('renewed_at', 3);
                $table->timestamp('expires_at', 3);
            });
        }
        if (! Schema::hasTable('workflow_leases')) {
            Schema::create('workflow_leases', function (Blueprint $table): void {
                $table->string('key', 80)->primary();
                $table->unsignedBigInteger('fencing_token')->default(0);
                $table->foreignUlid('claim_id')->nullable()->constrained('workflow_lease_claims')->restrictOnDelete();
                $table->timestamp('expires_at', 3)->nullable();
            });
        }
        if (! Schema::hasTable('workflow_lease_events')) {
            Schema::create('workflow_lease_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('workflow_id')->index();
                $table->foreignUlid('claim_id')->nullable()->constrained('workflow_lease_claims')->restrictOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('action');
                $table->string('reason', 1000)->nullable();
                $table->timestamp('recorded_at', 3);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_lease_events_{$operation} BEFORE {$operation} ON workflow_lease_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lease events are immutable'");
        }
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_workflow_fences BEFORE DELETE ON workflow_leases FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lease fencing counters must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER monotonic_workflow_fences BEFORE UPDATE ON workflow_leases FOR EACH ROW BEGIN IF NEW.fencing_token < OLD.fencing_token OR (NEW.claim_id IS NOT NULL AND NOT (NEW.claim_id <=> OLD.claim_id) AND NEW.fencing_token <= OLD.fencing_token) OR NEW.`key` != OLD.`key` THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lease fencing counters must increase on acquisition'; END IF; END");
        DB::unprepared("CREATE OR REPLACE TRIGGER retain_workflow_claims BEFORE DELETE ON workflow_lease_claims FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lease claims must be retained'");
        DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_claim_identity BEFORE UPDATE ON workflow_lease_claims FOR EACH ROW BEGIN IF NEW.id != OLD.id OR NEW.workflow_id != OLD.workflow_id OR NEW.miner_id != OLD.miner_id OR NEW.slot_id != OLD.slot_id OR NEW.mac_address != OLD.mac_address OR NEW.mac_fence != OLD.mac_fence OR NEW.slot_fence != OLD.slot_fence OR NEW.actor_id != OLD.actor_id OR NEW.acquired_at != OLD.acquired_at THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lease ownership is immutable'; END IF; END");
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_lease_events');
        Schema::dropIfExists('workflow_leases');
        Schema::dropIfExists('workflow_lease_claims');
    }
};
