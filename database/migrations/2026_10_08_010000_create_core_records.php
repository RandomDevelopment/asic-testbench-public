<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sites')) {
            Schema::create('sites', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('name');
                $table->string('timezone')->default('UTC');
                $table->string('source')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('miners')) {
            Schema::create('miners', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('model')->nullable();
                $table->string('source')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('bench_slots')) {
            Schema::create('bench_slots', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('site_id')->constrained()->restrictOnDelete();
                $table->string('name');
                $table->foreignUlid('active_miner_id')->nullable()->unique()->constrained('miners')->restrictOnDelete();
                $table->string('source')->nullable();
                $table->timestamps();
                $table->unique(['site_id', 'name']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bench_slots');
        Schema::dropIfExists('miners');
        Schema::dropIfExists('sites');
    }
};
