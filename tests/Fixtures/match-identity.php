<?php

use App\Application\MinerIdentity;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$actor = User::findOrFail($argv[1]);
$result = $app->make(MinerIdentity::class)->match($actor, $argv[2]);
echo json_encode(['id' => $result['id'], 'miner_id' => $result['miner_id']], JSON_THROW_ON_ERROR);
