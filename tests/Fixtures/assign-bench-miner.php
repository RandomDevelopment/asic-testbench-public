<?php

use App\Application\Benches;
use App\Domain\WorkflowFailure;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    $app->make(Benches::class)->assign(User::findOrFail($argv[1]), $argv[2], $argv[3], null, 'Synthetic concurrent placement.');
} catch (WorkflowFailure) {
    exit(3);
}
