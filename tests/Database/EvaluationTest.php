<?php

namespace Tests\Database;

use App\Application\Evaluations;
use App\Application\Telemetry;
use App\Application\WorkflowScheduler;
use App\Domain\CanonicalJson;
use App\Domain\TestEvaluator;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Livewire\WorkflowIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\TimedWorkflowFixtures;
use Tests\TestCase;

class EvaluationTest extends TestCase
{
    use TimedWorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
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
        $row = DB::table('test_evaluations')->where('action_id', $action->id)->first();
        $document = app(Evaluations::class)->document($row);
        $this->assertSame($target['profile'], $document['profile_version_id']);
        $this->assertTrue($document['result']['coverage_proven']);
        $this->assertNotEmpty($document['input_refs']);
        $inputs = $document['inputs'];
        $again = TestEvaluator::evaluate($document['policy'], $inputs['timing'], $inputs['samples'], $inputs['components'], $inputs['identity_verified'], $inputs['configuration_proof']['verified'], true);
        $this->assertSame($document['result'], json_decode(CanonicalJson::encode($again), true));
        app(WorkflowScheduler::class)->run($action->id);
        $this->assertSame(1, DB::table('test_evaluations')->where('action_id', $action->id)->count());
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
                $raw['paused'] = true;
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
}
