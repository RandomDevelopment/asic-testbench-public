<?php

namespace App\Jobs;

use App\Application\WorkflowScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExecuteWorkflowAction implements ShouldQueue
{
    use Queueable;

    public int $timeout = 15;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $actionId, public int $expectedAttempt = 0) {}

    public function handle(WorkflowScheduler $scheduler): void
    {
        $scheduler->run($this->actionId, $this->expectedAttempt);
        if (DB::table('workflow_actions')->where('id', $this->actionId)->where('state', 'pending')->where('attempts', $this->expectedAttempt)->exists()) {
            $this->release(2);
        }
    }

    public function retryUntil(): Carbon
    {
        return Carbon::parse(DB::table('workflow_actions')->where('id', $this->actionId)->value('expires_at'));
    }

    public function failed(?Throwable $exception): void
    {
        app(WorkflowScheduler::class)->reconcile();
    }
}
