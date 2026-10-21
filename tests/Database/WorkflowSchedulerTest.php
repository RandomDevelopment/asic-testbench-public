<?php

namespace Tests\Database;

use App\Application\MinerIdentity;
use App\Application\Profiles;
use App\Application\TerminalSafety;
use App\Application\WorkflowExecutor;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\WorkflowAction;
use App\Domain\WorkflowFailure;
use App\Jobs\ExecuteWorkflowAction;
use App\Jobs\VerifyTerminalSafety;
use App\Livewire\WorkflowIndex;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class WorkflowSchedulerTest extends TestCase
{
    use InventoryFixtures;

    private QueueManager $realQueue;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->realQueue = app('queue');
        Queue::fake();
    }

    private function workflow(): string
    {
        $actor = $this->operator(true);
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $site = (string) Str::ulid();
        $slot = (string) Str::ulid();
        $profile = app(Profiles::class)->create($actor, 'Synthetic scheduler', config('profiles.defaults'));
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic site']);
        DB::table('bench_slots')->insert(['id' => $slot, 'site_id' => $site, 'name' => 'Synthetic slot', 'active_miner_id' => $miner]);

        return app(Workflows::class)->create($actor, $miner, $slot, DB::table('profile_versions')->where('profile_id', $profile)->value('id'), (string) Str::uuid());
    }

    public function test_reconciliation_rebuilds_lost_queue_work_and_duplicate_delivery_has_one_effect(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $scheduler->reconcile();
        $this->assertSame(1, DB::table('jobs')->where('payload->workflow_action_id', '!=', null)->count());
        $action = DB::table('workflow_actions')->first();
        DB::table('jobs')->delete();
        $scheduler->reconcile();
        $this->assertSame(1, DB::table('jobs')->count());
        $processes = [new Process([PHP_BINARY, base_path('tests/Fixtures/run-workflow-action.php'), $action->id]), new Process([PHP_BINARY, base_path('tests/Fixtures/run-workflow-action.php'), $action->id])];
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        }
        $scheduler->run($action->id);
        $this->assertSame('identity_review', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame(1, DB::table('workflow_action_results')->where('action_id', $action->id)->count());
        $scheduler->reconcile();
        $next = DB::table('workflow_actions')->where('operation', 'review_identity')->first();
        $scheduler->run($next->id);
        $this->assertSame('ready', DB::table('workflow_runs')->where('id', $id)->value('state'));
    }

    public function test_expired_pending_action_is_finalized_without_another_delivery(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        DB::table('jobs')->delete();
        Carbon::setTestNow(now()->addSeconds(WorkflowAction::WINDOW_SECONDS + 1));
        try {
            $scheduler->reconcile();
            $scheduler->reconcile();
            $this->assertSame('failed', DB::table('workflow_actions')->value('state'));
            $this->assertSame('timeout', DB::table('workflow_action_results')->value('code'));
            $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
            $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
            $this->assertSame('pending', DB::table('workflow_runs')->where('id', $id)->value('safety_state'));
            $this->assertSame(1, DB::table('terminal_safety_requests')->where('workflow_id', $id)->count());
            $this->assertSame(1, DB::table('jobs')->count());
            $this->assertSame(1, DB::table('jobs')->where('payload->terminal_safety_id', $id)->where('payload->terminal_safety_attempt', 0)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_exhausted_intake_retries_freeze_a_blocked_result(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->value('id');
        try {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $scheduler->run($action);
                Carbon::setTestNow(now()->addSeconds(3));
            }
            $scheduler->reconcile();
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->assertSame(3, DB::table('workflow_action_results')->where('action_id', $action)->count());
            $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
            $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
            $this->assertSame('pending', DB::table('workflow_runs')->where('id', $id)->value('safety_state'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_idempotent_retry_repairs_a_lost_initial_queue_hint(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $scheduler = app(WorkflowScheduler::class);
        $key = (string) Str::uuid();
        $due = Carbon::now();
        $action = $scheduler->schedule($id, 'intake', [], $key, $due);
        DB::table('jobs')->delete();
        $this->assertSame($action, $scheduler->schedule($id, 'intake', [], $key, $due));
        $this->assertSame(1, DB::table('jobs')->where('payload->workflow_action_id', $action)->count());
        $scheduler->schedule($id, 'intake', [], $key, $due);
        $this->assertSame(1, DB::table('jobs')->where('payload->workflow_action_id', $action)->count());
    }

    public function test_cancelled_required_stage_freezes_an_aborted_result(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->value('id');
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        $scheduler->cancel($actor, $action);
        $scheduler->reconcile();
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $id)->value('safety_state'));
        $this->assertSame(1, DB::table('workflow_actions')->count());
    }

    public function test_expired_read_attempt_can_retry_but_expired_write_is_unknown(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        foreach (['intake', 'pause'] as $operation) {
            $actionId = $scheduler->schedule($id, $operation, [], (string) Str::uuid(), now());
            DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->subSecond(), 'due_at' => now()]);
        }
        $scheduler->reconcile();
        $this->assertSame('pending', DB::table('workflow_actions')->where('operation', 'intake')->value('state'));
        $this->assertSame('unknown', DB::table('workflow_actions')->where('operation', 'pause')->value('state'));
        $this->assertSame(2, DB::table('workflow_action_results')->where('code', 'interrupted')->count());
        $this->expectException(WorkflowFailure::class);
        $scheduler->schedule($id, 'resume', [], (string) Str::uuid(), now());
    }

    public function test_cancellation_and_global_timeout_prevent_execution(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), now());
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        $scheduler->cancel($actor, $action);
        $scheduler->run($action);
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $expired = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), now());
        Carbon::setTestNow(now()->addSeconds(WorkflowAction::WINDOW_SECONDS + 1));
        try {
            $scheduler->run($expired);
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $expired)->value('state'));
            $this->assertSame('timeout', DB::table('workflow_action_results')->where('action_id', $expired)->value('code'));
            $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
            $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expired_read_dispatch_still_records_timeout_and_keeps_bounded_retry(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                Carbon::setTestNow(now()->addSeconds(11));

                return parent::execute($action, $run, 0, $cancelled);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        try {
            $scheduler->run($action->id);
            $this->assertSame('pending', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
            $this->assertSame('timeout', DB::table('workflow_action_results')->where('action_id', $action->id)->value('code'));
            $this->assertSame($action->expires_at, DB::table('workflow_actions')->where('id', $action->id)->value('expires_at'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_retryable_reads_retain_attempt_evidence_and_mutations_fail_closed(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $action = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('pending', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('retryable', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        $this->app->forgetInstance(WorkflowExecutor::class);
        $pause = $scheduler->schedule($id, 'pause', [], (string) Str::uuid(), now());
        $scheduler->run($pause);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $pause)->value('state'));
        $this->assertSame('unsupported', DB::table('workflow_action_results')->where('action_id', $pause)->value('code'));
        $this->assertSame(15, (new ExecuteWorkflowAction($pause))->timeout);
    }

    public function test_a_worker_replaced_after_its_deadline_cannot_commit_its_old_result(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $actionId = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), now());
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                Carbon::setTestNow(now()->addSeconds(11));
                app(WorkflowScheduler::class)->reconcile();
                app()->forgetInstance(WorkflowExecutor::class);
                app(WorkflowScheduler::class)->run($action->id);

                return ['state' => 'identity_review', 'reason' => 'stage_ready', 'outcome' => null, 'safety_state' => null];
            }
        });
        try {
            $scheduler->run($actionId);
            $this->assertSame(2, DB::table('workflow_actions')->where('id', $actionId)->value('attempts'));
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $actionId)->value('state'));
            $this->assertSame(2, DB::table('workflow_action_results')->where('action_id', $actionId)->count());
            $this->assertSame(2, DB::table('workflow_runs')->where('id', $id)->value('version'));
            foreach (DB::table('workflow_action_results')->where('action_id', $actionId)->get() as $result) {
                $this->assertSame($result->content_hash, hash('sha256', $result->document));
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_generic_scheduler_cannot_verify_stopping_without_registered_safety_proof(): void
    {
        $id = $this->workflow();
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        app(Workflows::class)->abort($actor, $id, 1, (string) Str::uuid());
        app(Workflows::class)->advance($id, 2, 'final_pause', 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                return ['state' => 'verifying_stopped', 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null];
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'verify_stopped', [], (string) Str::uuid(), now());
        $scheduler->run($action);
        $this->assertSame('final_pause', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('pending', DB::table('terminal_safety_requests')->where('workflow_id', $id)->value('state'));
        app(TerminalSafety::class)->run($id);
        $this->assertSame('complete', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame('verified_stopped', DB::table('terminal_safety_requests')->where('workflow_id', $id)->value('state'));
        $this->assertSame(0, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
    }

    public function test_restart_reconciliation_gives_new_actions_a_fresh_original_window(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        try {
            foreach (['intake', 'review_identity'] as $operation) {
                Carbon::setTestNow(now()->addSeconds(61));
                $scheduler->reconcile();
                $action = DB::table('workflow_actions')->where('workflow_id', $id)->where('operation', $operation)->first();
                $this->assertTrue(Carbon::parse($action->expires_at)->greaterThan(now()));
                $scheduler->run($action->id);
                $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
            }
            $this->assertSame('ready', DB::table('workflow_runs')->where('id', $id)->value('state'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_scheduling_retry_returns_the_original_action_after_its_transition(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $key = (string) Str::uuid();
        $due = now();
        $action = $scheduler->schedule($id, 'intake', [], $key, $due);
        $scheduler->run($action);
        $this->assertSame($action, $scheduler->schedule($id, 'intake', [], $key, $due));
        $this->assertSame(1, DB::table('workflow_actions')->count());
        foreach ([['review_identity', $due], ['intake', $due->copy()->addSecond()]] as [$operation, $changedDue]) {
            try {
                $scheduler->schedule($id, $operation, [], $key, $changedDue);
                $this->fail('A changed request reused an action key.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('idempotency_conflict', $failure->getMessage());
            }
        }
    }

    public function test_unknown_print_submission_does_not_block_new_or_queued_final_pause(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $queued = $scheduler->schedule($id, 'pause', [], (string) Str::uuid(), now());
        $print = $scheduler->schedule($id, 'print_submit', [], (string) Str::uuid(), now());
        DB::table('workflow_actions')->where('id', $print)->update(['state' => 'unknown']);
        $new = $scheduler->schedule($id, 'pause', [], (string) Str::uuid(), now());
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                return ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null];
            }
        });
        foreach ([$queued, $new] as $action) {
            $scheduler->run($action);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        }
        $this->assertSame('unknown', DB::table('workflow_actions')->where('id', $print)->value('state'));
        $this->expectException(WorkflowFailure::class);
        $scheduler->schedule($id, 'print_submit', [], (string) Str::uuid(), now());
    }

    public function test_future_actions_are_queued_at_their_due_time(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $due = Carbon::now()->addSeconds(10);
        $action = app(WorkflowScheduler::class)->schedule($id, 'intake', [], (string) Str::uuid(), $due);
        $job = DB::table('jobs')->where('payload->workflow_action_id', $action)->first();
        $this->assertNotNull($job);
        $this->assertSame($due->copy()->ceilSecond()->getTimestamp(), $job->available_at);
    }

    public function test_read_retry_queues_a_new_generation_while_the_original_job_is_reserved(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), Carbon::now());
        DB::table('jobs')->update(['reserved_at' => now()->getTimestamp()]);
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $scheduler->run($action);
        $this->assertSame(2, DB::table('jobs')->count());
        $retry = DB::table('jobs')->whereNull('reserved_at')->first();
        $this->assertSame(Carbon::parse(DB::table('workflow_actions')->where('id', $action)->value('due_at'))->ceilSecond()->getTimestamp(), $retry->available_at);
        $this->app->forgetInstance(WorkflowExecutor::class);
        Carbon::setTestNow(now()->addSeconds(3));
        try {
            (new ExecuteWorkflowAction($action))->handle($scheduler);
            $this->assertSame(1, DB::table('workflow_actions')->where('id', $action)->value('attempts'));
            (new ExecuteWorkflowAction($action, 1))->handle($scheduler);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_dead_reservation_is_rebuilt_before_the_action_window_expires(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        $reserved = DB::table('jobs')->value('id');
        DB::table('jobs')->where('id', $reserved)->update(['reserved_at' => now()->getTimestamp()]);
        $scheduler->reconcile();
        $this->assertSame(1, DB::table('jobs')->count());
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $scheduler->reconcile();
            $this->assertSame('pending', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
            $this->assertSame(2, DB::table('jobs')->count());
            $scheduler->reconcile();
            $this->assertSame(2, DB::table('jobs')->count());
            $job = Queue::connection()->pop();
            $this->assertNotNull($job);
            $this->assertNotSame((string) $reserved, $job->getJobId());
            (new ExecuteWorkflowAction($action->id))->setJob($job)->handle($scheduler);
            $scheduler->run($action->id, 0);
            $this->assertSame('identity_review', DB::table('workflow_runs')->where('id', $id)->value('state'));
            $this->assertSame(1, DB::table('workflow_action_results')->where('action_id', $action->id)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expiry_after_a_retry_preserves_separate_timeout_evidence(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), Carbon::now());
        $scheduler->run($action);
        $prior = DB::table('workflow_action_results')->where('action_id', $action)->first();
        Carbon::setTestNow(Carbon::parse(DB::table('workflow_actions')->where('id', $action)->value('expires_at'))->addSecond());
        try {
            $scheduler->reconcile();
            $scheduler->reconcile();
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->assertSame('retryable', DB::table('workflow_action_results')->where('id', $prior->id)->value('code'));
            $this->assertSame(1, DB::table('workflow_action_expirations')->where('action_id', $action)->count());
            $expiry = DB::table('workflow_action_expirations')->where('action_id', $action)->first();
            $this->assertSame('timeout', json_decode($expiry->document, true)['code']);
            $this->assertSame(hash('sha256', $expiry->document), $expiry->content_hash);
            $event = DB::table('workflow_events')->where('workflow_id', $id)->where('reason', 'timeout')->first();
            $this->assertSame([['ref' => 'workflow-action-expirations/'.$expiry->id, 'sha256' => $expiry->content_hash]], json_decode($event->evidence, true));
            $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
            (require database_path('migrations/2026_10_12_010001_create_workflow_action_expirations.php'))->up();
            $this->assertSame($expiry->document, DB::table('workflow_action_expirations')->where('id', $expiry->id)->value('document'));
            $this->expectException(QueryException::class);
            DB::table('workflow_action_expirations')->where('id', $expiry->id)->update(['code' => 'success']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_global_expiry_after_an_attempt_timeout_retains_two_distinct_events(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('timeout');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        $scheduler->run($action->id);
        $prior = DB::table('workflow_action_results')->where('action_id', $action->id)->first();
        $this->assertSame('pending', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        $this->assertSame(0, DB::table('workflow_action_expirations')->count());
        Carbon::setTestNow(Carbon::parse($action->expires_at)->addSecond());
        try {
            $scheduler->reconcile();
            $scheduler->reconcile();
            $this->assertSame($prior->document, DB::table('workflow_action_results')->where('id', $prior->id)->value('document'));
            $this->assertSame(1, DB::table('workflow_action_expirations')->where('action_id', $action->id)->count());
            $expiry = DB::table('workflow_action_expirations')->where('action_id', $action->id)->first();
            $this->assertSame('timeout', $expiry->code);
            $this->assertGreaterThan($prior->recorded_at, $expiry->recorded_at);
            $this->assertSame(hash('sha256', $expiry->document), $expiry->content_hash);
            $event = DB::table('workflow_events')->where('workflow_id', $id)->where('to_state', 'finalizing')->first();
            $this->assertSame([['ref' => 'workflow-action-expirations/'.$expiry->id, 'sha256' => $expiry->content_hash]], json_decode($event->evidence, true));
            $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ui_cancellation_handles_lost_target_ownership_without_changing_the_action(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        DB::table('bench_slots')->where('id', $run->slot_id)->update(['active_miner_id' => null]);
        Livewire::actingAs(User::findOrFail($run->actor_id))->test(WorkflowIndex::class)
            ->set('selectedRun', $id)->call('loadRun')->set('selectedAction', $action->id)
            ->call('cancelAction')->assertHasErrors(['selectedAction']);
        $this->assertSame('pending', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        $this->assertSame(0, DB::table('workflow_action_cancellations')->where('action_id', $action->id)->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $id)->value('outcome'));
    }

    /** @return array<string, array{string, bool, string}> */
    public static function deadlineFailures(): array
    {
        return ['cancelled before effect' => ['cancelled', true, 'cancelled'], 'timeout before effect' => ['timeout', true, 'failed'], 'cancelled with uncertainty' => ['cancelled', false, 'unknown'], 'timeout with uncertainty' => ['timeout', false, 'unknown']];
    }

    #[DataProvider('deadlineFailures')]
    public function test_expired_mutations_preserve_proven_no_effect_failures(string $code, bool $noEffect, string $state): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class($code, $noEffect) extends WorkflowExecutor
        {
            public function __construct(private string $code, private bool $noEffect) {}

            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                Carbon::setTestNow(now()->addSeconds(11));
                throw new WorkflowFailure($this->code, noEffect: $this->noEffect);
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'resume', [], (string) Str::uuid(), now());
        try {
            $scheduler->run($action);
            $this->assertSame($state, DB::table('workflow_actions')->where('id', $action)->value('state'));
            $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
            $this->assertSame($noEffect ? $code : 'unknown', $result->code);
            $this->assertSame($noEffect, json_decode($result->document, true)['result']['no_effect']);
            if (! $noEffect) {
                $this->expectException(WorkflowFailure::class);
            }
            $this->assertNotEmpty($scheduler->schedule($id, 'pause', [], (string) Str::uuid(), now()));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_third_interrupted_read_keeps_attempt_evidence_without_fabricating_expiration(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        DB::table('workflow_actions')->where('id', $action->id)->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->subSecond()]);
        $scheduler->reconcile();
        $scheduler->reconcile();
        $this->assertTrue(Carbon::parse($action->expires_at)->greaterThan(now()));
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        $this->assertSame(0, DB::table('workflow_action_expirations')->where('action_id', $action->id)->count());
        $result = DB::table('workflow_action_results')->where('action_id', $action->id)->first();
        $this->assertSame('interrupted', $result->code);
        $this->assertSame('interrupted', json_decode($result->document, true)['code']);
        $this->assertSame(hash('sha256', $result->document), $result->content_hash);
        $event = DB::table('workflow_events')->where('workflow_id', $id)->where('reason', 'timeout')->first();
        $this->assertSame([['ref' => 'workflow-action-results/'.$result->id, 'sha256' => $result->content_hash]], json_decode($event->evidence, true));
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
    }

    public function test_cancellation_after_a_retry_retains_the_actor_and_prior_attempt(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), Carbon::now());
        $scheduler->run($action);
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        $scheduler->cancel($actor, $action);
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('workflow_action_cancellations'));
        $this->assertSame($actor->getKey(), DB::table('workflow_action_cancellations')->where('action_id', $action)->value('actor_id'));
        $this->assertSame('retryable', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
    }

    public function test_cancelling_a_running_mutation_records_unknown_attempt_evidence(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'pause', [], (string) Str::uuid(), now());
        DB::table('workflow_actions')->where('id', $action)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        $scheduler->cancel($actor, $action);
        $this->assertSame('unknown', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $result = DB::table('workflow_action_results')->where('action_id', $action)->first();
        $this->assertSame('unknown', $result->code);
        $this->assertSame('unknown', json_decode($result->document, true)['code']);
        $this->assertSame($actor->getKey(), json_decode($result->document, true)['result']['actor_id']);
        $this->assertSame($actor->getKey(), DB::table('workflow_action_cancellations')->where('action_id', $action)->value('actor_id'));
        $this->expectException(WorkflowFailure::class);
        $scheduler->schedule($id, 'resume', [], (string) Str::uuid(), now());
    }

    public function test_lease_rejection_between_attempts_preserves_the_prior_result_and_terminal_diagnosis(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        $scheduler->run($action->id);
        $prior = DB::table('workflow_action_results')->where('action_id', $action->id)->first();
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        DB::table('bench_slots')->where('id', $run->slot_id)->update(['active_miner_id' => null]);
        Carbon::setTestNow(now()->addSeconds(3));
        try {
            $scheduler->run($action->id);
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
            $this->assertSame(1, DB::table('workflow_actions')->where('id', $action->id)->value('attempts'));
            $this->assertSame($prior->document, DB::table('workflow_action_results')->where('id', $prior->id)->value('document'));
            $rejected = DB::table('workflow_action_rejections')->where('action_id', $action->id)->first();
            $this->assertSame('identity_conflict', $rejected->code);
            $this->assertSame('slot_mismatch', json_decode($rejected->document, true)['result']['lease_reason']);
            $this->assertSame(hash('sha256', $rejected->document), $rejected->content_hash);
            DB::table('bench_slots')->where('id', $run->slot_id)->update(['active_miner_id' => $run->miner_id]);
            $scheduler->reconcile();
            $scheduler->reconcile();
            $this->assertSame(1, DB::table('workflow_action_rejections')->where('action_id', $action->id)->count());
            $event = DB::table('workflow_events')->where('workflow_id', $id)->where('to_state', 'finalizing')->first();
            $this->assertSame('identity_conflict', $event->reason);
            $this->assertSame([['ref' => 'workflow-action-rejections/'.$rejected->id, 'sha256' => $rejected->content_hash]], json_decode($event->evidence, true));
            (require database_path('migrations/2026_10_12_010002_create_workflow_action_rejections.php'))->up();
            $this->assertSame($rejected->document, DB::table('workflow_action_rejections')->where('id', $rejected->id)->value('document'));
            $this->expectException(QueryException::class);
            DB::table('workflow_action_rejections')->where('id', $rejected->id)->update(['code' => 'success']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_serialized_pending_delivery_releases_within_its_original_window(): void
    {
        $id = $this->workflow();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $scheduler = app(WorkflowScheduler::class);
        $sibling = $scheduler->schedule($id, 'read', [], (string) Str::uuid(), Carbon::now());
        DB::table('workflow_actions')->where('id', $sibling)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        DB::table('jobs')->where('payload->workflow_action_id', $sibling)->update(['reserved_at' => now()->getTimestamp()]);
        $pending = $scheduler->schedule($id, 'read', [], (string) Str::uuid(), Carbon::now());
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                return ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null];
            }
        });
        Carbon::setTestNow(now()->addSecond());
        try {
            $job = Queue::connection()->pop();
            $this->assertNotNull($job);
            $this->assertSame(Carbon::parse(DB::table('workflow_actions')->where('id', $pending)->value('expires_at'))->getTimestamp(), $job->retryUntil());
            (new ExecuteWorkflowAction($pending))->setJob($job)->handle($scheduler);
            $this->assertTrue($job->isReleased());
            $this->assertSame(0, DB::table('workflow_actions')->where('id', $pending)->value('attempts'));
            DB::table('workflow_actions')->where('id', $sibling)->update(['state' => 'completed', 'attempt_token' => null]);
            Carbon::setTestNow(now()->addSeconds(3));
            $next = Queue::connection()->pop();
            $this->assertNotNull($next);
            (new ExecuteWorkflowAction($pending))->setJob($next)->handle($scheduler);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $pending)->value('state'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_version_stale_stateless_result_cannot_record_success(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                app(Workflows::class)->abort(User::findOrFail($run->actor_id), $run->id, $run->version, (string) Str::uuid());

                return ['state' => null, 'reason' => 'stage_verified', 'outcome' => null, 'safety_state' => null];
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'read', [], (string) Str::uuid(), Carbon::now());
        $scheduler->run($action);
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('stale', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
    }

    public function test_an_unproven_cancelled_mutation_retains_uncertainty(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('cancelled');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'resume', [], (string) Str::uuid(), Carbon::now());
        $scheduler->run($action);
        $this->assertSame('unknown', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->expectException(WorkflowFailure::class);
        $scheduler->schedule($id, 'resume', [], (string) Str::uuid(), Carbon::now());
    }

    public function test_identity_review_records_blocked_when_the_frozen_decision_changes(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $intake = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), Carbon::now());
        $scheduler->run($intake);
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        app(MinerIdentity::class)->match($actor, $this->observation($actor, [], '192.0.2.2'));
        $review = $scheduler->schedule($id, 'review_identity', [], (string) Str::uuid(), Carbon::now());
        $scheduler->run($review);
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $id)->value('safety_state'));
    }

    public function test_an_expired_pending_delivery_records_timeout_once_and_does_not_redispatch(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->first();
        Queue::fake();
        Carbon::setTestNow(now()->addSeconds(WorkflowAction::WINDOW_SECONDS + 1));
        try {
            $scheduler->reconcile();
            $scheduler->reconcile();
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
            $this->assertSame(1, DB::table('workflow_action_results')->where('action_id', $action->id)->count());
            $this->assertSame('timeout', DB::table('workflow_action_results')->where('action_id', $action->id)->value('code'));
            $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
            $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
            $this->assertSame('pending', DB::table('workflow_runs')->where('id', $id)->value('safety_state'));
            $this->assertSame(1, DB::table('terminal_safety_requests')->where('workflow_id', $id)->count());
            Queue::assertNotPushed(ExecuteWorkflowAction::class);
            Queue::assertPushed(VerifyTerminalSafety::class, fn ($job) => $job->workflowId === $id && $job->expectedAttempt === 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_identity_review_rechecks_its_frozen_decision_at_completion(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $scheduler->run(DB::table('workflow_actions')->where('operation', 'intake')->value('id'));
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        $candidate = $this->observation($actor, [], '192.0.2.2');
        $this->app->instance(WorkflowExecutor::class, new class($candidate) extends WorkflowExecutor
        {
            public function __construct(private string $candidate) {}

            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                $result = parent::execute($action, $run, $remainingMs, $cancelled);
                app(MinerIdentity::class)->match(User::findOrFail($run->actor_id), $this->candidate);

                return $result;
            }
        });
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->where('operation', 'review_identity')->value('id');
        $scheduler->run($action);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('identity_conflict', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
    }

    public function test_an_aged_required_action_can_be_cancelled_with_safe_renewed_ownership(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->value('id');
        $actor = User::findOrFail(DB::table('workflow_runs')->where('id', $id)->value('actor_id'));
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $scheduler->cancel($actor, $action);
            $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->assertSame($actor->getKey(), DB::table('workflow_action_cancellations')->where('action_id', $action)->value('actor_id'));
            $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_post_claim_identity_conflict_remains_recoverable_after_resolution(): void
    {
        $id = $this->workflow();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        $scheduler->run(DB::table('workflow_actions')->where('operation', 'intake')->value('id'));
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $actor = User::findOrFail($run->actor_id);
        $candidate = $this->observation($actor, ['serial_number' => 'synthetic-replacement', 'controller_id' => 'synthetic-replacement-controller']);
        $state = new \stdClass;
        $this->app->instance(WorkflowExecutor::class, new class($candidate, $state) extends WorkflowExecutor
        {
            public function __construct(private string $candidate, private \stdClass $state) {}

            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                $this->state->decision = app(MinerIdentity::class)->match(User::findOrFail($run->actor_id), $this->candidate);

                return parent::execute($action, $run, $remainingMs, $cancelled);
            }
        });
        $scheduler->reconcile();
        $action = DB::table('workflow_actions')->where('operation', 'review_identity')->value('id');
        $scheduler->run($action);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
        $this->assertSame('identity_conflict', DB::table('workflow_action_results')->where('action_id', $action)->value('code'));
        app(MinerIdentity::class)->resolve($actor, $state->decision['id'], $run->miner_id, 'Synthetic reviewed replacement', 'replacement');
        $scheduler->reconcile();
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $id)->value('state'));
    }

    public function test_exhausted_initial_reads_finalize_blocked_without_extending_the_original_window(): void
    {
        $id = $this->workflow();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable');
            }
        });
        $scheduler = app(WorkflowScheduler::class);
        $action = $scheduler->schedule($id, 'intake', [], (string) Str::uuid(), Carbon::now());
        $expires = DB::table('workflow_actions')->where('id', $action)->value('expires_at');
        try {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $scheduler->run($action);
                Carbon::setTestNow(now()->addSeconds(3));
            }
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->assertSame(3, DB::table('workflow_action_results')->where('action_id', $action)->count());
            $this->assertSame($expires, DB::table('workflow_actions')->where('id', $action)->value('expires_at'));
            $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
            $this->assertSame('pending', DB::table('workflow_runs')->where('id', $id)->value('safety_state'));
        } finally {
            Carbon::setTestNow();
        }
    }
}
