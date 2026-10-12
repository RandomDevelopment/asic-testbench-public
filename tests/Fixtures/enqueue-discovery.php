<?php

use App\Application\Discovery;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['config']->set('queue.default', 'database');
$app->make(Discovery::class)->enqueue($argv[1]);
