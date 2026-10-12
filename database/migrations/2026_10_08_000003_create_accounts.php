<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->boolean('administrator')->default(false);
                $table->rememberToken();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('account_events')) {
            Schema::create('account_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id');
                $table->string('action');
                $table->timestamp('created_at')->useCurrent();
            });
        }
        if (! in_array(['user_id'], array_column(Schema::getForeignKeys('account_events'), 'columns'), true)) {
            Schema::table('account_events', function (Blueprint $table): void {
                $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_events');
        Schema::dropIfExists('users');
    }
};
