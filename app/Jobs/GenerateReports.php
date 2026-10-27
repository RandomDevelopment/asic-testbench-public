<?php

namespace App\Jobs;

use App\Application\ReportArtifacts;
use App\Application\Reports;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GenerateReports implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 25;

    public int $tries = 1;

    public int $uniqueFor = 60;

    public bool $failOnTimeout = true;

    public function __construct(public string $workflowId) {}

    public function uniqueId(): string
    {
        return $this->workflowId;
    }

    public function handle(Reports $reports): void
    {
        $reports->reconcile($this->workflowId);
        app(ReportArtifacts::class)->render($this->workflowId);
    }
}
