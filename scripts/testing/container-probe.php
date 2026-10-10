<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Container lifecycle probes require the disposable testing environment.');
}
try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (($argv[1] ?? '') === 'seed') {
        DB::statement('CREATE TABLE container_probe (id INT PRIMARY KEY)');
        DB::table('container_probe')->insert(['id' => 1]);
    }
    if (DB::table('container_probe')->count() !== 1) {
        throw new RuntimeException('Container restart did not preserve the disposable database.');
    }
    echo "Container database persistence passed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
