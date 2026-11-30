<?php

use App\Domain\CanonicalJson;
use App\Infrastructure\MinerAgent\S21Observation;
use App\Infrastructure\MinerAgent\VnishBench;
use App\Infrastructure\MinerAgent\VnishBenchConfig;

foreach (['DestinationDenied', 'DestinationPurpose', 'DestinationAdmission', 'DestinationPolicy', 'CanonicalJson'] as $class) {
    require __DIR__.'/../app/Domain/'.$class.'.php';
}
foreach (['S21Observation', 'VnishReadback', 'VnishBenchConfig', 'VnishHttp', 'VnishBench'] as $class) {
    require __DIR__.'/../app/Infrastructure/MinerAgent/'.$class.'.php';
}
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $configured = (string) getenv('MINER_AGENT_TOKEN');
    if (strlen($configured) < 32 || ! hash_equals('Bearer '.$configured, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        throw new RuntimeException;
    }
    $path = $_SERVER['REQUEST_URI'] ?? '';
    if ($path === '/v1/bench') {
        $run = $_SERVER['HTTP_X_TESTBENCH_RUN'] ?? '';
        $body = file_get_contents('php://input', length: 8193);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json' ||
            ! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $run) || ! is_string($body) || strlen($body) > 8192 ||
            ! hash_equals(hash_hmac('sha256', "bench-v1\n".$run."\n".$body, $configured), $_SERVER['HTTP_X_TESTBENCH_SIGNATURE'] ?? '')) {
            throw new RuntimeException('invalid_command');
        }
        $events = [];
        $log = static function (string $action, array $detail) use (&$events, $run): void {
            $event = ['at' => gmdate(DATE_ATOM), 'run_id' => $run, 'miner_action' => $action] + $detail;
            $events[] = $event;
            error_log(json_encode($event, JSON_THROW_ON_ERROR));
        };
        try {
            $command = CanonicalJson::decode($body);
            if (! is_array($command)) {
                throw new RuntimeException('invalid_command');
            }
            $data = (new VnishBench($log))->execute($command, VnishBenchConfig::password());
            $response = ['data' => $data, 'error' => null];
        } catch (Throwable $failure) {
            $code = $failure->getMessage();
            $response = ['data' => null, 'error' => $failure instanceof RuntimeException && preg_match('/^[a-z_]{1,48}$/D', $code) ? $code : 'miner_exchange_failed'];
            http_response_code(422);
        }
        echo json_encode($response + ['events' => $events], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return;
    }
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
