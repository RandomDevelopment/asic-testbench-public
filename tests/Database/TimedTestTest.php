<?php

namespace Tests\Database;

use App\Application\Profiles;
use App\Application\TimedTests;
use App\Application\WorkflowScheduler;
use App\Domain\WorkflowFailure;
use App\Livewire\WorkflowIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\TimedWorkflowFixtures;
use Tests\TestCase;

class TimedTestTest extends TestCase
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

    /** @param array<string, mixed> $facts */
    private function observe(string $id, int $time, array $facts = []): string
    {
        $this->timingClock($id, $time);
        $run = DB::table('workflow_runs')->where('id', $id)->first();

        return app(TimedTests::class)->record($id, $run->version, hash('sha256', (string) $time), $time, array_replace(['mining' => true, 'paused' => false, 'hashrate_ths' => 200, 'power_w' => 3500, 'complete' => true], $facts), ['ref' => 'synthetic/timing', 'sha256' => hash('sha256', 'synthetic timing')]);
    }

    public function test_hashing_without_verified_resume_never_starts_and_inputs_are_frozen(): void
    {
        $target = $this->timedWorkflow(false);
        $time = now()->getTimestampMs();
        $id = $this->observe($target['run'], $time);
        $row = DB::table('test_timing_events')->where('id', $id)->first();
        $document = app(TimedTests::class)->document($row);
        $this->assertSame('waiting', $document['state']['status']);
        $this->assertFalse($document['resume_verified']);
        $this->assertSame($target['profile'], $document['profile_version_id']);
        $this->assertSame($id, $this->observe($target['run'], $time));
        $this->expectException(WorkflowFailure::class);
        $this->observe($target['run'], $time, ['paused' => true]);
    }

    public function test_restart_and_profile_edit_preserve_saved_interval_and_scheduler_transitions(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $profile = DB::table('profile_versions')->where('id', $target['profile'])->first();
        $configuration = app(Profiles::class)->configuration($target['profile']);
        $configuration['test_policy']['duration_seconds'] = 3600;
        app(Profiles::class)->publish($target['actor'], $profile->profile_id, $configuration);
        foreach (range(0, 1860, 30) as $offset) {
            $event = $this->observe($target['run'], $start + $offset * 1000);
            $action = app(WorkflowScheduler::class)->schedule($target['run'], 'read', ['artifact_id' => $event], hash('sha256', $event), Carbon::now());
            app(WorkflowScheduler::class)->run($action);
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action)->value('state'));
            $this->app->forgetInstance(TimedTests::class);
        }
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('evaluation', $run->state);
        $this->assertNull($run->outcome);
        $last = DB::table('test_timing_events')->orderByDesc('sequence')->first();
        $this->assertSame(1800000, app(TimedTests::class)->document($last)['state']['required_ms']);
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $run->id)->call('loadRun')->assertSee('Elapsed 1800 seconds')->assertSee('Remaining 0 seconds');
    }

    public function test_paused_interval_contaminates_and_freezes_outcome_with_safety_pending(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30, 60, 90] as $offset) {
            $event = $this->observe($target['run'], $start + $offset * 1000, ['paused' => $offset === 90]);
            $action = app(WorkflowScheduler::class)->schedule($target['run'], 'read', ['artifact_id' => $event], hash('sha256', $event), Carbon::now());
            app(WorkflowScheduler::class)->run($action);
        }
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('CONTAMINATED', $run->outcome);
        $this->assertSame('pending', $run->safety_state);
        $this->assertNull($run->completed_at);
    }

    public function test_raw_sql_cannot_rewrite_interval_evidence(): void
    {
        $target = $this->timedWorkflow();
        $id = $this->observe($target['run'], now()->getTimestampMs());
        $migration = require database_path('migrations/2026_10_14_010000_create_test_timing_events.php');
        $migration->up();
        $this->expectException(QueryException::class);
        DB::table('test_timing_events')->where('id', $id)->update(['document' => '{}']);
    }
}
