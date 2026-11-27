<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appliance_control', function (Blueprint $table): void {
            $table->json('setup_draft')->nullable();
            $table->timestamp('setup_completed_at')->nullable();
            $table->unsignedBigInteger('settings_revision')->default(0);
            $table->foreignUlid('bench_site_id')->nullable()->constrained('sites')->restrictOnDelete();
            $table->string('miner_scope', 64)->nullable();
            $table->foreignUlid('bench_printer_id')->nullable()->constrained('printers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appliance_control', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bench_site_id');
            $table->dropConstrainedForeignId('bench_printer_id');
            $table->dropColumn(['setup_draft', 'setup_completed_at', 'settings_revision', 'miner_scope']);
        });
    }
};
