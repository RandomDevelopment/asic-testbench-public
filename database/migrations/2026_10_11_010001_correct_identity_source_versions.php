<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['identity-1.0', 'identity-1.1', 'identity-1.2', 'identity-1.3'] as $version) {
            DB::table('miners')->where('source', 'identity-'.$version)->update(['source' => $version]);
        }
    }

    public function down(): void {}
};
