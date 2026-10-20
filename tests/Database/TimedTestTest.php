<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\Profiles;
use App\Application\Telemetry;
use App\Application\TimedTests;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Livewire\WorkflowIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

        return app(TimedTests::class)->record($id, $run->version, hash('sha256', (string) $time), $time, array_replace(['mining' => true, 'paused' => false, 'hashrate_ths' => 200, 'power_w' => 3500, 'complete' => true, 'accepted_shares' => $time], $facts), ['ref' => 'synthetic/timing', 'sha256' => hash('sha256', 'synthetic timing')]);
    }

    public function test_share_progression_is_frozen_and_optional_only_by_profile(): void
    {
        config(['profiles.defaults.test_policy.shares_must_increase' => false]);
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30000, 60000] as $offset) {
            $id = $this->observe($target['run'], $start + $offset, ['accepted_shares' => null]);
        }
        $saved = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertSame($start + 60000, $saved['state']['started_at_ms']);
        $this->assertFalse($saved['policy']['shares_must_increase']);
    }

    /** @return array<string, array{int|null}> */
    public static function invalidShareCounts(): array
    {
        return ['missing' => [null], 'counter reset' => [0]];
    }

    #[DataProvider('invalidShareCounts')]
    public function test_missing_or_reset_share_counts_break_the_timed_interval(?int $accepted): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30000, 60000] as $offset) {
            $this->observe($target['run'], $start + $offset);
        }
        $id = $this->observe($target['run'], $start + 90000, ['accepted_shares' => $accepted]);
        $saved = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertSame('contaminated', $saved['state']['status']);
        $this->assertFalse($saved['healthy']);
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
        $this->assertSame($id, $this->observe($target['run'], $time, ['hashrate_ths' => 200.0]));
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

    public function test_latest_saved_completion_reconciles_without_new_observations(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach (range(0, 1860, 30) as $offset) {
            $this->observe($target['run'], $start + $offset * 1000);
        }
        $count = DB::table('test_timing_events')->count();
        for ($index = 0; $index < 3; $index++) {
            app(WorkflowScheduler::class)->reconcile();
            $action = DB::table('workflow_actions')->where('operation', 'read')->where('state', 'pending')->first();
            $this->assertNotNull($action);
            app(WorkflowScheduler::class)->run($action->id);
        }
        $this->assertSame('evaluation', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertSame($count, DB::table('test_timing_events')->count());
    }

    public function test_scalar_policy_returns_validation_feedback_and_legacy_run_has_no_lease(): void
    {
        $target = $this->workflowTarget();
        $data = config('profiles.defaults');
        $data['test_policy'] = 'invalid';
        try {
            app(Profiles::class)->create($target['actor'], 'Scalar policy', $data);
            $this->fail('Scalar policy accepted');
        } catch (ValidationException $failure) {
            $this->assertArrayHasKey('test_policy', $failure->errors());
        }
        $data['test_policy'] = ['duration_seconds' => 1800];
        $profile = app(Profiles::class)->create($target['actor'], 'Legacy run', $data);
        $version = DB::table('profile_versions')->where('profile_id', $profile)->value('id');
        try {
            app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $version, (string) Str::uuid());
            $this->fail('Legacy timing run accepted');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('unsupported', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('workflow_runs')->count());
        $this->assertSame(0, DB::table('workflow_lease_claims')->count());
    }

    public function test_cancelled_action_cannot_append_timing_evidence(): void
    {
        $target = $this->timedWorkflow();
        $at = now()->getTimestampMs();
        $actionId = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => $at], hash('sha256', 'cancelled-sample'), Carbon::now());
        DB::table('workflow_actions')->where('id', $actionId)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $actionId)->first();
        app(WorkflowScheduler::class)->cancel($target['actor'], $actionId);
        try {
            app(TimedTests::class)->record($target['run'], 6, hash('sha256', 'late-timing'), $at, ['mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450, 'complete' => true], ['ref' => 'synthetic/cancelled', 'sha256' => hash('sha256', 'cancelled')], $action);
            $this->fail('Cancelled worker appended timing');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('stale', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('test_timing_events')->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_watchdog_finalizes_startup_without_further_observations(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->observe($target['run'], $start, ['mining' => false, 'hashrate_ths' => 0]);
        app(TimedTests::class)->scheduleProgress($target['run']);
        $watchdog = DB::table('workflow_actions')->where('operation', 'read')->whereNotNull('input->sample_at_ms')->first();
        $this->assertNotNull($watchdog);
        $this->timingClock($target['run'], $start + 300000);
        app(WorkflowScheduler::class)->run($watchdog->id);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('BLOCKED', $run->outcome);
        $this->assertSame('pending', $run->safety_state);
        $this->assertSame(2, DB::table('test_timing_events')->count());
    }

    public function test_verified_late_resume_starts_its_own_deadline_after_unverified_observation(): void
    {
        $target = $this->timedWorkflow(false);
        $start = now()->getTimestampMs();
        $this->observe($target['run'], $start, ['mining' => false]);
        $this->timingClock($target['run'], $start + 360000);
        app(TimedTests::class)->scheduleProgress($target['run']);
        $this->assertSame(0, DB::table('workflow_actions')->where('operation', 'read')->count());
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $this->observe($target['run'], $start + 360000, ['mining' => false]);
        $saved = app(TimedTests::class)->document(DB::table('test_timing_events')->orderByDesc('sequence')->first());
        $this->assertSame($start + 360000, $saved['state']['startup_at_ms']);
        $this->assertSame('waiting', $saved['state']['status']);
    }

    public function test_expired_watchdog_is_replaced_after_long_restart(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->observe($target['run'], $start, ['mining' => false]);
        app(TimedTests::class)->scheduleProgress($target['run']);
        $old = DB::table('workflow_actions')->where('operation', 'read')->first();
        $this->timingClock($target['run'], $start + 480000);
        app(WorkflowScheduler::class)->run($old->id);
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $old->id)->value('state'));
        app(TimedTests::class)->scheduleProgress($target['run']);
        $replacement = DB::table('workflow_actions')->where('operation', 'read')->where('state', 'pending')->first();
        $this->assertNotNull($replacement);
        $this->assertNotSame($old->id, $replacement->id);
        app(WorkflowScheduler::class)->run($replacement->id);
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_target_mutations_are_rejected_once_stabilization_started(): void
    {
        $target = $this->timedWorkflow();
        $this->observe($target['run'], now()->getTimestampMs());
        foreach (['pause', 'resume', 'settings_apply'] as $operation) {
            try {
                app(ExactTargets::class)->plan($target['actor'], $target['run'], $operation, $operation === 'settings_apply' ? ['ignore_broken_sensors' => false] : [], (string) Str::uuid());
                $this->fail('Mutation was accepted within stabilization');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('changed_plan', $failure->getMessage());
            }
        }
    }

    public function test_positive_hashrate_dip_does_not_invent_a_continuity_gap(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30, 60] as $offset) {
            $this->observe($target['run'], $start + $offset * 1000);
        }
        $id = $this->observe($target['run'], $start + 90000, ['hashrate_ths' => 0.5]);
        $state = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first())['state'];
        $this->assertSame('testing', $state['status']);
        $this->assertSame(30000, $state['elapsed_ms']);
    }

    public function test_running_and_unknown_mutations_prevent_timing_appends(): void
    {
        $target = $this->timedWorkflow(false);
        $manifest = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'settings_apply', ['ignore_broken_sensors' => false], (string) Str::uuid());
        DB::table('target_attempts')->insert(['manifest_id' => $manifest, 'state' => 'running', 'job_id' => (string) Str::uuid(), 'started_at' => now(), 'deadline_at' => now()->addSeconds(10)]);
        foreach (['running', 'unknown'] as $state) {
            DB::table('target_attempts')->where('manifest_id', $manifest)->update(['state' => $state]);
            try {
                $this->observe($target['run'], now()->getTimestampMs());
                $this->fail('An unresolved mutation credited timing');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('unresolved_outcome', $failure->getMessage());
            }
        }
        $this->assertSame(0, DB::table('test_timing_events')->count());
    }

    public function test_same_timestamp_requires_identical_complete_input_even_with_new_key(): void
    {
        $target = $this->timedWorkflow();
        $at = now()->getTimestampMs();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $facts = ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450];
        $source = ['ref' => 'synthetic/same-time', 'sha256' => hash('sha256', 'original')];
        $first = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'original-key'), $at, $facts, $source);
        $this->assertSame($first, app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'new-key'), $at, $facts, $source));
        foreach ([[$facts, ['ref' => 'synthetic/changed-source', 'sha256' => hash('sha256', 'changed')]], [array_replace($facts, ['hashrate_ths' => 194]), $source]] as [$changedFacts, $changedSource]) {
            try {
                app(TimedTests::class)->record($run->id, $run->version, hash('sha256', json_encode([$changedFacts, $changedSource])), $at, $changedFacts, $changedSource);
                $this->fail('Conflicting same-time evidence was accepted');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('conflicting_timing_evidence', $failure->getMessage());
            }
        }
        $this->assertSame(1, DB::table('test_timing_events')->count());
    }

    public function test_legacy_sample_timing_without_component_reference_continues(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();

        $timing = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'legacy-sample'), $sample->source_at_ms, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450], ['ref' => 'telemetry-samples/'.$sampleId, 'sha256' => $sample->content_hash]);

        $this->assertSame($timing, DB::table('test_timing_events')->value('id'));
        $this->assertSame(0, DB::table('component_evidence')->count());
    }

    public function test_verified_resume_prevents_pre_stabilization_mutations(): void
    {
        $target = $this->timedWorkflow();
        foreach (['pause', 'resume', 'settings_apply'] as $operation) {
            try {
                app(ExactTargets::class)->plan($target['actor'], $target['run'], $operation, $operation === 'settings_apply' ? ['ignore_broken_sensors' => false] : [], (string) Str::uuid());
                $this->fail('A later mutation reused old resume proof');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('changed_plan', $failure->getMessage());
            }
        }
    }

    public function test_backwards_timing_uses_the_writer_conflict_contract(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->observe($target['run'], $start);
        $this->observe($target['run'], $start + 30000);
        try {
            $this->observe($target['run'], $start + 15000);
            $this->fail('Backwards timing must be rejected.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('conflicting_timing_evidence', $failure->getMessage());
        }
        $this->assertSame(2, DB::table('test_timing_events')->where('workflow_id', $target['run'])->count());
    }

    public function test_ingestion_latency_does_not_change_source_continuity(): void
    {
        config(['profiles.defaults.test_policy.sample_seconds' => 5, 'profiles.defaults.test_policy.max_gap_seconds' => 5, 'profiles.defaults.test_policy.stabilization_seconds' => 10]);
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 5000, 10000, 15000] as $offset) {
            $this->timingClock($target['run'], $start + $offset + 6000);
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $id = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'latency-'.$offset), $start + $offset, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450, 'accepted_shares' => $offset], ['ref' => 'synthetic/latency', 'sha256' => hash('sha256', 'latency')]);
        }
        $document = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertSame('testing', $document['state']['status']);
        $this->assertSame(5000, $document['state']['elapsed_ms']);
        $this->assertSame(0, $document['state']['interruptions']);
    }

    public function test_malformed_source_shapes_use_the_writer_failure_contract(): void
    {
        $target = $this->timedWorkflow();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        foreach ([[], ['ref' => [], 'sha256' => hash('sha256', 'bad')], ['ref' => 'synthetic/bad', 'sha256' => false]] as $source) {
            try {
                app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'bad-source'), now()->getTimestampMs(), [], $source);
                $this->fail('Malformed sources must be structured workflow failures.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        $this->assertSame(0, DB::table('test_timing_events')->where('workflow_id', $run->id)->count());
    }

    public function test_future_timing_sources_do_not_advance_state(): void
    {
        $target = $this->timedWorkflow();
        try {
            app(TimedTests::class)->record($target['run'], 6, hash('sha256', 'future'), now()->getTimestampMs() + 300001, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450], ['ref' => 'synthetic/future', 'sha256' => hash('sha256', 'future')]);
            $this->fail('Future source time must be rejected.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('conflicting_timing_evidence', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('test_timing_events')->count());
        $this->assertSame('resuming', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    /** @return array<string, array{string, bool}> */
    public static function startupPausePolicies(): array
    {
        return [
            'contaminate before stabilization' => ['contaminate', false],
            'contaminate during stabilization' => ['contaminate', true],
            'reset before stabilization' => ['reset', false],
            'reset during stabilization' => ['reset', true],
        ];
    }

    #[DataProvider('startupPausePolicies')]
    public function test_startup_pause_requires_new_authorized_resume_under_either_policy(string $continuity, bool $stabilizing): void
    {
        config(['profiles.defaults.test_policy.continuity' => $continuity]);
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        if ($stabilizing) {
            $this->observe($target['run'], $start);
            app(Workflows::class)->advance($target['run'], 6, 'stabilizing', 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        }
        $id = $this->observe($target['run'], $start + 30000, ['mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0]);
        $document = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertSame('waiting', $document['state']['status']);
        $this->assertSame($start + 30000, $document['state']['resume_after_ms']);
        $this->assertNull($document['state']['startup_at_ms']);
        foreach ([60000, 90000, 120000] as $offset) {
            $id = $this->observe($target['run'], $start + $offset);
            $document = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
            $this->assertFalse($document['resume_verified']);
            $this->assertSame([], $document['resume_manifest_ids']);
            $this->assertNull($document['state']['stabilizing_at_ms']);
            $this->assertNull($document['state']['started_at_ms']);
        }
        $this->assertSame(1, DB::table('replay_mutation_effects')->count());
        $this->timingClock($target['run'], $start + 150000);
        foreach (['pause' => [], 'settings_apply' => ['ignore_broken_sensors' => false]] as $operation => $payload) {
            try {
                app(ExactTargets::class)->plan($target['actor'], $target['run'], $operation, $payload, (string) Str::uuid());
                $this->fail('Pause recovery permits only an authorized resume.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('changed_plan', $failure->getMessage());
            }
        }
        $resume = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($resume)['state']);
        foreach ([180000, 210000, 240000] as $offset) {
            $id = $this->observe($target['run'], $start + $offset);
        }
        $document = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertSame([$resume], $document['resume_manifest_ids']);
        $this->assertSame($start + 240000, $document['state']['started_at_ms']);
        $this->assertSame(0, $document['state']['elapsed_ms']);
    }

    public function test_paused_reset_requires_new_stage_bound_resume_and_restabilization(): void
    {
        config(['profiles.defaults.test_policy.continuity' => 'reset']);
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30000, 60000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'reset-'.$offset), $start + $offset, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450, 'accepted_shares' => $offset], ['ref' => 'synthetic/reset-'.$offset, 'sha256' => hash('sha256', 'reset-'.$offset)]);
            if ($offset === 0 || $offset === 60000) {
                app(Workflows::class)->advance($run->id, $run->version, $offset === 0 ? 'stabilizing' : 'testing', 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
            }
        }
        $this->timingClock($target['run'], $start + 90000);
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'reset-pause'), $start + 90000, ['complete' => true, 'mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0], ['ref' => 'synthetic/reset-pause', 'sha256' => hash('sha256', 'reset-pause')]);
        $this->timingClock($run->id, $start + 95000);
        $id = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'unapproved-unpause'), $start + 95000, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450, 'accepted_shares' => 95000], ['ref' => 'synthetic/unapproved-unpause', 'sha256' => hash('sha256', 'unapproved-unpause')]);
        $document = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertFalse($document['resume_verified']);
        $this->assertNull($document['state']['stabilizing_at_ms']);
        Carbon::setTestNow(Carbon::createFromTimestampMs($start + 156000));
        app(WorkflowScheduler::class)->reconcile();
        $recovery = DB::table('workflow_actions')->where('workflow_id', $run->id)->where('operation', 'read')->where('state', 'pending')->where('input->sample_at_ms', intdiv(now()->getTimestampMs(), 30000) * 30000)->first();
        $this->assertNotNull($recovery);
        app(WorkflowScheduler::class)->run($recovery->id);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $recovery->id)->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $run->id)->value('outcome'));
        try {
            app(ExactTargets::class)->plan($target['actor'], $run->id, 'pause', [], (string) Str::uuid());
            $this->fail('Reset recovery permits only resume.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('changed_plan', $failure->getMessage());
        }
        $resume = app(ExactTargets::class)->plan($target['actor'], $run->id, 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($resume)['state']);
        foreach ([180000, 210000, 240000] as $offset) {
            $this->timingClock($run->id, $start + $offset);
            $id = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'new-interval-'.$offset), $start + $offset, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450, 'accepted_shares' => $offset], ['ref' => 'synthetic/new-interval-'.$offset, 'sha256' => hash('sha256', 'new-interval-'.$offset)]);
        }
        $document = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $id)->first());
        $this->assertSame([$resume], $document['resume_manifest_ids']);
        $this->assertSame($start + 240000, $document['state']['started_at_ms']);
        $this->assertSame(0, $document['state']['elapsed_ms']);
    }

    public function test_legacy_active_run_finalizes_blocked_after_lease_expiry(): void
    {
        $target = $this->legacyTimedWorkflow();
        $version = $target['legacy_profile'];
        Carbon::setTestNow(now()->addSeconds(61));
        app(WorkflowScheduler::class)->reconcile();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('finalizing', $run->state);
        $this->assertSame('BLOCKED', $run->outcome);
        $this->assertSame('pending', $run->safety_state);
        $this->assertNull($run->completed_at);
        $this->assertSame($version->id, $run->profile_version_id);
        $this->assertSame($version->configuration, DB::table('profile_versions')->where('id', $version->id)->value('configuration'));
    }

    public function test_legacy_ownership_conflict_does_not_stop_unrelated_reconciliation(): void
    {
        $target = $this->legacyTimedWorkflow();
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        Carbon::setTestNow(now()->addSeconds(61));
        $other = $this->workflowTarget(['mac_address' => '02:60:ed:20:2a:73', 'serial_number' => 'synthetic-other-serial', 'controller_id' => 'synthetic-other-controller']);
        $draft = app(Workflows::class)->create($other['actor'], $other['miner'], $other['slot'], $other['profile'], (string) Str::uuid());
        app(WorkflowScheduler::class)->reconcile();
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertTrue(DB::table('workflow_actions')->where('workflow_id', $draft)->where('operation', 'intake')->where('state', 'pending')->exists());
    }

    /** @return array<string, mixed> */
    private function legacyTimedWorkflow(): array
    {
        $target = $this->timedWorkflow(false);
        $run = (array) DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(Workflows::class)->abort($target['actor'], $target['run'], $run['version'], (string) Str::uuid());
        app(WorkflowLeases::class)->release($run['lease_claim_id'], $run['mac_fence'], $run['slot_fence']);
        $data = config('profiles.defaults');
        $data['test_policy'] = ['duration_seconds' => 1800];
        $profile = app(Profiles::class)->create($target['actor'], 'Synthetic imported legacy run', $data);
        $version = DB::table('profile_versions')->where('profile_id', $profile)->first();
        $target['run'] = (string) Str::ulid();
        $snapshot = json_decode($run['target_snapshot'], true);
        $lease = app(WorkflowLeases::class)->acquire($target['actor'], $target['miner'], $target['slot'], $snapshot['identity']['mac_address'], $target['run'], 60);
        DB::table('workflow_runs')->insert(array_replace($run, ['id' => $target['run'], 'idempotency_key' => (string) Str::uuid(), 'profile_version_id' => $version->id, 'lease_claim_id' => $lease['id'], 'mac_fence' => $lease['mac_fence'], 'slot_fence' => $lease['slot_fence']]));
        $target['legacy_profile'] = $version;

        return $target;
    }

    public function test_terminal_outcome_allows_only_independent_safety_pause(): void
    {
        $target = $this->timedWorkflow();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(Workflows::class)->abort($target['actor'], $run->id, $run->version, (string) Str::uuid());
        foreach (['resume' => [], 'pool_replace' => [], 'settings_apply' => ['ignore_broken_sensors' => false]] as $operation => $payload) {
            try {
                app(ExactTargets::class)->plan($target['actor'], $run->id, $operation, $payload, (string) Str::uuid());
                $this->fail('A terminal run permits only safety pause.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('changed_plan', $failure->getMessage());
            }
        }
        $pause = app(ExactTargets::class)->plan($target['actor'], $run->id, 'pause', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($pause)['state']);
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $run->id)->value('outcome'));
    }
}
