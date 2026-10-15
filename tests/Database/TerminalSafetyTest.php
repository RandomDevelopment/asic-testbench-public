<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\TerminalSafety;
use App\Application\Workflows;
use App\Infrastructure\MinerAgent\ReplayMutations;
use App\Jobs\VerifyTerminalSafety;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class TerminalSafetyTest extends TestCase
{
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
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

    public function test_target_substitution_and_expired_ownership_never_send_a_pause(): void
    {
        $target = $this->terminal();
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['mac_address'] = '020000000002';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('attention_required', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $other = $this->terminal();
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            app(TerminalSafety::class)->run($other['run']);
            $this->assertSame('attention_required', DB::table('workflow_runs')->where('id', $other['run'])->value('safety_state'));
            $this->assertSame(2, DB::table('replay_mutation_effects')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_missing_queue_work_is_rebuilt_without_report_or_print_progress(): void
    {
        $target = $this->terminal();
        $this->app->instance(\App\Application\WorkflowExecutor::class, new class extends \App\Application\WorkflowExecutor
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
}
