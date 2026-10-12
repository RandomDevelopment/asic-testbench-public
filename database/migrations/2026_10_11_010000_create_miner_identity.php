<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_registry')) {
            Schema::create('identity_registry', function (Blueprint $table): void {
                $table->unsignedInteger('id')->primary();
            });
        }
        DB::table('identity_registry')->insertOrIgnore(['id' => 1]);
        foreach (['chassis', 'controllers'] as $name) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table): void {
                    $table->ulid('id')->primary();
                    $table->timestamp('created_at', 3);
                });
            }
        }
        if (! Schema::hasTable('identity_decisions')) {
            Schema::create('identity_decisions', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->unsignedBigInteger('sequence')->unique();
                $table->foreignUlid('candidate_id')->constrained('discovery_candidates')->restrictOnDelete();
                $table->foreignUlid('miner_id')->nullable()->constrained('miners')->restrictOnDelete();
                $table->string('outcome');
                $table->string('rules_version');
                $table->text('reason');
                $table->json('candidates');
                $table->foreignUlid('supersedes_id')->nullable()->constrained('identity_decisions')->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at', 3);
            });
        }
        if (! Schema::hasColumn('identity_decisions', 'resolution_type')) {
            Schema::table('identity_decisions', function (Blueprint $table): void {
                $table->string('resolution_type')->nullable();
            });
        }
        if (! Schema::hasTable('miner_identity_links')) {
            Schema::create('miner_identity_links', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->unsignedBigInteger('sequence')->unique();
                $table->foreignUlid('miner_id')->constrained('miners')->restrictOnDelete();
                $table->foreignUlid('chassis_id')->constrained('chassis')->restrictOnDelete();
                $table->foreignUlid('controller_id')->constrained('controllers')->restrictOnDelete();
                $table->foreignUlid('decision_id')->unique()->constrained('identity_decisions')->restrictOnDelete();
                $table->json('facts');
                $table->timestamp('effective_from', 3);
            });
        }
        foreach (['identity_decisions', 'miner_identity_links'] as $table) {
            DB::statement("ALTER TABLE {$table} MODIFY sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT");
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE OR REPLACE TRIGGER immutable_{$table}_{$operation} BEFORE {$operation} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Identity evidence is immutable'");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('miner_identity_links');
        Schema::dropIfExists('identity_decisions');
        Schema::dropIfExists('controllers');
        Schema::dropIfExists('chassis');
        Schema::dropIfExists('identity_registry');
    }
};
