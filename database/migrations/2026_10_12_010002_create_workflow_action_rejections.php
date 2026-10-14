<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('workflow_action_rejections')) {
            Schema::create('workflow_action_rejections', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('action_id')->constrained('workflow_actions')->restrictOnDelete();
                $table->unsignedInteger('attempt');
                $table->uuid('attempt_token')->nullable();
                $table->string('code');
                $table->json('document');
                $table->string('content_hash', 64);
                $table->timestamp('recorded_at', 3);
                $table->unique(['action_id', 'attempt']);
            });
        }
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_workflow_action_rejections_{$operation} BEFORE {$operation} ON workflow_action_rejections FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Claim rejection evidence is immutable'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_action_rejections');
    }
};
