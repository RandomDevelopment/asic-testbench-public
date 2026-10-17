<?php

namespace App\Domain;

use InvalidArgumentException;

final class TestTiming
{
    public const VERSION = 'timing-1.0';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return ['version' => self::VERSION, 'duration_seconds' => 1800, 'stabilization_seconds' => 60, 'startup_timeout_seconds' => 300, 'sample_seconds' => 30, 'max_gap_seconds' => 45, 'continuity' => 'contaminate', 'startup_gates' => ['mining', 'not_paused', 'hashrate', 'power'], 'thresholds' => ['min_hashrate_ths' => 1, 'min_average_hashrate_ths' => 1, 'min_final_hashrate_ths' => 1, 'min_power_w' => 1, 'max_temperature_c' => 90, 'min_fan_rpm' => 1000, 'expected_boards' => 3, 'expected_chips_per_chain' => 108, 'chip_tolerance' => 0, 'min_required_fans' => 2, 'min_sensors_per_board' => 2], 'shares_must_increase' => true, 'terminal_faults' => ['dead_fan', 'dead_board', 'failed_chain', 'unsafe_temperature']];
    }

    /** @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    public static function initial(array $policy): array
    {
        return ['version' => self::VERSION, 'status' => 'waiting', 'watermark_ms' => null, 'last_at_ms' => null, 'last_healthy' => null, 'last_resumed' => null, 'startup_at_ms' => null, 'stabilizing_at_ms' => null, 'started_at_ms' => null, 'elapsed_ms' => 0, 'required_ms' => $policy['duration_seconds'] * 1000, 'remaining_ms' => $policy['duration_seconds'] * 1000, 'interruptions' => 0];
    }

    /** @param array<string, mixed> $policy
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function observe(array $policy, array $state, int $atMs, bool $resumed, bool $healthy): array
    {
        if ($atMs < 0 || (($state['watermark_ms'] ?? null) !== null && $atMs < $state['watermark_ms']) || ($state['last_at_ms'] !== null && ($atMs < $state['last_at_ms'] || ($atMs === $state['last_at_ms'] && ($healthy !== $state['last_healthy'] || $resumed !== $state['last_resumed']))))) {
            throw new InvalidArgumentException('conflicting_timing_evidence');
        }
        if ($atMs === $state['last_at_ms'] || in_array($state['status'], ['complete', 'contaminated', 'startup_timeout'], true)) {
            return $state;
        }
        if ($resumed) {
            $state['startup_at_ms'] ??= $atMs;
        }
        if ($state['started_at_ms'] === null && $state['startup_at_ms'] !== null && $atMs - $state['startup_at_ms'] >= $policy['startup_timeout_seconds'] * 1000) {
            $state['status'] = 'startup_timeout';
            $state['last_at_ms'] = $atMs;
            $state['last_healthy'] = $healthy;
            $state['last_resumed'] = $resumed;

            return $state;
        }
        $gap = $state['last_at_ms'] !== null && $atMs - $state['last_at_ms'] > $policy['max_gap_seconds'] * 1000;
        $broken = (! $resumed || ! $healthy || $gap) && $state['stabilizing_at_ms'] !== null;
        if ($broken) {
            $wasTesting = $state['started_at_ms'] !== null;
            $state['interruptions']++;
            $state['watermark_ms'] = $atMs;
            if ($state['started_at_ms'] !== null && $policy['continuity'] === 'contaminate') {
                $state['status'] = 'contaminated';
            } else {
                $state['status'] = 'waiting';
                $state['stabilizing_at_ms'] = null;
                $state['started_at_ms'] = null;
                $state['elapsed_ms'] = 0;
                if ($wasTesting) {
                    $state['startup_at_ms'] = $resumed ? $atMs : null;
                }
            }
        }
        if ($state['status'] !== 'contaminated' && $resumed && $healthy) {
            $state['stabilizing_at_ms'] ??= $atMs;
            if ($atMs - $state['stabilizing_at_ms'] >= $policy['stabilization_seconds'] * 1000) {
                $state['started_at_ms'] ??= $atMs;
                $state['elapsed_ms'] = min($state['required_ms'], $atMs - $state['started_at_ms']);
                $state['status'] = $state['elapsed_ms'] >= $state['required_ms'] ? 'complete' : 'testing';
            } else {
                $state['status'] = 'stabilizing';
            }
        }
        $state['remaining_ms'] = max(0, $state['required_ms'] - $state['elapsed_ms']);
        $state['last_at_ms'] = $atMs;
        $state['last_healthy'] = $healthy;
        $state['last_resumed'] = $resumed;

        return $state;
    }

    /** @param array<string, mixed> $policy
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function watchdog(array $policy, array $state, int $atMs): array
    {
        if (in_array($state['status'], ['complete', 'contaminated', 'startup_timeout'], true)) {
            return $state;
        }
        if ($state['started_at_ms'] === null && $state['startup_at_ms'] !== null && $atMs >= $state['startup_at_ms'] + $policy['startup_timeout_seconds'] * 1000) {
            $state['status'] = 'startup_timeout';
            $state['watermark_ms'] = $atMs;
        } elseif ($state['last_at_ms'] !== null && $state['stabilizing_at_ms'] !== null && $atMs > $state['last_at_ms'] + $policy['max_gap_seconds'] * 1000) {
            $state['interruptions']++;
            $state['watermark_ms'] = $atMs;
            if ($state['started_at_ms'] !== null && $policy['continuity'] === 'contaminate') {
                $state['status'] = 'contaminated';
            } else {
                $wasTesting = $state['started_at_ms'] !== null;
                $state['status'] = 'waiting';
                $state['stabilizing_at_ms'] = null;
                $state['started_at_ms'] = null;
                $state['elapsed_ms'] = 0;
                $state['remaining_ms'] = $state['required_ms'];
                if ($wasTesting) {
                    $state['startup_at_ms'] = $atMs;
                }
            }
        }

        return $state;
    }
}
