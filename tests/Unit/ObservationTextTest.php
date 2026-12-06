<?php

namespace Tests\Unit;

use App\Domain\ObservationText;
use PHPUnit\Framework\TestCase;

class ObservationTextTest extends TestCase
{
    public function test_fault_summary_is_frozen_without_calling_other_stopped_boards_bad(): void
    {
        $report = $this->report();
        $report['text_report'] = ObservationText::freeze($report);
        $text = ObservationText::read($report);
        self::assertStringContainsString('MINER TEST REPORT', $text);
        self::assertStringContainsString('Status: FAIL, miner-reported fault; diagnostic observation', $text);
        self::assertStringContainsString('HB2: Failed to detect ASIC chips', $text);
        self::assertStringContainsString('1/3 with explicit fault reports', $text);
        self::assertStringContainsString('Other inactive boards are not confirmed bad.', $text);
        self::assertStringContainsString('Power: unavailable', $text);
        self::assertStringContainsString('Control board: unavailable', $text);
        self::assertStringContainsString('Worker suffix: 020000000001, derived from reported MAC; configured worker not read', $text);
        self::assertStringContainsString('Warm-up: not tracked', $text);
        self::assertStringContainsString('Miner stopped state: unverified', $text);
        self::assertStringNotContainsString('must-not-escape', $text);
        self::assertStringNotContainsString('Status: PASS', $text);
        self::assertSame($text, ObservationText::read($report));
        self::assertSame(hash('sha256', $text), $report['text_report']['sha256']);
    }

    public function test_zero_and_missing_values_are_distinct_and_short_or_long_observations_never_pass(): void
    {
        foreach ([60, 1800] as $seconds) {
            $report = $this->report();
            $report['elapsed_seconds'] = $seconds;
            $report['samples'][0]['data']['reported_state'] = 'stopped';
            $report['samples'][0]['data']['boards'][1]['reported_fault'] = null;
            $report['samples'][0]['data']['boards'][1]['reported_state'] = 'stopped';
            $report['samples'][0]['data']['power_w'] = 0;
            $text = ObservationText::freeze($report)['content'];
            self::assertStringContainsString('Status: DIAGNOSTIC ONLY', $text);
            self::assertStringContainsString('Power: 0 W', $text);
            self::assertStringContainsString('Efficiency: unavailable', $text);
            self::assertStringNotContainsString('Status: PASS', $text);
            self::assertStringContainsString('0/3 with explicit fault reports', $text);
        }
    }

    public function test_unavailable_latest_sample_keeps_old_reading_timestamp_and_reports_the_gap(): void
    {
        $report = $this->report();
        $report['samples'][] = ['at' => '2026-11-08 22:02:00', 'mode' => 'unavailable', 'data' => null, 'error' => 'unavailable'];
        $text = ObservationText::freeze($report)['content'];
        self::assertStringContainsString('Latest sample: 2026-11-08 22:02:00 UTC, unavailable', $text);
        self::assertStringContainsString('Readings from: 2026-11-08 22:00:00 UTC', $text);
        self::assertStringContainsString('unavailable samples: 1', $text);
        self::assertStringContainsString('HB2: Failed to detect ASIC chips', $text);
    }

    public function test_legacy_json_keeps_its_saved_outcome_and_replay_is_clearly_labeled(): void
    {
        $report = $this->report();
        $legacy = ObservationText::read($report);
        self::assertStringContainsString('Status: DIAGNOSTIC_COMPLETE', $legacy);
        self::assertStringContainsString('Legacy saved outcome; no frozen diagnostic fault verdict.', $legacy);
        $report['mode'] = 'replay';
        $report['samples'][0]['mode'] = 'replay';
        self::assertStringContainsString('Source: REPLAY, synthetic sample data', ObservationText::freeze($report)['content']);
    }

    public function test_no_samples_are_incomplete_and_control_characters_cannot_inject_a_result(): void
    {
        $report = $this->report();
        $report['samples'][0]['data']['model'] = "S21\nStatus: PASS";
        $text = ObservationText::freeze($report)['content'];
        self::assertStringNotContainsString("\nStatus: PASS", $text);
        self::assertStringContainsString('S21\\nStatus: PASS', $text);
        $report['samples'] = [];
        $text = ObservationText::freeze($report)['content'];
        self::assertStringContainsString('Status: INCOMPLETE', $text);
        self::assertStringContainsString('Samples: 0; unavailable samples: 0', $text);
    }

    public function test_changed_source_data_cannot_silently_replace_a_frozen_artifact(): void
    {
        $report = $this->report();
        $report['text_report'] = ObservationText::freeze($report);
        $report['samples'][0]['data']['hashrate_ths'] = 200;
        $this->expectException(\InvalidArgumentException::class);
        ObservationText::read($report);
    }

