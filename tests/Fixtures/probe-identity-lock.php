<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
try {
    DB::transaction(fn () => DB::table('identity_registry')->where('id', 1)->lockForUpdate()->first());
    exit(1);
} catch (QueryException $failure) {
    exit(($failure->errorInfo[1] ?? null) === 1205 ? 0 : 2);
}
