<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing') {
    throw new RuntimeException('Container lifecycle probes require the disposable testing environment.');
}
try {
    require '/workspace/vendor/autoload.php';
    $app = require '/workspace/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    if (($argv[1] ?? '') === 'seed') {
        DB::statement('CREATE TABLE container_probe (id INT PRIMARY KEY)');
        DB::table('container_probe')->insert(['id' => 1]);
    }
    if (DB::table('container_probe')->count() !== 1) {
        throw new RuntimeException('Container restart did not preserve the disposable database.');
    }
    echo "Container database persistence passed.\n";
    if (($argv[1] ?? '') === 'schedule') {
        // Probe one due-event cycle without waiting for sub-minute repetition.
        Date::setTestNow(Date::now());
        if ($kernel->call('schedule:interrupt') !== 0 || $kernel->call('schedule:run', ['--no-ansi' => true]) !== 0) {
            throw new RuntimeException('Container scheduler cycle failed.');
        }
        echo $kernel->output();
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
