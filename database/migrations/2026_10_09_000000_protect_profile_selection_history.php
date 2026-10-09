<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("CREATE OR REPLACE TRIGGER immutable_profile_selection_{$operation} BEFORE {$operation} ON profile_selection_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Profile selections are immutable'");
        }
    }

    public function down(): void
    {
        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared("DROP TRIGGER IF EXISTS immutable_profile_selection_{$operation}");
        }
    }
};
