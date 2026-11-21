<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\MinerIdentity;
use App\Application\TerminalSafety;
use App\Application\WorkflowExecutor;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\Client;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayMutations;
use App\Jobs\VerifyTerminalSafety;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class TerminalSafetyTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    private QueueManager $realQueue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->realQueue = app('queue');
        Queue::fake();
    }

    /** @return array<string, mixed> */
    private function terminal(string $outcome = 'ABORTED', string $reason = 'terminal_fault'): array
    {
        $target = $this->workflowTarget();
        $target['run'] = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $workflows = app(Workflows::class);
        $version = 1;
        if ($outcome === 'PASS') {
            foreach (['identity_review', 'ready', 'firmware_planning', 'configuring', 'resuming', 'stabilizing', 'testing', 'evaluation'] as $stage) {
                $workflows->advance($target['run'], $version++, $stage, 'stage_verified', (string) Str::uuid(), [['ref' => 'synthetic/test', 'sha256' => hash('sha256', 'synthetic')]], null, (string) Str::uuid());
            }
        }
        if ($outcome === 'ABORTED') {
            $workflows->abort($target['actor'], $target['run'], $version, (string) Str::uuid());
        } else {
            $workflows->advance($target['run'], $version, 'finalizing', $reason, (string) Str::uuid(), [['ref' => 'synthetic/result', 'sha256' => hash('sha256', 'synthetic')]], $outcome, (string) Str::uuid());
        }

        return $target;
    }

    /** @return array<string, array{string, string}> */
    public static function outcomes(): array
    {
        return ['pass' => ['PASS', 'stage_verified'], 'fail' => ['FAIL', 'terminal_fault'], 'blocked' => ['BLOCKED', 'identity_conflict'], 'abort' => ['ABORTED', 'operator_abort'], 'contaminated' => ['CONTAMINATED', 'continuity_lost'], 'timeout' => ['BLOCKED', 'timeout'], 'internal error' => ['BLOCKED', 'internal_error']];
    }

    #[DataProvider('outcomes')]
    public function test_every_terminal_path_dispatches_and_verifies_an_independent_pause(string $outcome, string $reason): void
    {
        $target = $this->terminal($outcome, $reason);
        $resultAt = DB::table('workflow_runs')->where('id', $target['run'])->value('result_at');
        Queue::assertPushed(VerifyTerminalSafety::class);
        $service = app(TerminalSafety::class);
        $service->request($target['run']);
        $service->request($target['run']);
        $this->assertSame(1, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->count());
        $service->run($target['run']);
        $service->run($target['run']);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('complete', $run->state);
        $this->assertSame($outcome, $run->outcome);
        $this->assertSame($resultAt, $run->result_at);
        $this->assertSame('verified_stopped', $run->safety_state);
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        $event = DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('state', 'verified_stopped')->first();
        $this->assertSame(hash('sha256', $event->document), $event->content_hash);
        $evidence = json_decode($event->document, true);
        $this->assertSame(0, $evidence['reading']['power_w']);
    }

    public function test_acknowledgement_without_stopping_requires_attention_and_never_replays_the_mutation(): void
    {
        $target = $this->terminal();
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            public function mutate(\stdClass $manifest, array $payload, \Closure $cancelled, int $deadlineMs): array
            {
                return ['acknowledged' => true, 'manifest_id' => $manifest->id, 'action' => 'pause', 'adapter_version' => self::VERSION];
            }
        });
        $service = app(TerminalSafety::class);
        $service->run($target['run']);
        $service->reconcile();
        $service->run($target['run']);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('ABORTED', $run->outcome);
        $this->assertSame('safety_attention', $run->state);
        $this->assertSame('attention_required', $run->safety_state);
        $this->assertNull($run->completed_at);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('unresolved_outcome');
        $service->retry($target['actor'], $target['run'], 'Synthetic unknown-outcome retry must be rejected');
    }

    public function test_generic_stage_evidence_cannot_bypass_the_registered_safety_attempt(): void
    {
        $target = $this->terminal();
        $workflows = app(Workflows::class);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $workflows->advance($run->id, $run->version, 'final_pause', 'stage_ready', (string) Str::uuid(), [], null, (string) Str::uuid());
        try {
            $workflows->advance($run->id, $run->version + 1, 'verifying_stopped', 'stage_verified', (string) Str::uuid(), [['ref' => 'synthetic/stop.json', 'sha256' => hash('sha256', 'synthetic stopped')]], null, (string) Str::uuid());
            $this->fail('Generic stage evidence bypassed independent safety verification.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_transition', $failure->getMessage());
        }
        $this->assertNull(DB::table('workflow_runs')->where('id', $run->id)->value('completed_at'));
        $this->assertSame('pending', DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('state'));
        app(TerminalSafety::class)->run($run->id);
        app(TerminalSafety::class)->reconcile();
        $this->assertSame('verified_stopped', DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('state'));
        $this->assertSame('complete', DB::table('workflow_runs')->where('id', $run->id)->value('state'));
    }

    /** @return array<string, array{string}> */
    public static function changedCompletionGuards(): array
    {
        return ['controller replacement' => ['identity'], 'authorization revoked' => ['authorization'], 'firmware family changed' => ['firmware_family'], 'firmware version changed' => ['firmware_version']];
    }

    #[DataProvider('changedCompletionGuards')]
    public function test_completion_rechecks_the_target_and_authorization_under_its_commit_lock(string $change): void
    {
        $target = $this->terminal();
        $resultAt = DB::table('workflow_runs')->where('id', $target['run'])->value('result_at');
        $changed = function () use ($target, $change): void {
            if ($change === 'authorization') {
                Gate::define('replay-mutation', fn () => false);
            } elseif (in_array($change, ['firmware_family', 'firmware_version'], true)) {
                $firmware = ['firmware_family' => 'vnish', 'firmware_version' => 'synthetic-1.0'];
                $firmware[$change] = $change === 'firmware_family' ? 'luxos' : 'synthetic-2.0';
                app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], $firmware));
            } else {
                $decision = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['serial_number' => 'synthetic-replacement', 'controller_id' => 'synthetic-replacement-controller']));
                app(MinerIdentity::class)->resolve($target['actor'], $decision['id'], $target['miner'], 'Synthetic controller replacement before safety commit', 'replacement');
            }
        };
        $this->app->instance(WorkflowLeases::class, new class($target['run'], $changed) extends WorkflowLeases
        {
            private bool $changed = false;

            public function __construct(private string $workflowId, private \Closure $change) {}

            public function run(string $claimId, int $macFence, int $slotFence, \Closure $stage, bool $allowPostStageLoss = false): mixed
            {
                $result = parent::run($claimId, $macFence, $slotFence, $stage, $allowPostStageLoss);
                if (! $this->changed && DB::table('target_read_artifacts')->where('workflow_id', $this->workflowId)->where('operation', 'stop_metrics')->exists()) {
                    $this->changed = true;
                    ($this->change)();
                }

                return $result;
            }
        });
        app(TerminalSafety::class)->run($target['run']);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('attention_required', $run->safety_state);
        $this->assertSame('ABORTED', $run->outcome);
        $this->assertSame($resultAt, $run->result_at);
        $this->assertNull($run->completed_at);
        $this->assertSame(0, DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('state', 'verified_stopped')->count());
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
    }

    public function test_reconciliation_expires_pending_safety_without_a_queue_worker_or_new_mutation(): void
    {
        $target = $this->terminal();
        Carbon::setTestNow(now()->addSeconds(121));
        try {
            $service = app(TerminalSafety::class);
            $service->reconcile();
            $service->reconcile();
            $service->run($target['run'], 0);
            $this->assertSame('attention_required', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
            $this->assertSame('safety_attention', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
            $this->assertSame(0, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
            $this->assertSame(1, DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('reason', 'timeout')->count());
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_runtime_pause_with_nonzero_power_does_not_complete_the_workflow(): void
    {
        $target = $this->terminal();
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            public function stopEvidence(string $runId, \Closure $cancelled, int $deadlineMs): array
            {
                return array_replace(parent::stopEvidence($runId, $cancelled, $deadlineMs), ['power_w' => 80]);
            }
        });
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('attention_required', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    public function test_target_substitution_never_sends_a_pause(): void
    {
        $target = $this->terminal();
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['mac_address'] = '020000000002';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('attention_required', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
    }

    /** @return array<string, array{string}> */
    public static function lostCancellationAuthority(): array
    {
        return ['replaced token' => ['token'], 'cleared token' => ['cleared'], 'changed workflow' => ['version'], 'expired deadline' => ['deadline'], 'deadline during read' => ['read_deadline']];
    }

    #[DataProvider('lostCancellationAuthority')]
    public function test_safety_cancellation_rechecks_authority_and_deadline_before_pause(string $loss): void
    {
        Carbon::setTestNow(now());
        try {
            $target = $this->terminal();
            $targets = new class($target['run'], $loss) extends ExactTargets
            {
                public ?bool $before = null;

                public ?bool $after = null;

                public function __construct(private string $workflowId, private string $loss) {}

                public function execute(string $id, ?\Closure $cancelled = null, ?int $deadlineMs = null, bool $fresh = false, ?string $jobId = null): array
                {
                    $this->before = $cancelled();
                    if ($this->loss === 'version') {
                        DB::table('workflow_runs')->where('id', $this->workflowId)->increment('version');
                    } elseif ($this->loss === 'deadline') {
                        Carbon::setTestNow(now()->addSeconds(11));
                    } elseif ($this->loss === 'read_deadline') {
                        $delayed = false;
                        DB::listen(function ($query) use (&$delayed): void {
                            if (! $delayed && str_contains($query->sql, 'terminal_safety_requests')) {
                                $delayed = true;
                                Carbon::setTestNow(now()->addSeconds(11));
                            }
                        });
                    } else {
                        DB::table('terminal_safety_requests')->where('workflow_id', $this->workflowId)->update(['attempt_token' => $this->loss === 'cleared' ? null : (string) Str::uuid()]);
                    }
                    $this->after = $cancelled();

                    return parent::execute($id, $cancelled, $deadlineMs, $fresh, $jobId);
                }
            };
            $this->app->instance(ExactTargets::class, $targets);
            app(TerminalSafety::class)->run($target['run']);
            $this->assertFalse($targets->before);
            $this->assertTrue($targets->after);
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $this->assertSame('ABORTED', $run->outcome);
            $this->assertNull($run->completed_at);
            $this->assertNotSame('verified_stopped', $run->safety_state);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_expired_ownership_never_sends_a_pause(): void
    {
        $target = $this->terminal();
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            app(TerminalSafety::class)->run($target['run']);
            $this->assertSame('attention_required', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_missing_queue_work_is_rebuilt_without_report_or_print_progress(): void
    {
        $target = $this->terminal();
        $this->app->instance(WorkflowExecutor::class, new class extends WorkflowExecutor
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                throw new \RuntimeException('Synthetic report and printer failure');
            }
        });
        app(TerminalSafety::class)->reconcile();
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    public function test_a_known_no_effect_transport_failure_can_retry_with_a_new_signed_plan(): void
    {
        $target = $this->terminal();
        $this->app->instance(ReplayMutations::class, new class extends ReplayMutations
        {
            private bool $failed = false;

            public function client(string $runId, \Closure $cancelled): Client
            {
                if (! $this->failed) {
                    $this->failed = true;
                    throw new Failure('transport_error');
                }

                return parent::client($runId, $cancelled);
            }
        });
        $service = app(TerminalSafety::class);
        $service->run($target['run']);
        $this->assertSame('pending', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        Carbon::setTestNow(now()->addSeconds(3));
        try {
            $service->run($target['run']);
            $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
            $this->assertSame(2, DB::table('replay_mutation_effects')->count());
            $this->assertSame(2, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
        } finally {
            Carbon::setTestNow();
        }
    }

    /** @return array<string, array{int}> */
    public static function previousWriteAttempts(): array
    {
        return ['first write available' => [0], 'last write available' => [2]];
    }

    #[DataProvider('previousWriteAttempts')]
    public function test_repeated_unplanned_interruptions_preserve_the_remaining_write_budget(int $previousWrites): void
    {
        Carbon::setTestNow(now());
        try {
            $target = $this->terminal();
            DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->update(['attempts' => $previousWrites]);
            $original = DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $service = app(TerminalSafety::class);
            for ($interruption = 0; $interruption < 3; $interruption++) {
                $token = (string) Str::uuid();
                DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->update(['state' => 'running', 'attempts' => $previousWrites + 1, 'attempt_token' => $token, 'workflow_version' => $run->version, 'deadline_at' => now()->addSeconds(10)]);
                Carbon::setTestNow(now()->addSeconds(11));
                $service->reconcile();
                $service->reconcile();
                $request = DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->first();
                $this->assertSame('pending', $request->state);
                $this->assertSame($previousWrites, $request->attempts);
                $this->assertSame($original->attempt_limit, $request->attempt_limit);
                $this->assertSame($original->expires_at, $request->expires_at);
                $this->assertNull($request->attempt_token);
                $this->assertNull($request->manifest_id);
                $event = DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('attempt_token', $token)->where('reason', 'worker_recovery')->sole();
                $this->assertSame($previousWrites + 1, $event->attempt);
                $this->assertSame($token, $service->document($event)['attempt_token']);
            }
            $this->assertSame(3, DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('reason', 'worker_recovery')->count());
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            $service->run($run->id, $previousWrites + 1);
            $this->assertSame('pending', DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('state'));
            $service->run($run->id, $previousWrites);
            $service->run($run->id, $previousWrites);
            $finished = DB::table('workflow_runs')->where('id', $run->id)->first();
            $this->assertSame('verified_stopped', $finished->safety_state);
            $this->assertSame('complete', $finished->state);
            $this->assertSame($run->outcome, $finished->outcome);
            $this->assertSame($run->result_at, $finished->result_at);
            $this->assertSame($previousWrites + 1, DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('attempts'));
            $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_an_unplanned_recovery_cannot_extend_the_request_expiry(): void
    {
        $target = $this->terminal();
        DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'deadline_at' => now()->subSecond(), 'expires_at' => now()->subSecond()]);
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $service->run($target['run']);
        $request = DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->first();
        $this->assertSame('attention_required', $request->state);
        $this->assertSame(2, $request->attempts);
        $this->assertSame('timeout', DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('state', 'attention_required')->value('reason'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('completed_at'));
    }

    public function test_a_linked_unclaimed_plan_keeps_its_reserved_write_attempt(): void
    {
        $target = $this->terminal();
        $manifest = $this->interruptedPause($target, 3);
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $this->assertSame(3, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
        $service->run($target['run'], 3);
        $this->assertSame('attention_required', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertFalse(DB::table('target_attempts')->where('manifest_id', $manifest)->exists());
    }

    /** @return array<string, array{bool}> */
    public static function unlinkedPlanWindows(): array
    {
        return ['before plan' => [false], 'after plan before link' => [true]];
    }

    #[DataProvider('unlinkedPlanWindows')]
    public function test_a_recovered_unlinked_claim_cannot_send_a_stale_pause(bool $planCommitted): void
    {
        $target = $this->terminal();
        $targets = new class($planCommitted) extends ExactTargets
        {
            public ?string $manifest = null;

            public function __construct(private bool $planCommitted) {}

            public function plan(User $actor, string $runId, string $action, array $payload, string $key, ?array $destination = null): string
            {
                if ($this->planCommitted) {
                    $this->manifest = parent::plan($actor, $runId, $action, $payload, $key, $destination);
                }
                Carbon::setTestNow(now()->addSeconds(11));
                app(TerminalSafety::class)->reconcile();

                return $this->manifest ??= parent::plan($actor, $runId, $action, $payload, $key, $destination);
            }
        };
        $this->app->instance(ExactTargets::class, $targets);
        try {
            $service = app(TerminalSafety::class);
            $service->run($target['run'], 0);
            $request = DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->first();
            $this->assertSame('pending', $request->state);
            $this->assertSame(0, $request->attempts);
            $this->assertNull($request->manifest_id);
            $this->assertNull($request->attempt_token);
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            $this->assertSame('cancelled', DB::table('target_attempts')->where('manifest_id', $targets->manifest)->value('code'));
            $this->app->forgetInstance(ExactTargets::class);
            $service->run($target['run'], 0);
            $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
            $this->assertSame(1, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
            $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    /** @param array<string, mixed> $target */
    private function interruptedPause(array $target, int $attempts): string
    {
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(Workflows::class)->advance($run->id, $run->version, 'final_pause', 'stage_ready', (string) Str::uuid(), [], null, (string) Str::uuid());
        $manifest = app(ExactTargets::class)->plan($target['actor'], $run->id, 'pause', [], (string) Str::uuid());
        DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->update(['state' => 'running', 'attempts' => $attempts, 'attempt_token' => (string) Str::uuid(), 'manifest_id' => $manifest, 'workflow_version' => $run->version + 1, 'deadline_at' => now()->subSecond()]);

        return $manifest;
    }

    /** @return array<string, array{string}> */
    public static function noEffectCodes(): array
    {
        return ['transport' => ['transport_error'], 'timeout' => ['timeout'], 'busy' => ['busy']];
    }

    #[DataProvider('noEffectCodes')]
    public function test_restart_after_a_persisted_no_effect_result_restores_a_bounded_retry(string $code): void
    {
        $target = $this->terminal();
        $manifest = $this->interruptedPause($target, 1);
        $this->app->instance(ReplayMutations::class, new class($code) extends ReplayMutations
        {
            public function __construct(private string $code) {}

            public function client(string $runId, \Closure $cancelled): Client
            {
                if ($this->code === 'busy') {
                    throw new WorkflowFailure('busy', noEffect: true);
                }
                throw new Failure($this->code);
            }
        });
        $this->assertSame(['state' => 'blocked', 'code' => $code, 'manifest_id' => $manifest], app(ExactTargets::class)->execute($manifest));
        $this->app->forgetInstance(ReplayMutations::class);
        $original = DB::table('target_attempts')->where('manifest_id', $manifest)->first();
        $resultAt = DB::table('workflow_runs')->where('id', $target['run'])->value('result_at');
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $request = DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->first();
        $this->assertSame('pending', $request->state);
        $this->assertSame(1, $request->attempts);
        $this->assertNull($request->manifest_id);
        $this->assertNull($request->attempt_token);
        $this->assertTrue(Carbon::parse($request->due_at)->greaterThan(now()));
        $event = DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('reason', $code)->first();
        $this->assertTrue($service->document($event)['no_effect']);
        $this->assertSame($manifest, $event->manifest_id);
        $service->run($target['run'], 1);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        Carbon::setTestNow(now()->addSeconds(3));
        try {
            $service->run($target['run'], 0);
            $this->assertSame(1, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
            $service->run($target['run'], 1);
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $this->assertSame('complete', $run->state);
            $this->assertSame('ABORTED', $run->outcome);
            $this->assertSame($resultAt, $run->result_at);
            $this->assertSame(2, DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('attempts'));
            $this->assertSame(2, DB::table('replay_mutation_effects')->count());
            $this->assertNotSame($manifest, DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('manifest_id'));
            $this->assertEquals($original, DB::table('target_attempts')->where('manifest_id', $manifest)->first());
        } finally {
            Carbon::setTestNow();
        }
    }

    /** @return array<string, array{int, int}> */
    public static function exhaustedRecoveryBudgets(): array
    {
        return ['write limit' => [3, 120], 'insufficient retry time' => [1, 2], 'expired' => [1, 0]];
    }

    #[DataProvider('exhaustedRecoveryBudgets')]
    public function test_persisted_no_effect_recovery_preserves_its_attempt_and_time_limits(int $attempts, int $secondsLeft): void
    {
        $target = $this->terminal();
        $manifest = $this->interruptedPause($target, $attempts);
        DB::table('target_attempts')->insert(['manifest_id' => $manifest, 'state' => 'blocked', 'code' => 'transport_error', 'job_id' => (string) Str::uuid(), 'started_at' => now(), 'deadline_at' => now(), 'finished_at' => now()]);
        DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->update(['expires_at' => now()->addSeconds($secondsLeft)]);
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $service->run($target['run']);
        $this->assertSame('attention_required', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
        $this->assertSame($attempts, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('completed_at'));
    }

    /** @return array<string, array{string}> */
    public static function unresolvedAttempts(): array
    {
        return ['running' => ['running'], 'unknown' => ['unknown']];
    }

    #[DataProvider('unresolvedAttempts')]
    public function test_interrupted_unresolved_attempts_never_gain_fresh_write_authority(string $state): void
    {
        $target = $this->terminal();
        $manifest = $this->interruptedPause($target, 1);
        DB::table('target_attempts')->insert(['manifest_id' => $manifest, 'state' => $state, 'code' => 'timeout', 'job_id' => (string) Str::uuid(), 'started_at' => now(), 'deadline_at' => now()->subSecond()]);
        $original = DB::table('target_attempts')->where('manifest_id', $manifest)->first();
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $service->run($target['run']);
        $this->assertSame('attention_required', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->assertEquals($original, DB::table('target_attempts')->where('manifest_id', $manifest)->first());
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('unresolved_outcome');
        $service->retry($target['actor'], $target['run'], 'Unresolved synthetic attempts cannot authorize a new pause');
    }

    /** @return array<string, array{int, int}> */
    public static function committedPauseAttempts(): array
    {
        return ['first attempt' => [1, 120], 'last attempt' => [3, 120], 'near expiry' => [3, 5]];
    }

    #[DataProvider('committedPauseAttempts')]
    public function test_restart_after_committed_pause_collects_new_readback_without_a_second_mutation(int $attempts, int $secondsLeft): void
    {
        $target = $this->terminal();
        $manifest = $this->interruptedPause($target, $attempts);
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->update(['expires_at' => now()->addSeconds($secondsLeft)]);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $original = DB::table('target_attempts')->where('manifest_id', $manifest)->first();
        $oldToken = DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('attempt_token');
        $beforeRead = now()->getTimestampMs();
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $service->run($run->id, $attempts);
        $service->run($run->id, $attempts);
        $finished = DB::table('workflow_runs')->where('id', $run->id)->first();
        $this->assertSame('verified_stopped', $finished->safety_state);
        $this->assertSame('complete', $finished->state);
        $this->assertSame($run->result_at, $finished->result_at);
        $this->assertSame($run->outcome, $finished->outcome);
        $this->assertSame($attempts, DB::table('terminal_safety_requests')->where('workflow_id', $run->id)->value('attempts'));
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        $this->assertSame(1, DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('reason', 'worker_recovery')->count());
        $started = DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('reason', 'attempt_started')->first();
        $this->assertNotSame($oldToken, $started->attempt_token);
        $startedProof = $service->document($started);
        $this->assertTrue($startedProof['read_only']);
        $this->assertLessThanOrEqual($startedProof['expires_at_ms'], $startedProof['deadline_at_ms']);
        $event = DB::table('terminal_safety_events')->where('workflow_id', $run->id)->where('state', 'verified_stopped')->first();
        $proof = $service->document($event);
        $this->assertGreaterThanOrEqual($beforeRead, $proof['reading']['observed_at_ms']);
        $this->assertCount(3, array_unique(array_column($proof['reading']['read_refs'], 'ref')));
        $this->assertEquals($original, DB::table('target_attempts')->where('manifest_id', $manifest)->first());
    }

    public function test_verified_pause_recovery_still_expires_before_readback(): void
    {
        $target = $this->terminal();
        $manifest = $this->interruptedPause($target, 3);
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->update(['expires_at' => now()->subSecond()]);
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $service->run($target['run'], 3);
        $this->assertSame('attention_required', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
        $this->assertSame(3, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
        $this->assertSame(0, DB::table('target_read_artifacts')->where('workflow_id', $target['run'])->where('operation', 'stop_metrics')->count());
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('completed_at'));
    }

    public function test_a_reviewed_operator_can_retry_known_failure_and_evidence_is_immutable(): void
    {
        $target = $this->terminal();
        Gate::define('replay-mutation', fn () => false);
        $service = app(TerminalSafety::class);
        $service->run($target['run']);
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        Gate::define('replay-mutation', fn () => true);
        $service->retry($target['actor'], $target['run'], 'Synthetic authorization restored after review');
        $retry = DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->where('reason', 'operator_retry')->first();
        $retryDocument = $service->document($retry);
        $this->assertSame('operator_retry', $retryDocument['reason']);
        $this->assertSame('Synthetic authorization restored after review', $retryDocument['operator_reason']);
        $service->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
        $this->assertSame(2, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
        $event = DB::table('terminal_safety_events')->where('workflow_id', $target['run'])->orderByDesc('sequence')->first();
        $this->expectException(QueryException::class);
        DB::table('terminal_safety_events')->where('id', $event->id)->update(['reason' => 'replaced']);
    }

    public function test_operator_retry_refreshes_nearly_expired_ownership_before_queue_delay(): void
    {
        Carbon::setTestNow(now()->startOfSecond());
        try {
            $target = $this->terminal();
            $service = app(TerminalSafety::class);
            Gate::define('replay-mutation', fn () => false);
            $service->run($target['run']);
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $this->assertSame('attention_required', $run->safety_state);
            $claim = DB::table('workflow_lease_claims')->where('id', $run->lease_claim_id)->first();
            Carbon::setTestNow(Carbon::parse($claim->expires_at)->subSecond());
            Gate::define('replay-mutation', fn () => true);
            $service->retry($target['actor'], $target['run'], 'Synthetic retry with renewed ownership');
            $renewed = DB::table('workflow_lease_claims')->where('id', $claim->id)->first();
            $leases = DB::table('workflow_leases')->where('claim_id', $claim->id)->pluck('expires_at')->all();
            $expiresAt = now()->addSeconds(60);
            $this->assertSame(1, DB::table('replay_mutation_effects')->count());
            Carbon::setTestNow(now()->addSeconds(2));
            $service->run($target['run']);
            $finished = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $this->assertSame('verified_stopped', $finished->safety_state);
            $this->assertSame('complete', $finished->state);
            $this->assertSame($run->outcome, $finished->outcome);
            $this->assertSame($run->result_at, $finished->result_at);
            $this->assertSame($claim->id, $finished->lease_claim_id);
            $this->assertSame($claim->mac_fence, $finished->mac_fence);
            $this->assertSame($claim->slot_fence, $finished->slot_fence);
            $this->assertTrue(Carbon::parse($renewed->expires_at)->equalTo($expiresAt));
            $this->assertSame([$renewed->expires_at, $renewed->expires_at], $leases);
            $this->assertSame(2, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
            $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_reconciliation_rebuilds_lost_queue_hints_without_duplicate_jobs(): void
    {
        $target = $this->terminal();
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $service = app(TerminalSafety::class);
        $service->reconcile();
        $service->reconcile();
        $this->assertSame(1, DB::table('jobs')->where('payload->terminal_safety_id', $target['run'])->count());
        DB::table('jobs')->delete();
        $service->reconcile();
        $this->assertSame(1, DB::table('jobs')->where('payload->terminal_safety_id', $target['run'])->count());
        $service->run($target['run'], 0);
        $service->run($target['run'], 0);
        $this->assertSame(1, DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('attempts'));
        $this->assertSame(2, DB::table('replay_mutation_effects')->count());
    }

    public function test_failed_report_and_printer_actions_do_not_gate_safety_dispatch(): void
    {
        $target = $this->terminal();
        $scheduler = app(WorkflowScheduler::class);
        foreach (['report', 'print_submit', 'print_check'] as $operation) {
            $action = $scheduler->schedule($target['run'], $operation, [], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $action)->update(['state' => $operation === 'print_submit' ? 'unknown' : 'failed']);
        }
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }
}
