<?php

namespace Tests\Unit;

use App\Domain\ComponentEvidence;
use App\Domain\TelemetrySample;
use App\Domain\TestEvaluator;
use App\Domain\TestTiming;
use PHPUnit\Framework\TestCase;

class TestEvaluatorTest extends TestCase
{
    /** @return array{array<string, mixed>, array<string, mixed>} */
    private function measurement(int $at = 0, array $changes = []): array
    {
        $raw = json_encode(array_replace(['hashrate_ths' => 193, 'rolling_hashrate_ths' => 193, 'theoretical_hashrate_ths' => 200, 'faults' => [], 'power_w' => 3450, 'temperature_c' => 54, 'mining' => true, 'paused' => false, 'shares' => ['accepted' => intdiv($at, 30000) + 1, 'rejected' => 0], 'pools' => [], 'messages' => [], 'boards' => array_map(fn ($id) => ['chain' => $id, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2])], $changes));
        $sample = TelemetrySample::parse($raw) + ['id' => 'sample-'.$at, 'source_at_ms' => $at, 'ordering' => 'ordered', 'raw_sha256' => hash('sha256', $raw), 'source_class' => 'synthetic'];
        $component = ComponentEvidence::parse($raw, $at, $at, 45000) + ['id' => 'component-'.$at, 'sample_id' => $sample['id']];

        return [$sample, $component];
    }

    public function test_saved_continuous_interval_produces_deterministic_pass(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach (range(0, 1860000, 30000) as $at) {
            [$samples[], $components[]] = $this->measurement($at);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $this->assertSame('PASS', $result['outcome']);
        $this->assertSame($result, TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true));
        $this->assertSame(TestEvaluator::VERSION, $result['evaluator_version']);
    }

    public function test_proven_terminal_fan_fault_stops_without_waiting_for_duration(): void
    {
        [$sample, $component] = $this->measurement(0, ['boards' => [['chain' => 0, 'asic_count' => 108, 'fan_rpm' => [0], 'chip_temp_c' => 55, 'pcb_temp_c' => 50]]]);
        $result = TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $fan = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'dead_fan'))[0];
        $this->assertTrue($fan['terminal']);
        $this->assertSame('board/0/fan/0', $fan['component']);
        $this->assertSame('sample-0', $fan['source']['sample_id']);
    }

    public function test_missing_conflicting_identity_and_invalid_interval_never_pass(): void
    {
        [$sample, $component] = $this->measurement();
        $policy = TestTiming::defaults();
        $timing = TestTiming::initial($policy);
        $this->assertSame('BLOCKED', TestEvaluator::evaluate($policy, $timing, [], [], true, true, true)['outcome']);
        $this->assertSame('BLOCKED', TestEvaluator::evaluate($policy, $timing, [$sample], [$component], false, true, true)['outcome']);
        $timing['status'] = 'contaminated';
        $this->assertSame('CONTAMINATED', TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true)['outcome']);
        [$sample, $component] = $this->measurement(0, ['mining' => true, 'paused' => true]);
        $this->assertSame('BLOCKED', TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true)['outcome']);
    }

    public function test_boundary_temperature_is_safe_but_exceeding_it_is_terminal(): void
    {
        $policy = TestTiming::defaults();
        [$sample, $component] = $this->measurement(0, ['temperature_c' => 90]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertNull($result['outcome']);
        [$sample, $component] = $this->measurement(0, ['temperature_c' => 90.01]);
        $this->assertSame('FAIL', TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false)['outcome']);
    }

    public function test_unknown_components_do_not_fabricate_hardware_faults(): void
    {
        [$sample, $component] = $this->measurement(0, ['boards' => null]);
        $result = TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$sample], [$component], true, true, true);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
    }

    public function test_optional_fan_false_is_preserved_and_startup_fault_requires_current_proof(): void
    {
        $policy = TestTiming::defaults();
        [$sample, $component] = $this->measurement(0, ['fans' => [['fan' => 99, 'required' => false, 'rpm' => 0]]]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertNull($result['outcome']);
        $this->assertEmpty($result['faults']);
        [$sample, $component] = $this->measurement(300000, ['mining' => false, 'paused' => true, 'hashrate_ths' => 0]);
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::observe($policy, $timing, 300000, true, false);
        $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('no_start', array_column($result['faults'], 'code'));
    }

    public function test_proven_terminal_sensor_fault_is_not_suppressed_by_an_unrelated_malformed_sensor(): void
    {
        [$sample, $component] = $this->measurement();
        $raw = ['hashrate_ths' => 193, 'rolling_hashrate_ths' => 193, 'theoretical_hashrate_ths' => 200, 'faults' => [], 'power_w' => 3450, 'temperature_c' => 54, 'mining' => true, 'paused' => false, 'shares' => ['accepted' => 1, 'rejected' => 0], 'pools' => [], 'messages' => [], 'boards' => array_map(fn ($id) => ['chain' => $id, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => $id === 0 ? 'unreadable' : ($id === 1 ? 100 : 50), 'pcb_temp_c' => 50], [0, 1, 2])];
        $json = json_encode($raw);
        $sample = TelemetrySample::parse($json) + ['id' => 'sample-0', 'source_at_ms' => 0, 'ordering' => 'ordered', 'raw_sha256' => hash('sha256', $json), 'source_class' => 'synthetic'];
        $component = ComponentEvidence::parse($json, 0, 0, 45000) + ['id' => 'component-0', 'sample_id' => 'sample-0'];
        $result = TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
    }
}
