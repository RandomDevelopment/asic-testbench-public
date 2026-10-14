<?php

namespace Tests\Database;

use App\Application\Telemetry;
use App\Application\WorkflowScheduler;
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

class TelemetryTest extends TestCase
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

    public function test_cadence_restart_and_raw_provenance_use_bounded_jobs(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $scheduler = app(WorkflowScheduler::class);
        $scheduler->reconcile();
        foreach ([0, 30, 60, 90] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->first();
            $this->assertNotNull($action);
            $scheduler->run($action->id);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
            $scheduler->run($action->id);
            $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->first();
            $document = app(Telemetry::class)->document($sample);
            $this->assertTrue($document['complete']);
            $this->assertSame(0, $document['fields']['shares']['value']['rejected']);
            $this->assertSame(false, $document['fields']['paused']['value']);
            $this->assertSame($target['profile'], $sample->profile_version_id);
            $this->assertSame(ReplayTelemetry::VERSION, $document['agent_version']);
            $next = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->first();
            $this->assertSame(30000, Carbon::parse($next->due_at)->getTimestampMs() - $sample->source_at_ms);
            DB::table('jobs')->delete();
            $scheduler->reconcile();
            $this->assertSame(1, DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('state', 'pending')->count());
        }
        $this->assertSame(4, DB::table('telemetry_artifacts')->count());
        $this->assertSame(4, DB::table('telemetry_samples')->count());
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $target['run'])->call('loadRun')->assertSee('Recent telemetry')->assertSee('Complete')->assertSee('Raw artifact');
    }

    public function test_gap_after_stabilization_contaminates_without_counting_unobserved_time(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30, 60, 120] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
        }
        $this->assertSame('CONTAMINATED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_out_of_order_conflicting_partial_and_malformed_samples_retain_raw_evidence(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class($start) extends ReplayTelemetry
        {
            private int $index = 0;

            public function __construct(private int $start) {}

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $raw = ['{"mining":false,"paused":true,"hashrate_ths":0,"boards":[]}', '{"mining":false,"paused":true,"hashrate_ths":0,"boards":[]}', '{"mining":true,"boards":[{"chain":0}]}', '{'];
                $times = [$this->start, $this->start, $this->start, $this->start - 1];
                $index = $this->index++;

                return ['raw' => $raw[$index], 'observed_at_ms' => $times[$index], 'agent_version' => self::VERSION, 'source_class' => 'synthetic', 'provenance' => ['case' => 'synthetic-malformed']];
            }
        });
        foreach ([0, 30, 60, 90] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
        }
        $this->assertSame(['ordered', 'duplicate', 'conflicting', 'out_of_order'], DB::table('telemetry_samples')->orderBy('sequence')->pluck('ordering')->all());
        $this->assertSame(4, DB::table('telemetry_artifacts')->count());
        $this->assertSame('{', DB::table('telemetry_artifacts')->orderByDesc('collected_at')->value('raw'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_raw_artifacts_and_samples_are_immutable(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $migration = require database_path('migrations/2026_10_14_020000_create_telemetry.php');
        $migration->up();
        $this->expectException(QueryException::class);
        DB::table('telemetry_artifacts')->update(['raw' => '{}']);
    }
}
