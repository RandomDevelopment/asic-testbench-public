<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('account_events', 'actor_user_id')) {
            Schema::table('account_events', function (Blueprint $table): void {
                $table->foreignId('actor_user_id')->nullable();
            });
        }
        if (! in_array(['actor_user_id'], array_column(Schema::getForeignKeys('account_events'), 'columns'), true)) {
            Schema::table('account_events', function (Blueprint $table): void {
                $table->foreign('actor_user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('account_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('actor_user_id');
        });
    }
};
