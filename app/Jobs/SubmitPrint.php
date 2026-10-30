<?php

namespace App\Jobs;

use App\Application\Printing;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SubmitPrint implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 20;

    public int $tries = 1;

    public int $uniqueFor = 60;

    public bool $failOnTimeout = true;

    public function __construct(public string $jobId)
    {
        $this->onQueue('printing');
    }

    public function uniqueId(): string
    {
        return $this->jobId;
    }

    public function handle(Printing $printing): void
    {
        $printing->submit($this->jobId);
    }
}
