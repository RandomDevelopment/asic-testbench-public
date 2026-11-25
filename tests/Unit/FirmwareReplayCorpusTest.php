<?php

namespace Tests\Unit;

use App\Domain\CanonicalJson;
use App\Domain\FirmwareClassifier;
use App\Domain\FirmwarePlan;
use App\Domain\StockFirmwareDetection;
use App\Domain\WorkflowFailure;
use App\Infrastructure\Firmware\BraiinsAdapter;
use App\Infrastructure\Firmware\FakeDriver;
use App\Infrastructure\Firmware\HashcoreAdapter;
use App\Infrastructure\Firmware\TransitionEvidence;
use App\Infrastructure\Firmware\TransitionReadback;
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
        $this->assertSame('mixed', $manifest['source_class']);
        $this->assertFalse($manifest['hardware_validated']);
        $this->assertCount(24, array_filter($manifest['cases'], fn ($case) => $case['source_class'] === 'synthetic'));
        $names = array_column($manifest['cases'], 'name');
        $this->assertCount(count($names), array_unique($names));
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
        foreach (['stock-install-success', 'braiins-restore-and-install-success', 'interrupted-install', 'ambiguous-install', 'target-mismatch', 'wrong-stock-intermediate', 'wrong-destination-readback', 'timeout-after-effect', 'cancelled-after-effect', 'megaminer-evidence', 'luxos-evidence', 'megaminer-s21-saved-observation', 'megaminer-s21-vnish-info'] as $required) {
            $this->assertContains($required, $names);
        }
    }

    #[DataProvider('scenarios')]
    public function test_hash_pinned_saved_evidence_runs_through_actual_contracts(array $case): void
    {
        $sourceHash = $case['source_sha256'];
        unset($case['source_sha256']);
        $this->assertSame($sourceHash, hash('sha256', CanonicalJson::encode($case)));
        if ($case['kind'] === 'classification') {
            $this->assertSame($case['raw_sha256'], hash('sha256', $case['payload']));
            $evidence = ['ref' => $case['source_class'].'/'.$case['name'], 'sha256' => $case['raw_sha256'], 'source_class' => $case['source_class'], 'parser_version' => $case['provenance']['source_parser_version'] ?? 'synthetic-saved-response-1.0'];
            $result = FirmwareClassifier::parse($case['payload'], $evidence, $case['format']);
            $this->assertSame($case['parser_version'], $result['parser_version']);
            foreach ($case['expected'] as $field => $value) {
                $this->assertSame($value, $result[$field], $field);
            }
            $this->assertSame($evidence, $result['evidence']);
            if ($case['source_class'] === 'sanitized-capture') {
                // Exercise the common stock exclusion fields without presenting the payload as a wrapper capture.
                $stock = StockFirmwareDetection::parse($case['payload'], $evidence);
                foreach ($case['expected_stock'] as $field => $value) {
                    $this->assertSame($value, $stock[$field], $field);
                }
                $this->assertSame($evidence, $stock['evidence']);
                $this->assertObservationCannotSupplyTransitionProof($case, $result);
            }

            return;
        }
        $this->assertSame('synthetic', $case['source_class']);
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

    private function assertObservationCannotSupplyTransitionProof(array $case, array $result): void
    {
        $clock = 100;
        $driver = new FakeDriver(fn () => $clock);
        $this->assertSame($case['driver_version'], $driver->capabilities()['driver_version']);
        $request = FirmwareDriverTest::request('vnish');
        $plan = $driver->plan($request);
        $request['source'] = array_intersect_key($result, $request['source']);
        try {
            $driver->plan($request);
            $this->fail('Bench evidence must not produce a transition plan.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('unsupported', $failure->getMessage());
        }

        $manifest = FirmwareDriverTest::manifest($plan);
        $session = new MemoryFirmwareSession($manifest);
        $session->observation = ['evidence' => $result['evidence']];
        $audit = [];
        try {
            (new TransitionReadback(fn () => $clock))->observe($session, $manifest['expected'], $plan['request']['destination'], fn () => false, 1000, function (array $event) use (&$audit) {
                $audit[] = TransitionEvidence::redact($event);
            });
            $this->fail('A saved observation must not satisfy post-transition verification.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('malformed_result', $failure->getMessage());
        }
        $this->assertSame(['manual_recovery_required'], array_column($audit, 'classification'));
        $this->assertSame([$result['evidence']], array_column($audit, 'evidence'));
        $this->assertSame(0, $session->writes);
    }
}
