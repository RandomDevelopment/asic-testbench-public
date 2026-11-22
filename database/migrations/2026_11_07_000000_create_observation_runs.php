<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('observation_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('mode', 16);
            $table->string('address', 45)->nullable();
            $table->unsignedInteger('duration_seconds');
            $table->string('state', 24);
            $table->timestamp('started_at', 6);
            $table->timestamp('ended_at', 6)->nullable();
            $table->longText('report')->nullable();
        });
        Schema::create('observation_samples', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('run_id')->constrained('observation_runs')->restrictOnDelete();
            $table->timestamp('observed_at', 6);
            $table->string('mode', 16);
            $table->json('data')->nullable();
            $table->string('error', 80)->nullable();
            $table->index(['run_id', 'observed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('observation_samples');
        Schema::dropIfExists('observation_runs');
    }
};
