<?php

namespace Tests\Unit;

use App\Domain\DestinationDenied;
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

    public function test_destination_policy_rejects_local_and_metadata_addresses_before_transport(): void
    {
        foreach (['127.0.0.1', '169.254.169.254', '10.0.0.1:4028', 'localhost', '0.0.0.0'] as $address) {
            try {
                S21Observation::admission($address, 1000);
                self::fail('Unsafe target was accepted.');
            } catch (DestinationDenied|RuntimeException) {
                self::assertTrue(true);
            }
        }
    }
}
