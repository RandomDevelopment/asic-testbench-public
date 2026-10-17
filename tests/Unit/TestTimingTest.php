<?php

namespace Tests\Unit;

use App\Domain\TestTiming;
use PHPUnit\Framework\TestCase;

class TestTimingTest extends TestCase
{
    public function test_startup_delay_and_thirty_minutes_are_proven_without_sleeping(): void
    {
        $policy = TestTiming::defaults();
        $state = TestTiming::initial($policy);
        $state = TestTiming::observe($policy, $state, 0, false, true);
        $this->assertSame(0, $state['elapsed_ms']);
        for ($time = 30000; $time <= 1890000; $time += 30000) {
            $state = TestTiming::observe($policy, $state, $time, true, true);
        }
        $this->assertSame('complete', $state['status']);
        $this->assertSame(1800000, $state['elapsed_ms']);
        $this->assertSame(90000, $state['started_at_ms']);
        $this->assertSame(0, $state['remaining_ms']);
        $this->assertArrayNotHasKey('outcome', $state);
    }

    public function test_pause_gap_and_restart_cannot_credit_unobserved_time(): void
    {
        $policy = TestTiming::defaults();
        $state = TestTiming::initial($policy);
        for ($time = 0; $time <= 120000; $time += 30000) {
            $state = TestTiming::observe($policy, $state, $time, true, true);
        }
        $saved = json_decode(json_encode($state), true);
        $this->assertSame($state, TestTiming::observe($policy, $saved, 120000, true, true));
        $state = TestTiming::observe($policy, $saved, 240000, true, true);
        $this->assertSame('contaminated', $state['status']);
        $this->assertSame(1, $state['interruptions']);
        $this->assertSame(60000, $state['elapsed_ms']);
        $state = TestTiming::observe($policy, $state, 270000, true, true);
        $this->assertSame('contaminated', $state['status']);
    }

    public function test_reset_requires_new_stabilization_and_never_counts_paused_time(): void
    {
        $policy = TestTiming::defaults();
        $policy['continuity'] = 'reset';
        $state = TestTiming::initial($policy);
        foreach ([0, 30000, 60000, 90000] as $time) {
            $state = TestTiming::observe($policy, $state, $time, true, true);
        }
        $state = TestTiming::observe($policy, $state, 120000, true, false);
        $this->assertSame(0, $state['elapsed_ms']);
        $this->assertNull($state['started_at_ms']);
        foreach ([150000, 180000, 210000] as $time) {
            $state = TestTiming::observe($policy, $state, $time, true, true);
        }
        $this->assertSame(210000, $state['started_at_ms']);
        $this->assertSame(1, $state['interruptions']);
    }

    public function test_old_or_conflicting_timestamps_do_not_credit_time(): void
    {
        $policy = TestTiming::defaults();
        $state = TestTiming::observe($policy, TestTiming::initial($policy), 1000, true, true);
        foreach ([999, 1000] as $time) {
            try {
                TestTiming::observe($policy, $state, $time, true, false);
                $this->fail('Conflicting time was accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_startup_deadline_blocks_late_success(): void
    {
        $policy = TestTiming::defaults();
        $state = TestTiming::observe($policy, TestTiming::initial($policy), 0, true, false);
        $state = TestTiming::observe($policy, $state, 300000, true, true);
        $this->assertSame('startup_timeout', $state['status']);
        $this->assertSame(0, $state['elapsed_ms']);
        $state = TestTiming::observe($policy, $state, 400000, true, true);
        $this->assertSame('startup_timeout', $state['status']);
    }

    public function test_repeated_startup_interruptions_cannot_extend_the_deadline(): void
    {
        $policy = TestTiming::defaults();
        $state = TestTiming::initial($policy);
        foreach (range(0, 300000, 30000) as $at) {
            $state = TestTiming::observe($policy, $state, $at, true, $at % 60000 === 0);
        }
        $this->assertSame('startup_timeout', $state['status']);
        $this->assertSame(0, $state['startup_at_ms']);
    }

    public function test_watchdog_expires_startup_and_continuity_without_new_measurements(): void
    {
        $policy = TestTiming::defaults();
        $state = TestTiming::initial($policy);
        $state['startup_at_ms'] = 0;
        $this->assertSame('startup_timeout', TestTiming::watchdog($policy, $state, 300000)['status']);
        foreach ([0, 30000, 60000] as $at) {
            $state = TestTiming::observe($policy, $state, $at, true, true);
        }
        $this->assertSame($state, TestTiming::watchdog($policy, $state, 105000));
        $expired = TestTiming::watchdog($policy, $state, 105001);
        $this->assertSame('contaminated', $expired['status']);
        $this->assertSame(0, $expired['elapsed_ms']);
        $this->assertSame(60000, $expired['last_at_ms']);
    }

    public function test_reset_watchdog_rejects_samples_older_than_its_watermark(): void
    {
        $policy = TestTiming::defaults();
        $policy['continuity'] = 'reset';
        $state = TestTiming::initial($policy);
        foreach ([0, 30000, 60000] as $at) {
            $state = TestTiming::observe($policy, $state, $at, true, true);
        }
        $state = TestTiming::watchdog($policy, $state, 105001);
        try {
            TestTiming::observe($policy, $state, 90000, true, true);
            $this->fail('An old sample restabilized the interval');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('conflicting_timing_evidence', $exception->getMessage());
        }
        $state = TestTiming::observe($policy, $state, 120000, true, true);
        $state = TestTiming::observe($policy, $state, 150000, true, true);
        $this->assertNull($state['started_at_ms']);
        $this->assertSame('stabilizing', $state['status']);
    }
}
