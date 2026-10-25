<?php

namespace Tests\Database;

use App\Application\ExactTargets;
use App\Application\FirmwareTransitions;
use App\Application\Telemetry;
use App\Application\TimedTests;
use App\Application\WorkflowScheduler;
use App\Domain\ComponentEvidence;
use App\Domain\TargetManifest;
use App\Domain\TelemetrySample;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Livewire\WorkflowIndex;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TimedWorkflowFixtures;
use Tests\TestCase;
use Tests\Unit\FirmwareDriverTest;

class TelemetryTest extends TestCase
{
    use TimedWorkflowFixtures;

    /** @return array<string, array{bool}> */
    public static function reportedFaultPhases(): array
    {
        return ['startup' => [false], 'timed interval' => [true]];
    }

    #[DataProvider('reportedFaultPhases')]
    public function test_reported_faults_cannot_receive_healthy_timing_credit(bool $afterStartup): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class($start + ($afterStartup ? 90000 : 0)) extends ReplayTelemetry
        {
            public function __construct(private int $faultAt) {}

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                if ($capture['observed_at_ms'] >= $this->faultAt) {
                    $raw = json_decode($capture['raw'], true);
                    $raw['faults'] = ['dead_board'];
                    $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
                }

                return $capture;
            }
        });
        foreach ([0, 30000, 60000, 90000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        }
        $sample = app(Telemetry::class)->document(DB::table('telemetry_samples')->orderByDesc('sequence')->first());
        $this->assertTrue($sample['complete']);
        $this->assertSame(['dead_board'], $sample['fields']['faults']['value']);
        $timing = app(TimedTests::class)->document(DB::table('test_timing_events')->orderByDesc('sequence')->first());
        $this->assertFalse($timing['healthy']);
        $this->assertSame(0, $timing['state']['elapsed_ms']);
        $this->assertSame($afterStartup ? 'contaminated' : 'waiting', $timing['state']['status']);
    }

    public function test_flat_share_counts_cannot_complete_stabilization(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['shares']['accepted'] = 0;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        foreach ([0, 30000, 60000, 90000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        }
        $timing = app(TimedTests::class)->document(DB::table('test_timing_events')->orderByDesc('sequence')->first());
        $this->assertFalse($timing['healthy']);
        $this->assertSame(0, $timing['input']['facts']['accepted_shares']);
        $this->assertNull($timing['state']['started_at_ms']);
        $this->assertSame(0, $timing['state']['elapsed_ms']);
    }

    public function test_generated_shares_continue_past_fixture_end_and_hold_during_late_pause(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $counts = [];
        foreach ([0, 1740000, 1770000, 1800000, 1830000, 1860000, 1890000, 1920000, 1950000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            if ($offset === 1890000 || $offset === 1920000) {
                $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
                $state['runtime'] = ['mining' => $offset === 1920000, 'paused' => $offset === 1890000];
                DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
            }
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->getTimestampMs()], (string) Str::uuid(), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            app(Telemetry::class)->store($action, $run, $capture);
            $counts[$offset] = json_decode($capture['raw'], true)['shares']['accepted'];
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed']);
        }
        foreach ([1770000, 1800000, 1830000, 1860000] as $offset) {
            $this->assertGreaterThan($counts[$offset - 30000], $counts[$offset]);
        }
        $this->assertSame($counts[1860000], $counts[1890000]);
        $this->assertSame($counts[1890000], $counts[1920000]);
        $this->assertGreaterThan($counts[1920000], $counts[1950000]);
        $this->assertSame($counts[1830000] - $counts[1800000], $counts[1950000] - $counts[1920000]);
    }

    public function test_generated_share_counts_hold_during_pause_and_do_not_catch_up_on_resume(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $counts = [];
        foreach ([0, 30000, 60000, 90000, 120000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            if ($offset === 60000 || $offset === 90000) {
                $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
                $state['runtime'] = ['mining' => $offset === 90000, 'paused' => $offset === 60000];
                DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state, JSON_THROW_ON_ERROR)]);
            }
            app(Telemetry::class)->scheduleNext($target['run']);
            $id = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id');
            app(WorkflowScheduler::class)->run($id);
            $counts[$offset] = json_decode(DB::table('telemetry_artifacts')->where('action_id', $id)->value('raw'), true)['shares']['accepted'];
        }
        $this->assertGreaterThan($counts[0], $counts[30000]);
        $this->assertSame($counts[30000], $counts[60000]);
        $this->assertSame($counts[60000], $counts[90000]);
        $this->assertGreaterThan($counts[90000], $counts[120000]);
    }

    public function test_timing_commit_survives_same_worker_deadline_finalization(): void
    {
        $target = $this->timedWorkflow();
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
        $this->assertSame(1, DB::table('test_timing_events')->where('idempotency_key', hash('sha256', $id))->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    /** @return array<string, array{string}> */
    public static function duplicateRecoveryModes(): array
    {
        return ['late finalization' => ['finalize'], 'expired restart' => ['expired'], 'exhausted restart' => ['exhausted'], 'cancellation' => ['cancel'], 'incompatible component schema' => ['schema'], 'invalid sample' => ['bad_sample'], 'invalid component' => ['bad_component']];
    }

    #[DataProvider('duplicateRecoveryModes')]
    public function test_untimed_duplicate_survives_deadline_and_restart_without_interval_credit(string $mode): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class($start) extends ReplayTelemetry
        {
            private ?string $raw = null;

            public function __construct(private int $start) {}

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $this->raw ??= $capture['raw'];
                $capture['raw'] = $this->raw;
                $capture['observed_at_ms'] = $this->start;

                return $capture;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $this->timingClock($target['run'], $start + 30000);
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id');
        if ($mode === 'finalize') {
            $this->app->instance(Telemetry::class, new class extends Telemetry
            {
                public function execute(\stdClass $action, \stdClass $run, int $remainingMs, \Closure $cancelled): array
                {
                    $result = parent::execute($action, $run, $remainingMs, $cancelled);
                    Carbon::setTestNow(now()->addSeconds(11));

                    return $result;
                }
            });
            app(WorkflowScheduler::class)->run($id);
        } else {
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
            if ($mode === 'schema') {
                $sample = DB::table('telemetry_samples')->where('action_id', $id)->first();
                $this->importEvidence('component_evidence', fn () => DB::table('component_evidence')->where('sample_id', $sample->id)->update(['schema_version' => strtoupper(ComponentEvidence::VERSION)]));
            }
            if (in_array($mode, ['bad_sample', 'bad_component'], true)) {
                $sample = DB::table('telemetry_samples')->where('action_id', $id)->first();
                $table = $mode === 'bad_sample' ? 'telemetry_samples' : 'component_evidence';
                $this->importEvidence($table, fn () => DB::table($table)->where($mode === 'bad_sample' ? 'id' : 'sample_id', $sample->id)->update(['document' => '{}', 'content_hash' => hash('sha256', '{}')]));
            }
            if ($mode === 'cancel') {
                app(WorkflowScheduler::class)->cancel($target['actor'], $id);
            } else {
                Carbon::setTestNow($mode === 'expired' ? Carbon::parse($action->expires_at)->addSecond() : now()->addSeconds(11));
                app(WorkflowScheduler::class)->reconcile();
            }
        }
        if (in_array($mode, ['schema', 'bad_sample', 'bad_component'], true)) {
            $this->assertSame('failed', DB::table('workflow_actions')->where('id', $id)->value('state'));
            $this->assertFalse(DB::table('workflow_action_results')->where('action_id', $id)->where('code', 'success')->exists());
            $this->assertSame(1, DB::table('test_timing_events')->count());

            return;
        }
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $row = DB::table('workflow_action_results')->where('action_id', $id)->first();
        $this->assertSame('success', $row->code);
        $result = json_decode($row->document, true)['result'];
        $sample = DB::table('telemetry_samples')->where('action_id', $id)->first();
        $this->assertSame('duplicate', $sample->ordering);
        $this->assertTrue($result['duplicate_noop']);
        $this->assertSame($sample->id, $result['sample_id']);
        $this->assertSame($sample->content_hash, $result['sample_sha256']);
        $component = DB::table('component_evidence')->where('sample_id', $sample->id)->first();
        $this->assertSame($component->id, $result['component_id']);
        $this->assertSame($component->content_hash, $result['component_sha256']);
        $this->assertSame(1, DB::table('test_timing_events')->count());
        $this->assertSame(2, DB::table('telemetry_artifacts')->count());
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_historical_metadata_must_match_the_retained_capture(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('telemetry_samples')->first();
        foreach (['collected_at_ms' => 0, 'source_at_ms' => 0, 'source_class' => 'observed', 'agent_version' => 'foreign-agent'] as $field => $value) {
            $sample = clone $original;
            $document = json_decode($sample->document, true);
            $sample->parser_version = $document['parser_version'] = 'historical-parser';
            $document[$field] = $value;
            if ($field === 'source_at_ms') {
                $sample->source_at_ms = $value;
            }
            $sample->document = json_encode($document, JSON_THROW_ON_ERROR);
            $sample->content_hash = hash('sha256', $sample->document);
            try {
                app(Telemetry::class)->document($sample);
                $this->fail('Historical metadata must match immutable raw provenance.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
    }

    public function test_sample_documents_reject_duplicate_object_members(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('telemetry_samples')->first();
        foreach ([TelemetrySample::PARSER, 'historical-telemetry-0.9'] as $parser) {
            $row = clone $original;
            $document = json_decode($row->document, true);
            $row->parser_version = $document['parser_version'] = $parser;
            $reordered = array_reverse($document, true);
            $row->document = json_encode($reordered, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            $row->content_hash = hash('sha256', $row->document);
            $this->assertSame($reordered, app(Telemetry::class)->document($row));
            $valid = json_encode($document, JSON_THROW_ON_ERROR);
            foreach ([
                '{"complete":false,'.substr($valid, 1),
                '{"comple\\u0074e":false,'.substr($valid, 1),
                str_replace('"fields":{', '"fields":{"mining":{"value":false},', $valid),
            ] as $ambiguous) {
                $row->document = $ambiguous;
                $row->content_hash = hash('sha256', $ambiguous);
                try {
                    app(Telemetry::class)->document($row);
                    $this->fail('Ambiguous telemetry document members must be rejected.');
                } catch (WorkflowFailure $failure) {
                    $this->assertSame('malformed_result', $failure->getMessage());
                }
            }
        }
        $this->assertSame((array) $original, (array) DB::table('telemetry_samples')->first());
    }

    public function test_historical_sample_shape_is_checked_before_display(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('telemetry_samples')->first();
        foreach (['fields' => null, 'warnings' => 'invalid', 'field' => ['value' => 1]] as $container => $value) {
            $sample = clone $original;
            $document = json_decode($sample->document, true);
            $sample->parser_version = $document['parser_version'] = 'historical-parser';
            if ($container === 'field') {
                $document['fields'] = ['hashrate_ths' => $value];
            } else {
                $document[$container] = $value;
            }
            $sample->document = json_encode($document, JSON_THROW_ON_ERROR);
            $sample->content_hash = hash('sha256', $sample->document);
            try {
                app(Telemetry::class)->document($sample);
                $this->fail('Malformed historical telemetry must not reach rendering.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        $import = (array) $sample;
        unset($import['sequence']);
        $import['id'] = (string) Str::ulid();
        DB::table('telemetry_samples')->insert($import);
        $this->actingAs($target['actor']);
        Livewire::withQueryParams(['run' => $target['run'], 'sample' => $import['id']])->test(WorkflowIndex::class)
            ->assertSee('Telemetry interpretation unavailable')
            ->assertSee($sample->artifact_id);
    }

    public function test_current_sample_parser_rejects_measurements_not_in_the_raw_capture(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('telemetry_samples')->first();
        foreach (['hashrate_ths', 'mining'] as $field) {
            $sample = clone $original;
            $document = json_decode($sample->document, true);
            $document['fields'][$field]['value'] = $field === 'mining' ? false : 0;
            $sample->document = json_encode($document, JSON_THROW_ON_ERROR);
            $sample->content_hash = hash('sha256', $sample->document);
            try {
                app(Telemetry::class)->document($sample);
                $this->fail('A sample hash cannot authorize measurements absent from the raw capture.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        $sample = clone $original;
        $document = json_decode($sample->document, true);
        $sample->schema_version = $document['schema_version'] = 'synthetic-foreign-schema';
        $sample->document = json_encode($document, JSON_THROW_ON_ERROR);
        $sample->content_hash = hash('sha256', $sample->document);
        $this->expectException(WorkflowFailure::class);
        app(Telemetry::class)->document($sample);
    }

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
            $this->assertSame('present', $document['fields']['faults']['state']);
            $this->assertSame(200, $document['fields']['theoretical_hashrate_ths']['value']);
            $this->assertSame(false, $document['fields']['paused']['value']);
            $this->assertSame($target['profile'], $sample->profile_version_id);
            $this->assertSame(ReplayTelemetry::VERSION, $document['agent_version']);
            $provenance = json_decode(DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->value('provenance'), true);
            $this->assertSame('synthetic-vnish-status-v1', $provenance['fixture_api_version']);
            $this->assertSame('1.1', $provenance['runtime_api_version']);
            $this->assertSame('generated from fake runtime unless present in source', $provenance['board_activity_semantics']);
            $this->assertTrue($document['fields']['boards']['value'][0]['active']);
            $next = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->first();
            $this->assertSame(30000, Carbon::parse($next->due_at)->getTimestampMs() - $sample->source_at_ms);
            DB::table('jobs')->delete();
            $scheduler->reconcile();
            $this->assertSame(1, DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->count());
        }
        $this->assertSame(4, DB::table('telemetry_artifacts')->count());
        $this->assertSame(4, DB::table('telemetry_samples')->count());
        $values = DB::table('telemetry_samples')->orderBy('sequence')->get()->map(fn ($row) => json_decode($row->document, true)['fields']['hashrate_ths']['value'])->all();
        $this->assertSame([193, 193, 194, 194], $values);
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $target['run'])->call('loadRun')->assertSee('Recent telemetry')->assertSee('Complete')->assertSee('Raw artifact');
    }

    public function test_gap_after_stabilization_contaminates_without_counting_unobserved_time(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30, 60, 120] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->first();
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
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->getTimestampMs()], hash('sha256', 'storage-'.$offset), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            app(Telemetry::class)->store($action, $run, $capture);
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed', 'attempt_token' => null]);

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

    public function test_cancellation_after_capture_cannot_append_timing_state(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(TimedTests::class, new class($target['actor']) extends TimedTests
        {
            public function __construct(private User $actor) {}

            public function record(string $runId, int $version, string $key, int $atMs, array $facts, array $source, ?\stdClass $action = null): string
            {
                $id = DB::table('workflow_actions')->where('workflow_id', $runId)->where('state', 'running')->value('id');
                app(WorkflowScheduler::class)->cancel($this->actor, $id);

                return parent::record($runId, $version, $key, $atMs, $facts, $source, $action);
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $action = DB::table('workflow_actions')->where('operation', 'sample')->first();
        app(WorkflowScheduler::class)->run($action->id);
        $this->assertSame(1, DB::table('telemetry_artifacts')->count());
        $this->assertSame(0, DB::table('test_timing_events')->count());
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_binary_boundary_payload_and_versioned_interpretations_are_retained(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                return ['raw' => str_repeat('x', 65535).chr(255), 'observed_at_ms' => now()->getTimestampMs(), 'agent_version' => self::VERSION, 'source_class' => 'synthetic', 'provenance' => ['case' => 'binary-boundary']];
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $raw = DB::table('telemetry_artifacts')->first();
        $this->assertNotNull($raw);
        $this->assertSame(65536, strlen($raw->raw));
        $this->assertSame(chr(255), substr($raw->raw, -1));
        $sample = (array) DB::table('telemetry_samples')->first();
        $document = json_decode($sample['document'], true);
        $this->assertFalse($document['complete']);
        $document['parser_version'] = 'synthetic-parser-2.0';
        $sample['id'] = (string) Str::ulid();
        unset($sample['sequence']);
        $sample['parser_version'] = 'synthetic-parser-2.0';
        $sample['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $sample['content_hash'] = hash('sha256', $sample['document']);
        DB::table('telemetry_samples')->insert($sample);
        $historical = app(Telemetry::class)->document((object) $sample);
        $this->assertSame('synthetic-parser-2.0', $historical['parser_version']);
        $this->assertSame(2, DB::table('telemetry_samples')->where('artifact_id', $raw->id)->count());
        $this->assertSame(1, DB::table('telemetry_artifacts')->count());
    }

    public function test_exhausted_sampling_reads_freeze_blocked_without_hardware_fault_or_lost_safety(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                throw new WorkflowFailure('retryable', noEffect: true);
            }
        });
        $this->timingClock($target['run'], $start);
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        foreach ([0, 2, 4] as $offset) {
            $this->timingClock($target['run'], $start + $offset * 1000);
            app(WorkflowScheduler::class)->run($id);
        }
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $this->assertSame('BLOCKED', $run->outcome);
        $this->assertSame('pending', $run->safety_state);
        $this->assertNull($run->completed_at);
        $this->assertSame(3, DB::table('workflow_action_results')->where('action_id', $id)->count());
        $this->assertSame(0, DB::table('telemetry_artifacts')->count());
    }

    public function test_reparse_after_completion_reuses_raw_and_does_not_rewrite_timing(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        app(WorkflowScheduler::class)->run($id);
        $sample = DB::table('telemetry_samples')->where('action_id', $id)->first();
        $before = DB::table('test_timing_events')->count();
        $this->assertSame($sample->id, app(Telemetry::class)->reparse($target['actor'], $sample->artifact_id));
        $this->assertSame($before, DB::table('test_timing_events')->count());
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
    }

    public function test_consecutive_cancellations_do_not_stop_cadence_and_lease_rejection_does(): void
    {
        $target = $this->timedWorkflow();
        foreach ([1, 2] as $ignored) {
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->cancel($target['actor'], $action->id);
        }
        app(Telemetry::class)->scheduleNext($target['run']);
        $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
        $this->assertNotNull($action);
        Carbon::setTestNow(Carbon::parse($action->due_at));
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        app(WorkflowScheduler::class)->run($action->id);
        $count = DB::table('workflow_actions')->where('operation', 'sample')->count();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(Telemetry::class)->scheduleNext($target['run']);
        $this->assertSame($count, DB::table('workflow_actions')->where('operation', 'sample')->count());
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => $target['miner']]);
        app(WorkflowScheduler::class)->reconcile();
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
    }

    public function test_completed_run_can_append_a_new_interpretation_to_old_parser_evidence(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = (array) DB::table('telemetry_samples')->first();
        $raw = (array) DB::table('telemetry_artifacts')->first();
        $action = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->getTimestampMs()], hash('sha256', 'historical-reparse'), Carbon::now());
        DB::table('workflow_actions')->where('id', $action)->update(['state' => 'completed']);
        $raw['id'] = (string) Str::ulid();
        $raw['action_id'] = $action;
        DB::table('telemetry_artifacts')->insert($raw);
        $sample['id'] = (string) Str::ulid();
        $sample['action_id'] = $action;
        $sample['workflow_version'] = DB::table('workflow_actions')->where('id', $action)->value('workflow_version');
        $sample['artifact_id'] = $raw['id'];
        $sample['parser_version'] = 'synthetic-parser-previous';
        unset($sample['sequence']);
        $document = json_decode($sample['document'], true);
        $document['artifact_id'] = $raw['id'];
        $document['parser_version'] = $sample['parser_version'];
        $sample['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $sample['content_hash'] = hash('sha256', $sample['document']);
        DB::table('telemetry_samples')->insert($sample);
        DB::table('workflow_runs')->where('id', $target['run'])->update(['state' => 'completed', 'outcome' => 'BLOCKED', 'completed_at' => now()]);
        $before = DB::table('test_timing_events')->count();
        $id = app(Telemetry::class)->reparse($target['actor'], $raw['id']);
        $this->assertNotSame($sample['id'], $id);
        $this->assertSame(1, DB::table('component_evidence')->where('sample_id', $id)->count());
        $this->assertSame(2, DB::table('telemetry_samples')->where('artifact_id', $raw['id'])->count());
        $this->assertSame($id, app(Telemetry::class)->reparse($target['actor'], $raw['id']));
        $this->assertSame($before, DB::table('test_timing_events')->count());
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame($sample['parser_version'], app(Telemetry::class)->document((object) $sample)['parser_version']);
    }

    public function test_cancellation_after_committed_timing_completes_the_action(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(TimedTests::class, new class($target['actor']) extends TimedTests
        {
            public function __construct(private User $actor) {}

            public function record(string $runId, int $version, string $key, int $atMs, array $facts, array $source, ?\stdClass $action = null): string
            {
                $id = parent::record($runId, $version, $key, $atMs, $facts, $source, $action);
                app(WorkflowScheduler::class)->cancel($this->actor, $action->id);

                return $id;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $action = DB::table('workflow_actions')->where('operation', 'sample')->first();
        app(WorkflowScheduler::class)->run($action->id);
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $action->id)->value('state'));
        $this->assertSame(1, DB::table('test_timing_events')->count());
        $this->assertSame(0, DB::table('workflow_action_cancellations')->where('action_id', $action->id)->count());
        $this->assertSame('success', DB::table('workflow_action_results')->where('action_id', $action->id)->value('code'));
    }

    public function test_recovery_reuses_the_interpretation_bound_to_committed_timing(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $current = app(Telemetry::class)->store($action, $run, $capture);
        $old = (array) DB::table('telemetry_samples')->where('id', $current)->first();
        unset($old['sequence']);
        $old['id'] = (string) Str::ulid();
        $old['parser_version'] = 'synthetic-parser-previous';
        $document = json_decode($old['document'], true);
        $document['parser_version'] = $old['parser_version'];
        $old['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $old['content_hash'] = hash('sha256', $old['document']);
        DB::table('telemetry_samples')->insert($old);
        app(TimedTests::class)->record($run->id, $run->version, hash('sha256', $id), $old['source_at_ms'], ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450], $this->componentSource($old['id']), $action);
        $result = app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
        $this->assertSame($old['id'], $result['sample_id']);
        $this->assertSame(2, DB::table('telemetry_samples')->count());
        $this->assertSame(1, DB::table('test_timing_events')->count());
    }

    public function test_any_differing_same_time_hash_keeps_repeated_payload_conflicting(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([1, 2, 2] as $index => $value) {
            $this->timingClock($target['run'], $start + $index * 30000);
            $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->getTimestampMs()], hash('sha256', 'same-time-'.$index), Carbon::now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $action = DB::table('workflow_actions')->where('id', $id)->first();
            $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
            $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
            $capture['raw'] = json_encode(['mining' => true, 'hashrate_ths' => $value], JSON_THROW_ON_ERROR);
            $capture['observed_at_ms'] = $start;
            app(Telemetry::class)->store($action, $run, $capture);
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed', 'attempt_token' => null]);
        }
        $this->assertSame(['ordered', 'conflicting', 'conflicting'], DB::table('telemetry_samples')->orderBy('sequence')->pluck('ordering')->all());
    }

    public function test_committed_watchdog_recovery_does_not_require_a_source_input(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(TimedTests::class)->record($run->id, $run->version, hash('sha256', 'waiting-for-startup'), $start, ['complete' => true, 'mining' => false, 'paused' => false, 'hashrate_ths' => 0, 'power_w' => 0], ['ref' => 'synthetic/startup', 'sha256' => hash('sha256', 'synthetic startup')]);
        $this->timingClock($target['run'], $start + 300000);
        $id = app(WorkflowScheduler::class)->schedule($run->id, 'sample', ['sample_at_ms' => now()->getTimestampMs()], hash('sha256', 'watchdog-recovery'), Carbon::now());
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $sample = app(Telemetry::class)->store($action, $run, $capture);
        $timing = app(TimedTests::class)->watchdog($action, $run);
        $this->assertNotNull($timing);
        $result = app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
        $this->assertSame('BLOCKED', $result['outcome']);
        $this->assertSame($sample, $result['sample_id']);
        $this->assertSame(2, DB::table('test_timing_events')->count());
    }

    public function test_replay_origin_survives_due_time_rewrites(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        app(Telemetry::class)->scheduleNext($target['run']);
        $first = DB::table('workflow_actions')->where('operation', 'sample')->first();
        DB::table('workflow_actions')->where('id', $first->id)->update(['due_at' => now()->addSeconds(45), 'state' => 'cancelled']);
        $this->timingClock($target['run'], $start + 60000);
        $id = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => $start + 60000], hash('sha256', 'stable-origin'), Carbon::now());
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running']);
        $capture = app(ReplayTelemetry::class)->collect($target['run'], 10000, fn () => false);
        $raw = json_decode($capture['raw'], true);
        $this->assertSame(194, $raw['hashrate_ths']);
        $this->assertSame([], $raw['pools']);
        $this->assertSame(426000, $capture['provenance']['fixture_time_ms']);
    }

    public function test_later_reinterpretation_does_not_shift_capture_cadence(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
        }
        $next = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
        app(WorkflowScheduler::class)->cancel($target['actor'], $next->id);
        $this->timingClock($target['run'], $start + 45000);
        $old = (array) DB::table('telemetry_samples')->orderBy('sequence')->first();
        unset($old['sequence']);
        $old['id'] = (string) Str::ulid();
        $old['parser_version'] = 'synthetic-reparse-version';
        $old['recorded_at'] = now()->format('Y-m-d H:i:s.v');
        $document = json_decode($old['document'], true);
        $document['parser_version'] = $old['parser_version'];
        $old['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $old['content_hash'] = hash('sha256', $old['document']);
        DB::table('telemetry_samples')->insert($old);
        app(Telemetry::class)->scheduleNext($target['run']);
        $next = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
        $this->assertSame($start + 90000, Carbon::parse($next->due_at)->getTimestampMs());
    }

    public static function postTransitionFirmwareCases(): array
    {
        return [
            'verified destination' => ['verified', null],
            'unapproved destination' => ['wrong_firmware', 'firmware_conflict'],
            'damaged proof cannot approve the original firmware' => ['damaged_proof', 'firmware_conflict'],
            'swapped identity' => ['wrong_identity', 'identity_conflict'],
        ];
    }

    #[DataProvider('postTransitionFirmwareCases')]
    public function test_telemetry_uses_verified_firmware_without_rewriting_intake(string $mode, ?string $warning): void
    {
        $target = $this->timedWorkflow(false);
        $snapshot = DB::table('workflow_runs')->where('id', $target['run'])->value('target_snapshot');
        $observations = DB::table('miner_observations')->orderBy('id')->get()->toJson();
        $request = FirmwareDriverTest::request('vnish');
        $manifest = app(FirmwareTransitions::class)->plan($target['actor'], $target['run'], $request, (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($manifest)['state']);
        $resume = app(ExactTargets::class)->plan($target['actor'], $target['run'], 'resume', [], (string) Str::uuid());
        $this->assertSame('verified', app(ExactTargets::class)->execute($resume)['state']);
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        if ($mode === 'wrong_firmware') {
            $state['identity']['firmware_version'] = 'synthetic-unapproved';
        } elseif ($mode === 'damaged_proof') {
            $state['identity']['firmware_version'] = json_decode($snapshot, true)['firmware_version'];
            $verification = DB::table('target_evidence')->where('manifest_id', $manifest)->where('phase', 'firmware_verification')->first();
            DB::table('target_evidence')->insert(['id' => (string) Str::ulid(), 'manifest_id' => $manifest, 'phase' => 'firmware_verification', 'document' => $verification->document, 'content_hash' => str_repeat('0', 64), 'recorded_at' => now()]);
        } elseif ($mode === 'wrong_identity') {
            $state['identity']['mac_address'] = '020000000099';
        }
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        $sample = app(Telemetry::class)->document(DB::table('telemetry_samples')->orderByDesc('sequence')->first());
        $this->assertSame($warning === null, $sample['complete']);
        if ($warning === null) {
            $this->assertNotContains('firmware_conflict', $sample['warnings']);
            $this->assertSame('synthetic-2.0', $sample['target_identity']['firmware_version']);
            $evaluation = json_decode(DB::table('test_evaluations')->orderByDesc('recorded_at')->value('document'), true);
            $this->assertFalse($evaluation['inputs']['configuration_proof']['verified'], 'Firmware proof does not replace the missing profile-bound settings contract.');
        } else {
            $this->assertContains($warning, $sample['warnings']);
        }
        $this->assertSame($snapshot, DB::table('workflow_runs')->where('id', $target['run'])->value('target_snapshot'));
        $this->assertSame($observations, DB::table('miner_observations')->orderBy('id')->get()->toJson());
    }

    public function test_unapproved_firmware_cannot_credit_timing(): void
    {
        $target = $this->timedWorkflow();
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['identity']['firmware_version'] = 'synthetic-unapproved';
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $saved = app(Telemetry::class)->document(DB::table('telemetry_samples')->first());
        $this->assertFalse($saved['complete']);
        $this->assertContains('firmware_conflict', $saved['warnings']);
        $this->assertSame('synthetic-unapproved', $saved['target_identity']['firmware_version']);
    }

    public function test_self_consistent_fake_pools_must_match_the_frozen_profile(): void
    {
        $target = $this->timedWorkflow();
        $pools = [['url' => 'stratum+tcp://synthetic-private-redaction.example.invalid:3333', 'worker' => 'synthetic.private.redaction.worker', 'secret_reference' => 'pool:synthetic-private-redaction-reference']];
        $state = json_decode(DB::table('replay_target_states')->where('workflow_id', $target['run'])->value('state'), true);
        $state['encrypted_pools'] = Crypt::encryptString(json_encode($pools, JSON_THROW_ON_ERROR));
        $state['pools_hash'] = TargetManifest::payloadHash($pools, (string) config('app.key'));
        DB::table('replay_target_states')->where('workflow_id', $target['run'])->update(['state' => json_encode($state)]);
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $saved = app(Telemetry::class)->document(DB::table('telemetry_samples')->first());
        $this->assertFalse($saved['complete']);
        $this->assertContains('pool_configuration_conflict', $saved['warnings']);
        $this->assertNull($saved['fields']['pools']['value']);
        $this->assertSame('unreadable', $saved['fields']['pools']['state']);
        $artifact = DB::table('telemetry_artifacts')->first();
        foreach ($pools[0] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $artifact->raw);
            $this->assertStringNotContainsString($privateValue, json_encode($saved));
        }
        $this->assertStringContainsString('redacted before persistence', $artifact->provenance);
    }

    public function test_exhausted_restart_preserves_committed_sample_timing(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $sampleId = app(Telemetry::class)->store($action, $run, $capture);
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        $timing = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', $id), $sample->source_at_ms, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450], $this->componentSource($sampleId), $action);
        Carbon::setTestNow(now()->addSeconds(11));
        app(WorkflowScheduler::class)->reconcile();
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $run->id)->value('outcome'));
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($timing, $result['timing_id']);
        $this->assertSame($sampleId, $result['sample_id']);
        $this->assertSame($sample->content_hash, $result['sample_sha256']);
        $this->assertTrue($result['committed_before_recovery']);
        $this->assertSame(1, DB::table('test_timing_events')->count());
    }
}
