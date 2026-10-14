<?php

use App\Infrastructure\MinerAgent\ReplayAgent;

require __DIR__.'/../app/Domain/CanonicalJson.php';

foreach (['Failure', 'Contract', 'ReplayAgent'] as $class) {
    require __DIR__.'/../app/Infrastructure/MinerAgent/'.$class.'.php';
}

// ponytail: Replay-only internal server. Replace it before enabling live adapters.
$clock = fn () => (int) floor(microtime(true) * 1000);
$agent = new ReplayAgent(
    __DIR__.'/../tests/fixtures/s21/healthy-pass.json',
    (string) getenv('MINER_AGENT_TOKEN'),
    $clock,
    fn () => connection_aborted() !== 0,
    fn ($record) => file_put_contents('php://stdout', json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL),
);
$body = file_get_contents('php://input', length: 32769);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['REQUEST_URI'] ?? '') !== '/v1/read' || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
    $body = '';
}
$response = $agent->handle($body === false ? '' : $body, $_SERVER['HTTP_AUTHORIZATION'] ?? '');
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo $response;
