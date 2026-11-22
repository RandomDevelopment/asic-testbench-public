<?php

namespace Tests\Database;

use App\Application\Components;
use App\Application\Evaluations;
use App\Application\ExactTargets;
use App\Application\Telemetry;
use App\Application\TimedTests;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\CanonicalJson;
use App\Domain\ComponentEvidence;
use App\Domain\LeaseFailure;
use App\Domain\TestEvaluator;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Livewire\WorkflowIndex;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\TimedWorkflowFixtures;
use Tests\TestCase;

class EvaluationTest extends TestCase
{
    use ReusesDatabaseSchema;
    use TimedWorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach (range(0, 1860, 30) as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        }
        $this->assertSame('evaluation', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        app(WorkflowScheduler::class)->reconcile();
        $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'evaluate')->where('state', 'pending')->first();
        $this->assertNotNull($action);
        app(WorkflowScheduler::class)->run($action->id);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('PASS', $run->outcome);
        $this->assertSame('finalizing', $run->state);
        $this->assertSame('pending', $run->safety_state);
        $this->assertNull($run->completed_at);
        $componentQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$componentQueries): void {
            if (str_contains($query->sql, 'component_evidence')) {
                $componentQueries[] = $query->sql;
            }
        });
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $run->id)->call('loadRun')->assertSee('Frozen measurement summaries')->assertSee('Standard deviation')->assertSee('Time within threshold')->assertSee('Frozen configuration readback')->assertSee('configuration_verified')->assertSee('Firmware vnish')->assertSee('Settings readback hash');
        // Livewire renders once for construction and once per update/call.
        $this->assertLessThanOrEqual(6, count($componentQueries));
        $row = DB::table('test_evaluations')->where('action_id', $action->id)->first();
        $document = app(Evaluations::class)->document($row);
        $this->assertSame($target['profile'], $document['profile_version_id']);
        $this->assertTrue($document['result']['coverage_proven']);
        $this->assertNotEmpty($document['input_refs']);
        $this->assertArrayNotHasKey('samples', $document['inputs']);
        $this->assertArrayNotHasKey('components', $document['inputs']);
        $inputs = app(Evaluations::class)->inputs($document);
        $again = TestEvaluator::evaluate($document['policy'], $inputs['timing'], $inputs['samples'], $inputs['components'], $inputs['identity_verified'], $inputs['configuration_proof']['verified'], true, $inputs['evidence_limit_exceeded'], $inputs['evidence_missing']);
        $this->assertSame($document['result'], json_decode(CanonicalJson::encode($again), true));
        app(WorkflowScheduler::class)->run($action->id);
        $this->assertSame(1, DB::table('test_evaluations')->where('action_id', $action->id)->count());
    }

    public function test_early_evaluator_result_without_summaries_renders_without_rewriting_history(): void
    {
        $target = $this->timedWorkflow();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $actionId = app(WorkflowScheduler::class)->schedule($run->id, 'evaluate', [], (string) Str::uuid(), Carbon::now());
        $policy = TestTiming::defaults();
        $document = CanonicalJson::encode([
            'evaluator_version' => 'evaluator-1.0', 'profile_version_id' => $target['profile'], 'workflow_version' => $run->version,
            'phase' => 'final', 'final' => true, 'policy' => $policy, 'timing_id' => null, 'timing_sha256' => null, 'input_refs' => [],
            'inputs' => ['timing' => TestTiming::initial($policy), 'samples' => [], 'components' => [], 'identity_verified' => true, 'configuration_proof' => ['verified' => false, 'identity_verified' => false, 'reason' => 'fresh_observation_missing']],
            'result' => ['evaluator_version' => 'evaluator-1.0', 'policy_version' => TestTiming::VERSION, 'outcome' => 'BLOCKED', 'terminal' => false, 'eligible' => false, 'coverage_proven' => false, 'input_sha256' => hash('sha256', 'early frozen inputs'), 'faults' => [['code' => 'incomplete_evidence', 'severity' => 'blocking', 'component' => 'evidence', 'source' => [], 'terminal' => false, 'classification' => 'evidence']]],
        ]);
        $id = (string) Str::ulid();
        $hash = hash('sha256', $document);
        DB::table('test_evaluations')->insert(['id' => $id, 'workflow_id' => $run->id, 'action_id' => $actionId, 'profile_version_id' => $target['profile'], 'workflow_version' => $run->version, 'phase' => 'final', 'evaluator_version' => 'evaluator-1.0', 'outcome' => 'BLOCKED', 'document' => $document, 'content_hash' => $hash, 'recorded_at' => now()]);
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $run->id)->call('loadRun')
            ->assertSee('Evaluator evaluator-1.0')->assertSee('Outcome BLOCKED')->assertSee('incomplete_evidence')
            ->assertSee('Measurement summaries unavailable for this saved evaluation.');
        $row = DB::table('test_evaluations')->where('id', $id)->first();
        $this->assertSame($document, $row->document);
        $this->assertSame($hash, $row->content_hash);
        $this->assertArrayNotHasKey('summaries', app(Evaluations::class)->document($row)['result']);
        $this->assertSame(1, DB::table('test_evaluations')->count());
    }

    public function test_committed_terminal_evaluation_survives_post_return_deadline(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['boards'][0]['fan_rpm'][0] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        $this->app->instance(Telemetry::class, new class extends Telemetry
        {
            public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
            {
                $result = parent::execute($action, $run, $remainingMs, $cancelled);
                Carbon::setTestNow(now()->addSeconds(11));

                return $result;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        app(WorkflowScheduler::class)->run($id);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame('FAIL', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame(1, DB::table('test_evaluations')->where('action_id', $id)->count());
        $this->assertSame(0, DB::table('test_timing_events')->count());
    }

    public function test_proven_terminal_fault_finalizes_immediately_and_links_saved_components(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['boards'][1]['fan_rpm'][0] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
                $capture['provenance']['case'] = 'synthetic-dead-fan';

                return $capture;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('FAIL', $run->outcome);
        $this->assertSame('finalizing', $run->state);
        $this->assertSame('pending', $run->safety_state);
        $this->assertSame(0, DB::table('test_timing_events')->count());
        $this->assertSame(0, DB::table('workflow_actions')->where('state', 'pending')->count());
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $run->id)->call('loadRun')->assertSee('Saved evaluation')->assertSee('dead_fan')->assertSee('board/1/fan/0')->assertSee('Source evidence');
        $this->expectException(QueryException::class);
        DB::table('test_evaluations')->update(['outcome' => 'PASS']);
    }

    public function test_healthy_status_and_zero_chips_block_instead_of_freezing_a_chain_failure(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['boards'][0]['status'] = 'healthy';
                $raw['boards'][0]['asic_count'] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $sample = app(Evaluations::class)->document(DB::table('test_evaluations')->where('phase', 'sample')->first());
        $this->assertFalse($sample['result']['eligible']);
        $this->assertEmpty(array_filter($sample['result']['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
        $this->timingClock($target['run'], $start + 300000);
        app(TimedTests::class)->scheduleProgress($target['run']);
        $watchdog = DB::table('workflow_actions')->where('operation', 'read')->where('input->sample_at_ms', $start + 300000)->first();
        app(WorkflowScheduler::class)->run($watchdog->id);
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $watchdog->id)->first());
        $conflict = array_values(array_filter($saved['result']['faults'], fn ($fault) => $fault['code'] === 'conflicting_evidence'))[0];
        $this->assertSame('$.boards[0].asic_count', $conflict['source']['path']);
        $this->assertSame('$.boards[0].status', $conflict['source']['status_path']);
        $this->assertSame(0, $conflict['observed']);
        $this->assertSame(108, $conflict['expected']);
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    public function test_mismatched_readback_never_marks_configuration_verified(): void
    {
        $target = $this->timedWorkflow();
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['serial_number'] = 'synthetic-wrong-target';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->first());
        $this->assertSame('BLOCKED', $saved['result']['outcome']);
        $this->assertFalse($saved['inputs']['configuration_proof']['verified']);
        $this->assertFalse($saved['inputs']['configuration_proof']['identity_verified']);
        $this->assertSame('identity_conflict', $saved['inputs']['configuration_proof']['reason']);
    }

    public function test_final_grading_loads_nonterminal_stabilization_faults(): void
    {
        config(['profiles.defaults.test_policy.terminal_faults' => []]);
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            private bool $first = true;

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                if ($this->first) {
                    $this->first = false;
                    $raw = json_decode($capture['raw'], true);
                    $raw['temperature_c'] = 91;
                    $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
                }

                return $capture;
            }
        });
        foreach (range(0, 1860, 30) as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        }
        app(WorkflowScheduler::class)->reconcile();
        $action = DB::table('workflow_actions')->where('operation', 'evaluate')->where('state', 'pending')->value('id');
        $this->assertNotNull($action);
        app(WorkflowScheduler::class)->run($action);
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $action)->first());
        $this->assertSame('FAIL', $saved['result']['outcome']);
        $fault = array_values(array_filter($saved['result']['faults'], fn ($fault) => $fault['code'] === 'unsafe_temperature'))[0];
        $first = DB::table('telemetry_samples')->orderBy('sequence')->first();
        $this->assertSame($first->id, $fault['source']['sample_id']);
        $this->assertContains('telemetry-samples/'.$first->id, array_column($saved['input_refs'], 'ref'));
        $this->assertTrue($saved['result']['coverage_proven']);
        $this->assertLessThan(91, $saved['result']['summaries']['temperature_c']['maximum']);
    }

    public function test_changed_fresh_configuration_blocks_and_does_not_invent_a_hardware_fault(): void
    {
        $target = $this->timedWorkflow();
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['settings_hash'] = str_repeat('a', 64);
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $document = app(Evaluations::class)->document(DB::table('test_evaluations')->first());
        $this->assertContains('configuration_unverified', array_column($document['result']['faults'], 'code'));
        $this->assertEmpty(array_filter($document['result']['faults'], fn ($fault) => $fault['classification'] === 'hardware'));
    }

    public function test_incomplete_startup_sample_can_recover_without_poisoning_the_interval(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            private int $reads = 0;

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                if ($this->reads++ === 0) {
                    $raw = json_decode($capture['raw'], true);
                    unset($raw['rolling_hashrate_ths']);
                    $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
                }

                return $capture;
            }
        });
        foreach ([0, 30, 60, 90] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
        }
        $this->assertSame('testing', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame(4, DB::table('telemetry_artifacts')->count());
    }

    public function test_startup_watchdog_can_fail_fresh_underperformance_before_the_deadline_sample_runs(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['hashrate_ths'] = 0.5;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        foreach (range(0, 270, 30) as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        }
        $this->timingClock($target['run'], $start + 300000);
        $pendingSample = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
        $this->assertNotNull($pendingSample);
        $watchdog = DB::table('workflow_actions')->where('operation', 'read')->whereNotNull('input->sample_at_ms')->first();
        app(WorkflowScheduler::class)->run($watchdog->id);
        $this->assertSame('FAIL', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame('pending', DB::table('workflow_actions')->where('id', $pendingSample->id)->value('state'));
        $this->assertSame(10, DB::table('telemetry_artifacts')->count());
        $result = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $watchdog->id)->first())['result'];
        $fault = array_values(array_filter($result['faults'], fn ($fault) => $fault['code'] === 'performance_below_threshold'))[0];
        $this->assertSame('$.hashrate_ths', $fault['source']['path']);
        $this->assertSame(0.5, $fault['observed']);
        $this->assertSame($start + 270000, DB::table('telemetry_samples')->where('id', $fault['source']['sample_id'])->value('source_at_ms'));
    }

    public function test_startup_watchdog_freezes_evaluation_without_inventing_hardware_failure(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['mining'] = false;
                $raw['paused'] = false;
                $raw['hashrate_ths'] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $this->timingClock($target['run'], $start + 300000);
        $watchdog = DB::table('workflow_actions')->where('operation', 'read')->whereNotNull('input->sample_at_ms')->first();
        app(WorkflowScheduler::class)->run($watchdog->id);
        $row = DB::table('test_evaluations')->where('action_id', $watchdog->id)->first();
        $this->assertNotNull($row);
        $result = app(Evaluations::class)->document($row)['result'];
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertNotContains('no_start', array_column($result['faults'], 'code'));
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    public function test_startup_watchdog_grades_fresh_no_start_before_the_deadline_sample_runs(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['mining'] = false;
                $raw['paused'] = false;
                $raw['hashrate_ths'] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        $this->timingClock($target['run'], $start + 270000);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $this->timingClock($target['run'], $start + 300000);
        app(TimedTests::class)->scheduleProgress($target['run']);
        $watchdog = DB::table('workflow_actions')->where('operation', 'read')->where('input->sample_at_ms', $start + 300000)->first();
        app(WorkflowScheduler::class)->run($watchdog->id);
        $this->assertSame('FAIL', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $watchdog->id)->first());
        $faults = array_values(array_filter($saved['result']['faults'], fn ($fault) => $fault['code'] === 'no_start'));
        $this->assertSame(['$.mining', '$.hashrate_ths'], array_column(array_column($faults, 'source'), 'path'));
        $this->assertSame([false, 0], array_column($faults, 'observed'));
        foreach ($faults as $fault) {
            $this->assertSame($start + 270000, DB::table('telemetry_samples')->where('id', $fault['source']['sample_id'])->value('source_at_ms'));
        }
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    /** @return array<string, array{int, bool}> */
    public static function restartedStartupEvidence(): array
    {
        return ['old fault' => [1, false], 'old byte limit' => [35, false], 'current fault' => [1, true]];
    }

    #[DataProvider('restartedStartupEvidence')]
    public function test_startup_watchdog_and_recovery_select_only_current_resume_evidence(int $oldCount, bool $currentFault): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $captureSample = function (int $at) use ($target): string {
            $this->timingClock($target['run'], $at);
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => $at], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            $raw = json_decode($capture['raw'], true);
            $raw['boards'][0]['asic_count'] = 100;
            $raw['ignored_padding'] = '';
            $raw['ignored_padding'] = str_repeat('x', 65000 - strlen(json_encode($raw, JSON_THROW_ON_ERROR)));
            $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
            $sample = app(Telemetry::class)->store($action, $run, $capture);
            app(Components::class)->extract($sample);
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed']);

            return $sample;
        };
        foreach (range(0, $oldCount - 1) as $index) {
            $captureSample($start + $index);
        }
        $this->timingClock($target['run'], $start + 30000);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'startup-pause'), $start + 30000, ['mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0, 'complete' => true], ['ref' => 'synthetic/startup-pause', 'sha256' => hash('sha256', 'startup pause')]);
        $this->timingClock($target['run'], $start + 60000);
        $resume = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($resume)['state']);
        $currentSample = $currentFault ? $captureSample($start + 60000) : null;
        $this->timingClock($target['run'], $start + 360000);
        $id = app(WorkflowScheduler::class)->schedule($target['run'], 'read', ['sample_at_ms' => $start + 360000], (string) Str::uuid(), Carbon::now());
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $timingId = app(TimedTests::class)->watchdog($action, $run);
        $timing = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $timingId)->first());
        $this->assertSame('startup_timeout', $timing['state']['status']);
        $this->assertNull($timing['state']['started_at_ms']);
        $this->assertSame($start + 60000, $timing['state']['startup_at_ms']);
        foreach (['watchdog', 'recovery'] as $phase) {
            $result = app(Evaluations::class)->assess($action, $run, $phase, true);
            $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('id', $result['evaluation_id'])->first());
            $this->assertSame($currentFault ? 'FAIL' : 'BLOCKED', $result['outcome']);
            $this->assertFalse($saved['inputs']['evidence_limit_exceeded']);
            $this->assertFalse($saved['inputs']['evidence_missing']);
            $this->assertSame($currentFault ? 1 : 0, $saved['inputs']['selected_sample_count']);
            $this->assertSame($currentFault ? 1 : 0, $saved['inputs']['raw_capture_count']);
            $this->assertSame($currentFault ? 65000 : 0, $saved['inputs']['raw_input_bytes']);
            $inputs = app(Evaluations::class)->inputs($saved);
            $this->assertSame($currentFault ? [$currentSample] : [], array_column($inputs['samples'], 'id'));
            $this->assertSame($currentFault, in_array('dead_chip', array_column($result['faults'], 'code'), true));
            $this->assertSame($oldCount + ($currentFault ? 1 : 0), DB::table('telemetry_samples')->count());
        }
    }

    public function test_expanded_evidence_limit_blocks_before_loading_payloads(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $sampleId = app(Telemetry::class)->store($action, $run, $capture);
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        $component = ComponentEvidence::parse($capture['raw'], $sample->source_at_ms, $sample->source_at_ms, 45000);
        $component += ['sample_id' => $sampleId, 'raw_ref' => 'telemetry-artifacts/'.$sample->artifact_id, 'profile_version_id' => $target['profile'], 'synthetic_expansion' => str_repeat('x', TestEvaluator::MAX_INPUT_BYTES)];
        $json = json_encode($component, JSON_THROW_ON_ERROR);
        DB::table('component_evidence')->insert(['id' => (string) Str::ulid(), 'sample_id' => $sampleId, 'artifact_id' => $sample->artifact_id, 'schema_version' => ComponentEvidence::VERSION, 'parser_version' => ComponentEvidence::PARSER, 'document' => $json, 'content_hash' => hash('sha256', $json), 'recorded_at' => now()]);
        $result = app(Evaluations::class)->assess($action, $run, 'sample', false);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertContains('evidence_limit_exceeded', array_column($result['faults'], 'code'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->first());
        $this->assertTrue($saved['inputs']['evidence_limit_exceeded']);
        $this->assertLessThan(20000, strlen(json_encode($saved)));
        $this->assertSame([], app(Evaluations::class)->inputs($saved)['samples']);
    }

    public function test_selection_uses_one_compatible_interpretation_per_capture(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $currentId = app(Telemetry::class)->store($action, $run, $capture);
        app(Components::class)->extract($currentId);
        $old = (array) DB::table('telemetry_samples')->where('id', $currentId)->first();
        unset($old['sequence']);
        $old['id'] = (string) Str::ulid();
        $old['parser_version'] = 'synthetic-previous';
        $document = json_decode($old['document'], true);
        $document['parser_version'] = $old['parser_version'];
        $old['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $old['content_hash'] = hash('sha256', $old['document']);
        DB::table('telemetry_samples')->insert($old);
        app(Evaluations::class)->assess($action, $run, 'sample', false);
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->first());
        $inputs = app(Evaluations::class)->inputs($saved);
        $this->assertCount(1, $inputs['samples']);
        $this->assertSame($currentId, $inputs['samples'][0]['id']);
        $this->assertFalse($inputs['evidence_missing']);
    }

    public function test_runtime_pools_conflicting_with_readback_block_the_run(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['pools'] = [['url' => 'stratum+tcp://pool.example.invalid:3333', 'worker' => 'synthetic.worker']];
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->first());
        $this->assertSame('pool_evidence_conflict', $saved['inputs']['configuration_proof']['reason']);
    }

    public function test_cancelled_evaluation_gets_a_fresh_bounded_action(): void
    {
        $target = $this->timedWorkflow();
        foreach (['stabilizing', 'testing', 'evaluation'] as $state) {
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            app(Workflows::class)->advance($run->id, $run->version, $state, 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        }
        app(Evaluations::class)->schedule($target['run']);
        $old = DB::table('workflow_actions')->where('operation', 'evaluate')->first();
        app(WorkflowScheduler::class)->cancel($target['actor'], $old->id);
        app(Evaluations::class)->schedule($target['run']);
        $new = DB::table('workflow_actions')->where('operation', 'evaluate')->where('state', 'pending')->first();
        $this->assertNotNull($new);
        $this->assertNotSame($old->id, $new->id);
    }

    public function test_contamination_freezes_all_saved_interval_evidence(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30, 60, 90, 150] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        }
        $this->assertSame('CONTAMINATED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $row = DB::table('test_evaluations')->where('action_id', $action->id)->where('phase', 'interval')->first();
        $this->assertNotNull($row);
        $saved = app(Evaluations::class)->document($row);
        $inputs = app(Evaluations::class)->inputs($saved);
        $this->assertCount(5, $inputs['samples']);
        $this->assertCount(5, $inputs['components']);
        $this->assertSame([$start, $start + 30000, $start + 60000, $start + 90000, $start + 150000], array_column($inputs['samples'], 'source_at_ms'));
        $this->assertSame(3, $saved['result']['summaries']['hashrate_ths']['count']);
        $this->assertSame(5, $saved['inputs']['raw_capture_count']);
        $this->assertCount(10, $saved['input_refs']);
        $this->assertFalse($saved['result']['coverage_proven']);
    }

    public function test_restored_settings_cannot_erase_an_earlier_capture_conflict(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $original = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        foreach ([0, 30000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            $state = $original;
            if ($offset === 0) {
                $state['settings_hash'] = str_repeat('a', 64);
            }
            DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => $start + $offset], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            app(Components::class)->extract(app(Telemetry::class)->store($action, $run, $capture));
            if ($offset === 0) {
                DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed']);
            }
        }
        $result = app(Evaluations::class)->assess($action, $run, 'recovery', false);
        $this->assertSame('BLOCKED', $result['outcome']);
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $action->id)->first());
        $this->assertSame(2, $saved['inputs']['selected_sample_count']);
        $this->assertSame('settings_evidence_conflict', $saved['inputs']['configuration_proof']['reason']);
        $this->assertFalse($saved['inputs']['configuration_proof']['verified']);
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $run->id)->call('loadRun')->assertSee('Frozen configuration readback')->assertSee('settings_evidence_conflict')->assertSee('Conflicting configuration sample')->assertSee(str_repeat('a', 64));
    }

    public function test_old_source_capture_that_contaminates_is_retained_in_the_manifest(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class($start) extends ReplayTelemetry
        {
            public function __construct(private int $start) {}

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                if (now()->getTimestampMs() === $this->start + 90000) {
                    $capture['observed_at_ms'] = $this->start + 59000;
                }

                return $capture;
            }
        });
        foreach ([0, 30000, 60000, 90000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
        }
        $this->assertSame('CONTAMINATED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $action->id)->where('phase', 'interval')->first());
        $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->first();
        $this->assertSame('out_of_order', $sample->ordering);
        $this->assertContains('telemetry-samples/'.$sample->id, array_column($saved['input_refs'], 'ref'));
        $this->assertSame(4, $saved['inputs']['raw_capture_count']);
        $inputs = app(Evaluations::class)->inputs($saved);
        $this->assertCount(4, $inputs['samples']);
        $this->assertCount(4, $inputs['components']);
        $this->assertSame([$start, $start + 30000, $start + 59000, $start + 60000], array_column($inputs['samples'], 'source_at_ms'));
        $this->assertCount(8, $saved['input_refs']);
    }

    public function test_cancelled_late_capture_cannot_be_discarded_as_stabilization_evidence(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30000, 60000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        }
        $this->assertSame('testing', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->timingClock($target['run'], $start + 75000);
        $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => $start + 75000], (string) Str::uuid(), Carbon::now());
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $capture['observed_at_ms'] = $start + 59000;
        $sampleId = app(Telemetry::class)->store($action, $run, $capture);
        app(Components::class)->extract($sampleId, $action);
        app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame('out_of_order', DB::table('telemetry_samples')->where('id', $sampleId)->value('ordering'));
        $this->assertSame(0, DB::table('test_timing_events')->where('idempotency_key', hash('sha256', $id))->count());
        // Miss one cadence to end continuity under the admitted thirty-minute policy.
        $this->timingClock($target['run'], $start + 120000);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        $this->assertSame('CONTAMINATED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->whereNotNull('outcome')->first());
        $this->assertContains('telemetry-samples/'.$sampleId, array_column($saved['input_refs'], 'ref'));
        $this->assertNotEmpty(array_filter($saved['result']['faults'], fn ($fault) => $fault['code'] === 'conflicting_evidence' && ($fault['source']['sample_id'] ?? null) === $sampleId));
        $this->assertFalse($saved['result']['eligible']);
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    public static function committedRecoveryModes(): array
    {
        return ['cancellation' => [false], 'expired third attempt' => [true]];
    }

    #[DataProvider('committedRecoveryModes')]
    public function test_committed_terminal_sample_is_recovered_before_cancellation_or_exhaustion(bool $expire): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['boards'][1]['fan_rpm'][0] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        $this->app->instance(Evaluations::class, new class($target['actor'], $expire) extends Evaluations
        {
            public function __construct(private User $actor, private bool $expire) {}

            public function assess(\stdClass $action, \stdClass $run, string $phase, bool $final): array
            {
                $result = parent::assess($action, $run, $phase, $final);
                if ($result['outcome'] !== null) {
                    if ($this->expire) {
                        Carbon::setTestNow(now()->addSeconds(11));
                        app(WorkflowScheduler::class)->reconcile();
                    } else {
                        app(WorkflowScheduler::class)->cancel($this->actor, $action->id);
                    }
                }

                return $result;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        if ($expire) {
            DB::table('workflow_actions')->where('id', $id)->update(['attempts' => 2]);
        }
        app(WorkflowScheduler::class)->run($id);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('FAIL', $run->outcome);
        $this->assertSame('finalizing', $run->state);
        $this->assertSame('pending', $run->safety_state);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame(0, DB::table('test_timing_events')->count());
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $evaluation = DB::table('test_evaluations')->where('action_id', $id)->first();
        $this->assertSame($evaluation->id, $result['evaluation_id']);
        $this->assertSame($evaluation->content_hash, $result['evaluation_sha256']);
        $this->assertSame(DB::table('telemetry_samples')->where('action_id', $id)->value('id'), $result['sample_id']);
        $this->assertSame($result['sample_id'], DB::table('component_evidence')->where('id', $result['component_id'])->value('sample_id'));
    }

    public static function committedCaptureCancellationModes(): array
    {
        return ['active terminal capture' => ['running', false, true], 'active healthy capture' => ['running', false, false], 'previously assessed expired healthy capture' => ['running', true, false, true], 'expired terminal capture' => ['running', true, true], 'pending retained terminal capture' => ['pending', false, true]];
    }

    #[DataProvider('committedCaptureCancellationModes')]
    public function test_cancellation_assesses_committed_captures_without_discarding_recoverable_work(string $state, bool $expired, bool $terminal, bool $assessed = false): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        if ($terminal) {
            $raw = json_decode($capture['raw'], true);
            $raw['boards'][0]['fan_rpm'][0] = 0;
            $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
        }
        $sample = app(Telemetry::class)->store($action, $run, $capture);
        $component = app(Components::class)->extract($sample, $action);
        $this->assertSame(0, DB::table('test_evaluations')->count());
        if ($assessed) {
            app(Evaluations::class)->assess($action, $run, 'sample', false);
        }
        if ($expired) {
            Carbon::setTestNow(now()->addSeconds(11));
        }
        if ($state === 'pending') {
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'pending', 'attempt_token' => null]);
        }
        app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        if (($expired || $state === 'pending') && ! $assessed) {
            $retained = DB::table('workflow_actions')->where('id', $id)->first();
            $this->assertSame($state, $retained->state);
            $this->assertSame($action->attempt_deadline_at, $retained->attempt_deadline_at);
            $this->assertSame($action->expires_at, $retained->expires_at);
            $this->assertSame(0, DB::table('test_evaluations')->count());
            app(WorkflowScheduler::class)->reconcile();
            $this->assertSame('pending', DB::table('workflow_actions')->where('id', $id)->value('state'));
            app(WorkflowScheduler::class)->run($id);
        }
        $this->assertSame($terminal ? 'FAIL' : null, DB::table('workflow_runs')->where('id', $run->id)->value('outcome'));
        $this->assertSame($terminal ? 'completed' : 'cancelled', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame($terminal ? 0 : 1, DB::table('workflow_action_cancellations')->where('action_id', $id)->count());
        $this->assertSame(0, DB::table('test_timing_events')->count());
        $this->assertSame(1, DB::table('telemetry_artifacts')->count());
        $evaluation = DB::table('test_evaluations')->where('action_id', $id)->first();
        $saved = app(Evaluations::class)->document($evaluation);
        $this->assertContains('telemetry-samples/'.$sample, array_column($saved['input_refs'], 'ref'));
        $this->assertContains('component-evidence/'.$component, array_column($saved['input_refs'], 'ref'));
    }

    public function test_rejected_transition_keeps_the_committed_terminal_evaluation_recoverable(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['boards'][1]['fan_rpm'][0] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        $this->app->instance(Workflows::class, $workflows = new class extends Workflows
        {
            public int $rejections = 0;

            public function advance(string $id, int $expectedVersion, string $to, string $reason, string $idempotencyKey, array $evidence, ?string $outcome, string $attemptToken, ?string $safetyState = null): void
            {
                $leases = app(WorkflowLeases::class);
                app()->instance(WorkflowLeases::class, new class extends WorkflowLeases
                {
                    public function run(string $claimId, int $macFence, int $slotFence, \Closure $stage, bool $allowPostStageLoss = false): mixed
                    {
                        throw new LeaseFailure('expired');
                    }
                });
                try {
                    parent::advance($id, $expectedVersion, $to, $reason, $idempotencyKey, $evidence, $outcome, $attemptToken, $safetyState);
                } catch (WorkflowFailure $failure) {
                    $this->rejections = DB::table('workflow_events')->where('workflow_id', $id)->where('idempotency_key', $idempotencyKey)->where('accepted', false)->where('reason', 'stale_lease')->count();
                    throw $failure;
                } finally {
                    app()->instance(WorkflowLeases::class, $leases);
                }
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        app(WorkflowScheduler::class)->run($id);
        $transitionKey = DB::table('workflow_actions')->where('id', $id)->value('transition_key');
        $this->assertSame(1, $workflows->rejections);
        $this->assertSame(0, DB::table('workflow_events')->where('workflow_id', $target['run'])->where('idempotency_key', $transitionKey)->count());
        $evaluation = DB::table('test_evaluations')->where('action_id', $id)->first();
        $this->assertSame('FAIL', $evaluation->outcome);
        $this->assertSame('running', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame(0, DB::table('workflow_action_results')->where('action_id', $id)->count());
        $this->app->forgetInstance(Workflows::class);
        Carbon::setTestNow(now()->addSeconds(11));
        app(WorkflowScheduler::class)->reconcile();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('FAIL', $run->outcome);
        $this->assertSame('finalizing', $run->state);
        $this->assertSame('pending', $run->safety_state);
        $this->assertSame(1, DB::table('workflow_events')->where('workflow_id', $target['run'])->where('idempotency_key', $transitionKey)->where('accepted', true)->count());
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($evaluation->id, $result['evaluation_id']);
        $this->assertSame($evaluation->content_hash, $result['evaluation_sha256']);
        $this->assertSame(1, DB::table('test_evaluations')->whereNotNull('outcome')->count());
        $this->assertSame(0, DB::table('test_timing_events')->count());
    }

    public function test_evaluation_loads_sample_dependencies_in_a_bounded_query_count(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach (range(0, 63) as $index) {
            $this->timingClock($target['run'], $start + $index * 30000);
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->getTimestampMs()], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            $capture['raw'] = '{}';
            app(Components::class)->extract(app(Telemetry::class)->store($action, $run, $capture));
            if ($index < 63) {
                DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed']);
            }
        }
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $result = app(Evaluations::class)->assess($action, $run, 'recovery', false);
        $this->assertLessThanOrEqual(50, count($queries));
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('id', $result['evaluation_id'])->first());
        $this->assertSame(64, $saved['inputs']['selected_sample_count']);
        $this->assertCount(128, $saved['input_refs']);
        $this->assertFalse($saved['inputs']['evidence_limit_exceeded']);
        $this->assertSame('BLOCKED', $saved['result']['outcome']);
    }

    public function test_raw_payload_bytes_are_capped_before_hydration(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach (range(0, 34) as $index) {
            $at = $start + $index * 30000;
            $this->timingClock($target['run'], $at);
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => $at], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            $raw = json_decode($capture['raw'], true);
            $raw['ignored_padding'] = '';
            $raw['ignored_padding'] = str_repeat('x', 65000 - strlen(json_encode($raw, JSON_THROW_ON_ERROR)));
            $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
            $this->assertSame(65000, strlen($capture['raw']));
            app(Components::class)->extract(app(Telemetry::class)->store($action, $run, $capture));
            if ($index < 34) {
                DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed']);
            }
        }
        $this->app->instance(Components::class, new class extends Components
        {
            public function documentFromRows(\stdClass $row, ?\stdClass $sample, ?\stdClass $raw, ?\stdClass $run, ?array $measurement = null, ?array $policy = null): array
            {
                throw new \LogicException('Oversized raw evidence must not hydrate components.');
            }
        });
        $result = app(Evaluations::class)->assess($action, $run, 'recovery', false);
        $this->assertSame('BLOCKED', $result['outcome']);
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('action_id', $id)->first());
        $this->assertSame(35 * 65000, $saved['inputs']['raw_input_bytes']);
        $this->assertTrue($saved['inputs']['evidence_limit_exceeded']);
        $this->assertSame([], app(Evaluations::class)->inputs($saved)['samples']);
    }

    public function test_saved_evaluation_inputs_load_dependencies_once_and_preserve_references(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach (range(0, 3) as $index) {
            $this->timingClock($target['run'], $start + $index * 30000);
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->getTimestampMs()], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            app(Components::class)->extract(app(Telemetry::class)->store($action, $run, $capture));
            if ($index < 3) {
                DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed']);
            }
        }
        $result = app(Evaluations::class)->assess($action, $run, 'recovery', false);
        $saved = app(Evaluations::class)->document(DB::table('test_evaluations')->where('id', $result['evaluation_id'])->first());
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $inputs = app(Evaluations::class)->inputs($saved);
        $this->assertLessThanOrEqual(8, count($queries));
        $this->assertCount(4, $inputs['samples']);
        $this->assertCount(4, $inputs['components']);
        $again = TestEvaluator::evaluate($saved['policy'], $inputs['timing'], $inputs['samples'], $inputs['components'], $inputs['identity_verified'], $inputs['configuration_proof']['verified'], false, $inputs['evidence_limit_exceeded'], $inputs['evidence_missing']);
        $this->assertSame($saved['result'], json_decode(CanonicalJson::encode($again), true));

        $saved['input_refs'][7]['sha256'] = str_repeat('0', 64);
        $this->expectException(WorkflowFailure::class);
        $this->expectExceptionMessage('malformed_result');
        app(Evaluations::class)->inputs($saved);
    }

    public function test_expired_evaluation_does_not_commit_a_decision(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        app(Components::class)->extract(app(Telemetry::class)->store($action, $run, $capture));
        $this->app->instance(Components::class, new class extends Components
        {
            public function documentFromRows(\stdClass $row, ?\stdClass $sample, ?\stdClass $raw, ?\stdClass $run, ?array $measurement = null, ?array $policy = null): array
            {
                $document = parent::documentFromRows($row, $sample, $raw, $run, $measurement, $policy);
                Carbon::setTestNow(now()->addSeconds(11));

                return $document;
            }
        });
        try {
            app(Evaluations::class)->assess($action, $run, 'sample', false);
            $this->fail('Expired evaluation must not commit.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('timeout', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('test_evaluations')->count());
    }
}
