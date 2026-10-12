<?php

use App\Application\Discovery;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['config']->set('queue.default', 'database');
try {
    $app->make(Discovery::class)->start(User::findOrFail($argv[1]), '192.0.2.0/30', 30000);
} catch (ValidationException $failure) {
    exit(3);
}
