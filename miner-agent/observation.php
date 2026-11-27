<?php

use App\Infrastructure\MinerAgent\S21Observation;

foreach (['DestinationDenied', 'DestinationPurpose', 'DestinationAdmission', 'DestinationPolicy'] as $class) {
    require __DIR__.'/../app/Domain/'.$class.'.php';
}
require __DIR__.'/../app/Infrastructure/MinerAgent/S21Observation.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $configured = (string) getenv('MINER_AGENT_TOKEN');
    if (strlen($configured) < 32 || ! hash_equals('Bearer '.$configured, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        throw new RuntimeException;
    }
    $path = $_SERVER['REQUEST_URI'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ! in_array($path, ['/v1/observe', '/v1/firmware'], true)
        || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
        throw new RuntimeException;
    }
    $input = json_decode(file_get_contents('php://input', length: 1025), true, 4, JSON_THROW_ON_ERROR);
    if (! is_array($input) || array_keys($input) !== ['address'] || ! is_string($input['address'])) {
        throw new RuntimeException;
    }
    $run = $_SERVER['HTTP_X_TESTBENCH_RUN'] ?? '';
    $log = preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $run) === 1
        ? static fn (string $action, array $detail) => error_log(json_encode(['at' => gmdate(DATE_ATOM), 'run_id' => $run, 'miner_action' => $action] + $detail, JSON_THROW_ON_ERROR))
        : null;
    $reader = new S21Observation;
    $data = $path === '/v1/firmware' ? $reader->readFirmware($input['address'], $log) : $reader->read($input['address'], $log);
    echo json_encode(['mode' => 'live', 'data' => $data, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $failure) {
    http_response_code(422);
    $unsupported = $failure instanceof JsonException || in_array($failure->getMessage(), ['unsupported_model', 'unsupported_response'], true);
    echo json_encode(['mode' => $unsupported ? 'unsupported' : 'unavailable', 'data' => null, 'error' => $unsupported ? 'unsupported' : 'unavailable'], JSON_THROW_ON_ERROR);
}
