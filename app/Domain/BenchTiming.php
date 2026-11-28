<?php

namespace App\Domain;

final class BenchTiming
{
    public const VERSION = 'megaminer-bench-1.0';

    public const WARMUP = 300;

    public const READY_CADENCE = 60;

    public const STARTUP_LIMIT = 1200;

    public const SAMPLE_CADENCE = 180;

    public const CLOCK_GRACE = 65;

    /** @param array<string,mixed> $sample */
    public static function hashing(array $sample): bool
    {
        return self::miningClock($sample) && $sample['hashrate_ths'] > 0;
    }

    /** @param array<string,mixed> $sample */
    public static function miningClock(array $sample): bool
    {
        return $sample['reported_state'] === 'mining' && $sample['summary_state'] === 'mining'
            && $sample['hashrate_ths'] !== null && $sample['mining_seconds'] !== null && $sample['runtime_seconds'] !== null;
    }

    /** @param array<string,mixed> $sample */
    public static function ready(array $sample): bool
    {
        return self::hashing($sample) && $sample['active_pool'] && $sample['faults'] === [] && self::boardsActive($sample);
    }

    /** @param array<string,mixed> $sample */
    public static function boardsActive(array $sample): bool
    {
        return array_column($sample['boards'], 'id') === [1, 2, 3] && array_all($sample['boards'], fn (array $board) => $board['active']);
    }

    /** @param array<string,mixed> $sample
     * @return array{at:int,mining:?int,runtime:?int,restarts:?int}
     */
    public static function clocks(int $at, array $sample): array
    {
        return ['at' => $at, 'mining' => $sample['mining_seconds'], 'runtime' => $sample['runtime_seconds'], 'restarts' => $sample['restart_count']];
    }

    /** @param array{at:int,mining:?int,runtime:?int,restarts:?int} $previous
     * @param  array{at:int,mining:?int,runtime:?int,restarts:?int}  $current
     */
    public static function continuous(array $previous, array $current, int $maxGap): bool
    {
        $gap = $current['at'] - $previous['at'];

        return $gap > 0 && $gap <= $maxGap
            && $previous['mining'] !== null && $current['mining'] !== null && $current['mining'] > $previous['mining']
            && abs(($current['mining'] - $previous['mining']) - $gap) <= 12
            && $previous['runtime'] !== null && $current['runtime'] !== null && $current['runtime'] >= $previous['runtime']
            && abs(($current['runtime'] - $previous['runtime']) - $gap) <= self::CLOCK_GRACE
            && $current['restarts'] === $previous['restarts'];
    }

    /** @param array{at:int,mining:?int,runtime:?int,restarts:?int} $start
     * @param  array{at:int,mining:?int,runtime:?int,restarts:?int}  $end
     */
    public static function elapsed(array $start, array $end): int
    {
        return min($end['at'] - $start['at'], $end['mining'] - $start['mining'], $end['runtime'] - $start['runtime']);
    }

    /** @param array<string,mixed> $sample
     * @return list<string>
     */
    public static function failures(array $sample, ?float $rating): array
    {
        $failures = $sample['faults'];
        if (! self::boardsActive($sample)) {
            $failures[] = 'Fewer than three hashboards were active';
        }
        if ($rating !== null && $sample['hashrate_ths'] < $rating * 0.9) {
            $failures[] = 'Hashrate below 90% of sticker rating';
        }

        return array_values(array_unique($failures));
    }
}
