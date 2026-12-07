<?php

namespace Tests\Unit;

use App\Domain\DestinationDenied;
use App\Domain\DiscoveryScope;
use App\Infrastructure\MinerAgent\AsicRsClient;
use App\Infrastructure\MinerAgent\VnishBenchConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AsicRsClientTest extends TestCase
{
    /** @param callable(): void $fn */
    private function withBenchEnv(array $vars, callable $fn): void
    {
        $names = ['TESTBENCH_BENCH_CONFIG', 'VNISH_BENCH_NETWORK', 'VNISH_BENCH_DENIED_NETWORKS', 'ASIC_RS_URL', 'ASIC_RS_INTERNAL_TOKEN'];
        $prior = [];
        foreach ($names as $name) {
            $prior[$name] = getenv($name);
            putenv($name.'=');
        }
        foreach ($vars as $name => $value) {
            putenv($name.'='.$value);
        }
        try {
            $fn();
        } finally {
            foreach ($prior as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }

    public function test_discover_enforces_admission_and_passes_scope_to_transport(): void
    {
        $this->withBenchEnv([
            'VNISH_BENCH_NETWORK' => '192.0.2.0/28',
            'VNISH_BENCH_DENIED_NETWORKS' => '192.0.2.1/32, 127.0.0.0/8',
        ], function (): void {
            $calls = [];
            $client = new AsicRsClient(static function (string $path, array $payload, int $timeout) use (&$calls): array {
                $calls[] = [$path, $payload, $timeout];

                return [
                    'miners' => [
                        ['address' => '192.0.2.10', 'model' => 'S21', 'firmware' => 'MegaMiner VNish', 'firmware_family' => 'vnish'],
                    ],
                    'error' => null,
                ];
            });

            $result = $client->discover(new DiscoveryScope('192.0.2.0/29', 4500), excluded: ['192.0.2.2']);
            self::assertCount(1, $calls);
            self::assertSame('/discover', $calls[0][0]);
            self::assertSame(['scope' => '192.0.2.0/29', 'timeout_ms' => 4500, 'excluded' => ['192.0.2.2']], $calls[0][1]);
            self::assertSame('192.0.2.10', $result['miners'][0]['address']);

            try {
                $client->discover(new DiscoveryScope('198.51.100.0/29', 4500));
                self::fail('Out-of-network discovery scope was accepted.');
            } catch (DestinationDenied) {
                self::assertCount(1, $calls);
            }

            try {
                $client->discover(new DiscoveryScope('192.0.2.1/32', 4500));
                self::fail('Fully denied single-host discovery scope was accepted.');
            } catch (DestinationDenied) {
                self::assertCount(1, $calls);
            }
        });
    }

    public function test_single_target_operations_enforce_admission_and_map_errors(): void
    {
        $this->withBenchEnv([
            'VNISH_BENCH_NETWORK' => '192.0.2.0/28',
            'VNISH_BENCH_DENIED_NETWORKS' => '192.0.2.1/32, 127.0.0.0/8',
        ], function (): void {
            $calls = [];
            $client = new AsicRsClient(static function (string $path, array $payload) use (&$calls): array {
                $calls[] = [$path, $payload];
                if ($path === '/identify') {
                    return ['data' => null, 'error' => 'auth_failed'];
                }
                if ($path === '/telemetry') {
                    return ['telemetry' => ['hashrate_ths' => 195.5, 'power_w' => 3420.0], 'error' => null];
                }
                if ($path === '/pools/read') {
                    return ['pools' => [['position' => 0, 'url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'has_password' => true]], 'error' => null];
                }
                if ($path === '/pools/write') {
                    return ['data' => null, 'error' => 'pools_config_unsupported'];
                }

                return [];
            });

            foreach (['192.0.2.1', '127.0.0.1', '169.254.169.254', '198.51.100.10'] as $denied) {
                try {
                    $client->identify($denied);
                    self::fail('Denied address reached identify transport: '.$denied);
                } catch (DestinationDenied) {
                    $this->addToAssertionCount(1);
                }
            }
            self::assertSame([], $calls);

            try {
                $client->identify('192.0.2.10');
                self::fail('Expected auth_failed exception.');
            } catch (RuntimeException $failure) {
                self::assertSame('auth_failed', $failure->getMessage());
            }

            $telemetry = $client->telemetry('192.0.2.10');
            self::assertSame(195.5, $telemetry['hashrate_ths']);

            $pools = $client->readPools('192.0.2.10');
            self::assertSame('worker.1', $pools[0]['user']);

            try {
                $client->writePools('192.0.2.10', [
                    ['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'pass' => 'x'],
                ], ['mac' => '02:00:00:00:00:01'], 50);
                self::fail('Expected pools_config_unsupported exception.');
            } catch (RuntimeException $failure) {
                self::assertSame('pools_config_unsupported', $failure->getMessage());
            }
            self::assertSame(50, $calls[array_key_last($calls)][1]['timeout_ms']);

            $countBeforeZeroTimeout = count($calls);
            try {
                $client->writePools('192.0.2.10', [
                    ['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'pass' => 'x'],
                ], ['mac' => '02:00:00:00:00:01'], 0);
                self::fail('Expected timeout exception.');
            } catch (RuntimeException $failure) {
                self::assertSame('timeout', $failure->getMessage());
            }
            self::assertCount($countBeforeZeroTimeout, $calls);

            foreach ([[], ['model' => 'S21'], ['mac' => '   '], ['mac' => '02:00:00:00:00:01', 'extra' => 'x']] as $badExpected) {
                try {
                    $client->writePools('192.0.2.10', [
                        ['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'pass' => 'x'],
                    ], $badExpected);
                    self::fail('Invalid expected_identity was accepted.');
                } catch (RuntimeException $failure) {
                    self::assertSame('invalid_command', $failure->getMessage());
                }
            }
        });
    }

    public function test_loopback_curl_sends_run_header_and_emits_no_deprecations(): void
    {
        $serverCode = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) { exit(1); }
fwrite(STDOUT, stream_socket_get_name($server, false)."\n");
fflush(STDOUT);
$conn = stream_socket_accept($server, 5);
if ($conn === false) { exit(1); }
stream_set_timeout($conn, 2);
$raw = '';
while (($line = fgets($conn)) !== false) {
    $raw .= $line;
    if ($line === "\r\n" || $line === "\n") { break; }
}
if (preg_match('/Content-Length:\s*(\d+)/i', $raw, $m)) {
    $len = (int) $m[1];
    $body = '';
    while (strlen($body) < $len) {
        $chunk = fread($conn, $len - strlen($body));
        if ($chunk === '' || $chunk === false) { break; }
        $body .= $chunk;
    }
    $raw .= $body;
}
$hasRun = preg_match('/^x-testbench-run:\s*01J123456789ABCDEFGHJKMNPQ\r?$/im', $raw) === 1;
$payload = json_encode(['telemetry' => ['hashrate_ths' => $hasRun ? 195.5 : 0.0, 'power_w' => 3400.5], 'error' => null]);
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($payload)."\r\nConnection: close\r\n\r\n".$payload);
fclose($conn);
fclose($server);
PHP;
        $proc = proc_open(
            [PHP_BINARY, '-r', $serverCode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($proc);
        $addr = null;
        try {
            fclose($pipes[0]);
            $line = fgets($pipes[1]);
            self::assertIsString($line);
            $addr = trim($line);
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $addr);

            $this->withBenchEnv([
                'VNISH_BENCH_NETWORK' => '192.0.2.0/28',
                'VNISH_BENCH_DENIED_NETWORKS' => '127.0.0.0/8',
                'ASIC_RS_URL' => 'http://'.$addr,
                'ASIC_RS_INTERNAL_TOKEN' => str_repeat('c', 64),
            ], function (): void {
                set_error_handler(static function (int $severity, string $message): never {
                    throw new RuntimeException('Unexpected PHP notice/deprecation: '.$message, $severity);
                });
                try {
                    $client = new AsicRsClient(runId: '01J123456789ABCDEFGHJKMNPQ');
                    $telemetry = $client->telemetry('192.0.2.10', 4000);
                    self::assertSame(195.5, $telemetry['hashrate_ths']);
                    self::assertSame(3400.5, $telemetry['power_w']);
                } finally {
                    restore_error_handler();
                }
            });
        } finally {
            foreach ([1, 2] as $idx) {
                if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
                    fclose($pipes[$idx]);
                }
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
        }
    }

    public function test_observation_router_rejects_malformed_json_and_unbounded_pool_writes(): void
    {
        $root = dirname(__DIR__, 2);
        $token = str_repeat('d', 64);
        $run = '01J123456789ABCDEFGHJKMNPQ';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0', $root.'/miner-agent/observation.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            [
                'MINER_AGENT_TOKEN' => $token,
                'VNISH_BENCH_NETWORK' => '192.0.2.0/28',
                'VNISH_BENCH_DENIED_NETWORKS' => '127.0.0.0/8',
                'ASIC_RS_URL' => 'http://127.0.0.1:18083',
                'ASIC_RS_INTERNAL_TOKEN' => str_repeat('e', 64),
            ],
        );
        self::assertIsResource($proc);
        try {
            fclose($pipes[0]);
            $listen = null;
            stream_set_timeout($pipes[2], 5);
            while (($line = fgets($pipes[2])) !== false) {
                if (preg_match('/\(http:\/\/(127\.0\.0\.1:\d+)\)\s+started/', $line, $m)) {
                    $listen = $m[1];
                    break;
                }
            }
            self::assertNotNull($listen, 'observation.php server failed to start');

            $post = static function (string $path, string $body, array $extraHeaders = []) use ($listen, $token): array {
                $ch = curl_init('http://'.$listen.$path);
                self::assertNotFalse($ch);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => array_merge([
                        'Authorization: Bearer '.$token,
                        'Content-Type: application/json',
                    ], $extraHeaders),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT_MS => 4000,
                ]);
                $resp = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

                return [$code, json_decode((string) $resp, true, 16, JSON_THROW_ON_ERROR)];
            };

            [$code, $badJson] = $post('/v1/discover', '{not-json');
            self::assertSame(422, $code);
            self::assertSame('unavailable', $badJson['mode']);
            self::assertSame('invalid_request', $badJson['error']);

            [$code, $unsigned] = $post('/v1/discover', '{"scope":"192.0.2.0/28"}', ['X-Testbench-Run: '.$run]);
            self::assertSame(422, $code);
            self::assertSame('invalid_request', $unsigned['error']);

            $slot = '01J123456789ABCDEFGHJKMNPR';
            $missingDeadline = json_encode([
                'address' => '192.0.2.10',
                'action' => 'write',
                'mac_fence' => 1,
                'slot_fence' => 1,
                'actor' => 1,
                'slot' => $slot,
                'expected_identity' => ['mac' => '02:00:00:00:00:01'],
                'pools' => [['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'pass' => 'x']],
            ], JSON_THROW_ON_ERROR);
            $sig = hash_hmac('sha256', "pools-v1\n".$run."\n".$missingDeadline, $token);
            [$code, $noDeadline] = $post('/v1/pools', $missingDeadline, ['X-Testbench-Run: '.$run, 'X-Testbench-Signature: '.$sig]);
            self::assertSame(422, $code);
            self::assertSame('invalid_command', $noDeadline['error']);

            $unknownKeyPayload = json_encode([
                'address' => '192.0.2.10',
                'action' => 'write',
                'deadline_ms' => (int) floor(microtime(true) * 1000) + 15000,
                'mac_fence' => 1,
                'slot_fence' => 1,
                'actor' => 1,
                'slot' => $slot,
                'expected_identity' => ['mac' => '02:00:00:00:00:01'],
                'pools' => [['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'pass' => 'x']],
                'extra' => true,
            ], JSON_THROW_ON_ERROR);
            $unknownKeySig = hash_hmac('sha256', "pools-v1\n".$run."\n".$unknownKeyPayload, $token);
            [$code, $unknownKey] = $post('/v1/pools', $unknownKeyPayload, ['X-Testbench-Run: '.$run, 'X-Testbench-Signature: '.$unknownKeySig]);
            self::assertSame(422, $code);
            self::assertSame('invalid_command', $unknownKey['error']);

            $badExpectedPayload = json_encode([
                'address' => '192.0.2.10',
                'action' => 'write',
                'deadline_ms' => (int) floor(microtime(true) * 1000) + 15000,
                'mac_fence' => 1,
                'slot_fence' => 1,
                'actor' => 1,
                'slot' => $slot,
                'expected_identity' => ['model' => 'S21'],
                'pools' => [['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'worker.1', 'pass' => 'x']],
            ], JSON_THROW_ON_ERROR);
            $badExpectedSig = hash_hmac('sha256', "pools-v1\n".$run."\n".$badExpectedPayload, $token);
            [$code, $badExpected] = $post('/v1/pools', $badExpectedPayload, ['X-Testbench-Run: '.$run, 'X-Testbench-Signature: '.$badExpectedSig]);
            self::assertSame(422, $code);
            self::assertSame('invalid_command', $badExpected['error']);

            $badUrlPayload = json_encode([
                'address' => '192.0.2.10',
                'action' => 'write',
                'deadline_ms' => (int) floor(microtime(true) * 1000) + 15000,
                'mac_fence' => 1,
                'slot_fence' => 1,
                'actor' => 1,
                'slot' => $slot,
                'expected_identity' => ['mac' => '02:00:00:00:00:01'],
                'pools' => [['url' => 'http://bad-scheme.invalid/path', 'user' => 'worker.1', 'pass' => 'x']],
            ], JSON_THROW_ON_ERROR);
            $badUrlSig = hash_hmac('sha256', "pools-v1\n".$run."\n".$badUrlPayload, $token);
            [$code, $badUrl] = $post('/v1/pools', $badUrlPayload, ['X-Testbench-Run: '.$run, 'X-Testbench-Signature: '.$badUrlSig]);
            self::assertSame(422, $code);
            self::assertSame('invalid_pool_configuration', $badUrl['error']);
        } finally {
            foreach ([1, 2] as $idx) {
                if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
                    fclose($pipes[$idx]);
                }
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
        }
    }

    public function test_loopback_guard_and_missing_internal_token_fail_closed(): void
    {
        $this->withBenchEnv([
            'VNISH_BENCH_NETWORK' => '192.0.2.0/28',
            'VNISH_BENCH_DENIED_NETWORKS' => '127.0.0.0/8',
            'ASIC_RS_URL' => 'http://192.0.2.99:8083',
            'ASIC_RS_INTERNAL_TOKEN' => str_repeat('a', 64),
        ], function (): void {
            $client = new AsicRsClient;
            try {
                $client->identify('192.0.2.10');
                self::fail('Non-loopback ASIC_RS_URL was accepted.');
            } catch (RuntimeException $failure) {
                self::assertSame('invalid_agent_url', $failure->getMessage());
            }

            putenv('ASIC_RS_URL=http://127.0.0.1:8083');
            putenv('ASIC_RS_INTERNAL_TOKEN=');
            try {
                $client->identify('192.0.2.10');
                self::fail('Missing internal token was accepted.');
            } catch (RuntimeException $failure) {
                self::assertSame('miner_unavailable', $failure->getMessage());
            }
            self::assertSame('http://127.0.0.1:8083', VnishBenchConfig::asicRsUrl());
        });
    }
}
