<?php

namespace Tests\Unit;

use App\Domain\DestinationDenied;
use App\Infrastructure\MinerAgent\AsicRsClient;
use App\Infrastructure\MinerAgent\S21Observation;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class S21ObservationTest extends TestCase
{
    public function test_normalizes_only_read_evidence_and_preserves_unknowns(): void
    {
        $result = S21Observation::normalize([
            'version' => ['VERSION' => [['Type' => 'Antminer S21', 'CompileTime' => 'synthetic-build', 'MAC' => '02:00:00:00:00:01', 'password' => 'must-not-escape']]],
            'summary' => ['SUMMARY' => [['GHS 5s' => 201000, 'Accepted' => 10, 'Rejected' => 0]]],
            'stats' => ['STATS' => [['chain_acn1' => 108, 'temp2_1' => 65, 'fan1' => 4200]]],
        ]);
        self::assertSame(201.0, $result['hashrate_ths']);
        self::assertNull($result['power_w']);
        self::assertSame(0.0, $result['rejected']);
        self::assertStringNotContainsString('must-not-escape', json_encode($result));
        self::assertSame('synthetic-build', $result['firmware_version']);
    }

    public function test_does_not_claim_s21_support_for_another_model(): void
    {
        $this->expectException(RuntimeException::class);
        S21Observation::normalize(['version' => ['VERSION' => [['Type' => 'Antminer S19']]]]);
    }

    public function test_vnish_stats_identity_and_failed_chain_are_retained_when_version_is_unsupported(): void
    {
        // Sanitized projection of the operator-authorized S21 VNish 1.3.6 read.
        $result = S21Observation::normalize([
            'version' => ['STATUS' => [['STATUS' => 'E', 'Msg' => 'Invalid command']]],
            'summary' => ['SUMMARY' => [['Elapsed' => 257, 'GHS 5s' => 0, 'Accepted' => 0, 'Rejected' => 0]]],
            'stats' => ['STATS' => [
                ['Type' => 'Antminer S21 (Vnish 1.3.6)', 'CompileTime' => '2026-09-24 06:04:04'],
                ['chain_acn1' => 108, 'chain_acn2' => 0, 'chain_acn3' => 108, 'temp2_1' => 0, 'temp2_2' => 0, 'temp2_3' => 0,
                    'chain_state1' => 'stopped', 'chain_state2' => 'failure', 'chain_state3' => 'stopped',
                    'chain_fault1' => '', 'chain_fault2' => 'Failed to detect ASIC chips', 'chain_fault3' => '',
                    'state' => 'failure', 'fan1' => 0, 'fan2' => 0, 'fan3' => 0, 'fan4' => 0, 'pool_password' => 'must-not-escape'],
            ]],
        ]);
        self::assertSame('Antminer S21 (Vnish 1.3.6)', $result['model']);
        self::assertSame('1.3.6', $result['firmware_version']);
        self::assertSame('2026-09-24 06:04:04', $result['firmware_build']);
        self::assertSame('failure', $result['reported_state']);
        self::assertSame(0.0, $result['hashrate_ths']);
        self::assertNull($result['power_w']);
        self::assertSame([0.0, 0.0, 0.0, 0.0], $result['fans_rpm']);
        self::assertSame([108.0, 0.0, 108.0], array_column($result['boards'], 'chips'));
        self::assertSame(['chain' => 2, 'chips' => 0.0, 'temperature_c' => 0.0, 'reported_state' => 'failure', 'reported_fault' => 'Failed to detect ASIC chips'], $result['boards'][1]);
        self::assertStringNotContainsString('must-not-escape', json_encode($result));
    }

    public function test_parenthesized_firmware_labels_do_not_admit_other_models_or_markup(): void
    {
        foreach (['Antminer S19 (Vnish 1.3.6)', 'Antminer S21 <script>'] as $model) {
            try {
                S21Observation::normalize(['stats' => ['STATS' => [['Type' => $model]]]]);
                self::fail('Unsupported model or markup was accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('unsupported_model', $error->getMessage());
            }
        }
    }

    public function test_destination_policy_rejects_local_and_metadata_addresses_before_transport(): void
    {
        foreach (['127.0.0.1', '169.254.169.254', '10.0.0.1:4028', 'localhost', '0.0.0.0'] as $address) {
            try {
                (new S21Observation)->readFirmware($address);
                self::fail('Unsafe target was accepted.');
            } catch (DestinationDenied|RuntimeException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_read_and_firmware_delegate_to_asic_rs_and_surface_auth_failed(): void
    {
        $names = ['VNISH_BENCH_NETWORK', 'VNISH_BENCH_DENIED_NETWORKS'];
        $prior = [];
        foreach ($names as $name) {
            $prior[$name] = getenv($name);
        }
        putenv('VNISH_BENCH_NETWORK=192.0.2.0/28');
        putenv('VNISH_BENCH_DENIED_NETWORKS=127.0.0.0/8');
        try {
            $telemetryReader = new S21Observation(new AsicRsClient(static function (string $path): array {
                self::assertSame('/telemetry', $path);

                return ['telemetry' => ['model' => 'Antminer S21', 'hashrate_ths' => 198.4, 'power_w' => 3480.0, 'boards' => []]];
            }));
            $data = $telemetryReader->read('192.0.2.10');
            self::assertSame(198.4, $data['hashrate_ths']);
            self::assertSame(198.4, $telemetryReader->readHashrate('192.0.2.10', intdiv(hrtime(true), 1000000) + 5000, static fn () => null));

            $firmwareReader = new S21Observation(new AsicRsClient(static fn (): array => [
                'identity' => [
                    'firmware_family' => 'vnish',
                    'evidence_format' => 'vnish-info',
                    'raw_evidence' => '{"fw_name":"vnish","build_name":"megaminer","fw_version":"1.3.6","model":"Antminer S21","platform":"aml"}',
                ],
            ]));
            $reads = $firmwareReader->readFirmware('192.0.2.10');
            self::assertSame(['vnish-info'], array_keys($reads));
            self::assertSame(200, $reads['vnish-info']['status']);

            $authFailReader = new S21Observation(new AsicRsClient(static fn (): array => ['data' => null, 'error' => 'auth_failed']));
            $this->expectExceptionMessage('auth_failed');
            $authFailReader->readFirmware('192.0.2.10');
        } finally {
            foreach ($prior as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }
}
