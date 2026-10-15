<?php

namespace App\Jobs;

use App\Application\TerminalSafety;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyTerminalSafety implements ShouldQueue
{
    use Queueable;

    public int $timeout = 15;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $workflowId, public int $expectedAttempt) {}

    public function handle(TerminalSafety $safety): void
    {
        $safety->run($this->workflowId, $this->expectedAttempt);
    }
}
