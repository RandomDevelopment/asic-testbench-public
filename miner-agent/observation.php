<?php

use App\Domain\CanonicalJson;
use App\Domain\DestinationDenied;
use App\Domain\DiscoveryScope;
use App\Infrastructure\ApplianceNetwork;
use App\Infrastructure\MinerAgent\AsicRsClient;
use App\Infrastructure\MinerAgent\MinerDiscovery;
use App\Infrastructure\MinerAgent\S21Observation;
use App\Infrastructure\MinerAgent\VnishBench;
use App\Infrastructure\MinerAgent\VnishBenchConfig;
use App\Infrastructure\MinerAgent\VnishReadback;

foreach (['DestinationDenied', 'DestinationPurpose', 'DestinationAdmission', 'DestinationPolicy', 'DiscoveryScope', 'CanonicalJson'] as $class) {
    require __DIR__.'/../app/Domain/'.$class.'.php';
}
require __DIR__.'/../app/Infrastructure/ApplianceNetwork.php';
foreach (['AsicRsClient', 'MinerDiscovery', 'S21Observation', 'VnishReadback', 'VnishBenchConfig', 'VnishHttp', 'VnishBench'] as $class) {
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
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    $run = $_SERVER['HTTP_X_TESTBENCH_RUN'] ?? '';
    $validRun = preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $run) === 1;
    $runId = $validRun ? $run : null;

    if ($path === '/v1/bench') {
        $body = file_get_contents('php://input', length: 8193);
        if ($method !== 'POST' || $contentType !== 'application/json' ||
            ! $validRun || ! is_string($body) || strlen($body) > 8192 ||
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
            $data = (new VnishBench($log, asicRs: new AsicRsClient(runId: $run)))->execute($command, VnishBenchConfig::password());
            $response = ['data' => $data, 'error' => null];
        } catch (Throwable $failure) {
            $code = $failure->getMessage();
            $response = ['data' => null, 'error' => $failure instanceof RuntimeException && preg_match('/^[a-z_]{1,48}$/D', $code) ? $code : 'miner_exchange_failed'];
            http_response_code(422);
        }
        echo json_encode($response + ['events' => $events], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return;
    }

    if ($method !== 'POST' || $contentType !== 'application/json') {
        throw new RuntimeException;
    }

    if (in_array($path, ['/v1/observe', '/v1/firmware'], true)) {
        $input = json_decode(file_get_contents('php://input', length: 1025), true, 4, JSON_THROW_ON_ERROR);
        if (! is_array($input) || array_keys($input) !== ['address'] || ! is_string($input['address'])) {
            throw new RuntimeException;
        }
        $log = $validRun
            ? static fn (string $action, array $detail) => error_log(json_encode(['at' => gmdate(DATE_ATOM), 'run_id' => $run, 'miner_action' => $action] + $detail, JSON_THROW_ON_ERROR))
            : null;
        $reader = new S21Observation(new AsicRsClient(runId: $runId));
        $data = $path === '/v1/firmware' ? $reader->readFirmware($input['address'], $log) : $reader->read($input['address'], $log);
        echo json_encode(['mode' => 'live', 'data' => $data, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return;
    }

    $logAgent = static function (string $action, array $detail) use ($validRun, $run): void {
        if ($validRun) {
            error_log(json_encode(['at' => gmdate(DATE_ATOM), 'run_id' => $run, 'miner_action' => $action] + $detail, JSON_THROW_ON_ERROR));
        }
    };

    if (in_array($path, ['/v1/discover', '/v1/identify', '/v1/telemetry', '/v1/pools'], true)) {
        $client = new AsicRsClient(runId: $runId);
        $started = hrtime(true);
        try {
            $body = file_get_contents('php://input', length: 8193);
            if (! is_string($body) || strlen($body) > 8192) {
                throw new RuntimeException('invalid_request');
            }
            $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($input)) {
                throw new RuntimeException('invalid_request');
            }
            if ($path === '/v1/discover') {
                if (array_diff(array_keys($input), ['scope', 'timeout_ms']) !== []) {
                    throw new RuntimeException('invalid_scope');
                }
                if (! $validRun || ! hash_equals(hash_hmac('sha256', "discover-v1\n".$run."\n".$body, $configured), $_SERVER['HTTP_X_TESTBENCH_SIGNATURE'] ?? '')) {
                    throw new RuntimeException('invalid_request');
                }
                $scopeRaw = $input['scope'] ?? null;
                $timeoutMs = $input['timeout_ms'] ?? 18000;
                if (! is_string($scopeRaw) || ! is_int($timeoutMs)) {
                    throw new RuntimeException('invalid_scope');
                }
                try {
                    $scope = new DiscoveryScope($scopeRaw, $timeoutMs);
                } catch (InvalidArgumentException) {
                    throw new RuntimeException('invalid_scope');
                }
                $network = ApplianceNetwork::read();
                if ($network === null) {
                    throw new RuntimeException('network_status_unavailable');
                }
                $excluded = MinerDiscovery::excludedAddresses($scope, $network);
                if (ApplianceNetwork::overlapsContainer($scope)) {
                    throw new RuntimeException('container_subnet_overlap');
                }
                $logAgent('request', ['command' => 'discover', 'scope' => $scope->input]);
                $result = $client->discover($scope, excluded: $excluded);
                $miners = $result['miners'] ?? null;
                $truncated = $result['truncated'] ?? null;
                if (! is_array($miners) || ! array_is_list($miners) || ! is_bool($truncated)) {
                    throw new RuntimeException('malformed_response');
                }
                $logAgent('response', ['command' => 'discover', 'found' => count($miners), 'truncated' => $truncated, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                echo json_encode(['mode' => 'live', 'miners' => $miners, 'truncated' => $truncated, 'data' => $miners, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return;
            }

            $address = $input['address'] ?? null;
            $timeoutMs = is_int($input['timeout_ms'] ?? null) ? $input['timeout_ms'] : 10000;
            if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                throw new RuntimeException('invalid_address');
            }

            if ($path === '/v1/identify') {
                if (array_diff(array_keys($input), ['address', 'timeout_ms']) !== []) {
                    throw new RuntimeException('invalid_request');
                }
                $logAgent('request', ['command' => 'identify', 'address' => $address]);
                $identity = $client->identify($address, $timeoutMs);
                $logAgent('response', ['command' => 'identify', 'address' => $address, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                echo json_encode(['mode' => 'live', 'identity' => $identity, 'data' => $identity, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return;
            }

            if ($path === '/v1/telemetry') {
                if (array_diff(array_keys($input), ['address', 'timeout_ms']) !== []) {
                    throw new RuntimeException('invalid_request');
                }
                $logAgent('request', ['command' => 'telemetry', 'address' => $address]);
                $telemetry = $client->telemetry($address, $timeoutMs);
                $logAgent('response', ['command' => 'telemetry', 'address' => $address, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                echo json_encode(['mode' => 'live', 'telemetry' => $telemetry, 'data' => $telemetry, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return;
            }

            $action = $input['action'] ?? (isset($input['pools']) ? 'write' : 'read');
            if ($action === 'read') {
                if (array_diff(array_keys($input), ['address', 'action', 'timeout_ms']) !== []) {
                    throw new RuntimeException('invalid_request');
                }
                $logAgent('request', ['command' => 'pools_read', 'address' => $address]);
                $pools = $client->readPools($address, $timeoutMs);
                $logAgent('response', ['command' => 'pools_read', 'address' => $address, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
                echo json_encode(['mode' => 'live', 'pools' => $pools, 'data' => $pools, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return;
            }

            $wallClock = (int) floor(microtime(true) * 1000);
            $deadlineMs = $input['deadline_ms'] ?? null;
            if ($action !== 'write'
                || array_diff(array_keys($input), ['address', 'action', 'deadline_ms', 'mac_fence', 'slot_fence', 'actor', 'slot', 'expected_identity', 'pools', 'timeout_ms']) !== []
                || ! is_int($deadlineMs) || $deadlineMs <= $wallClock || $deadlineMs > $wallClock + 30000
                || ! $validRun
                || ! hash_equals(hash_hmac('sha256', "pools-v1\n".$run."\n".$body, $configured), $_SERVER['HTTP_X_TESTBENCH_SIGNATURE'] ?? '')
                || ! is_int($input['mac_fence'] ?? null) || $input['mac_fence'] < 1
                || ! is_int($input['slot_fence'] ?? null) || $input['slot_fence'] < 1
                || ! is_int($input['actor'] ?? null) || $input['actor'] < 1
                || ! is_string($input['slot'] ?? null) || preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $input['slot']) !== 1) {
                throw new RuntimeException('invalid_command');
            }

            $expectedIdentity = $input['expected_identity'] ?? null;
            if (! is_array($expectedIdentity) || $expectedIdentity === []
                || array_diff(array_keys($expectedIdentity), ['mac', 'serial', 'model', 'firmware_family']) !== []
                || array_any($expectedIdentity, static fn (mixed $value): bool => ! is_string($value) || trim($value) === '')
                || (! isset($expectedIdentity['mac']) && ! isset($expectedIdentity['serial']))) {
                throw new RuntimeException('invalid_command');
            }
            $rawPools = $input['pools'] ?? null;
            if (! is_array($rawPools) || ! array_is_list($rawPools) || $rawPools === [] || count($rawPools) > 8) {
                throw new RuntimeException('invalid_pool_configuration');
            }
            $pools = [];
            foreach ($rawPools as $pool) {
                if (! is_array($pool)
                    || array_diff(array_keys($pool), ['url', 'user', 'pass']) !== []
                    || count($pool) !== 3
                    || VnishReadback::poolUrl($pool['url'] ?? null) === null
                    || ! is_string($pool['user'] ?? null) || preg_match('/^[A-Za-z0-9._:@\/-]{1,128}$/D', trim($pool['user'])) !== 1
                    || ! is_string($pool['pass'] ?? null) || strlen($pool['pass']) > 255 || preg_match('/[\r\n]/', $pool['pass']) === 1) {
                    throw new RuntimeException('invalid_pool_configuration');
                }
                $pools[] = ['url' => trim($pool['url']), 'user' => trim($pool['user']), 'pass' => $pool['pass']];
            }
            $remaining = $deadlineMs - $wallClock;
            $writeTimeout = is_int($input['timeout_ms'] ?? null) ? min($input['timeout_ms'], $remaining) : min(15000, $remaining);
            $logAgent('request', ['command' => 'pools_write', 'address' => $address]);
            $written = $client->writePools($address, $pools, $expectedIdentity, $writeTimeout);
            $logAgent('response', ['command' => 'pools_write', 'address' => $address, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            echo json_encode(['mode' => 'live', 'applied' => true, 'pools' => $written['pools'] ?? [], 'data' => $written, 'error' => null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return;
        } catch (JsonException) {
            http_response_code(422);
            $logAgent('error', ['path' => $path, 'error_code' => 'invalid_request', 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            echo json_encode(['mode' => 'unavailable', 'data' => null, 'error' => 'invalid_request'], JSON_THROW_ON_ERROR);

            return;
        } catch (DestinationDenied) {
            http_response_code(422);
            $logAgent('error', ['path' => $path, 'error_code' => 'destination_denied', 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            echo json_encode(['mode' => 'unavailable', 'data' => null, 'error' => 'destination_denied'], JSON_THROW_ON_ERROR);

            return;
        } catch (Throwable $failure) {
            http_response_code(422);
            $code = $failure->getMessage();
            $safeCode = $failure instanceof RuntimeException && preg_match('/^[a-z_]{1,48}$/D', $code) === 1
                ? $code
                : 'unavailable';
            $logAgent('error', ['path' => $path, 'error_code' => $safeCode, 'elapsed_ms' => (int) ((hrtime(true) - $started) / 1000000)]);
            echo json_encode(['mode' => 'unavailable', 'data' => null, 'error' => $safeCode], JSON_THROW_ON_ERROR);

            return;
        }
    }

    throw new RuntimeException;
} catch (Throwable $failure) {
    http_response_code(422);
    $message = $failure->getMessage();
    $unsupported = $failure instanceof JsonException || in_array($message, ['unsupported_model', 'unsupported_response', 'unsupported_miner', 'unknown_firmware'], true);
    $explicit = $failure instanceof DestinationDenied
        ? 'destination_denied'
        : ($failure instanceof RuntimeException && in_array($message, ['auth_failed', 'destination_denied'], true) ? $message : null);
    echo json_encode([
        'mode' => $unsupported ? 'unsupported' : 'unavailable',
        'data' => null,
        'error' => $explicit ?? ($unsupported ? 'unsupported' : 'unavailable'),
    ], JSON_THROW_ON_ERROR);
}
