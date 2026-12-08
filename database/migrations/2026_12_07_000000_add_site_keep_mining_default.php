<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('keep_mining_default')->default(false);
        });
        Schema::table('bench_slots', function (Blueprint $table): void {
            $table->ulid('bench_placement_run_id')->nullable();
        });
        Schema::table('observation_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('bench_verification_sequence')->nullable()->unique();
            $table->string('verified_mac', 17)->nullable()->index();
            $table->string('verified_serial', 80)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('keep_mining_default');
        });
        Schema::table('bench_slots', function (Blueprint $table): void {
            $table->dropColumn('bench_placement_run_id');
        });
        Schema::table('observation_runs', function (Blueprint $table): void {
            $table->dropUnique(['bench_verification_sequence']);
            $table->dropIndex(['verified_mac']);
            $table->dropIndex(['verified_serial']);
            $table->dropColumn(['bench_verification_sequence', 'verified_mac', 'verified_serial']);
        });
    }
};