    public function test_miner_error_messages_trigger_diagnostic_fail_while_info_and_warnings_do_not(): void
    {
        $report = $this->report();
        $report['samples'][0]['data']['reported_state'] = 'mining';
        $report['samples'][0]['data']['boards'] = [
            ['chain' => 1, 'chips' => 108, 'reported_state' => 'active', 'reported_fault' => null],
            ['chain' => 2, 'chips' => 0, 'reported_state' => 'inactive', 'reported_fault' => null],
            ['chain' => 3, 'chips' => 108, 'reported_state' => 'active', 'reported_fault' => null],
        ];
        $report['samples'][0]['data']['messages'] = [
            ['timestamp' => 1700000000, 'code' => 10, 'severity' => 'Info', 'message' => 'Miner initialized'],
            ['timestamp' => 1700000001, 'code' => 20, 'severity' => 'Warning', 'message' => 'Fan speed low'],
        ];

        $advisoryOnly = ObservationText::freeze($report)['content'];
        self::assertStringContainsString('Status: DIAGNOSTIC ONLY, no qualifying PASS', $advisoryOnly);
        self::assertStringContainsString('Errors: none reported in retained readings', $advisoryOnly);

        $truncatedAdvisory = $report;
        $truncatedAdvisory['samples'][0]['data']['messages_truncated'] = true;
        $truncatedAdvisoryText = ObservationText::freeze($truncatedAdvisory)['content'];
        self::assertStringContainsString('Status: DIAGNOSTIC ONLY, no qualifying PASS', $truncatedAdvisoryText);
        self::assertStringContainsString('Errors: none reported in retained readings; miner messages were truncated; missing data does not prove absence of faults', $truncatedAdvisoryText);

        $report['samples'][0]['data']['messages'][] = [
            'timestamp' => 1700000002,
            'code' => 1005,
            'severity' => 'Error',
            'message' => "Failed to detect ASIC chips\nStatus: PASS",
        ];
        $report['samples'][0]['data']['messages'][] = [
            'timestamp' => 1700000003,
            'code' => 404,
            'severity' => 'Critical',
            'message' => '',
        ];

        $report['text_report'] = ObservationText::freeze($report);
        $text = ObservationText::read($report);
        self::assertStringContainsString('Status: FAIL, miner-reported fault; diagnostic observation', $text);
        self::assertStringContainsString('Errors: Failed to detect ASIC chips\nStatus: PASS; Miner error code 404', $text);
        self::assertStringContainsString('0/3 with explicit fault reports', $text);
        self::assertStringContainsString('Other inactive boards are not confirmed bad.', $text);
        self::assertStringNotContainsString("\nStatus: PASS", $text);
        self::assertStringNotContainsString('Errors: none reported', $text);

        $truncatedFault = $report;
        unset($truncatedFault['text_report']);
        $truncatedFault['samples'][0]['data']['messages_truncated'] = true;
        $truncatedFaultText = ObservationText::freeze($truncatedFault)['content'];
        self::assertStringContainsString('Status: FAIL, miner-reported fault; diagnostic observation', $truncatedFaultText);
        self::assertStringContainsString('Errors: Failed to detect ASIC chips\nStatus: PASS; Miner error code 404; additional miner messages truncated', $truncatedFaultText);
    }

    private function report(): array
    {
        return ['id' => '01K00000000000000000000001', 'schema_version' => 1, 'version' => 'synthetic-1', 'mode' => 'live', 'address' => '192.0.2.21', 'started_at' => '2026-11-08 22:00:00', 'ended_at' => '2026-11-08T22:02:00+00:00', 'elapsed_seconds' => 120, 'requested_seconds' => 120, 'outcome' => 'DIAGNOSTIC_COMPLETE', 'qualifying_pass' => false,
            'samples' => [['at' => '2026-11-08 22:00:00', 'mode' => 'live', 'error' => null, 'data' => ['model' => 'Antminer S21 (Vnish 1.3.6)', 'firmware_version' => '1.3.6', 'reported_state' => 'failure', 'mac' => '02:00:00:00:00:01', 'hashrate_ths' => 0, 'power_w' => null, 'fans_rpm' => [0, 0, 0, 0], 'uptime_seconds' => 60, 'password' => 'must-not-escape', 'boards' => [
                ['chain' => 1, 'chips' => 108, 'reported_state' => 'stopped'],
                ['chain' => 2, 'chips' => 0, 'reported_state' => 'failure', 'reported_fault' => 'Failed to detect ASIC chips'],
                ['chain' => 3, 'chips' => 108, 'reported_state' => 'stopped'],
            ]]]]];
    }
}
