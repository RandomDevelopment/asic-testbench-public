<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appliance_control', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('state')->default('idle');
            $table->ulid('owner_id')->nullable();
            $table->timestamp('idle_since', 3)->nullable();
            $table->unsignedBigInteger('fence')->default(0);
            $table->string('channel')->default('stable');
            $table->unsignedBigInteger('minimum_sequence')->default(0);
            $table->string('minimum_version')->default('0.0.0');
            $table->string('installed_version')->default('0.0.0');
            $table->ulid('recovery_candidate_id')->nullable();
            $table->string('installed_manifest', 64)->nullable();
            $table->timestamp('scheduled_at', 3)->nullable();
        });
        DB::table('appliance_control')->insert(['id' => 1]);
        foreach (['release_candidates', 'appliance_backups', 'appliance_updates'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name): void {
                $table->ulid('id')->primary();
                $table->string('state')->index();
                $table->longText('document');
                $table->string('content_hash', 64);
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at', 3);
                $table->timestamp('updated_at', 3);
                if ($name === 'release_candidates') {
                    $table->string('manifest_hash', 64)->unique();
                    $table->longText('envelope');
                } elseif ($name === 'appliance_backups') {
                    $table->string('archive_hash', 64)->nullable();
                    $table->string('storage_path')->nullable();
                } else {
                    $table->foreignUlid('candidate_id')->constrained('release_candidates')->restrictOnDelete();
                    $table->foreignUlid('backup_id')->nullable()->constrained('appliance_backups')->restrictOnDelete();
                    $table->unsignedBigInteger('fence')->nullable();
                    $table->uuid('step_token')->nullable();
                    $table->timestamp('step_deadline', 3)->nullable();
                }
            });
        }
        Schema::create('appliance_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operation_id')->index();
            $table->string('kind');
            $table->longText('document');
            $table->string('content_hash', 64);
            $table->timestamp('recorded_at', 3);
        });
        foreach (['appliance_events', 'release_candidates'] as $name) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared("CREATE TRIGGER immutable_{$name}_{$operation} BEFORE {$operation} ON {$name} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Appliance evidence is immutable'");
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Appliance history requires forward recovery.');
    }
};
