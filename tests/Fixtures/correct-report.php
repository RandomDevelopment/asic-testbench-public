<?php

use App\Application\Reports;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('Concurrent report probes require the disposable test environment.');
}
try {
    $app->make(Reports::class)->correct(User::findOrFail($argv[1]), $argv[2], $argv[3], ['owner' => $argv[4]], 'Synthetic concurrent correction.');
} catch (ValidationException) {
    exit(3);
}
