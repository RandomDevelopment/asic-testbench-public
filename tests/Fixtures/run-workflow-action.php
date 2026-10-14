<?php

use App\Application\WorkflowScheduler;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Workflow probes require a disposable test environment.');
}
$app->make(WorkflowScheduler::class)->run($argv[1]);
