<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chassis_facts')) {
            Schema::create('chassis_facts', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->unsignedBigInteger('sequence')->unique();
                $table->foreignUlid('chassis_id')->constrained('chassis')->restrictOnDelete();
                $table->json('facts');
                $table->string('schema_version');
                $table->string('source');
                $table->string('verification_method');
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->text('reason');
                $table->foreignUlid('supersedes_id')->nullable()->unique()->constrained('chassis_facts')->restrictOnDelete();
                $table->timestamp('recorded_at', 3);
            });
        }
        DB::statement('ALTER TABLE chassis_facts MODIFY sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_chassis_facts_{$operation} BEFORE {$operation} ON chassis_facts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Chassis facts are immutable'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chassis_facts');
    }
};
