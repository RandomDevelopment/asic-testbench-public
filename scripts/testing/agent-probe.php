<?php

use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\ReplayAgent;

$root = '/workspace';
if (file_exists($root.'/scripts/testing')) {
    throw new RuntimeException('The replay image must not contain executable test probes.');
}
require $root.'/app/Domain/CanonicalJson.php';
foreach (['Failure', 'Contract', 'ReplayAgent', 'Client'] as $class) {
    require $root.'/app/Infrastructure/MinerAgent/'.$class.'.php';
}
$credential = bin2hex(random_bytes(24));
$clock = fn () => (int) floor(microtime(true) * 1000);
$agent = new ReplayAgent($root.'/tests/fixtures/s21/healthy-pass.json', $credential, $clock);
$client = new Client(fn ($json, $authorization, $timeout) => $agent->handle($json, $authorization), $credential, $clock);
foreach (Contract::OPERATIONS as $operation) {
    $response = $client->read($operation, in_array($operation, ['health', 'capabilities']) ? null : Contract::FIXTURE, '12345678-1234-4234-8234-123456789abc');
    if ($response['error'] !== null || ! $response['replayed']) {
        throw new RuntimeException('Replay container contract failed.');
    }
}
echo "Replay agent package passed all six reads without a network transport.\n";
