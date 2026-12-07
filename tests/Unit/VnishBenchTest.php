<?php

namespace Tests\Unit;

use App\Domain\BenchTiming;
use App\Domain\DestinationAdmission;
use App\Domain\DestinationDenied;
use App\Domain\DestinationPurpose;
use App\Domain\DiscoveryScope;
use App\Infrastructure\MinerAgent\AsicRsClient;
use App\Infrastructure\MinerAgent\VnishBench;
use App\Infrastructure\MinerAgent\VnishBenchConfig;
use App\Infrastructure\MinerAgent\VnishHttp;
use App\Infrastructure\MinerAgent\VnishReadback;
use PHPUnit\Framework\TestCase;

class VnishBenchTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $networkEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['VNISH_BENCH_NETWORK' => '192.168.20.0/24', 'VNISH_BENCH_DENIED_NETWORKS' => '192.168.20.1/32'] as $name => $value) {
            $this->networkEnvironment[$name] = getenv($name);
            putenv($name.'='.$value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->networkEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function test_denied_miner_destinations_do_not_reach_the_transport(): void
    {
        $agent = new VnishBench(static fn () => null, static fn () => self::fail('A denied destination reached the transport.'));
        foreach (['192.168.20.1', '192.168.21.10', '127.0.0.1', '169.254.169.254', '224.0.0.1'] as $address) {
            try {
                $agent->execute(['operation' => 'identify', 'address' => $address, 'deadline_ms' => (int) floor(microtime(true) * 1000) + 20000], '');
                self::fail('A denied destination was accepted.');
            } catch (DestinationDenied $failure) {
                self::assertSame('destination_denied', $failure->getMessage());
            }
        }
    }

    public function test_miner_http_rejects_excess_framing_even_when_decoded_payload_fits(): void
    {
        foreach (['http' => "1\r\na\r\n0\r\n\r\n", 'ws' => "\x89\x03abc\x81\x01a"] as $scheme => $frame) {
            $admission = new DestinationAdmission(DestinationPurpose::MinerRead, $scheme, '192.168.20.10', 80, ['192.168.20.10'], 1, 1000, 6);
            $body = '';
            $bytes = 0;
            $callbacks = VnishHttp::responseOptions($admission, $body, $bytes);
            $handle = curl_init();
            $callbacks[CURLOPT_DEBUGFUNCTION]($handle, CURLINFO_DATA_IN, $frame);
            self::assertSame(0, $callbacks[CURLOPT_WRITEFUNCTION]($handle, 'a'));
            self::assertSame(1, $callbacks[CURLOPT_XFERINFOFUNCTION]());
            self::assertSame('', $body);
        }
    }

    public function test_plain_models_and_two_independent_identity_sources_are_required(): void
    {
        $info = $this->info();
        $model = $this->model();
        $identity = VnishReadback::identity('192.168.20.10', $info, $model);
        self::assertSame('02:d8:47:2b:0a:de', $identity['mac']);
        self::assertSame('s21', $identity['model']);
        foreach (['S21 Pro', 'S21 XP', 'S19j', 'S19k Pro'] as $other) {
            self::assertFalse(VnishReadback::identity('192.168.20.10', array_replace($info, ['model' => $other]), $model)['supported']);
        }
        self::assertSame('s19jpro', VnishReadback::identity('192.168.20.10', array_replace($info, ['model' => 'S19j Pro']), array_replace($model, ['model' => 'S19JPRO']))['model']);
        self::assertFalse(VnishReadback::identity('192.168.20.10', array_replace($info, ['build_name' => 'another']), $model)['supported']);
        $this->expectExceptionMessage('identity_unverified');
        VnishReadback::identity('192.168.20.10', $info, array_replace($model, ['serial' => 'OTHER']));
    }

    public function test_pool_and_misc_writes_are_typed_and_verified_before_resuming(): void
    {
        $info = $this->info();
        $model = $this->model();
        $identity = VnishReadback::identity('192.168.20.10', $info, $model);
        $settings = ['pools' => [], 'misc' => ['ignore_broken_sensors' => false, 'automatic_pause_on_boot' => true]];
        $pools = array_map(fn ($i) => ['url' => 'stratum+tcp://pool'.$i.'.example.invalid:3333', 'user' => 'bench.02d8472b0ade'], [1, 2, 3]);
        $writes = [];
        $agent = new VnishBench(static fn () => null, static function ($endpoint, $body, $token) use (&$settings, &$writes, $info, $model) {
            if ($endpoint === 'settings' && $body !== null) {
                self::assertSame('test-auth-token', $token);
                $settings = array_replace($settings, $body['miner']);
                $writes[] = array_keys($body['miner']);

                return ['restart_required' => isset($body['miner']['misc']), 'reboot_required' => false];
            }

            return match ($endpoint) {
                'info' => $info, 'model' => $model, 'unlock' => ['token' => 'test-auth-token'], 'settings' => ['miner' => $settings],
            };
        });
        $command = ['identity' => $identity, 'address' => '192.168.20.10', 'deadline_ms' => (int) floor(microtime(true) * 1000) + 20000,
            'pools' => $pools, 'slot' => '01M6Z5DYG3X031Q1FRGV08N2V2', 'mac_fence' => 1, 'slot_fence' => 1, 'actor' => 1];
        self::assertNull($agent->execute(['operation' => 'pools'] + $command, 'offline-test')['apply']);
        $sensors = $agent->execute(['operation' => 'sensors'] + $command, 'offline-test');
        self::assertSame('restart', $sensors['apply']);
        self::assertTrue($settings['misc']['automatic_pause_on_boot']);
        self::assertTrue($settings['misc']['ignore_broken_sensors']);
        self::assertNull($agent->execute(['operation' => 'prepared', 'misc_digest' => $sensors['misc_digest']] + $command, 'offline-test')['apply']);
        self::assertSame([['pools'], ['misc']], $writes);

        $settings['pools'][1]['user'] = 'stale-worker';
        $this->expectExceptionMessage('pool_readback_mismatch');
        $agent->execute(['operation' => 'prepared', 'misc_digest' => $sensors['misc_digest']] + $command, 'offline-test');
    }

    public function test_pool_verification_sample_unlocks_summary_when_unauthenticated_users_are_masked(): void
    {
        $info = $this->info();
        $model = $this->model();
        $pools = array_map(fn ($i) => ['url' => 'stratum+tcp://pool'.$i.'.example.invalid:3333', 'user' => 'bench.02d8472b0ade'], [1, 2, 3]);
        $requests = [];
        $agent = new VnishBench(static fn () => null, static function ($endpoint, $body, $token) use (&$requests, $info, $model, $pools) {
            $requests[] = [$endpoint, $token];

            return match ($endpoint) {
                'info' => $info,
                'model' => $model,
                'unlock' => ['token' => 'test-auth-token'],
                'summary' => ['miner' => ['hr_realtime' => 0, 'miner_status' => ['miner_state' => 'stopped'], 'pools' => array_map(
                    fn ($i, $pool) => ['id' => $i, 'status' => $i === 0 ? 'active' : 'alive', 'pool_type' => 'UserPool',
                        'url' => $pool['url'], 'user' => $token === 'test-auth-token' ? $pool['user'] : '*****'],
                    array_keys($pools), $pools,
                )]],
                'status' => ['miner_state' => 'stopped'],
                'boards' => [],
            };
        });
        $address = '192.168.20.10';
        $command = ['operation' => 'sample', 'address' => $address, 'identity' => VnishReadback::identity($address, $info, $model),
            'deadline_ms' => (int) floor(microtime(true) * 1000) + 20000];

        $sample = $agent->execute($command + ['pools' => $pools], 'offline-test')['sample'];
        self::assertTrue($sample['active_pool']);
        self::assertSame([true, true, true], array_column($sample['pools'], 'configured_pool'));
        self::assertSame([['info', null], ['model', null], ['unlock', null], ['summary', 'test-auth-token'],
            ['status', null], ['boards', null], ['info', null], ['model', null]], $requests);

        $requests = [];
        $sample = $agent->execute($command + ['pools' => []], '')['sample'];
        self::assertTrue(VnishBench::stopped($sample));
        self::assertSame([['info', null], ['model', null], ['summary', null], ['status', null], ['info', null], ['model', null]], $requests);
    }

    public function test_pause_dispatches_before_telemetry_and_rechecks_identity_after_readback(): void
    {
        $info = $this->info();
        $model = $this->model();
        $identity = VnishReadback::identity('192.168.20.10', $info, $model);
        $seen = [];
        $agent = new VnishBench(static fn () => null, static function ($endpoint) use (&$seen, $info, $model) {
            $seen[] = $endpoint;

            return match ($endpoint) {
                'info' => in_array('status', $seen, true)
                    ? array_replace($info, ['serial' => 'REPLACEMENT']) : $info,
                'model' => $model,
                'unlock' => ['token' => 'test-auth-token'],
                'mining/stop' => [],
                'summary' => ['miner' => ['hr_realtime' => 0, 'miner_status' => ['miner_state' => 'stopped']]],
                'status' => ['miner_state' => 'stopped'],
            };
        });
        try {
            $agent->execute(['operation' => 'pause', 'identity' => $identity, 'address' => '192.168.20.10',
                'deadline_ms' => (int) floor(microtime(true) * 1000) + 20000, 'slot' => '01M6Z5DYG3X031Q1FRGV08N2V2',
                'mac_fence' => 1, 'slot_fence' => 1, 'actor' => 1], 'offline-test');
            self::fail('A replaced miner cannot verify closeout.');
        } catch (\RuntimeException $failure) {
            self::assertSame('identity_unverified', $failure->getMessage());
        }
        self::assertSame(['info', 'model', 'unlock', 'info', 'model', 'mining/stop', 'summary', 'status', 'info', 'model'], $seen);
    }

    public function test_low_hashrate_is_a_measured_failure_and_chip_indicators_are_informational(): void
    {
        $info = $this->info();
        $identity = VnishReadback::identity('192.168.20.10', $info, $this->model());
        $pool = ['url' => 'stratum+tcp://pool.example.invalid:3333', 'user' => 'bench.02d8472b0ade'];
        $status = ['miner_state' => 'mining', 'miner_state_time' => 600];
        $miner = ['miner_status' => $status, 'hr_realtime' => 165000, 'power_consumption' => 3300,
            'chains' => array_map(fn ($id) => ['id' => $id, 'hashrate_rt' => 55000, 'status' => ['state' => 'mining'],
                'chip_count' => 107, 'chip_statuses' => ['red' => 1, 'orange' => 2, 'grey' => 0]], [1, 2, 3]),
            'pools' => [['id' => 0, 'status' => 'active', 'pool_type' => 'UserPool', 'url' => 'pool.example.invalid:3333', 'user' => $pool['user']]]];
        $sample = VnishReadback::sample(['miner' => $miner], $status, $info, $identity, [$pool]);
        self::assertSame(165.0, $sample['hashrate_ths']);
        self::assertSame(20.0, $sample['efficiency']);
        self::assertTrue(BenchTiming::ready($sample));
        self::assertSame([], BenchTiming::failures($sample, 180));
        self::assertSame(['Hashrate below 90% of sticker rating'], BenchTiming::failures($sample, 188));
        self::assertFalse(VnishBench::stopped(array_replace($sample, ['reported_state' => 'stopped', 'summary_state' => 'stopped'])));
        $miner['pools'][0]['pool_type'] = 'DevFee';
        self::assertFalse(VnishReadback::sample(['miner' => $miner], $status, $info, $identity, [$pool])['active_pool']);
        $failure = ['miner_state' => 'failure', 'description' => 'Resume mining failed', 'failure_code' => 11];
        self::assertSame([], VnishReadback::sample(['miner' => ['miner_status' => $failure]], $failure, $info, $identity, [$pool])['faults']);
    }

    public function test_board_log_attribution_requires_a_timestamp_in_the_current_resume_window(): void
    {
        $lines = "2026-11-10T12:59:00Z ERROR: chain#1 - failed to detect ASIC chips\n"
            ."2026-11-10T13:00:02Z ERROR: chain#2 - failed to detect ASIC chips\n"
            ."ERROR: chain#3 - failed to detect ASIC chips\n"
            .'2026-11-10T13:02:00Z ERROR: chain#3 - failed to detect ASIC chips';
        self::assertSame(['HB2 failed to detect ASIC chips'], VnishReadback::logFaults($lines, strtotime('2026-11-10T13:00:00Z'), strtotime('2026-11-10T13:00:05Z')));
    }

    public function test_bench_config_reads_file_fallback_honors_env_precedence_and_rejects_symlinks(): void
    {
        $dir = sys_get_temp_dir().'/vnish-config-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $configPath = $dir.'/config.json';
        $linkPath = $dir.'/link.json';
        $envVars = ['TESTBENCH_BENCH_CONFIG', 'VNISH_BENCH_PASSWORD', 'BITMAIN_BENCH_USERNAME', 'BITMAIN_BENCH_PASSWORD', 'VNISH_POOL_SECRETS', 'VNISH_BENCH_NETWORK', 'VNISH_BENCH_DENIED_NETWORKS'];
        $prior = [];
        foreach ($envVars as $name) {
            $prior[$name] = getenv($name);
            putenv($name.'=');
        }
        try {
            file_put_contents($configPath, json_encode([
                'password' => 'file-bench-pw',
                'stock_username' => 'file-stock-user',
                'stock_password' => 'file-stock-pw',
                'pool_secrets' => ['pool:primary' => 'file-pool-pw'],
                'bench_network' => '192.0.2.10/31, 192.0.2.12/30',
                'denied_networks' => ['127.0.0.0/8', '172.30.88.0/24'],
            ], JSON_THROW_ON_ERROR));
            putenv('TESTBENCH_BENCH_CONFIG='.$configPath);

            self::assertSame('file-bench-pw', VnishBenchConfig::password());
            self::assertSame('file-stock-user', VnishBenchConfig::stockUsername());
            self::assertSame('file-stock-pw', VnishBenchConfig::stockPassword());
            self::assertSame(['pool:primary' => 'file-pool-pw'], VnishBenchConfig::poolSecrets());
            self::assertSame('192.0.2.10/31, 192.0.2.12/30', VnishBenchConfig::network());
            self::assertSame(['192.0.2.10/31', '192.0.2.12/30'], VnishBenchConfig::networks());
            self::assertSame(['127.0.0.0/8', '172.30.88.0/24'], VnishBenchConfig::deniedNetworks());

            putenv('VNISH_BENCH_PASSWORD=env-bench-pw');
            putenv('BITMAIN_BENCH_USERNAME=env-stock-user');
            putenv('BITMAIN_BENCH_PASSWORD=env-stock-pw');
            putenv('VNISH_POOL_SECRETS='.json_encode(['pool:primary' => 'env-pool-pw'], JSON_THROW_ON_ERROR));
            putenv('VNISH_BENCH_NETWORK=198.51.100.0/24, 203.0.113.4/30');
            putenv('VNISH_BENCH_DENIED_NETWORKS=10.0.0.0/8, 169.254.0.0/16');
            self::assertSame('env-bench-pw', VnishBenchConfig::password());
            self::assertSame('env-stock-user', VnishBenchConfig::stockUsername());
            self::assertSame('env-stock-pw', VnishBenchConfig::stockPassword());
            self::assertSame(['pool:primary' => 'env-pool-pw'], VnishBenchConfig::poolSecrets());
            self::assertSame('198.51.100.0/24, 203.0.113.4/30', VnishBenchConfig::network());
            self::assertSame(['198.51.100.0/24', '203.0.113.4/30'], VnishBenchConfig::networks());
            self::assertSame(['10.0.0.0/8', '169.254.0.0/16'], VnishBenchConfig::deniedNetworks());

            self::assertSame(['192.0.2.21/32'], (new DiscoveryScope('192.0.2.21', 30000))->cidrs());
            self::assertSame(['192.0.2.0/28'], (new DiscoveryScope('192.0.2.0/28', 30000))->cidrs());
            self::assertSame(['192.0.2.10/31', '192.0.2.12/30', '192.0.2.16/30', '192.0.2.20/32'], (new DiscoveryScope('192.0.2.10-192.0.2.20', 30000))->cidrs());
            self::assertSame(['0.0.0.0/0'], (new DiscoveryScope('0.0.0.0/0', 30000))->cidrs());

            foreach (['VNISH_BENCH_PASSWORD', 'VNISH_POOL_SECRETS', 'VNISH_BENCH_NETWORK', 'VNISH_BENCH_DENIED_NETWORKS'] as $name) {
                putenv($name.'=');
            }
            symlink($configPath, $linkPath);
            putenv('TESTBENCH_BENCH_CONFIG='.$linkPath);
            self::assertSame('', VnishBenchConfig::password());
            self::assertSame([], VnishBenchConfig::poolSecrets());
            self::assertSame('', VnishBenchConfig::network());
            self::assertSame([], VnishBenchConfig::deniedNetworks());
        } finally {
            foreach ($prior as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
            @unlink($linkPath);
            @unlink($configPath);
            @rmdir($dir);
        }
    }

    public function test_identify_delegates_to_asic_rs_for_non_vnish_and_auth_failed(): void
    {
        $names = ['VNISH_BENCH_NETWORK', 'VNISH_BENCH_DENIED_NETWORKS'];
        $prior = [];
        foreach ($names as $name) {
            $prior[$name] = getenv($name);
        }
        putenv('VNISH_BENCH_NETWORK=192.0.2.0/28');
        putenv('VNISH_BENCH_DENIED_NETWORKS=127.0.0.0/8');
        try {
            $stockAgent = new VnishBench(static fn () => null, null, new AsicRsClient(static function (string $path): array {
                self::assertSame('/identify', $path);

                return [
                    'identity' => [
                        'address' => '192.0.2.10',
                        'make' => 'AntMiner',
                        'model' => 'Antminer S21',
                        'firmware' => 'AntMiner Stock',
                        'firmware_family' => 'stock',
                        'distributor' => null,
                        'version' => '20240501',
                        'mac' => '02:00:00:00:00:01',
                        'serial' => 'SER001',
                        'control_board' => 'aml',
                        'supports_pools_config' => false,
                    ],
                ];
            }));
            $deadline = (int) floor(microtime(true) * 1000) + 20000;
            $result = $stockAgent->execute(['operation' => 'identify', 'address' => '192.0.2.10', 'deadline_ms' => $deadline], '');
            self::assertFalse($result['identity']['supported']);
            self::assertSame('AntMiner Stock', $result['identity']['family']);
            self::assertSame('Antminer S21', $result['identity']['label']);
            self::assertSame('s21', $result['identity']['model']);
            self::assertSame('SER001', $result['identity']['serial']);

            foreach (['sn123' => 'SN123', 'unknown' => null, 'invalid serial' => null] as $serial => $expectedSerial) {
                $otherVnish = new VnishBench(static fn () => null, null, new AsicRsClient(static fn (): array => [
                    'identity' => [
                        'model' => 'Antminer S21', 'firmware_family' => 'vnish', 'serial' => $serial,
                        'distributor' => 'other-vnish-build', 'evidence_format' => 'vnish-info',
                        'raw_evidence' => '{"fw_name":"VNish","build_name":"other-vnish-build","model":"s21"}',
                    ],
                ]));
                $result = $otherVnish->execute(['operation' => 'identify', 'address' => '192.0.2.10', 'deadline_ms' => $deadline], '');
                self::assertFalse($result['identity']['supported']);
                self::assertSame('s21', $result['identity']['model']);
                self::assertSame($expectedSerial, $result['identity']['serial']);
                self::assertSame('vnish', $result['identity']['family']);
                self::assertSame('other-vnish-build', $result['identity']['brand']);
            }

            $authFailAgent = new VnishBench(static fn () => null, null, new AsicRsClient(static fn (): array => ['data' => null, 'error' => 'auth_failed']));
            $this->expectExceptionMessage('auth_failed');
            $authFailAgent->execute(['operation' => 'identify', 'address' => '192.0.2.10', 'deadline_ms' => $deadline], '');
        } finally {
            foreach ($prior as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }

    private function info(): array
    {
        return ['fw_name' => 'VNish', 'build_name' => 'MegaMiner', 'fw_version' => '1.3.6', 'platform' => 'aml',
            'model' => 'S21', 'serial' => 'SERIAL123', 'hr_measure' => 'GH/s',
            'system' => ['uptime' => '1 day, 04:30', 'network_status' => ['ip' => '192.168.20.10', 'mac' => '02:D8:47:2B:0A:DE']]];
    }

    private function model(): array
    {
        return ['model' => 'Antminer S21', 'serial' => 'SERIAL123', 'platform' => 'aml', 'chain' => ['num_chains' => 3, 'chips_per_chain' => 108]];
    }
}
