<?php

use App\Application\ExactTargets;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Exact-target probes require a disposable test environment.');
}
$result = $app->make(ExactTargets::class)->execute($argv[1]);
exit(in_array($result['state'], ['running', 'verified'], true) ? 0 : 1);
