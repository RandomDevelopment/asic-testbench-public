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
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['REQUEST_URI'] ?? '') !== '/v1/observe'
        || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
        throw new RuntimeException;
    }
    $input = json_decode(file_get_contents('php://input', length: 1025), true, 4, JSON_THROW_ON_ERROR);
    if (! is_array($input) || array_keys($input) !== ['address'] || ! is_string($input['address'])) {
        throw new RuntimeException;
    }
    echo json_encode(['mode' => 'live', 'data' => (new S21Observation)->read($input['address']), 'error' => null], JSON_THROW_ON_ERROR);
} catch (Throwable $failure) {
    http_response_code(422);
    $unsupported = $failure instanceof JsonException || in_array($failure->getMessage(), ['unsupported_model', 'unsupported_response'], true);
    echo json_encode(['mode' => $unsupported ? 'unsupported' : 'unavailable', 'data' => null, 'error' => $unsupported ? 'unsupported' : 'unavailable'], JSON_THROW_ON_ERROR);
}
