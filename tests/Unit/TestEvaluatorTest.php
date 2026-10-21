<?php

namespace Tests\Unit;

use App\Application\Evaluations;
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
        $raw = json_encode(array_replace(['hashrate_ths' => 193, 'rolling_hashrate_ths' => 193, 'theoretical_hashrate_ths' => 200, 'faults' => [], 'power_w' => 3450, 'temperature_c' => 54, 'mining' => true, 'paused' => false, 'shares' => ['accepted' => intdiv($at, 30000) + 1, 'rejected' => 0], 'pools' => [], 'messages' => [], 'boards' => array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2])], $changes));
        $sample = TelemetrySample::parse($raw) + ['id' => 'sample-'.$at, 'source_at_ms' => $at, 'ordering' => 'ordered', 'raw_sha256' => hash('sha256', $raw), 'source_class' => 'synthetic'];
        $component = ComponentEvidence::parse($raw, $at, $at, 45000) + ['id' => 'component-'.$at, 'sample_id' => $sample['id']];

        return [$sample, $component];
    }

    public function test_nonterminal_stabilization_fault_is_retained_without_changing_interval_summaries(): void
    {
        $policy = TestTiming::defaults();
        $policy['terminal_faults'] = [];
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach (range(0, 1860000, 30000) as $at) {
            $changes = $at === 0 ? ['temperature_c' => 91] : [];
            [$samples[], $components[]] = $this->measurement($at, $changes);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $this->assertSame('FAIL', $result['outcome']);
        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'unsafe_temperature'))[0];
        $this->assertSame('sample-0', $fault['source']['sample_id']);
        $this->assertSame('$.temperature_c', $fault['source']['path']);
        $this->assertTrue($result['coverage_proven']);
        $this->assertSame(61, $result['summaries']['temperature_c']['count']);
        $this->assertSame(54, $result['summaries']['temperature_c']['maximum']);
    }

    public function test_late_pre_interval_conflicts_block_grading_without_polluting_summaries(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach (range(0, 1860000, 30000) as $at) {
            [$samples[], $components[]] = $this->measurement($at);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        foreach (['out_of_order', 'conflicting'] as $ordering) {
            foreach ([30000, 90000] as $collectedAt) {
                [$late, $lateComponent] = $this->measurement(30000);
                $late['id'] = 'late';
                $late['ordering'] = $ordering;
                $late['collected_at_ms'] = $collectedAt;
                $lateComponent['id'] = 'late-component';
                $lateComponent['sample_id'] = $late['id'];
                $result = TestEvaluator::evaluate($policy, $timing, [...$samples, $late], [...$components, $lateComponent], true, true, true);
                $this->assertSame($collectedAt === 90000 ? 'BLOCKED' : 'PASS', $result['outcome']);
                $this->assertSame($collectedAt === 30000, $result['eligible']);
                $this->assertSame(61, $result['summaries']['hashrate_ths']['count']);
                $this->assertTrue($result['coverage_proven']);
                if ($collectedAt === 90000) {
                    $faults = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'conflicting_evidence'));
                    $this->assertCount(1, $faults);
                    $this->assertSame(['sample_id' => 'late', 'component_id' => 'late-component', 'path' => '$'], $faults[0]['source']);
                    $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
                }
            }
        }
        $late['ordering'] = 'duplicate';
        $result = TestEvaluator::evaluate($policy, $timing, [...$samples, $late], [...$components, $lateComponent], true, true, true);
        $this->assertSame('PASS', $result['outcome']);
        $this->assertSame(61, $result['summaries']['hashrate_ths']['count']);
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
        $this->assertSame('evaluator-1.3', $result['evaluator_version']);
        $this->assertSame('asicrs-components-1.5', TestEvaluator::COMPONENT_PARSER);
        foreach (['asicrs-components-1.0', 'asicrs-components-1.1', 'asicrs-components-1.2', 'asicrs-components-1.3', 'asicrs-components-1.4'] as $parser) {
            $historical = array_map(fn ($component) => array_replace($component, ['parser_version' => $parser]), $components);
            $rejected = TestEvaluator::evaluate($policy, $timing, $samples, $historical, true, true, true);
            $this->assertSame('BLOCKED', $rejected['outcome']);
            $this->assertSame('evaluator-1.3', $rejected['evaluator_version']);
        }
        foreach (['evaluator-1.0', 'evaluator-1.1', 'evaluator-1.2'] as $version) {
            $frozen = ['evaluator_version' => $version, 'profile_version_id' => 'historical-profile', 'result' => array_replace($result, ['evaluator_version' => $version])];
            $json = json_encode($frozen, JSON_THROW_ON_ERROR);
            $row = (object) ['document' => $json, 'content_hash' => hash('sha256', $json), 'evaluator_version' => $version, 'profile_version_id' => 'historical-profile', 'outcome' => 'PASS'];
            $this->assertSame(json_decode($json, true, flags: JSON_THROW_ON_ERROR), (new Evaluations)->document($row));
            $this->assertSame($json, $row->document);
        }
    }

    public function test_runtime_contradiction_does_not_hide_independent_terminal_faults(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'status' => $id === 0 ? 'failed' : 'healthy', 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        foreach (['unsafe_temperature' => ['temperature_c' => 99], 'failed_chain' => ['boards' => $boards], 'dead_fan' => ['fans' => [['fan' => 99, 'rpm' => 4000, 'status' => 'failed']]]] as $code => $changes) {
            [$sample, $component] = $this->measurement(0, ['paused' => true] + $changes);
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertSame('FAIL', $result['outcome']);
            $this->assertTrue($result['terminal']);
            $this->assertContains('contradictory_runtime', array_column($result['faults'], 'code'));
            $this->assertContains($code, array_column($result['faults'], 'code'));
        }
        $timing = TestTiming::initial($policy);
        $timing['status'] = 'startup_timeout';
        $timing['startup_at_ms'] = 0;
        [$sample, $component] = $this->measurement($policy['startup_timeout_seconds'] * 1000, ['paused' => true]);
        $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertNotContains('no_start', array_column($result['faults'], 'code'));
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
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'unsafe_temperature'))[0];
        $this->assertSame('$.temperature_c', $fault['source']['path']);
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
        $raw = ['hashrate_ths' => 193, 'rolling_hashrate_ths' => 193, 'theoretical_hashrate_ths' => 200, 'faults' => [], 'power_w' => 3450, 'temperature_c' => 54, 'mining' => true, 'paused' => false, 'shares' => ['accepted' => 1, 'rejected' => 0], 'pools' => [], 'messages' => [], 'boards' => array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => $id === 0 ? 'unreadable' : ($id === 1 ? 100 : 50), 'pcb_temp_c' => 50], [0, 1, 2])];
        $json = json_encode($raw);
        $sample = TelemetrySample::parse($json) + ['id' => 'sample-0', 'source_at_ms' => 0, 'ordering' => 'ordered', 'raw_sha256' => hash('sha256', $json), 'source_class' => 'synthetic'];
        $component = ComponentEvidence::parse($json, 0, 0, 45000) + ['id' => 'component-0', 'sample_id' => 'sample-0'];
        $result = TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
    }

    /** @return array<string, mixed> */
    private function interval(array $changes = [], array $thresholds = []): array
    {
        $policy = TestTiming::defaults();
        $policy['duration_seconds'] = 60;
        $policy['stabilization_seconds'] = 0;
        $policy['thresholds'] = array_replace($policy['thresholds'], $thresholds);
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach ([0, 30000, 60000] as $at) {
            [$samples[], $components[]] = $this->measurement($at, $changes);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }

        return TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
    }

    public function test_frozen_tolerance_and_topology_control_the_outcome(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 107, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $this->assertSame('FAIL', $this->interval(['boards' => $boards])['outcome']);
        $this->assertSame('PASS', $this->interval(['boards' => $boards], ['chip_tolerance' => 1])['outcome']);
        $boards[] = array_replace($boards[0], ['chain' => 3]);
        $result = $this->interval(['boards' => $boards], ['chip_tolerance' => 1]);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertContains('topology_conflict', array_column($result['faults'], 'code'));
    }

    public function test_chassis_fans_follow_the_profile_and_optional_flags(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $fans = [['fan' => 0, 'rpm' => 4000], ['fan' => 1, 'rpm' => 4000], ['fan' => 2, 'rpm' => 0, 'required' => false]];
        $this->assertSame('PASS', $this->interval(['boards' => $boards, 'fans' => $fans])['outcome']);
        $this->assertSame('FAIL', $this->interval(['boards' => $boards, 'fans' => $fans], ['min_required_fans' => 3])['outcome']);
    }

    public function test_complete_required_fan_deficit_uses_terminal_policy(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $fans = [['fan' => 0, 'rpm' => 4000], ['fan' => 1, 'rpm' => 4000]];
        $result = $this->interval(['boards' => $boards, 'fans' => $fans], ['min_required_fans' => 3]);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertTrue($result['terminal']);
        $policy = TestTiming::defaults();
        $policy['thresholds']['min_required_fans'] = 3;
        $policy['terminal_faults'] = [];
        [$sample, $component] = $this->measurement(0, ['boards' => $boards, 'fans' => $fans]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertNull($result['outcome']);
        $this->assertFalse($result['terminal']);
        $this->assertTrue($result['eligible']);
        $this->assertContains('dead_fan', array_column($result['faults'], 'code'));
        $fans[1]['rpm'] = null;
        $result = $this->interval(['boards' => $boards, 'fans' => $fans], ['min_required_fans' => 3]);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
    }

    public function test_extra_boards_block_hardware_attribution_but_preserve_unsafe_temperature(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => $id !== 3, 'status' => $id === 3 ? 'failed' : 'healthy', 'asic_count' => $id === 3 ? 0 : 108, 'fan_rpm' => $id === 3 ? [0, 0] : [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2, 3]);
        $result = $this->interval(['boards' => $boards]);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertContains('topology_conflict', array_column($result['faults'], 'code'));
        $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
        $boards[3]['chip_temp_c'] = 99;
        $result = $this->interval(['boards' => $boards]);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
    }

    public function test_unknown_fan_applicability_blocks_without_inventing_a_dead_fan(): void
    {
        foreach ([null, 'unknown', 1] as $required) {
            $result = $this->interval(['fans' => [['fan' => 99, 'required' => $required, 'rpm' => 0, 'status' => 'failed']]]);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
        }
    }

    public function test_runtime_alias_conflicts_block_inference_but_preserve_explicit_failure(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => $id !== 0, 'asic_count' => $id === 0 ? 0 : 108, 'fan_rpm' => $id === 0 ? [0, 0] : [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $result = $this->interval(['isMining' => false, 'boards' => $boards]);
        $this->assertSame('BLOCKED', $result['outcome']);
        foreach (['dead_board', 'failed_chain', 'dead_fan'] as $code) {
            $this->assertNotContains($code, array_column($result['faults'], 'code'));
        }
        $boards[0]['status'] = 'failed';
        [$sample, $component] = $this->measurement(0, ['isMining' => false, 'boards' => $boards]);
        $result = TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('failed_chain', array_column($result['faults'], 'code'));
    }

    public function test_optional_fan_rpm_and_status_do_not_make_required_evidence_incomplete(): void
    {
        foreach ([['rpm' => null, 'status' => null], ['rpm' => 'unreadable', 'status' => 7]] as $values) {
            $fan = ['fan' => 99, 'required' => false] + $values;
            $this->assertSame('PASS', $this->interval(['fans' => [$fan]])['outcome']);
            $fan['required'] = true;
            $this->assertSame('BLOCKED', $this->interval(['fans' => [$fan]])['outcome']);
            $fan['required'] = false;
            $fan['fan'] = null;
            $this->assertSame('BLOCKED', $this->interval(['fans' => [$fan]])['outcome']);
        }
        $fan = ['fan' => 99, 'required' => false, 'rpm' => null];
        $this->assertSame('BLOCKED', $this->interval(['fans' => [$fan, $fan]])['outcome']);
    }

    public function test_nonprogressing_and_reset_shares_block_pass_and_summaries_are_frozen(): void
    {
        $result = $this->interval(['shares' => ['accepted' => 0, 'rejected' => 0]]);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertContains('shares_not_progressing', array_column($result['faults'], 'code'));
        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'shares_not_progressing'))[0];
        $this->assertSame('$.shares.accepted', $fault['source']['path']);
        $this->assertNotEmpty($fault['source']['sample_ids']);
        $result = $this->interval();
        $this->assertSame(['count' => 3, 'average' => 193, 'final' => 193, 'minimum' => 193, 'maximum' => 193, 'standard_deviation' => 0.0, 'within_threshold_ms' => 60000], $result['summaries']['hashrate_ths']);
        $policy = TestTiming::defaults();
        $policy['duration_seconds'] = 60;
        $policy['stabilization_seconds'] = 0;
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach ([0 => 5, 30000 => 2, 60000 => 7] as $at => $accepted) {
            [$samples[], $components[]] = $this->measurement($at, ['shares' => ['accepted' => $accepted, 'rejected' => 0]]);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        $this->assertSame('BLOCKED', TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true)['outcome']);
    }

    public function test_watchdog_does_not_diagnose_no_start_from_old_runtime(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        [$sample, $component] = $this->measurement(0, ['mining' => false, 'paused' => true, 'hashrate_ths' => 0]);
        $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertNotContains('no_start', array_column($result['faults'], 'code'));
    }

    public function test_startup_no_start_requires_the_latest_fresh_source_and_retains_its_proof(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        foreach ([['mining' => false], ['mining' => false, 'paused' => true], ['hashrate_ths' => 0]] as $changes) {
            foreach ([254999, 255000, 270000, 300000] as $at) {
                [$sample, $component] = $this->measurement($at, $changes);
                $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
                $faults = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'no_start'));
                $this->assertSame($at >= 255000 ? 'FAIL' : 'BLOCKED', $result['outcome']);
                $this->assertCount($at >= 255000 ? count($changes) : 0, $faults);
                foreach ($faults as $index => $fault) {
                    $field = array_keys($changes)[$index];
                    $this->assertSame(['sample_id' => $sample['id'], 'component_id' => $component['id'], 'path' => '$.'.$field], $fault['source']);
                    $this->assertSame($changes[$field], $fault['observed']);
                }
            }
            [$sample, $component] = $this->measurement(300000, $changes);
            $delayed = $timing;
            $delayed['watermark_ms'] = 345001;
            $result = TestEvaluator::evaluate($policy, $delayed, [$sample], [$component], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('no_start', array_column($result['faults'], 'code'));
            [$healthy, $healthyComponent] = $this->measurement(310000);
            $result = TestEvaluator::evaluate($policy, $timing, [$sample, $healthy], [$component, $healthyComponent], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('no_start', array_column($result['faults'], 'code'));
        }
    }

    public function test_startup_deadline_grades_fresh_underperformance_without_using_old_or_conflicting_runtime(): void
    {
        $policy = TestTiming::defaults();
        $policy['thresholds']['min_hashrate_ths'] = 10;
        $policy['thresholds']['min_power_w'] = 100;
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        foreach (['hashrate_ths' => 'min_hashrate_ths', 'power_w' => 'min_power_w'] as $field => $threshold) {
            $minimum = $policy['thresholds'][$threshold];
            foreach ([254999, 300000] as $at) {
                [$sample, $component] = $this->measurement($at, [$field => $minimum - 1]);
                $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
                $this->assertSame($at === 300000 ? 'FAIL' : 'BLOCKED', $result['outcome']);
                $faults = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'performance_below_threshold'));
                $this->assertCount($at === 300000 ? 1 : 0, $faults);
                if ($faults !== []) {
                    $this->assertSame('performance', $faults[0]['classification']);
                    $this->assertSame('$.'.$field, $faults[0]['source']['path']);
                    $this->assertSame($sample['id'], $faults[0]['source']['sample_id']);
                    $this->assertSame($component['id'], $faults[0]['source']['component_id']);
                    $this->assertSame($minimum - 1, $faults[0]['observed']);
                    $this->assertSame($minimum, $faults[0]['expected']);
                }
            }
            [$sample, $component] = $this->measurement(300000, [$field => $minimum]);
            $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('performance_below_threshold', array_column($result['faults'], 'code'));
            [$sample, $component] = $this->measurement(300000, [$field => $minimum - 1, 'mining' => true, 'paused' => true]);
            $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('performance_below_threshold', array_column($result['faults'], 'code'));
        }
    }

    public function test_conflicting_chip_expectations_cannot_prove_numeric_failure_but_preserve_explicit_faults(): void
    {
        $policy = TestTiming::defaults();
        $policy['terminal_faults'][] = 'dead_chip';
        foreach ([0, 100] as $count) {
            $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => $count, 'expectedChipCount' => 100, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
            [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertFalse($result['eligible']);
            $this->assertNotContains('dead_chip', array_column($result['faults'], 'code'));
            $this->assertNotContains('failed_chain', array_column($result['faults'], 'code'));
            $this->assertContains('conflicting_evidence', array_column($result['faults'], 'code'));
            foreach (['status' => 'failed', 'chip_temp_c' => 100] as $field => $value) {
                $changed = $boards;
                $changed[0][$field] = $value;
                [$sample, $component] = $this->measurement(0, ['boards' => $changed]);
                $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
                $this->assertSame('FAIL', $result['outcome']);
                $this->assertContains($field === 'status' ? 'failed_chain' : 'unsafe_temperature', array_column($result['faults'], 'code'));
            }
        }
    }

    public function test_conflicting_board_health_does_not_hide_unsafe_sensor_temperatures(): void
    {
        foreach (['chip_temp_c', 'pcb_temp_c'] as $sensor) {
            $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
            $boards[0] = array_replace($boards[0], ['active' => false, 'status' => 'healthy', $sensor => 100]);
            [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
            $result = TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$sample], [$component], true, true, false);
            $this->assertSame('FAIL', $result['outcome']);
            $this->assertContains('conflicting_activity', array_column($result['faults'], 'code'));
            $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'unsafe_temperature'))[0];
            $this->assertSame('$.boards[0].'.$sensor, $fault['source']['path']);
            $this->assertSame(100, $fault['observed']);
            $this->assertNotContains('dead_board', array_column($result['faults'], 'code'));
        }
    }

    public function test_startup_watchdog_uses_only_the_latest_observation_within_the_frozen_gap(): void
    {
        $policy = TestTiming::defaults();
        $policy['thresholds']['min_hashrate_ths'] = 10;
        $policy['thresholds']['min_power_w'] = 100;
        foreach (['hashrate_ths' => 9, 'power_w' => 99] as $field => $value) {
            foreach ([254999 => 'BLOCKED', 255000 => 'FAIL', 270000 => 'FAIL'] as $at => $expected) {
                $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
                $timing = TestTiming::watchdog($policy, $timing, 300000);
                [$sample, $component] = $this->measurement($at, [$field => $value]);
                $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
                $this->assertSame($expected, $result['outcome']);
                [$healthy, $healthyComponent] = $this->measurement(299000);
                $result = TestEvaluator::evaluate($policy, $timing, [$sample, $healthy], [$component, $healthyComponent], true, true, true);
                $this->assertSame('BLOCKED', $result['outcome']);
                $this->assertNotContains('performance_below_threshold', array_column($result['faults'], 'code'));
                $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
                $timing = TestTiming::watchdog($policy, $timing, 400000);
                $this->assertSame('BLOCKED', TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true)['outcome']);
            }
        }
    }

    public function test_tied_conflicting_latest_samples_cannot_prove_startup_underperformance(): void
    {
        $policy = TestTiming::defaults();
        $policy['thresholds']['min_hashrate_ths'] = 10;
        $policy['thresholds']['min_power_w'] = 100;
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        foreach (['hashrate_ths' => 9, 'power_w' => 99] as $field => $value) {
            [$low, $lowComponent] = $this->measurement(270000, [$field => $value]);
            [$conflict, $conflictComponent] = $this->measurement(270000);
            $conflict['id'] .= '-conflict';
            $conflict['ordering'] = 'conflicting';
            $conflictComponent['id'] .= '-conflict';
            $conflictComponent['sample_id'] = $conflict['id'];
            [$duplicate, $duplicateComponent] = $this->measurement(270000, [$field => $value]);
            $duplicate['id'] .= '-duplicate';
            $duplicate['ordering'] = 'duplicate';
            $duplicateComponent['id'] .= '-duplicate';
            $duplicateComponent['sample_id'] = $duplicate['id'];
            [$healthy, $healthyComponent] = $this->measurement(299000);
            [$hot, $hotComponent] = $this->measurement(260000, ['temperature_c' => 99]);
            foreach ([
                'conflicting latest' => [[$low, $conflict], [$lowComponent, $conflictComponent], 'BLOCKED', false],
                'matching duplicate' => [[$low, $duplicate], [$lowComponent, $duplicateComponent], 'FAIL', true],
                'newer healthy observation' => [[$low, $conflict, $healthy], [$lowComponent, $conflictComponent, $healthyComponent], 'BLOCKED', false],
                'independent earlier hardware fault' => [[$hot, $low, $conflict], [$hotComponent, $lowComponent, $conflictComponent], 'FAIL', false],
            ] as $name => [$samples, $components, $outcome, $performance]) {
                $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
                $this->assertSame($outcome, $result['outcome'], $field.' '.$name);
                $this->assertSame($performance, in_array('performance_below_threshold', array_column($result['faults'], 'code'), true));
                if ($name === 'independent earlier hardware fault') {
                    $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
                }
            }
        }
    }

    public function test_tied_startup_runtime_cannot_prove_no_start(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        foreach ([[270000, ['mining' => false, 'paused' => true]], [270000, ['hashrate_ths' => 0]], [300000, ['mining' => false, 'paused' => true]], [300000, ['hashrate_ths' => 0]]] as [$at, $changes]) {
            [$stopped, $stoppedComponent] = $this->measurement($at, $changes);
            [$other, $otherComponent] = $this->measurement($at);
            $other['id'] .= '-other';
            $other['ordering'] = 'conflicting';
            $otherComponent['id'] .= '-other';
            $otherComponent['sample_id'] = $other['id'];
            [$duplicate, $duplicateComponent] = $this->measurement($at, $changes);
            $duplicate['id'] .= '-duplicate';
            $duplicate['ordering'] = 'duplicate';
            $duplicateComponent['id'] .= '-duplicate';
            $duplicateComponent['sample_id'] = $duplicate['id'];
            [$hot, $hotComponent] = $this->measurement($at - 30000, ['temperature_c' => 99]);
            foreach ([
                [[$stopped, $other], [$stoppedComponent, $otherComponent], 'BLOCKED', false],
                [[$stopped, $duplicate], [$stoppedComponent, $duplicateComponent], 'FAIL', true],
                [[$hot, $stopped, $other], [$hotComponent, $stoppedComponent, $otherComponent], 'FAIL', false],
            ] as [$samples, $components, $outcome, $noStart]) {
                $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
                $this->assertSame($outcome, $result['outcome']);
                $this->assertSame($noStart, in_array('no_start', array_column($result['faults'], 'code'), true));
            }
        }
    }

    public function test_invalid_fan_status_cannot_prove_low_rpm_failure(): void
    {
        foreach (['error', [], null] as $status) {
            foreach ([0, 999] as $rpm) {
                $fan = ['fan' => 99, 'required' => true, 'rpm' => $rpm, 'status' => $status];
                $result = $this->interval(['fans' => [$fan]], ['min_required_fans' => 7]);
                $this->assertSame('BLOCKED', $result['outcome']);
                $this->assertFalse($result['terminal']);
                $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
                $this->assertSame(0, $result['summaries']['power_w']['count']);
                $this->assertSame('PASS', $this->interval(['fans' => [array_replace($fan, ['required' => false])]])['outcome']);
                $hot = $this->interval(['fans' => [$fan], 'temperature_c' => 99]);
                $this->assertSame('FAIL', $hot['outcome']);
                $this->assertContains('unsafe_temperature', array_column($hot['faults'], 'code'));
                $this->assertNotContains('dead_fan', array_column($hot['faults'], 'code'));
                $failed = $this->interval(['fans' => [$fan, ['fan' => 100, 'required' => true, 'status' => 'failed']]]);
                $this->assertSame('FAIL', $failed['outcome']);
                $fanFaults = array_values(array_filter($failed['faults'], fn ($fault) => $fault['code'] === 'dead_fan'));
                $this->assertCount(3, $fanFaults);
                $this->assertSame(['fan/100'], array_values(array_unique(array_column($fanFaults, 'component'))));
            }
        }
        $this->assertSame('FAIL', $this->interval(['fans' => [['fan' => 99, 'required' => true, 'rpm' => 0]]])['outcome']);
    }

    public function test_unmatched_chain_prevents_a_missing_board_diagnosis(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1]);
        foreach ([[['chain' => 2, 'active' => true, 'asic_count' => 108]], [['chain' => 99, 'status' => 'failed']], null, 'bad'] as $chains) {
            $changes = ['boards' => $boards, 'chains' => $chains];
            $result = $this->interval($changes);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertFalse($result['eligible']);
            $this->assertFalse($result['terminal']);
            if (is_array($chains)) {
                $this->assertContains('topology_conflict', array_column($result['faults'], 'code'));
            }
            $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
            [$sample, $component] = $this->measurement(0, $changes);
            $policy = TestTiming::defaults();
            $checkpoint = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertNull($checkpoint['outcome']);
            $this->assertFalse($checkpoint['eligible']);
            $this->assertNotContains('dead_board', array_column($checkpoint['faults'], 'code'));
            $hot = $this->interval($changes + ['temperature_c' => 99]);
            $this->assertSame('FAIL', $hot['outcome']);
            $this->assertContains('unsafe_temperature', array_column($hot['faults'], 'code'));
            $this->assertNotContains('dead_board', array_column($hot['faults'], 'code'));
            $failedBoards = $boards;
            $failedBoards[0]['status'] = 'failed';
            $failed = $this->interval(array_replace($changes, ['boards' => $failedBoards]));
            $this->assertSame('FAIL', $failed['outcome']);
            $this->assertContains('failed_chain', array_column($failed['faults'], 'code'));
            $this->assertNotContains('dead_board', array_column($failed['faults'], 'code'));
        }
        $this->assertContains('dead_board', array_column($this->interval(['boards' => $boards])['faults'], 'code'));
    }

    public function test_explicit_failed_fan_without_rpm_remains_eligible_for_nonterminal_failure(): void
    {
        $policy = TestTiming::defaults();
        $policy['duration_seconds'] = 60;
        $policy['stabilization_seconds'] = 0;
        $policy['terminal_faults'] = [];
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $fans = [['fan' => 0, 'required' => true, 'status' => 'failed'], ['fan' => 1, 'required' => true, 'rpm' => 4000]];
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach ([0, 30000, 60000] as $at) {
            [$samples[], $components[]] = $this->measurement($at, ['boards' => $boards, 'fans' => $fans]);
            $result = TestEvaluator::evaluate($policy, $timing, [$samples[array_key_last($samples)]], [$components[array_key_last($components)]], true, true, false);
            $this->assertTrue($result['eligible']);
            $this->assertNull($result['outcome']);
            $this->assertCount(1, $result['faults']);
            $this->assertSame('$.fans[0].status', $result['faults'][0]['source']['path']);
            $timing = TestTiming::observe($policy, $timing, $at, true, $result['eligible']);
        }
        $this->assertSame('FAIL', TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true)['outcome']);
        $fans[0]['status'] = 'healthy';
        [$sample, $component] = $this->measurement(0, ['boards' => $boards, 'fans' => $fans]);
        $this->assertFalse(TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false)['eligible']);
    }

    public function test_transition_reason_matches_timeout_and_configuration_evidence(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        $result = TestEvaluator::evaluate($policy, $timing, [], [], true, true, true);
        $result += ['evaluation_id' => 'synthetic-id', 'evaluation_sha256' => str_repeat('a', 64)];
        $this->assertSame('timeout', (new Evaluations)->transition($result)['reason']);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [], [], true, false, true);
        $result += ['evaluation_id' => 'synthetic-id', 'evaluation_sha256' => str_repeat('a', 64)];
        $this->assertSame('stage_verified', (new Evaluations)->transition($result)['reason']);
        $this->assertContains('configuration_unverified', array_column($result['faults'], 'code'));
    }

    public function test_average_and_final_hashrate_allow_a_positive_instantaneous_dip(): void
    {
        $policy = TestTiming::defaults();
        $policy['duration_seconds'] = 60;
        $policy['stabilization_seconds'] = 0;
        $policy['thresholds']['min_hashrate_ths'] = 50;
        $policy['thresholds']['min_average_hashrate_ths'] = 75;
        $policy['thresholds']['min_final_hashrate_ths'] = 95;
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach ([0 => 100, 30000 => 40, 60000 => 100] as $at => $hashrate) {
            [$samples[], $components[]] = $this->measurement($at, ['hashrate_ths' => $hashrate]);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $this->assertSame('PASS', $result['outcome']);
        $this->assertSame(80, $result['summaries']['hashrate_ths']['average']);
        $policy['thresholds']['min_average_hashrate_ths'] = 81;
        $this->assertSame('FAIL', TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true)['outcome']);
        $policy['thresholds']['min_average_hashrate_ths'] = 75;
        $policy['thresholds']['min_final_hashrate_ths'] = 101;
        $this->assertSame('FAIL', TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true)['outcome']);
    }

    public function test_missing_board_activity_blocks_and_nonterminal_deficit_keeps_valid_evidence(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $this->assertSame('BLOCKED', $this->interval(['boards' => $boards])['outcome']);
        foreach ($boards as &$board) {
            $board['active'] = true;
            $board['asic_count'] = 107;
        }
        [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertTrue($result['eligible']);
        $this->assertNull($result['outcome']);
        $this->assertContains('dead_chip', array_column($result['faults'], 'code'));
    }

    public function test_rejected_identity_and_provenance_do_not_enter_summaries(): void
    {
        [$sample, $component] = $this->measurement();
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], false, true, true);
        $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
        $sample['warnings'][] = 'stale_source';
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
        $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
        [$sample, $component] = $this->measurement(0, ['mining' => true, 'paused' => true]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
        $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
    }

    public function test_fan_status_cannot_prove_board_activity_or_fail_an_optional_chain(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'asic_count' => 108, 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $fans = array_map(fn ($id) => ['fan' => $id, 'rpm' => 4000, 'status' => 'healthy'], [0, 1, 2]);
        $this->assertSame('BLOCKED', $this->interval(['boards' => $boards, 'fans' => $fans])['outcome']);
        $fans[] = ['fan' => 3, 'rpm' => 4000, 'status' => 'failed', 'required' => false];
        $this->assertSame('PASS', $this->interval(['fans' => $fans])['outcome']);
    }

    public function test_sensor_coverage_is_profile_driven(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55], [0, 1, 2]);
        $this->assertSame('BLOCKED', $this->interval(['boards' => $boards])['outcome']);
        $this->assertSame('PASS', $this->interval(['boards' => $boards], ['min_sensors_per_board' => 1])['outcome']);
        foreach ($boards as &$board) {
            unset($board['chip_temp_c']);
        }
        [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
        $this->assertSame('absent', $component['groups']['sensors']);
        $policy = TestTiming::defaults();
        foreach ([false, true] as $final) {
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, $final);
            $this->assertFalse($result['eligible']);
            $this->assertSame($final ? 'BLOCKED' : null, $result['outcome']);
        }
    }

    public function test_declared_input_budget_blocks_a_checkpoint_without_loading_evidence(): void
    {
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [], [], true, true, false, true);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertContains('evidence_limit_exceeded', array_column($result['faults'], 'code'));
        $this->assertFalse($result['eligible']);
    }

    public function test_unrelated_chips_cannot_cover_observed_boards_and_faults_explain_thresholds(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        $chains = array_map(fn ($id) => ['chain' => $id, 'asic_count' => 108], [3, 4, 5]);
        $this->assertSame('BLOCKED', $this->interval(['boards' => $boards, 'chains' => $chains])['outcome']);
        $result = $this->interval([], ['min_average_hashrate_ths' => 200]);
        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'hashrate_average_below_threshold'))[0];
        $this->assertSame('Average hashrate is below the frozen minimum.', $fault['explanation']);
        $this->assertSame(193, $fault['observed']);
        $this->assertSame(200, $fault['expected']);
        $this->assertNull($result['summaries']['theoretical_hashrate_ths']['within_threshold_ms']);
    }

    public function test_explicit_nonterminal_inactive_board_remains_eligible_and_grades_fail(): void
    {
        $policy = TestTiming::defaults();
        $policy['terminal_faults'] = array_values(array_diff($policy['terminal_faults'], ['dead_board']));
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach (range(0, 1860000, 30000) as $at) {
            $boards = array_map(fn ($id) => ['chain' => $id, 'active' => $id !== 1, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
            [$samples[], $components[]] = $this->measurement($at, ['boards' => $boards]);
            $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, false);
            $this->assertTrue($result['eligible']);
            $this->assertNull($result['outcome']);
            $this->assertFalse($result['terminal']);
            $timing = TestTiming::observe($policy, $timing, $at, true, $result['eligible']);
        }
        $final = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $this->assertSame('FAIL', $final['outcome']);
        $this->assertTrue($final['coverage_proven']);
        $this->assertContains('dead_board', array_column($final['faults'], 'code'));
        $this->assertNotContains('incomplete_evidence', array_column($final['faults'], 'code'));
    }

    public function test_conflicted_target_samples_cannot_supply_hardware_faults(): void
    {
        foreach (['identity_conflict', 'identity_unverified', 'firmware_conflict'] as $warning) {
            [$sample, $component] = $this->measurement(0, ['boards' => [['chain' => 0, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [0], 'chip_temp_c' => 55, 'pcb_temp_c' => 50]]]);
            $sample['warnings'][] = $warning;
            $sample['complete'] = false;
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
            $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
        }
    }

    public function test_unclassified_vendor_fault_names_its_exact_raw_field(): void
    {
        [$sample, $component] = $this->measurement(0, ['faults' => ['synthetic vendor fault']]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'vendor_fault_unclassified'))[0];
        $this->assertSame('$.faults', $fault['source']['path']);
        $this->assertSame($sample['id'], $fault['source']['sample_id']);
        $this->assertSame($component['id'], $fault['source']['component_id']);
        $this->assertFalse($result['eligible']);
    }

    public function test_supported_vendor_error_codes_fail_even_without_component_measurements(): void
    {
        foreach (['2004' => 'dead_fan', '1005' => 'failed_chain'] as $vendor => $code) {
            $message = ['code' => (string) $vendor, 'level' => 'error', 'text' => 'Synthetic captured fault', 'chain' => 1];
            [$sample, $component] = $this->measurement(0, ['boards' => null, 'messages' => [$message]]);
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertSame('FAIL', $result['outcome']);
            $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === $code))[0];
            $this->assertTrue($fault['terminal']);
            $this->assertSame($code === 'failed_chain' ? 'chain/1' : 'fans', $fault['component']);
            $this->assertSame((string) $vendor, $fault['source']['vendor_code']);
            $this->assertSame('$.messages[0].code', $fault['source']['path']);
            $this->assertNotContains('vendor_error_unclassified', array_column($result['faults'], 'code'));
            $policy['terminal_faults'] = array_values(array_diff($policy['terminal_faults'], [$code]));
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertNull($result['outcome']);
        }
    }

    public function test_ambiguous_alias_overlapping_a_fan_reporter_cannot_prove_missing_fans(): void
    {
        $policy = TestTiming::defaults();
        foreach ([54, 91] as $temperature) {
            foreach ([0, 4000] as $rpm) {
                [$sample, $component] = $this->measurement(0, ['temperature_c' => $temperature, 'boards' => [['chain' => 1, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [$rpm], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], ['chain' => 1, 'boardId' => 2]]]);
                $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
                $this->assertSame($temperature === 91 ? 'FAIL' : 'BLOCKED', $result['outcome']);
                $this->assertSame('conflicting', $component['groups']['fans']);
                $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
                $this->assertFalse($result['eligible']);
                if ($temperature === 91) {
                    $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
                }
            }
        }
        [$sample, $component] = $this->measurement(0, ['boards' => [['chain' => 0, 'fan_rpm' => [0]], ['chain' => 1, 'fan_rpm' => [4000]], ['chain' => 1, 'boardId' => 2]]]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $fan = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'dead_fan'));
        $this->assertCount(1, $fan);
        $this->assertSame('board/0/fan/0', $fan[0]['component']);
    }

    public function test_vendor_chain_fault_respects_explicitly_empty_board_topology(): void
    {
        $policy = TestTiming::defaults();
        $message = ['code' => '1005', 'level' => 'error', 'text' => 'Synthetic captured fault', 'chain' => 0];
        foreach ([54, 91] as $temperature) {
            [$sample, $component] = $this->measurement(0, ['boards' => [], 'messages' => [$message], 'temperature_c' => $temperature]);
            foreach ([false, true] as $final) {
                $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, $final);
                $this->assertSame($temperature === 91 ? 'FAIL' : ($final ? 'BLOCKED' : null), $result['outcome']);
                $this->assertSame($temperature === 91, $result['terminal']);
                $codes = array_column($result['faults'], 'code');
                $this->assertContains('topology_conflict', $codes);
                $this->assertNotContains('failed_chain', $codes);
                $this->assertNotContains('dead_board', $codes);
                $this->assertFalse($result['eligible']);
                if ($temperature === 91) {
                    $this->assertContains('unsafe_temperature', $codes);
                } else {
                    $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
                }
            }
        }
        [$sample, $component] = $this->measurement(0, ['messages' => [$message]]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('failed_chain', array_column($result['faults'], 'code'));
        $this->assertNotContains('topology_conflict', array_column($result['faults'], 'code'));
    }

    public function test_unknown_or_unlocated_vendor_errors_do_not_invent_hardware_faults(): void
    {
        foreach ([['code' => '9999', 'level' => 'error'], ['code' => '1005', 'level' => 'error'], ['code' => '2004', 'level' => 'warning']] as $message) {
            [$sample, $component] = $this->measurement(0, ['messages' => [$message]]);
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
        }
        [$sample, $component] = $this->measurement(0, ['messages' => [['code' => '1005', 'chain' => 99, 'level' => 'error']]]);
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertContains('topology_conflict', array_column($result['faults'], 'code'));
        $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
    }

    public function test_vendor_message_without_severity_prevents_pass(): void
    {
        [$sample, $component] = $this->measurement(0, ['messages' => [['code' => 'synthetic', 'text' => 'synthetic unclassified message']]]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertFalse($result['eligible']);
        $this->assertContains('vendor_error_unclassified', array_column($result['faults'], 'code'));
    }

    public function test_known_missing_board_is_eligible_for_nonterminal_failure_grading(): void
    {
        $policy = TestTiming::defaults();
        $policy['terminal_faults'] = array_values(array_diff($policy['terminal_faults'], ['dead_board']));
        foreach ([0, 2] as $count) {
            $timing = TestTiming::initial($policy);
            $samples = $components = [];
            foreach (range(0, 1860000, 30000) as $at) {
                $boards = array_slice(array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1]), 0, $count);
                [$samples[], $components[]] = $this->measurement($at, ['boards' => $boards, 'fans' => [['fan' => 90, 'rpm' => 4000], ['fan' => 91, 'rpm' => 4000]]]);
                $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, false);
                $this->assertTrue($result['eligible']);
                $this->assertNull($result['outcome']);
                $timing = TestTiming::observe($policy, $timing, $at, true, $result['eligible']);
            }
            $final = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
            $this->assertSame('FAIL', $final['outcome']);
            $fault = array_values(array_filter($final['faults'], fn ($fault) => $fault['code'] === 'dead_board'))[0];
            $this->assertSame($count, $fault['observed']);
            $this->assertSame(3, $fault['expected']);
            $this->assertFalse($fault['terminal']);
            $this->assertTrue($final['coverage_proven']);
            $this->assertSame(61, $final['summaries']['hashrate_ths']['count']);
        }
    }

    public function test_unknown_or_contradictory_board_health_cannot_pass_or_fabricate_dead_board(): void
    {
        foreach ([['active' => true, 'status' => 'error'], ['active' => false, 'status' => 'healthy']] as $health) {
            $boards = array_map(fn ($id) => ['chain' => $id, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50] + $health, [0, 1, 2]);
            [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertNotContains('dead_board', array_column($result['faults'], 'code'));
            $this->assertFalse($result['eligible']);
        }
    }

    public function test_healthy_chain_status_cannot_fabricate_numeric_chip_failure(): void
    {
        foreach (['boards', 'chains'] as $collection) {
            foreach (['healthy', 'active', 'running'] as $status) {
                foreach ([0, 100, 103] as $count) {
                    $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => $id === 0 ? $count : 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
                    $changes = ['boards' => $boards];
                    if ($collection === 'boards') {
                        $changes['boards'][0]['status'] = $status;
                    } else {
                        $changes['chains'] = [['chain' => 0, 'status' => $status, 'asic_count' => $count]];
                    }
                    $result = $this->interval($changes, ['chip_tolerance' => 5]);
                    $this->assertSame($count === 103 ? 'PASS' : 'BLOCKED', $result['outcome']);
                    $this->assertSame($count === 103, $result['eligible']);
                    $this->assertFalse($result['terminal']);
                    $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
                    if ($count !== 103) {
                        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'conflicting_evidence'))[0];
                        $this->assertSame(['sample_id' => 'sample-0', 'component_id' => 'component-0', 'path' => '$.'.$collection.'[0].asic_count', 'status_path' => '$.'.$collection.'[0].status'], $fault['source']);
                        $this->assertSame($count, $fault['observed']);
                        $this->assertSame(103, $fault['expected']);
                        $changes['boards'][0]['chip_temp_c'] = 100;
                        $changes['boards'][1]['status'] = 'failed';
                        [$sample, $component] = $this->measurement(0, $changes);
                        $policy = TestTiming::defaults();
                        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
                        $this->assertSame('FAIL', $result['outcome']);
                        $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
                        $this->assertNotEmpty(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'failed_chain' && $fault['component'] === 'board/1'));
                    }
                }
            }
        }
        foreach ([[], ['status' => 'failed']] as $health) {
            $boards[0] = array_replace($boards[0], ['asic_count' => 0]);
            unset($boards[0]['status']);
            $boards[0] += $health;
            $boards[0]['chip_temp_c'] = 55;
            unset($boards[1]['status']);
            [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertSame('FAIL', $result['outcome']);
            $this->assertContains('failed_chain', array_column($result['faults'], 'code'));
        }
    }

    public function test_missing_board_faults_retain_counts_and_the_actual_collection_path(): void
    {
        foreach ([0, 2] as $count) {
            $boards = array_slice(array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]), 0, $count);
            [$sample, $component] = $this->measurement(0, ['boards' => $boards, 'fans' => [['fan' => 90, 'rpm' => 4000], ['fan' => 91, 'rpm' => 4000]]]);
            $payload = array_map(fn ($field) => $field['value'], $sample['fields']);
            foreach (['$', '$.minerStatus'] as $prefix) {
                $raw = json_encode($prefix === '$' ? $payload : $payload + ['apiVersion' => 'synthetic-vnish-status-v1', 'minerStatus' => $payload], JSON_THROW_ON_ERROR);
                $sample = array_replace($sample, TelemetrySample::parse($raw), ['raw_sha256' => hash('sha256', $raw)]);
                $component = ComponentEvidence::parse($raw, 0, 0, 45000) + ['id' => 'component-0', 'sample_id' => 'sample-0'];
                $policy = TestTiming::defaults();
                foreach ([true, false] as $terminal) {
                    $policy['terminal_faults'] = $terminal ? ['dead_board'] : [];
                    $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
                    $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'dead_board'))[0];
                    $this->assertSame(['sample_id' => 'sample-0', 'component_id' => 'component-0', 'path' => $prefix.'.boards'], $fault['source']);
                    $this->assertSame($count, $fault['observed']);
                    $this->assertSame(3, $fault['expected']);
                    $this->assertSame($terminal, $fault['terminal']);
                }
            }
        }
    }

    public function test_unusable_board_or_chain_health_blocks_topology_diagnoses_but_not_independent_faults(): void
    {
        foreach (['boards', 'chains'] as $collection) {
            foreach ([['active' => false, 'status' => null], ['active' => false, 'status' => 123], ['active' => true, 'status' => null, 'asic_count' => 0], ['active' => true, 'status' => 123, 'asic_count' => 100], ['active' => null, 'status' => 'failed'], ['active' => 'invalid', 'status' => 'failed']] as $health) {
                $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
                $changes = $collection === 'boards'
                    ? ['boards' => array_replace($boards, [0 => array_replace($boards[0], $health)])]
                    : ['boards' => $boards, 'chains' => [array_replace(['chain' => 0, 'asic_count' => 108], $health)]];
                [$sample, $component] = $this->measurement(0, $changes);
                $policy = TestTiming::defaults();
                $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
                $this->assertSame('BLOCKED', $result['outcome']);
                $this->assertFalse($result['eligible']);
                $this->assertFalse($result['terminal']);
                $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
                $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
                $unusableField = is_bool($health['active']) ? 'status' : 'active';
                $this->assertNotEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'evidence' && ($fault['source']['path'] ?? null) === '$.'.$collection.'[0].'.$unusableField));

                $changes['boards'][0]['chip_temp_c'] = 100;
                $changes['boards'][1]['status'] = 'failed';
                [$sample, $component] = $this->measurement(0, $changes);
                $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
                $this->assertSame('FAIL', $result['outcome']);
                $this->assertContains('unsafe_temperature', array_column($result['faults'], 'code'));
                $this->assertNotEmpty(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'failed_chain' && $fault['component'] === 'board/1'));
                $this->assertEmpty(array_filter($result['faults'], fn ($fault) => in_array($fault['code'], ['dead_board', 'failed_chain', 'dead_chip'], true) && in_array($fault['component'], ['board/0', 'chain/0'], true)));
            }
        }
    }

    public function test_no_start_faults_retain_each_triggering_field_and_value(): void
    {
        $policy = TestTiming::defaults();
        $timing = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $timing = TestTiming::watchdog($policy, $timing, 300000);
        foreach ([['mining' => false], ['mining' => false, 'paused' => true], ['hashrate_ths' => 0], ['mining' => false, 'paused' => true, 'hashrate_ths' => 0]] as $changes) {
            [$sample, $component] = $this->measurement(300000, $changes);
            $result = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
            $faults = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'no_start'));
            $this->assertSame('FAIL', $result['outcome']);
            $this->assertCount(count($changes), $faults);
            foreach ($faults as $index => $fault) {
                $field = array_keys($changes)[$index];
                $this->assertSame(['sample_id' => $sample['id'], 'component_id' => $component['id'], 'path' => '$.'.$field], $fault['source']);
                $this->assertSame($changes[$field], $fault['observed']);
                $this->assertSame(match ($field) {
                    'mining' => true, 'paused' => false, 'hashrate_ths' => '> 0',
                }, $fault['expected']);
                $this->assertSame(in_array('no_start', $policy['terminal_faults'], true), $fault['terminal']);
            }
        }
    }

    public function test_profile_without_share_criterion_accepts_unavailable_summary_dimensions(): void
    {
        $policy = TestTiming::defaults();
        $policy['shares_must_increase'] = false;
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach (range(0, 1860000, 30000) as $at) {
            [$samples[], $components[]] = $this->measurement($at, ['shares' => null, 'theoretical_hashrate_ths' => null, 'rolling_hashrate_ths' => null]);
            $this->assertFalse($samples[array_key_last($samples)]['complete']);
            $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, false);
            $this->assertTrue($result['eligible']);
            $timing = TestTiming::observe($policy, $timing, $at, true, $result['eligible']);
        }
        $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $this->assertSame('PASS', $result['outcome']);
        $this->assertNull($result['summaries']['theoretical_hashrate_ths']['average']);
        $this->assertFalse(TestEvaluator::evaluate(TestTiming::defaults(), TestTiming::initial(TestTiming::defaults()), [$samples[0]], [$components[0]], true, true, false)['eligible']);
    }

    public function test_hashrate_threshold_faults_retain_single_and_aggregate_sources(): void
    {
        $policy = TestTiming::defaults();
        $policy['thresholds']['min_average_hashrate_ths'] = 200;
        $policy['thresholds']['min_final_hashrate_ths'] = 200;
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach (range(0, 1860000, 30000) as $at) {
            [$samples[], $components[]] = $this->measurement($at);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $faults = array_column($result['faults'], null, 'code');
        $this->assertSame('sample-1860000', $faults['hashrate_final_below_threshold']['source']['sample_id']);
        $this->assertSame('component-1860000', $faults['hashrate_final_below_threshold']['source']['component_id']);
        $this->assertSame('$.hashrate_ths', $faults['hashrate_final_below_threshold']['source']['path']);
        $this->assertSame('interval_average', $faults['hashrate_average_below_threshold']['source']['aggregation']);
        $this->assertCount(61, $faults['hashrate_average_below_threshold']['source']['sample_ids']);
    }

    public function test_whole_miner_pause_does_not_invent_dead_hardware_from_inactive_boards(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => false, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        [$sample, $component] = $this->measurement(0, ['boards' => $boards, 'mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertNull($result['outcome']);
        $this->assertNotContains('dead_board', array_column($result['faults'], 'code'));
    }

    public function test_explicit_chain_failure_is_not_hidden_by_continued_activity(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'status' => $id === 0 ? 'failed' : 'healthy', 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        [$sample, $component] = $this->measurement(0, ['boards' => $boards]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertSame('FAIL', $result['outcome']);
        $this->assertContains('failed_chain', array_column($result['faults'], 'code'));
        $this->assertTrue($result['terminal']);
    }

    public function test_healthy_fan_status_cannot_turn_conflicting_rpm_into_a_dead_fan(): void
    {
        foreach (['healthy', 'active', 'running'] as $status) {
            foreach ([0, 999] as $rpm) {
                $fans = [['fan' => 99, 'required' => true, 'rpm' => $rpm, 'status' => $status]];
                $result = $this->interval(['fans' => $fans], ['min_required_fans' => 7]);
                $this->assertSame('BLOCKED', $result['outcome']);
                $this->assertFalse($result['terminal']);
                $this->assertFalse($result['eligible']);
                $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
                $conflict = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'conflicting_evidence' && $fault['component'] === 'fan/99'))[0];
                $this->assertSame('$.fans[0].rpm', $conflict['source']['path']);
                $this->assertSame('$.fans[0].status', $conflict['source']['status_path']);
                $this->assertSame($rpm, $conflict['observed']);
                $this->assertSame(1000, $conflict['expected']);
                $this->assertSame(0, $result['summaries']['power_w']['count']);
            }
        }
        $this->assertSame('PASS', $this->interval(['fans' => [['fan' => 99, 'required' => true, 'rpm' => 1000, 'status' => 'healthy']]], ['min_required_fans' => 7])['outcome']);
        $this->assertSame('PASS', $this->interval(['fans' => [['fan' => 99, 'required' => false, 'rpm' => 0, 'status' => 'healthy']]])['outcome']);
        [$sample, $component] = $this->measurement(0, ['fans' => [['fan' => 99, 'rpm' => 0, 'status' => 'healthy']], 'mining' => false, 'paused' => true]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertNull($result['outcome']);
        $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
    }

    public function test_fan_contradictions_do_not_hide_independent_terminal_evidence(): void
    {
        $fan = ['fan' => 99, 'required' => true, 'rpm' => 0, 'status' => 'healthy'];
        foreach ([['fans' => [$fan], 'temperature_c' => 99], ['fans' => [$fan, ['fan' => 100, 'required' => true, 'rpm' => 4000, 'status' => 'failed']]]] as $changes) {
            $result = $this->interval($changes);
            $this->assertSame('FAIL', $result['outcome']);
            $this->assertTrue($result['terminal']);
            $this->assertContains('conflicting_evidence', array_column($result['faults'], 'code'));
            $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['component'] === 'fan/99' && $fault['classification'] === 'hardware'));
        }
    }

    public function test_low_power_fault_retains_its_exact_measurement_source(): void
    {
        $result = $this->interval(['power_w' => 2500], ['min_power_w' => 3000]);
        $this->assertSame('FAIL', $result['outcome']);
        $faults = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'performance_below_threshold' && $fault['component'] === 'power_w'));
        $this->assertCount(3, $faults);
        foreach ($faults as $index => $fault) {
            $this->assertSame('$.power_w', $fault['source']['path']);
            $this->assertSame('sample-'.($index * 30000), $fault['source']['sample_id']);
            $this->assertSame('component-'.($index * 30000), $fault['source']['component_id']);
            $this->assertSame(2500, $fault['observed']);
            $this->assertSame(3000, $fault['expected']);
        }
    }

    public function test_unknown_required_fan_health_blocks_pass_without_inventing_failure(): void
    {
        $fans = [['fan' => 99, 'required' => true, 'rpm' => 4000, 'status' => 'error']];
        $result = $this->interval(['fans' => $fans]);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertContains('unclassified_component_status', array_column($result['faults'], 'code'));
        $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
        $fans[0]['required'] = false;
        $this->assertSame('PASS', $this->interval(['fans' => $fans])['outcome']);
        $fans[0]['required'] = true;
        $fans[0]['status'] = 'healthy';
        $this->assertSame('PASS', $this->interval(['fans' => $fans])['outcome']);
    }

    public function test_incomplete_component_evidence_does_not_enter_frozen_summaries(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => true, 'asic_count' => 108, 'fan_rpm' => [4000, 4000], 'chip_temp_c' => 55], [0, 1, 2]);
        foreach ([['messages' => [['code' => 'synthetic', 'text' => 'Missing severity', 'chain' => 0]]], ['boards' => $boards]] as $changes) {
            $result = $this->interval($changes);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
            $this->assertNull($result['summaries']['hashrate_ths']['average']);
        }
        $this->assertSame(3, $this->interval()['summaries']['hashrate_ths']['count']);
        $policy = TestTiming::defaults();
        $policy['duration_seconds'] = 60;
        $policy['stabilization_seconds'] = 0;
        $timing = TestTiming::initial($policy);
        $samples = $components = [];
        foreach ([0, 30000, 60000] as $at) {
            $changes = $at === 30000 ? ['hashrate_ths' => 900, 'messages' => [['code' => 'synthetic', 'text' => 'Missing severity', 'chain' => 0]]] : [];
            [$samples[], $components[]] = $this->measurement($at, $changes);
            $timing = TestTiming::observe($policy, $timing, $at, true, true);
        }
        $result = TestEvaluator::evaluate($policy, $timing, $samples, $components, true, true, true);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertSame(2, $result['summaries']['hashrate_ths']['count']);
        $this->assertSame(193, $result['summaries']['hashrate_ths']['average']);
    }

    public function test_paused_chip_and_board_deficits_wait_for_resume(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => false, 'asic_count' => 0, 'fan_rpm' => [0, 0], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        foreach ([$boards, []] as $reported) {
            [$sample, $component] = $this->measurement(0, ['boards' => $reported, 'mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0]);
            $policy = TestTiming::defaults();
            $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
            $this->assertNull($result['outcome']);
            $this->assertEmpty(array_filter($result['faults'], fn ($fault) => in_array($fault['code'], ['dead_board', 'failed_chain', 'dead_chip'], true)));
        }
        $boards[0]['status'] = 'failed';
        [$sample, $component] = $this->measurement(0, ['boards' => $boards, 'mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0]);
        $this->assertSame('FAIL', TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false)['outcome']);
    }

    public function test_chain_only_startup_preserves_explicit_failure_without_inventing_board_topology(): void
    {
        foreach ([false, true] as $envelope) {
            foreach ([0, 'bad', null] as $chainId) {
                $payload = ['chains' => [['chain' => $chainId, 'status' => 'failed']]];
                $raw = json_encode($envelope ? ['apiVersion' => 'synthetic-vnish-startup-v1', 'minerStatus' => $payload] : $payload);
                $sample = TelemetrySample::parse($raw) + ['id' => 'startup', 'source_at_ms' => 0, 'ordering' => 'ordered', 'raw_sha256' => hash('sha256', $raw), 'source_class' => 'synthetic'];
                $component = ComponentEvidence::parse($raw, 0, 0, 45000) + ['id' => 'component', 'sample_id' => 'startup'];
                $policy = TestTiming::defaults();
                $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, true);
                if ($chainId === 0) {
                    $this->assertSame('FAIL', $result['outcome']);
                    $this->assertTrue($result['terminal']);
                    $faults = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'failed_chain'));
                    $this->assertCount(1, $faults);
                    $this->assertSame('chain/0', $faults[0]['component']);
                    $this->assertSame(($envelope ? '$.minerStatus' : '$').'.chains[0].status', $faults[0]['source']['path']);
                    $this->assertNotContains('topology_conflict', array_column($result['faults'], 'code'));
                    $this->assertSame('FAIL', TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false)['outcome']);
                } else {
                    $this->assertSame('BLOCKED', $result['outcome']);
                    $this->assertNotContains('failed_chain', array_column($result['faults'], 'code'));
                }
            }
        }
        $result = $this->interval(['boards' => [], 'chains' => [['chain' => 0, 'active' => false, 'asic_count' => 0]]]);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
    }

    public function test_unreadable_supplied_chains_block_interval_grading(): void
    {
        foreach ([null, 'bad'] as $chains) {
            $result = $this->interval(['chains' => $chains]);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertFalse($result['eligible']);
            $this->assertSame(0, $result['summaries']['hashrate_ths']['count']);
            $this->assertEmpty(array_filter($result['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
            $hot = $this->interval(['chains' => $chains, 'temperature_c' => 99]);
            $this->assertSame('FAIL', $hot['outcome']);
            $this->assertContains('unsafe_temperature', array_column($hot['faults'], 'code'));
        }
        $this->assertSame('PASS', $this->interval()['outcome']);
        $this->assertSame('PASS', $this->interval(['chains' => []])['outcome']);
        $this->assertSame('PASS', $this->interval(['chains' => [['chain' => 0, 'status' => 'healthy', 'asic_count' => 108]]])['outcome']);
    }

    public function test_unmatched_chain_facts_block_without_inventing_hardware_failure(): void
    {
        foreach ([['status' => 'failed'], ['active' => false], ['asic_count' => 0]] as $fault) {
            $result = $this->interval(['chains' => [['chain' => 99] + $fault]]);
            $this->assertSame('BLOCKED', $result['outcome']);
            $this->assertContains('topology_conflict', array_column($result['faults'], 'code'));
            $this->assertEmpty(array_filter($result['faults'], fn ($item) => $item['classification'] === 'hardware'));
        }
    }

    public function test_whole_miner_pause_does_not_diagnose_zero_rpm_as_dead_fans(): void
    {
        $boards = array_map(fn ($id) => ['chain' => $id, 'active' => false, 'asic_count' => 108, 'fan_rpm' => [0, 0], 'chip_temp_c' => 55, 'pcb_temp_c' => 50], [0, 1, 2]);
        [$sample, $component] = $this->measurement(0, ['boards' => $boards, 'mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0]);
        $policy = TestTiming::defaults();
        $result = TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false);
        $this->assertNull($result['outcome']);
        $this->assertNotContains('dead_fan', array_column($result['faults'], 'code'));
        $timing = TestTiming::initial($policy);
        $timing['started_at_ms'] = 0;
        $timing['status'] = 'contaminated';
        $stopped = TestEvaluator::evaluate($policy, $timing, [$sample], [$component], true, true, true);
        $this->assertSame(1, $stopped['summaries']['power_w']['count']);
        $this->assertSame(0, $stopped['summaries']['power_w']['minimum']);
        [$sample, $component] = $this->measurement(0, ['fans' => [['fan' => 0, 'required' => true, 'rpm' => 0, 'status' => 'failed']], 'mining' => false, 'paused' => true]);
        $this->assertSame('FAIL', TestEvaluator::evaluate($policy, TestTiming::initial($policy), [$sample], [$component], true, true, false)['outcome']);
    }
}
