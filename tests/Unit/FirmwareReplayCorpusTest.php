<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\FirmwareClassifier;
use App\Domain\FirmwarePlan;
use App\Infrastructure\Firmware\BraiinsAdapter;
use App\Infrastructure\Firmware\FakeDriver;
use App\Infrastructure\Firmware\HashcoreAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareReplayCorpusTest extends TestCase
{
    public static function scenarios(): iterable
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../firmware-replay/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    public function test_inventory_keeps_synthetic_provenance_and_required_failure_coverage(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../firmware-replay/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('firmware-replay-1.0', $manifest['schema_version']);
        $this->assertSame('synthetic', $manifest['source_class']);
        $this->assertFalse($manifest['hardware_validated']);
        $this->assertCount(6, $manifest['capture_gaps']);
        $this->assertCount(24, $manifest['cases']);
        $names = array_column($manifest['cases'], 'name');
        $this->assertCount(count($names), array_unique($names));
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
        foreach (['stock-install-success', 'braiins-restore-and-install-success', 'interrupted-install', 'ambiguous-install', 'target-mismatch', 'wrong-stock-intermediate', 'wrong-destination-readback', 'timeout-after-effect', 'cancelled-after-effect', 'megaminer-evidence', 'luxos-evidence'] as $required) {
            $this->assertContains($required, $names);
        }
    }

    #[DataProvider('scenarios')]
    public function test_hash_pinned_saved_evidence_runs_through_actual_contracts(array $case): void
    {
        $sourceHash = $case['source_sha256'];
        unset($case['source_sha256']);
        $this->assertSame($sourceHash, hash('sha256', CanonicalJson::encode($case)));
        $this->assertSame('synthetic', $case['source_class']);
        if ($case['kind'] === 'classification') {
            $this->assertSame($case['raw_sha256'], hash('sha256', $case['payload']));
            $evidence = ['ref' => 'synthetic/'.$case['name'], 'sha256' => $case['raw_sha256'], 'source_class' => 'synthetic', 'parser_version' => 'synthetic-saved-response-1.0'];
            $result = FirmwareClassifier::parse($case['payload'], $evidence, $case['format']);
            $this->assertSame($case['parser_version'], $result['parser_version']);
            foreach ($case['expected'] as $field => $value) {
                $this->assertSame($value, $result[$field], $field);
            }
            $this->assertSame($evidence, $result['evidence']);

            return;
        }
        $clock = 100;
        $this->assertSame($case['tool_versions']['hashcore'], (new HashcoreAdapter)->tool()['version']);
        $this->assertSame($case['tool_versions']['braiins'], (new BraiinsAdapter)->tool()['version']);
        $cancelled = false;
        $driver = new FakeDriver(function () use (&$clock) {
            return $clock;
        });
        $plan = $driver->plan($case['request']);
        $manifest = FirmwareDriverTest::manifest($plan);
        $session = new MemoryFirmwareSession($manifest);
        $session->mode = $case['behavior'];
        $session->afterWrite = function () use ($case, $session, &$clock, &$cancelled): void {
            if ($case['behavior'] === 'address-change') {
                $session->observation['identity']['ip_address'] = '192.0.2.99';
            } elseif ($case['behavior'] === 'timeout-after-effect') {
                $clock = 1000;
            } elseif ($case['behavior'] === 'cancel-after-effect') {
                $cancelled = true;
            }
        };
        $result = $driver->execute($manifest, $plan, $session, function () use (&$cancelled) {
            return $cancelled;
        }, 1000);
        $this->assertSame($case['driver_version'], $result['driver_version']);
        $this->assertSame($case['expected']['state'], $result['state']);
        $this->assertSame($case['expected']['code'], $result['code']);
        $this->assertSame($case['expected']['writes'], $session->writes);
        $this->assertSame($case['expected']['stages'], array_column($result['stages'], 'stage'));
        $this->assertSame($case['expected']['recovery'], $result['recovery']['action']);
        $this->assertFalse($result['recovery']['retryable']);
        FirmwarePlan::result($result);
    }
}
