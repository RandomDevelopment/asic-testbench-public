<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appliance_control', function (Blueprint $table): void {
            $table->string('target_firmware', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appliance_control', function (Blueprint $table): void {
            $table->dropColumn('target_firmware');
        });
    }
};
