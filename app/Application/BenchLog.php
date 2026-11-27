<?php

namespace App\Application;

use Illuminate\Support\Facades\Log;

final class BenchLog
{
    /** @param array<string, mixed> $detail */
    public static function record(string $action, string $run, array $detail = []): void
    {
        Log::info('Bench '.$action, ['at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'run_id' => $run] + $detail);
    }
}
