<?php

namespace App\Jobs;

use App\Application\Discovery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class DiscoverAddress implements ShouldQueue
{
    use Queueable;

    public int $timeout = 10;

    public int $tries = 3;

    public ?int $lane = null;

    public function __construct(public string $runId, ?int $lane = null)
    {
        $this->lane = $lane;
        $this->onQueue(config('discovery.queue'));
    }

    public function failed(?Throwable $exception): void
    {
        app(Discovery::class)->fail($this->runId);
    }

    public function handle(Discovery $discovery): void
    {
        $discovery->advance($this->runId, $this->lane, 32);
        $discovery->enqueue($this->runId, $this->job === null ? null : (string) $this->job->getJobId());
    }
}
