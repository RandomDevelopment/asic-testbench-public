<?php

namespace Tests\Unit;

use App\Domain\StoppedEvidence;
use PHPUnit\Framework\TestCase;

class StoppedEvidenceTest extends TestCase
{
    /** @return array<string, mixed> */
    private function reading(): array
    {
        return ['schema_version' => 'stopped-evidence-1.0', 'source_class' => 'synthetic', 'observed_at_ms' => 1100, 'identity' => ['model' => 'S21', 'mac_address' => '020000000001', 'serial_number' => 'synthetic-serial', 'controller_id' => 'synthetic-controller', 'ip_address' => '192.0.2.1', 'firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'], 'runtime' => ['mining' => false, 'paused' => true], 'capabilities' => ['hashrate' => true, 'power' => true, 'fans' => true], 'hashrate_ths' => 0.0, 'power_w' => 0, 'fan_rpm' => [1500, 1500], 'read_refs' => array_map(fn ($index) => ['ref' => 'target-read-artifacts/'.str_pad((string) $index, 26, '0', STR_PAD_LEFT), 'sha256' => hash('sha256', (string) $index)], [1, 2, 3])];
    }

    public function test_fresh_matching_runtime_and_zero_measurements_verify_stopping(): void
    {
        $reading = $this->reading();
        $this->assertSame(['state' => 'verified_stopped', 'reason' => 'stop_verified'], StoppedEvidence::assess($reading, $reading['identity'], 1000, 1200));
    }

    public function test_acknowledgement_alone_never_verifies_stopping(): void
    {
        $this->assertSame('attention_required', StoppedEvidence::assess(['acknowledged' => true], $this->reading()['identity'], 1000, 1200)['state']);
    }

    public function test_three_distinct_raw_sources_are_required(): void
    {
        $reading = $this->reading();
        $refs = $reading['read_refs'];
        foreach ([[], [$refs[0]], array_slice($refs, 0, 2), [$refs[0], $refs[0], $refs[2]], [...$refs, $refs[0]]] as $invalid) {
            $this->assertSame('attention_required', StoppedEvidence::assess(array_replace($reading, ['read_refs' => $invalid]), $reading['identity'], 1000, 1200)['state']);
        }
    }

    public function test_runtime_or_measurements_that_still_show_mining_require_attention(): void
    {
        foreach ([['runtime' => ['mining' => true, 'paused' => false]], ['hashrate_ths' => 0.1], ['power_w' => 80]] as $change) {
            $reading = array_replace($this->reading(), $change);
            $this->assertSame('attention_required', StoppedEvidence::assess($reading, $this->reading()['identity'], 1000, 1200)['state']);
        }
    }

    public function test_declared_unavailable_metrics_cannot_be_treated_as_zero(): void
    {
        foreach (['hashrate_ths', 'power_w', 'fan_rpm'] as $field) {
            $reading = array_replace($this->reading(), [$field => null]);
            $this->assertSame('attention_required', StoppedEvidence::assess($reading, $this->reading()['identity'], 1000, 1200)['state']);
        }
    }

    public function test_declared_fan_capability_requires_at_least_one_rpm_value(): void
    {
        $reading = array_replace($this->reading(), ['fan_rpm' => []]);
        $this->assertSame(['state' => 'attention_required', 'reason' => 'missing_stop_evidence'], StoppedEvidence::assess($reading, $reading['identity'], 1000, 1200));
        foreach ([[0], [1500], array_fill(0, 16, 100000)] as $values) {
            $reading['fan_rpm'] = $values;
            $this->assertSame('verified_stopped', StoppedEvidence::assess($reading, $reading['identity'], 1000, 1200)['state']);
        }
    }

    public function test_unsupported_metrics_are_explicit_and_use_best_available_runtime_evidence(): void
    {
        $reading = array_replace($this->reading(), ['capabilities' => ['hashrate' => false, 'power' => false, 'fans' => false], 'hashrate_ths' => null, 'power_w' => null, 'fan_rpm' => null]);
        $this->assertSame('verified_stopped', StoppedEvidence::assess($reading, $reading['identity'], 1000, 1200)['state']);
        $reading['power_w'] = 0;
        $this->assertSame('attention_required', StoppedEvidence::assess($reading, $reading['identity'], 1000, 1200)['state']);
    }

    public function test_stale_future_or_wrong_target_observations_require_attention(): void
    {
        foreach ([999, 1201] as $timestamp) {
            $reading = array_replace($this->reading(), ['observed_at_ms' => $timestamp]);
            $this->assertSame('attention_required', StoppedEvidence::assess($reading, $this->reading()['identity'], 1000, 1200)['state']);
        }
        $reading = $this->reading();
        $reading['identity']['mac_address'] = '020000000002';
        $this->assertSame('attention_required', StoppedEvidence::assess($reading, $this->reading()['identity'], 1000, 1200)['state']);
    }

    public function test_malformed_and_unbounded_metrics_do_not_verify_stopping(): void
    {
        foreach ([['hashrate_ths' => -1], ['power_w' => INF], ['power_w' => '0'], ['fan_rpm' => [-1]], ['runtime' => ['mining' => null, 'paused' => true]], ['capabilities' => ['hashrate' => true, 'power' => true, 'fans' => 'true']]] as $change) {
            $reading = array_replace($this->reading(), $change);
            $this->assertSame('attention_required', StoppedEvidence::assess($reading, $this->reading()['identity'], 1000, 1200)['state']);
        }
    }
}
