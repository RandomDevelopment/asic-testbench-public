<?php

namespace App\Jobs;

use App\Application\BenchTests;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AdvanceBenchTest implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 29;

    public int $uniqueFor = 35;

    public function __construct(public string $run) {}

    public function uniqueId(): string
    {
        return $this->run;
    }

    public function handle(BenchTests $bench): void
    {
        $bench->advance($this->run);
    }
}
