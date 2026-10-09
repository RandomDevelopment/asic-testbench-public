<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('profile_versions', 'schema_version')) {
            Schema::table('profile_versions', function (Blueprint $table) {
                // Existing immutable documents use the original contract without changing their hashes.
                $table->unsignedInteger('schema_version')->default(1);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('profile_versions', 'schema_version')) {
            if (DB::table('profile_versions')->where('schema_version', '!=', 1)->exists()) {
                throw new RuntimeException('Cannot discard profile contracts other than version 1.');
            }
            Schema::table('profile_versions', function (Blueprint $table) {
                $table->dropColumn('schema_version');
            });
        }
    }
};
