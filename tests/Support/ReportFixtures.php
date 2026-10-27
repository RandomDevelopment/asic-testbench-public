<?php

namespace Tests\Support;

trait ReportFixtures
{
    /** Synthetic data, never a miner capture. @return array<string, mixed> */
    protected function reportData(string $outcome = 'PASS'): array
    {
        $id = '01K00000000000000000000001';
        $known = fn ($value) => ['state' => 'known', 'value' => $value];

        return [
            'schema_version' => 'report-data-1.0',
            'templates' => ['text' => 'report-text-1.0', 'pdf' => 'report-pdf-1.0'],
            'report_id' => $id, 'workflow_id' => $id, 'version' => 1,
            'issued_at' => '2026-10-15T06:00:00.000Z', 'supersedes_id' => null,
            'change' => ['kind' => 'initial', 'actor' => null, 'reason' => 'workflow_finalized', 'at' => '2026-10-15T06:00:00.000Z', 'fields' => []],
            'run' => ['outcome' => $outcome, 'reason' => 'stage_verified', 'result_at' => '2026-10-15T06:00:00.000Z'],
            'identity' => ['miner_id' => $id, 'chassis_id' => $id, 'controller_id' => $id, 'mac_address' => $known('02:00:00:00:00:01'), 'serial_number' => $known('SYNTHETIC'), 'model' => $known('S21')],
            'physical_facts' => ['sticker_model' => $known('S21'), 'sticker_hashrate_ths' => ['state' => 'unknown', 'value' => null], 'owner' => $known('Synthetic owner'), 'visual_condition' => ['state' => 'unknown', 'value' => null]],
            'physical_source' => ['state' => 'unknown', 'value' => null],
            'profile' => ['id' => $id, 'version' => 1, 'schema_version' => 'profiles-1.0', 'sha256' => str_repeat('a', 64), 'test_policy' => ['version' => 'test-policy-1.0', 'duration_seconds' => 1800]],
            'firmware' => ['family' => $known('vnish'), 'version' => $known('synthetic-1.0')],
            'configuration' => $known(['verified' => true, 'reason' => 'configuration_verified']),
            'evaluation' => $known(['evaluator_version' => 'evaluator-1.0', 'result' => ['outcome' => $outcome, 'faults' => [], 'summaries' => ['hashrate_ths' => ['count' => 2, 'average' => 190, 'final' => 188, 'minimum' => 188, 'maximum' => 192, 'standard_deviation' => 2, 'within_threshold_ms' => 1800000]]], 'policy' => ['thresholds' => ['min_hashrate_ths' => 180]], 'inputs' => ['timing' => ['started_at_ms' => 1792042200000, 'continuous_ms' => 1800000]], 'input_refs' => []]),
            'components' => [],
            'evidence' => [['ref' => 'workflow-events/'.$id, 'sha256' => str_repeat('a', 64)]],
            'print' => ['state' => 'unavailable', 'value' => null],
            'safety' => ['state' => 'pending', 'reason' => 'terminal_outcome', 'event' => null],
            'internal' => ['target' => ['ip_address' => '192.0.2.1'], 'terminal_event' => ['id' => $id]],
        ];
    }
}
