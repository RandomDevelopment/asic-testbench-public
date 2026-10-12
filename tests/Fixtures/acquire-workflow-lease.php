<?php

use App\Application\WorkflowLeases;
use App\Domain\LeaseFailure;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    $actor = User::findOrFail($argv[1]);
    $claim = $app->make(WorkflowLeases::class)->acquire($actor, $argv[2], $argv[3], '020000000001', $argv[4], 30);
    echo json_encode(['id' => $claim['id']], JSON_THROW_ON_ERROR);
} catch (LeaseFailure $failure) {
    echo $failure->getMessage();
    exit(3);
}
