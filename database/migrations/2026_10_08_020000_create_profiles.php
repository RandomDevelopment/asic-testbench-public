<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('profiles')) {
            Schema::create('profiles', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->string('name')->unique();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at')->useCurrent();
            });
        }
        if (! Schema::hasTable('profile_versions')) {
            Schema::create('profile_versions', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('profile_id')->constrained('profiles')->restrictOnDelete();
                $table->unsignedInteger('version');
                $table->json('configuration');
                $table->char('content_hash', 64);
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['profile_id', 'version']);
            });
        }
        if (! Schema::hasColumn('sites', 'profile_version_id')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->foreignUlid('profile_version_id')->nullable();
            });
        }
        if (! in_array(['profile_version_id'], array_column(Schema::getForeignKeys('sites'), 'columns'), true)) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->foreign('profile_version_id')->references('id')->on('profile_versions')->restrictOnDelete();
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_profile_{$operation} BEFORE {$operation} ON profile_versions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Profile versions are immutable'");
        }
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('profile_version_id');
        });
        Schema::dropIfExists('profile_versions');
        Schema::dropIfExists('profiles');
    }
};
