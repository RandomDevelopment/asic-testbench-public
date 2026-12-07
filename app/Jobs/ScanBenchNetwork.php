<?php

namespace App\Jobs;

use App\Application\BenchDiscovery;
use App\Application\OperatorSetup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ScanBenchNetwork implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 25;

    public function __construct(public string $key, public string $run) {}

    public function handle(BenchDiscovery $discovery, OperatorSetup $setup): void
    {
        $discovery->perform($setup->control()->first(), $this->key, $this->run);
    }
}
