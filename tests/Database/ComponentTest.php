<?php

namespace Tests\Database;

use App\Application\Components;
use App\Application\Profiles;
use App\Application\Telemetry;
use App\Application\TimedTests;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\ComponentEvidence;
use App\Domain\TelemetrySample;
use App\Domain\TestTiming;
use App\Domain\WorkflowFailure;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Livewire\WorkflowIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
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

class ComponentTest extends TestCase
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

    public function test_component_facts_link_to_immutable_raw_and_render_without_policy(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $row = DB::table('component_evidence')->first();
        $this->assertNotNull($row);
        $this->assertSame($row->id, app(Components::class)->extract($sample->id));
        $document = app(Components::class)->document($row);
        $this->assertSame($sample->artifact_id, $row->artifact_id);
        $this->assertSame(ComponentEvidence::PARSER, $row->parser_version);
        $this->assertSame($sample->ordering, $document['ordering']);
        $this->assertSame('telemetry-artifacts/'.$sample->artifact_id, $document['raw_ref']);
        $this->assertArrayNotHasKey('outcome', $document);
        $historical = (array) $row;
        $historical['id'] = (string) Str::ulid();
        $historical['parser_version'] = 'synthetic-components-0.9';
        $old = $document;
        $old['parser_version'] = $historical['parser_version'];
        $historical['document'] = json_encode($old, JSON_THROW_ON_ERROR);
        $historical['content_hash'] = hash('sha256', $historical['document']);
        DB::table('component_evidence')->insert($historical);
        $this->assertSame('synthetic-components-0.9', app(Components::class)->document((object) $historical)['parser_version']);
        $this->actingAs($target['actor'])->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample->id]))->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertContent(DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->value('raw'));
        $this->get(route('workflow.sample.raw', ['workflow' => (string) Str::ulid(), 'sample' => $sample->id]))->assertNotFound();
        $this->assertNull(DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        Livewire::actingAs($target['actor'])->test(WorkflowIndex::class)->set('selectedRun', $target['run'])->call('loadRun')->assertSee('Component evidence')->assertSee('board/0')->assertSee('observed_chips')->assertSee('Source path')->assertSee('synthetic-components-0.9')->assertSee(ComponentEvidence::PARSER)->assertSee('Collection boards: present')->assertSee('Location light absent');
        $migration = require database_path('migrations/2026_10_14_030000_create_component_evidence.php');
        $migration->up();
        $this->expectException(QueryException::class);
        DB::table('component_evidence')->update(['document' => '{}']);
    }

    public static function legacyComponentParsers(): array
    {
        return [
            '1.0 aggregate fan identity' => ['asicrs-components-1.0', [['chain' => 'bad'], ['chain' => 1, 'fan_rpm' => [4000]]], 'fans', 'malformed', 'present'],
            '1.1 ambiguous reporter RPM' => ['asicrs-components-1.1', [['chain' => 1, 'fan_rpm' => [0]], ['chain' => 1, 'boardId' => 2]], 'fans', 'conflicting', 'conflicting'],
            '1.2 aggregate sensor identity' => ['asicrs-components-1.2', [['chain' => 'bad'], ['chain' => 1, 'chip_temp_c' => 50]], 'sensors', 'malformed', 'present'],
            '1.3 aggregate chip identity' => ['asicrs-components-1.3', [['chain' => 'bad'], ['chain' => 1, 'asicCount' => 108]], 'chips', 'malformed', 'present'],
            '1.4 standalone fan identity' => ['asicrs-components-1.4', [], 'fans', 'malformed', 'malformed'],
        ];
    }

    #[DataProvider('legacyComponentParsers')]
    public function test_changed_component_parser_appends_without_reinterpreting_legacy_rows(string $parser, array $boards, string $group, string $oldState, string $newState): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $raw = json_decode($capture['raw'], true);
        $raw['boards'] = $boards;
        if ($parser === 'asicrs-components-1.4') {
            $raw['fans'] = [['rpm' => 4000, 'required' => false, 'status' => 'running']];
        }
        $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);
        $sampleId = app(Telemetry::class)->store($action, $run, $capture);
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        $artifact = DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->first();
        $measurement = app(Telemetry::class)->document($sample);
        $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
        $legacy = ComponentEvidence::parse($artifact->raw, $artifact->source_at_ms, $measurement['collected_at_ms'], $policy['max_gap_seconds'] * 1000, $sample->ordering);
        $legacy['parser_version'] = $parser;
        $legacy['groups'][$group] = $oldState;
        if ($parser === 'asicrs-components-1.1') {
            foreach ($legacy['facts'] as &$fact) {
                if ($fact['kind'] === 'fan') {
                    $fact['state'] = 'present';
                    $fact['value'] = 0;
                    $legacy['warnings'] = array_values(array_diff($legacy['warnings'], [$fact['path'].':conflicting']));
                }
            }
            unset($fact);
        }
        if ($parser === 'asicrs-components-1.4') {
            foreach ($legacy['facts'] as &$fact) {
                if ($fact['kind'] === 'fan' && $fact['field'] !== 'id') {
                    $fact['state'] = 'present';
                    $fact['value'] = match ($fact['field']) {
                        'rpm' => 4000, 'required' => false, 'status' => 'running',
                    };
                    $legacy['warnings'] = array_values(array_diff($legacy['warnings'], [$fact['path'].':malformed']));
                }
            }
            unset($fact);
        }
        $legacy += ['raw_ref' => 'telemetry-artifacts/'.$artifact->id, 'sample_id' => $sampleId, 'profile_version_id' => $sample->profile_version_id, 'agent_version' => $artifact->agent_version, 'source_class' => $artifact->source_class];
        $json = json_encode($legacy, JSON_THROW_ON_ERROR);
        $oldId = (string) Str::ulid();
        DB::table('component_evidence')->insert(['id' => $oldId, 'sample_id' => $sampleId, 'artifact_id' => $artifact->id, 'schema_version' => ComponentEvidence::VERSION, 'parser_version' => $legacy['parser_version'], 'document' => $json, 'content_hash' => hash('sha256', $json), 'recorded_at' => now()]);
        $old = DB::table('component_evidence')->where('id', $oldId)->first();
        $this->assertSame($oldState, app(Components::class)->document($old)['groups'][$group]);
        $newId = app(Components::class)->extract($sampleId, $action);
        $this->assertNotSame($oldId, $newId);
        $this->assertSame($newId, app(Components::class)->extract($sampleId, $action));
        $current = app(Components::class)->document(DB::table('component_evidence')->where('id', $newId)->first());
        $this->assertSame(ComponentEvidence::PARSER, $current['parser_version']);
        $this->assertSame($newState, $current['groups'][$group]);
        if ($parser === 'asicrs-components-1.1') {
            $fan = array_values(array_filter($current['facts'], fn ($fact) => $fact['kind'] === 'fan'))[0];
            $this->assertSame('conflicting', $fan['state']);
            $this->assertNull($fan['value']);
        }
        if ($parser === 'asicrs-components-1.4') {
            $oldDocument = app(Components::class)->document($old);
            $oldRpm = array_values(array_filter($oldDocument['facts'], fn ($fact) => $fact['field'] === 'rpm'))[0];
            $newRpm = array_values(array_filter($current['facts'], fn ($fact) => $fact['field'] === 'rpm'))[0];
            $this->assertSame('present', $oldRpm['state']);
            $this->assertSame(4000, $oldRpm['value']);
            $this->assertSame('malformed', $newRpm['state']);
            $this->assertNull($newRpm['value']);
        }
        $this->assertSame((array) $old, (array) DB::table('component_evidence')->where('id', $oldId)->first());
        $this->assertSame(2, DB::table('component_evidence')->where('sample_id', $sampleId)->count());
    }

    public function test_raw_download_does_not_require_a_valid_interpretation(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = (array) DB::table('telemetry_samples')->first();
        unset($sample['sequence']);
        $sample['id'] = (string) Str::ulid();
        $sample['parser_version'] = 'malformed-historical-import';
        $sample['document'] = '{}';
        $sample['content_hash'] = hash('sha256', $sample['document']);
        DB::table('telemetry_samples')->insert($sample);
        $raw = DB::table('telemetry_artifacts')->where('id', $sample['artifact_id'])->first();
        Livewire::actingAs($target['actor'])->withQueryParams(['run' => $target['run']])->test(WorkflowIndex::class)->assertSee('Telemetry interpretation unavailable');
        $this->actingAs($target['actor'])->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample['id']]))
            ->assertOk()->assertContent($raw->raw)->assertHeader('X-Content-Type-Options', 'nosniff');
        $wrong = $sample;
        $wrong['id'] = (string) Str::ulid();
        $wrong['parser_version'] = 'wrong-action-import';
        $wrong['action_id'] = app(WorkflowScheduler::class)->schedule($target['run'], 'sample', ['sample_at_ms' => now()->addSecond()->getTimestampMs()], hash('sha256', 'wrong-action-import'), now()->addSecond());
        DB::table('telemetry_samples')->insert($wrong);
        $this->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $wrong['id']]))->assertNotFound();
        $this->get(route('workflow.sample.raw', ['workflow' => (string) Str::ulid(), 'sample' => $sample['id']]))->assertNotFound();
        $this->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => (string) Str::ulid()]))->assertNotFound();
        auth()->logout();
        $this->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample['id']]))->assertRedirect(route('login'));
    }

    public function test_raw_download_requires_the_matching_sampling_action(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $action = DB::table('workflow_actions')->where('id', $sample->action_id)->first();
        $other = $this->workflowTarget(['mac_address' => '020000000099', 'serial_number' => 'synthetic-other-serial', 'controller_id' => 'synthetic-other-controller']);
        $otherRun = app(Workflows::class)->create($other['actor'], $other['miner'], $other['slot'], $other['profile'], (string) Str::uuid());
        $url = route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample->id]);
        foreach (['workflow_id' => $otherRun, 'workflow_version' => $sample->workflow_version + 1, 'operation' => 'read'] as $field => $value) {
            $this->importActionRequest(fn () => DB::table('workflow_actions')->where('id', $action->id)->update([$field => $value]));
            try {
                $this->actingAs($target['actor'])->get($url)->assertNotFound();
            } finally {
                $this->importActionRequest(fn () => DB::table('workflow_actions')->where('id', $action->id)->update([$field => $action->{$field}]));
            }
        }
        foreach (['SAMPLE', 'sample '] as $operation) {
            $this->importActionRequest(fn () => DB::table('workflow_actions')->where('id', $action->id)->update(['operation' => $operation]));
            try {
                $this->get($url)->assertNotFound();
            } finally {
                $this->importActionRequest(fn () => DB::table('workflow_actions')->where('id', $action->id)->update(['operation' => 'sample']));
            }
        }
        foreach (['artifact_id' => 'telemetry_artifacts', 'action_id' => 'workflow_actions', 'workflow_id' => 'workflow_runs'] as $field => $table) {
            $colliding = strtolower($sample->{$field});
            $this->assertNotSame($sample->{$field}, $colliding);
            $this->assertSame($sample->{$field}, DB::table($table)->where('id', $colliding)->value('id'));
            $this->importEvidence('telemetry_samples', fn () => DB::table('telemetry_samples')->where('id', $sample->id)->update([$field => $colliding]));
            try {
                $this->get($url)->assertNotFound();
            } finally {
                $this->importEvidence('telemetry_samples', fn () => DB::table('telemetry_samples')->where('id', $sample->id)->update([$field => $sample->{$field}]));
            }
        }
        $this->get(route('workflow.sample.raw', ['workflow' => strtolower($target['run']), 'sample' => $sample->id]))->assertNotFound();
        $this->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => strtolower($sample->id)]))->assertNotFound();
        $this->get($url)->assertOk()->assertContent(DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->value('raw'));
    }

    public function test_rejected_component_link_names_the_sample_artifact_it_serves(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $component = (array) DB::table('component_evidence')->first();
        $this->timingClock($target['run'], $start + 30000);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id'));
        $component['id'] = (string) Str::ulid();
        $component['parser_version'] = 'wrong-artifact-import';
        $component['artifact_id'] = DB::table('telemetry_artifacts')->where('id', '!=', $sample->artifact_id)->value('id');
        DB::table('component_evidence')->insert($component);
        $page = Livewire::actingAs($target['actor'])->withQueryParams(['run' => $target['run']])->test(WorkflowIndex::class);
        $page->assertSee('Component interpretation unavailable');
        $url = route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample->id]);
        $this->assertStringContainsString('href="'.$url.'">Raw artifact '.$sample->artifact_id.'</a>', $page->html());
        $this->assertStringNotContainsString('href="'.$url.'">Raw artifact '.$component['artifact_id'].'</a>', $page->html());
        $this->actingAs($target['actor'])->get($url)->assertOk()->assertContent(DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->value('raw'));
    }

    public static function legacyTimingRecoveryPaths(): array
    {
        $paths = [];
        foreach (['worker', 'cancel', 'reconcile'] as $path) {
            foreach (['sample', 'watchdog'] as $kind) {
                $paths[$path.' '.$kind] = [$path, $kind];
            }
        }

        return $paths;
    }

    #[DataProvider('legacyTimingRecoveryPaths')]
    public function test_pre_component_committed_timing_recovers_without_inventing_evidence(string $path, string $kind): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        $policy = app(Profiles::class)->configuration($run->profile_version_id)['test_policy'];
        $input = $kind === 'sample' ? ['at_ms' => $sample->source_at_ms, 'facts' => ['complete' => false, 'mining' => null, 'paused' => null, 'hashrate_ths' => null, 'power_w' => null], 'source' => ['ref' => 'telemetry-samples/'.$sampleId, 'sha256' => $sample->content_hash]] : ['kind' => 'watchdog', 'checked_at_ms' => now()->getTimestampMs(), 'action_id' => $id, 'prior_id' => null, 'prior_sha256' => null];
        $document = json_encode(['timing_version' => TestTiming::VERSION, 'profile_version_id' => $run->profile_version_id, 'policy' => $policy, 'input' => $input, 'state' => TestTiming::initial($policy)], JSON_THROW_ON_ERROR);
        $timing = (string) Str::ulid();
        DB::table('test_timing_events')->insert(['id' => $timing, 'workflow_id' => $run->id, 'workflow_version' => $run->version, 'profile_version_id' => $run->profile_version_id, 'idempotency_key' => hash('sha256', $id), 'source_at_ms' => $sample->source_at_ms, 'document' => $document, 'content_hash' => hash('sha256', $document), 'recorded_at' => now()]);
        if ($path === 'worker') {
            $result = app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
        } else {
            if ($path === 'cancel') {
                app(WorkflowScheduler::class)->cancel($target['actor'], $id);
            } else {
                DB::table('workflow_actions')->where('id', $id)->update(['attempt_deadline_at' => now()->subSecond()]);
                $later = app(WorkflowScheduler::class)->schedule($run->id, 'sample', ['sample_at_ms' => now()->addMinute()->getTimestampMs()], hash('sha256', 'later-action'), now()->addMinute());
                app(WorkflowScheduler::class)->reconcile();
                $this->assertSame('pending', DB::table('workflow_actions')->where('id', $later)->value('state'));
            }
            $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
            $this->assertSame('success', DB::table('workflow_action_results')->where('action_id', $id)->value('code'));
            $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        }
        $this->assertSame($timing, $result['timing_id']);
        $this->assertTrue($result[$kind === 'sample' ? 'legacy_component_reference_missing' : 'legacy_sample_source_missing']);
        $this->assertSame($kind === 'sample' ? $sampleId : null, $result['sample_id'] ?? null);
        $this->assertArrayNotHasKey('component_id', $result);
        $this->assertSame(0, DB::table('component_evidence')->count());
        $this->assertSame($document, DB::table('test_timing_events')->where('id', $timing)->value('document'));
        $this->assertSame(1, DB::table('test_timing_events')->count());
    }

    public function test_explicit_invalid_committed_references_are_not_legacy_evidence(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $timing = DB::table('test_timing_events')->first();
        $action = DB::table('workflow_actions')->where('id', DB::table('telemetry_samples')->value('action_id'))->first();
        $document = json_decode($timing->document, true);
        $source = $document['input']['source'];
        $watchdog = ['source' => $source, 'kind' => 'watchdog', 'checked_at_ms' => now()->getTimestampMs(), 'action_id' => $action->id, 'prior_id' => null, 'prior_sha256' => null];
        $valid = clone $timing;
        $valid->document = json_encode(array_replace($document, ['input' => $watchdog]), JSON_THROW_ON_ERROR);
        $valid->content_hash = hash('sha256', $valid->document);
        $this->assertSame(app(Telemetry::class)->committedEvidence($action, $timing), app(Telemetry::class)->committedEvidence($action, $valid));
        foreach ([
            array_replace($document['input'], ['facts' => ['complete' => false, 'mining' => false, 'paused' => true, 'hashrate_ths' => 0, 'power_w' => 0, 'accepted_shares' => 0]]),
            array_replace($document['input'], ['facts' => ['complete' => false, 'mining' => null, 'paused' => null, 'hashrate_ths' => null, 'power_w' => null]]),
            array_replace($watchdog, ['prior_id' => (string) Str::ulid(), 'prior_sha256' => str_repeat('a', 64)]),
        ] as $input) {
            $valid->document = json_encode(array_replace($document, ['input' => $input]), JSON_THROW_ON_ERROR);
            $valid->content_hash = hash('sha256', $valid->document);
            $this->assertSame(app(Telemetry::class)->committedEvidence($action, $timing), app(Telemetry::class)->committedEvidence($action, $valid));
        }
        foreach (['sample' => substr($source['ref'], strlen('telemetry-samples/')), 'component' => substr($source['component']['ref'], strlen('component-evidence/'))] as $kind => $referenceId) {
            foreach ([strtolower($referenceId), $referenceId.' '] as $colliding) {
                $this->assertNotSame($referenceId, $colliding);
                $this->assertSame($referenceId, DB::table($kind === 'sample' ? 'telemetry_samples' : 'component_evidence')->where('id', $colliding)->value('id'));
                $input = $document;
                Arr::set($input, $kind === 'sample' ? 'input.source.ref' : 'input.source.component.ref', ($kind === 'sample' ? 'telemetry-samples/' : 'component-evidence/').$colliding);
                $bad = clone $timing;
                $bad->document = json_encode($input, JSON_THROW_ON_ERROR);
                $bad->content_hash = hash('sha256', $bad->document);
                $reads = [fn () => app(Telemetry::class)->committedEvidence($action, $bad)];
                if ($kind === 'sample') {
                    $reads[] = fn () => app(Components::class)->recorded($colliding, $source);
                }
                foreach ($reads as $read) {
                    try {
                        $read();
                        $this->fail('Collation must not change an exact frozen reference.');
                    } catch (WorkflowFailure $failure) {
                        $this->assertSame('malformed_result', $failure->getMessage());
                    }
                }
            }
        }
        foreach ([[$timing, TimedTests::class], [DB::table('telemetry_samples')->where('action_id', $action->id)->first(), Telemetry::class]] as [$row, $reader]) {
            $bad = clone $row;
            $bad->document = '{';
            $bad->content_hash = hash('sha256', $bad->document);
            try {
                app($reader)->document($bad);
                $this->fail('Malformed JSON must be a structured evidence failure.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        foreach ([
            ['kind' => 'watchdog', 'action_id' => 'wrong-action'],
            array_replace($document['input'], ['source' => array_replace($source, ['component' => null])]),
            array_replace($document['input'], ['source' => array_replace($source, ['sha256' => str_repeat('0', 64)])]),
            array_replace($document['input'], ['source' => array_replace($source, ['component' => ['ref' => 'component-evidence/missing', 'sha256' => str_repeat('0', 64)]])]),
            ['source' => $source, 'kind' => 'watchdog', 'action_id' => 'wrong-action'],
            ['source' => $source, 'kind' => 'watchdog'],
            ['source' => $source, 'action_id' => 'wrong-action'],
            array_replace($watchdog, ['kind' => null, 'action_id' => 'wrong-action']),
            array_replace($watchdog, ['kind' => 'sample', 'action_id' => 'wrong-action']),
            ['source' => $source],
            array_replace($document['input'], ['at_ms' => null]),
            array_replace($document['input'], ['facts' => null]),
            array_replace($document['input'], ['facts' => ['unknown' => true]]),
            ...array_map(function ($path) use ($document) {
                $input = $document['input'];
                Arr::forget($input, $path);

                return $input;
            }, ['facts.complete', 'facts.mining', 'facts.paused', 'facts.hashrate_ths', 'facts.power_w']),
            ...array_map(function ($path) use ($watchdog) {
                $input = $watchdog;
                Arr::forget($input, $path);

                return $input;
            }, ['checked_at_ms', 'prior_id', 'prior_sha256']),
            ...array_map(function ($field) use ($document) {
                $input = $document['input'];
                $input['facts'][$field] = 'invalid';

                return $input;
            }, ['complete', 'mining', 'paused', 'hashrate_ths', 'power_w', 'accepted_shares']),
            array_replace($watchdog, ['checked_at_ms' => '0']),
            array_replace($watchdog, ['checked_at_ms' => -1]),
            array_replace($watchdog, ['prior_id' => []]),
            array_replace($watchdog, ['prior_sha256' => 'invalid']),
            array_replace($watchdog, ['prior_id' => (string) Str::ulid()]),
            array_replace($watchdog, ['prior_sha256' => str_repeat('a', 64)]),
            array_replace($watchdog, ['unknown' => true]),
        ] as $invalid) {
            $bad = clone $timing;
            $input = $document;
            $input['input'] = $invalid;
            $bad->document = json_encode($input, JSON_THROW_ON_ERROR);
            $bad->content_hash = hash('sha256', $bad->document);
            try {
                app(Telemetry::class)->committedEvidence($action, $bad);
                $this->fail('Explicit invalid references must not use legacy recovery.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        $this->assertSame($timing->document, DB::table('test_timing_events')->where('id', $timing->id)->value('document'));
    }

    public static function invalidCommittedTiming(): array
    {
        return ['sample reference' => ['sample', 'recover'], 'component reference' => ['component', 'recover'], 'incomplete input' => ['input', 'recover'], 'invalid JSON' => ['json', 'recover'], 'read JSON' => ['read_json', 'recover'], 'cancel sample reference' => ['sample', 'cancel'], 'cancel component reference' => ['component', 'cancel'], 'cancel incomplete input' => ['input', 'cancel'], 'cancel invalid JSON' => ['json', 'cancel'], 'cancel read JSON' => ['read_json', 'cancel'], 'worker invalid JSON' => ['json', 'worker'], 'worker read JSON' => ['read_json', 'worker']];
    }

    #[DataProvider('invalidCommittedTiming')]
    public function test_invalid_committed_evidence_does_not_abort_other_workflow_recovery(string $corruption, string $path): void
    {
        $target = $this->timedWorkflow();
        $attempts = $path === 'worker' ? 1 : 3;
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => $attempts, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
        $timing = DB::table('test_timing_events')->where('idempotency_key', hash('sha256', $id))->first();
        if ($corruption === 'read_json') {
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'completed', 'attempt_token' => null]);
            $id = app(WorkflowScheduler::class)->schedule($run->id, 'read', ['sample_at_ms' => now()->getTimestampMs()], (string) Str::uuid(), now());
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => $attempts, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
            $import = (array) $timing;
            unset($import['sequence']);
            $import['id'] = (string) Str::ulid();
            $import['idempotency_key'] = hash('sha256', $id);
            DB::table('test_timing_events')->insert($import);
            $timing = (object) $import;
        }
        $document = json_decode($timing->document, true);
        if ($corruption === 'sample') {
            $document['input']['source']['ref'] = 'telemetry-samples/missing';
        } elseif ($corruption === 'component') {
            $document['input']['source']['component']['sha256'] = str_repeat('0', 64);
        } else {
            unset($document['input']['facts']['complete']);
        }
        $json = in_array($corruption, ['json', 'read_json'], true) ? '{' : json_encode($document, JSON_THROW_ON_ERROR);
        $checks = (int) DB::scalar('SELECT @@SESSION.check_constraint_checks');
        $this->assertSame(1, $checks);
        $trigger = DB::selectOne('SHOW CREATE TRIGGER immutable_test_timing_events_UPDATE')->{'SQL Original Statement'};
        DB::unprepared('DROP TRIGGER immutable_test_timing_events_UPDATE');
        try {
            // Model corrupt restored bytes only for this write in the disposable database.
            DB::statement('SET SESSION check_constraint_checks = 0');
            DB::table('test_timing_events')->where('id', $timing->id)->update(['document' => $json, 'content_hash' => hash('sha256', $json)]);
        } finally {
            try {
                DB::statement('SET SESSION check_constraint_checks = '.$checks);
            } finally {
                DB::unprepared($trigger);
            }
        }
        $this->assertSame($checks, (int) DB::scalar('SELECT @@SESSION.check_constraint_checks'));
        $other = $this->workflowTarget(['mac_address' => '020000000002', 'serial_number' => 'synthetic-other', 'controller_id' => 'synthetic-other']);
        $otherRun = app(Workflows::class)->create($other['actor'], $other['miner'], $other['slot'], $other['profile'], (string) Str::uuid());
        $later = app(WorkflowScheduler::class)->schedule($otherRun, 'intake', [], (string) Str::uuid(), now());
        DB::table('workflow_actions')->where('id', $later)->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $this->assertTrue(strcmp($id, $later) < 0);
        $token = DB::table('workflow_actions')->where('id', $id)->value('attempt_token');
        if ($path === 'worker') {
            DB::table('workflow_actions')->where('id', $id)->update(['state' => 'pending', 'attempt_token' => null]);
            app(WorkflowScheduler::class)->run($id);
        } elseif ($path === 'cancel') {
            app(WorkflowScheduler::class)->cancel($target['actor'], $id);
            app(WorkflowScheduler::class)->cancel($other['actor'], $id);
            $this->assertSame($target['actor']->id, DB::table('workflow_action_cancellations')->where('action_id', $id)->value('actor_id'));
            $this->assertSame($token, DB::table('workflow_action_cancellations')->where('action_id', $id)->value('attempt_token'));
            $this->assertSame(1, DB::table('workflow_action_cancellations')->where('action_id', $id)->count());
        }
        Carbon::setTestNow(now()->addSeconds(11));
        app(WorkflowScheduler::class)->reconcile();
        app(WorkflowScheduler::class)->reconcile();
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame($path === 'worker' ? 2 : 3, DB::table('workflow_actions')->where('id', $id)->value('attempts'));
        $this->assertNull(DB::table('workflow_actions')->where('id', $id)->value('attempt_token'));
        $this->assertSame('malformed_result', DB::table('workflow_action_results')->where('action_id', $id)->value('code'));
        $this->assertSame(1, DB::table('workflow_action_results')->where('action_id', $id)->count());
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertSame('finalizing', DB::table('workflow_runs')->where('id', $target['run'])->value('state'));
        $this->assertSame('pending', DB::table('workflow_runs')->where('id', $target['run'])->value('safety_state'));
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $later)->value('state'));
        $this->assertSame('interrupted', DB::table('workflow_action_results')->where('action_id', $later)->value('code'));
        $this->assertSame('BLOCKED', DB::table('workflow_runs')->where('id', $otherRun)->value('outcome'));
        $this->assertSame($json, DB::table('test_timing_events')->where('id', $timing->id)->value('document'));
        $this->assertSame(hash('sha256', $json), DB::table('test_timing_events')->where('id', $timing->id)->value('content_hash'));
        $this->assertSame($corruption === 'read_json' ? 2 : 1, DB::table('test_timing_events')->count());
        $this->assertSame(1, DB::table('component_evidence')->count());
    }

    public function test_duplicate_startup_watchdog_retains_sample_and_component_references(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        $this->app->instance(ReplayTelemetry::class, new class($start) extends ReplayTelemetry
        {
            private ?string $cached = null;

            public function __construct(private int $start) {}

            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['mining'] = false;
                $raw['paused'] = false;
                $raw['hashrate_ths'] = 0;
                $this->cached ??= json_encode($raw, JSON_THROW_ON_ERROR);
                $capture['raw'] = $this->cached;
                $capture['observed_at_ms'] = $this->start;

                return $capture;
            }
        });
        foreach ([0, 300000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
            if ($offset === 0) {
                $next = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
                app(WorkflowScheduler::class)->cancel($target['actor'], $next->id);
            }
        }
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $action->id)->value('document'), true)['result'];
        $this->assertSame('BLOCKED', $result['outcome']);
        $sample = DB::table('telemetry_samples')->where('action_id', $action->id)->first();
        $this->assertSame('duplicate', $sample->ordering);
        $this->assertSame($sample->id, $result['sample_id']);
        $this->assertSame($sample->content_hash, $result['sample_sha256']);
        $this->assertSame(DB::table('component_evidence')->where('sample_id', $sample->id)->value('id'), $result['component_id']);
    }

    public function test_component_read_rejects_mismatched_sample_and_raw_references(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        foreach ([0, 30000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            $action = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->first();
            app(WorkflowScheduler::class)->run($action->id);
        }
        $rows = DB::table('component_evidence')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $forged = clone $rows[0];
        $forged->sample_id = $rows[1]->sample_id;
        try {
            app(Components::class)->document($forged);
            $this->fail('Cross-capture evidence must be rejected.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('malformed_result', $failure->getMessage());
        }
        foreach (['sample_id' => 'synthetic-wrong-reference', 'raw_ref' => 'synthetic-wrong-reference', 'source_at_ms' => 0, 'collected_at_ms' => 0, 'agent_version' => 'synthetic-other-agent', 'source_class' => 'synthetic-other-source'] as $field => $value) {
            $forged = clone $rows[0];
            $document = json_decode($forged->document, true);
            $document[$field] = $value;
            $forged->document = json_encode($document, JSON_THROW_ON_ERROR);
            $forged->content_hash = hash('sha256', $forged->document);
            try {
                app(Components::class)->document($forged);
                $this->fail('Mismatched document references must be rejected.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
    }

    public function test_committed_cancellation_keeps_the_timing_source_interpretation(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $first = app(Telemetry::class)->store($action, $run, $capture);
        $chosen = (array) DB::table('telemetry_samples')->where('id', $first)->first();
        unset($chosen['sequence']);
        $chosen['id'] = (string) Str::ulid();
        $chosen['parser_version'] = 'synthetic-other-interpretation';
        $document = json_decode($chosen['document'], true);
        $document['parser_version'] = $chosen['parser_version'];
        $chosen['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $chosen['content_hash'] = hash('sha256', $chosen['document']);
        DB::table('telemetry_samples')->insert($chosen);
        $timing = app(TimedTests::class)->record($run->id, $run->version, hash('sha256', $id), $chosen['source_at_ms'], ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450], $this->componentSource($chosen['id']), $action);
        app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($timing, $result['timing_id']);
        $this->assertSame($chosen['id'], $result['sample_id']);
        $this->assertSame($chosen['content_hash'], $result['sample_sha256']);
        $this->assertSame($chosen['id'], DB::table('component_evidence')->where('id', $result['component_id'])->value('sample_id'));
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
    }

    public function test_expired_committed_watchdog_keeps_duplicate_sample_references(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $raw = DB::table('telemetry_artifacts')->first();
        $this->timingClock($target['run'], $start + 50000);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 3, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $capture['raw'] = $raw->raw;
        $capture['observed_at_ms'] = $raw->source_at_ms;
        $sampleId = app(Telemetry::class)->store($action, $run, $capture);
        $timing = app(TimedTests::class)->watchdog($action, $run);
        $this->assertNotNull($timing);
        Carbon::setTestNow(now()->addSeconds(11));
        app(WorkflowScheduler::class)->reconcile();
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($timing, $result['timing_id']);
        $this->assertSame($sampleId, $result['sample_id']);
        $this->assertSame(DB::table('telemetry_samples')->where('id', $sampleId)->value('content_hash'), $result['sample_sha256']);
        $this->assertSame($sampleId, DB::table('component_evidence')->where('id', $result['component_id'])->value('sample_id'));
        $this->assertSame('completed', DB::table('workflow_actions')->where('id', $id)->value('state'));
    }

    public function test_component_read_rejects_an_imported_sample_source_column_mismatch(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = (array) DB::table('telemetry_samples')->first();
        unset($sample['sequence']);
        $sample['id'] = (string) Str::ulid();
        $sample['parser_version'] = 'synthetic-imported-source';
        $document = json_decode($sample['document'], true);
        $document['parser_version'] = $sample['parser_version'];
        $sample['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $sample['content_hash'] = hash('sha256', $sample['document']);
        $sample['source_at_ms']++;
        DB::table('telemetry_samples')->insert($sample);
        $row = DB::table('component_evidence')->first();
        $row->sample_id = $sample['id'];
        $document = json_decode($row->document, true);
        $document['sample_id'] = $sample['id'];
        $row->document = json_encode($document, JSON_THROW_ON_ERROR);
        $row->content_hash = hash('sha256', $row->document);
        $this->expectException(WorkflowFailure::class);
        app(Components::class)->document($row);
    }

    /** @return array<string, array{bool}> */
    public static function committedRecoveryPaths(): array
    {
        return ['cancellation' => [false], 'expired restart' => [true]];
    }

    #[DataProvider('committedRecoveryPaths')]
    public function test_committed_recovery_uses_the_frozen_component_parser_interpretation(bool $expire): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $source = $this->componentSource($sampleId);
        $original = (array) DB::table('component_evidence')->where('sample_id', $sampleId)->first();
        $original['id'] = (string) Str::ulid();
        $original['parser_version'] = 'synthetic-original-component-parser';
        $document = json_decode($original['document'], true);
        $document['parser_version'] = $original['parser_version'];
        $original['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $original['content_hash'] = hash('sha256', $original['document']);
        DB::table('component_evidence')->insert($original);
        $source['component'] = ['ref' => 'component-evidence/'.$original['id'], 'sha256' => $original['content_hash']];
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        app(TimedTests::class)->record($run->id, $run->version, hash('sha256', $id), $sample->source_at_ms, ['complete' => true, 'mining' => true, 'paused' => false, 'hashrate_ths' => 193, 'power_w' => 3450], $source, $action);
        $recovered = app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
        $this->assertSame($original['id'], $recovered['component_id']);
        $this->assertSame($original['content_hash'], $recovered['component_sha256']);
        if ($expire) {
            DB::table('workflow_actions')->where('id', $id)->update(['attempt_deadline_at' => now()->subSecond()]);
            app(WorkflowScheduler::class)->reconcile();
        } else {
            app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        }
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($original['id'], $result['component_id']);
        $this->assertSame($original['content_hash'], $result['component_sha256']);
        $this->assertSame(2, DB::table('component_evidence')->where('sample_id', $sampleId)->count());
    }

    public function test_sampling_watchdog_freezes_exact_sample_and_component_references(): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $raw = DB::table('telemetry_artifacts')->first();
        $this->timingClock($target['run'], $start + 50000);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $capture = app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false);
        $capture['raw'] = $raw->raw;
        $capture['observed_at_ms'] = $raw->source_at_ms;
        $sampleId = app(Telemetry::class)->store($action, $run, $capture);
        $timing = app(TimedTests::class)->watchdog($action, $run);
        $this->assertNotNull($timing);
        $source = app(TimedTests::class)->document(DB::table('test_timing_events')->where('id', $timing)->first())['input']['source'];
        $this->assertSame('telemetry-samples/'.$sampleId, $source['ref']);
        $this->assertSame(DB::table('telemetry_samples')->where('id', $sampleId)->value('content_hash'), $source['sha256']);
        app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($sampleId, $result['sample_id']);
        $this->assertSame($source['component']['ref'], 'component-evidence/'.$result['component_id']);
    }

    public function test_component_read_rejects_fact_and_location_timestamp_mismatches(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('component_evidence')->first();
        foreach (['fact', 'location'] as $kind) {
            $row = clone $original;
            $document = json_decode($row->document, true);
            if ($kind === 'fact') {
                $document['facts'][0]['source_at_ms']++;
            } else {
                $document['location']['identify_light']['source_at_ms']++;
            }
            $row->document = json_encode($document, JSON_THROW_ON_ERROR);
            $row->content_hash = hash('sha256', $row->document);
            try {
                app(Components::class)->document($row);
                $this->fail('Individual fact provenance must match its capture.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
    }

    public function test_imported_sample_cannot_use_another_actions_raw_capture(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = (array) DB::table('telemetry_samples')->first();
        unset($sample['sequence']);
        $sample['id'] = (string) Str::ulid();
        $sample['action_id'] = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->where('state', 'pending')->value('id');
        $this->assertNotNull($sample['action_id']);
        $sample['parser_version'] = 'synthetic-imported-action';
        $document = json_decode($sample['document'], true);
        $document['parser_version'] = $sample['parser_version'];
        $sample['document'] = json_encode($document, JSON_THROW_ON_ERROR);
        $sample['content_hash'] = hash('sha256', $sample['document']);
        DB::table('telemetry_samples')->insert($sample);
        $this->expectException(WorkflowFailure::class);
        app(Components::class)->extract($sample['id']);
    }

    public function test_current_component_parser_rejects_a_foreign_schema(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $row = DB::table('component_evidence')->first();
        $document = json_decode($row->document, true);
        $row->schema_version = $document['schema_version'] = 'synthetic-foreign-schema';
        $row->document = json_encode($document, JSON_THROW_ON_ERROR);
        $row->content_hash = hash('sha256', $row->document);
        $this->expectException(WorkflowFailure::class);
        app(Components::class)->document($row);
    }

    public function test_current_component_interpretation_must_match_its_raw_capture(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('component_evidence')->first();
        foreach (['facts', 'groups', 'location', 'warnings'] as $field) {
            $row = clone $original;
            $document = json_decode($row->document, true);
            match ($field) {
                'facts' => $document['facts'][0]['state'] = 'unreadable',
                'groups' => $document['groups']['boards'] = 'absent',
                'location' => $document['location']['identify_light']['value'] = true,
                'warnings' => $document['warnings'][] = 'synthetic-forged-warning',
            };
            $row->document = json_encode($document, JSON_THROW_ON_ERROR);
            $row->content_hash = hash('sha256', $row->document);
            try {
                app(Components::class)->document($row);
                $this->fail('A recomputed hash cannot authorize facts absent from the raw capture.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function incompatibleCancellationComponents(): array
    {
        return [
            'foreign schema' => [ComponentEvidence::PARSER, 'synthetic-foreign-schema'],
            'colliding parser' => [strtoupper(ComponentEvidence::PARSER), ComponentEvidence::VERSION],
            'colliding schema' => [ComponentEvidence::PARSER, strtoupper(ComponentEvidence::VERSION).' '],
        ];
    }

    #[DataProvider('incompatibleCancellationComponents')]
    public function test_cancellation_ignores_incompatible_component_versions(string $parser, string $schema): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        DB::table('component_evidence')->insert(['id' => (string) Str::ulid(), 'sample_id' => $sampleId, 'artifact_id' => $sample->artifact_id, 'schema_version' => $schema, 'parser_version' => $parser, 'document' => '{}', 'content_hash' => hash('sha256', '{}'), 'recorded_at' => now()]);
        app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        $this->assertSame('cancelled', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($sampleId, $result['sample_id']);
        $this->assertSame($sample->content_hash, $result['sample_sha256']);
        $this->assertArrayNotHasKey('component_id', $result);
        $this->assertArrayNotHasKey('component_sha256', $result);
    }

    public function test_extraction_rolls_back_imported_source_metadata_conflicts(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $sample = (array) DB::table('telemetry_samples')->where('id', $sampleId)->first();
        $raw = (array) DB::table('telemetry_artifacts')->where('id', $sample['artifact_id'])->first();
        foreach (['source_at_ms', 'collected_at_ms', 'agent_version', 'source_class'] as $field) {
            $import = $sample;
            unset($import['sequence']);
            $import['id'] = (string) Str::ulid();
            $import['action_id'] = app(WorkflowScheduler::class)->schedule($run->id, 'sample', ['sample_at_ms' => now()->getTimestampMs()], (string) Str::uuid(), Carbon::now());
            $artifact = array_replace($raw, ['id' => (string) Str::ulid(), 'action_id' => $import['action_id']]);
            $import['artifact_id'] = $artifact['id'];
            $document = json_decode($import['document'], true);
            if ($field === 'source_at_ms') {
                $import['source_at_ms']++;
            } else {
                $document[$field] = $field === 'collected_at_ms' ? 0 : 'synthetic-mismatch';
            }
            $import['document'] = json_encode($document, JSON_THROW_ON_ERROR);
            $import['content_hash'] = hash('sha256', $import['document']);
            DB::table('telemetry_artifacts')->insert($artifact);
            DB::table('telemetry_samples')->insert($import);
            $this->assertSame(TelemetrySample::PARSER, $import['parser_version']);
            try {
                app(Components::class)->extract($import['id']);
                $this->fail('Extraction accepted conflicting imported source metadata: '.$field);
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
            $this->assertFalse(DB::table('component_evidence')->where('sample_id', $import['id'])->exists());
        }
    }

    /** @return array<string, array{bool}> */
    public static function extractionDeadlineCases(): array
    {
        return ['ordinary sample' => [false], 'duplicate watchdog' => [true]];
    }

    #[DataProvider('extractionDeadlineCases')]
    public function test_deadline_after_extraction_retains_failure_evidence_without_timing_credit(bool $duplicate): void
    {
        $target = $this->timedWorkflow();
        $start = now()->getTimestampMs();
        if ($duplicate) {
            $this->app->instance(ReplayTelemetry::class, new class($start) extends ReplayTelemetry
            {
                private ?string $raw = null;

                public function __construct(private int $sourceAt) {}

                public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
                {
                    $capture = parent::collect($runId, $remainingMs, $cancelled);
                    $this->raw ??= $capture['raw'];
                    $capture['raw'] = $this->raw;
                    $capture['observed_at_ms'] = $this->sourceAt;

                    return $capture;
                }
            });
            app(Telemetry::class)->scheduleNext($target['run']);
            app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
            $this->timingClock($target['run'], $start + 30000);
        }
        $this->app->instance(Components::class, new class extends Components
        {
            public function extract(string $sampleId, ?\stdClass $action = null): string
            {
                $id = parent::extract($sampleId, $action);
                Carbon::setTestNow(now()->addSeconds(11));

                return $id;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['attempts' => 2]);
        app(WorkflowScheduler::class)->run($id);
        $sample = DB::table('telemetry_samples')->where('action_id', $id)->first();
        $component = DB::table('component_evidence')->where('sample_id', $sample->id)->first();
        $row = DB::table('workflow_action_results')->where('action_id', $id)->first();
        $result = json_decode($row->document, true)['result'];
        $this->assertSame('failed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame('timeout', $row->code);
        $this->assertSame($sample->id, $result['sample_id']);
        $this->assertSame($sample->content_hash, $result['sample_sha256']);
        $this->assertSame($component->id, $result['component_id']);
        $this->assertSame($component->content_hash, $result['component_sha256']);
        $this->assertSame(0, DB::table('test_timing_events')->where('idempotency_key', hash('sha256', $id))->count());
    }

    public function test_cancellation_between_capture_and_extraction_prevents_unrecorded_interpretations(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        try {
            app(Components::class)->extract($sampleId, $action);
            $this->fail('A cancelled sampling worker cannot insert a new interpretation.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('stale', $failure->getMessage());
        }
        $this->assertSame(0, DB::table('component_evidence')->count());
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($sampleId, $result['sample_id']);
        $this->assertArrayNotHasKey('component_id', $result);
        $this->assertNotEmpty(app(Components::class)->extract($sampleId));
    }

    public function test_untimed_duplicate_action_freezes_the_component_hash(): void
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
        foreach ([0, 30000] as $offset) {
            $this->timingClock($target['run'], $start + $offset);
            app(Telemetry::class)->scheduleNext($target['run']);
            $id = DB::table('workflow_actions')->where('operation', 'sample')->where('state', 'pending')->value('id');
            app(WorkflowScheduler::class)->run($id);
        }
        $sample = DB::table('telemetry_samples')->where('action_id', $id)->first();
        $component = DB::table('component_evidence')->where('sample_id', $sample->id)->first();
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame('duplicate', $sample->ordering);
        $this->assertSame(1, DB::table('test_timing_events')->count());
        $this->assertSame($component->id, $result['component_id']);
        $this->assertSame($component->content_hash, $result['component_sha256']);
    }

    public function test_invalid_retained_profile_keeps_component_raw_access(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $component = DB::table('component_evidence')->first();
        $raw = DB::table('telemetry_artifacts')->where('id', $sample->artifact_id)->first();
        $profile = DB::table('profile_versions')->where('id', $sample->profile_version_id)->first();
        $definition = DB::selectOne('SHOW CREATE TRIGGER immutable_profile_UPDATE')->{'SQL Original Statement'};
        $import = function (array $changes) use ($profile, $definition): void {
            DB::unprepared('DROP TRIGGER immutable_profile_UPDATE');
            try {
                DB::table('profile_versions')->where('id', $profile->id)->update($changes);
            } finally {
                DB::unprepared($definition);
            }
        };
        foreach ([['content_hash' => str_repeat('0', 64)], ['schema_version' => 999]] as $changes) {
            try {
                $import($changes);
                try {
                    app(Components::class)->document($component);
                    $this->fail('Invalid retained profiles must be structured evidence failures.');
                } catch (WorkflowFailure $failure) {
                    $this->assertSame('malformed_result', $failure->getMessage());
                    $this->assertInstanceOf(ValidationException::class, $failure->getPrevious());
                }
                Livewire::actingAs($target['actor'])->withQueryParams(['run' => $target['run']])->test(WorkflowIndex::class)
                    ->assertSee('Component interpretation unavailable')->assertSee('Raw artifact '.$raw->id);
                $this->actingAs($target['actor'])->get(route('workflow.sample.raw', ['workflow' => $target['run'], 'sample' => $sample->id]))
                    ->assertOk()->assertContent($raw->raw);
                $this->assertSame((array) $component, (array) DB::table('component_evidence')->first());
                $this->assertSame((array) $sample, (array) DB::table('telemetry_samples')->first());
                $this->assertSame((array) $raw, (array) DB::table('telemetry_artifacts')->where('id', $raw->id)->first());
            } finally {
                $import(['content_hash' => $profile->content_hash, 'schema_version' => $profile->schema_version]);
            }
        }
        $this->assertSame(json_decode($component->document, true), app(Components::class)->document($component));
    }

    public function test_historical_component_rendering_requires_complete_document_shapes(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $row = DB::table('component_evidence')->first();
        $row->parser_version = 'historical-components-0.9';
        $document = json_decode($row->document, true);
        $document['parser_version'] = $row->parser_version;
        foreach (['groups', 'warnings', 'location.warnings', 'facts.0.component', 'facts.0.kind', 'facts.0.field', 'facts.0.value', 'facts.0.state', 'facts.0.unit', 'facts.0.path', 'location.identify_light.value'] as $path) {
            $bad = $document;
            Arr::forget($bad, $path);
            $row->document = json_encode($bad, JSON_THROW_ON_ERROR);
            $row->content_hash = hash('sha256', $row->document);
            try {
                app(Components::class)->document($row);
                $this->fail('Historical rendering accepted a missing required field: '.$path);
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        foreach (['groups' => false, 'warnings' => 'bad', 'location.warnings' => [false], 'facts.0.component' => [], 'facts.0.unit' => false, 'facts.0.path' => 0] as $path => $value) {
            $bad = $document;
            Arr::set($bad, $path, $value);
            $row->document = json_encode($bad, JSON_THROW_ON_ERROR);
            $row->content_hash = hash('sha256', $row->document);
            try {
                app(Components::class)->document($row);
                $this->fail('Historical rendering accepted a malformed field: '.$path);
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        $this->importEvidence('component_evidence', fn () => DB::table('component_evidence')->where('id', $row->id)->update(['parser_version' => $row->parser_version, 'document' => $row->document, 'content_hash' => $row->content_hash]));
        Livewire::actingAs($target['actor'])->withQueryParams(['run' => $target['run']])->test(WorkflowIndex::class)
            ->assertSee('Component interpretation unavailable')
            ->assertSee($row->parser_version)
            ->assertSee('Raw artifact');
    }

    public function test_component_documents_reject_duplicate_object_members(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $row = DB::table('component_evidence')->first();
        $document = json_decode($row->document, true);
        foreach ([ComponentEvidence::PARSER, 'historical-components-0.9'] as $parser) {
            $row->parser_version = $document['parser_version'] = $parser;
            $row->document = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            $row->content_hash = hash('sha256', $row->document);
            $this->assertSame($document, app(Components::class)->document($row));
            $valid = json_encode($document, JSON_THROW_ON_ERROR);
            foreach ([
                '{"groups":{"fans":"present"},'.substr($valid, 1),
                '{"gro\\u0075ps":{},'.substr($valid, 1),
                str_replace('"groups":{', '"groups":{"fans":"malformed",', $valid),
            ] as $ambiguous) {
                $row->document = $ambiguous;
                $row->content_hash = hash('sha256', $ambiguous);
                try {
                    app(Components::class)->document($row);
                    $this->fail('Ambiguous component document members must be rejected.');
                } catch (WorkflowFailure $failure) {
                    $this->assertSame('malformed_result', $failure->getMessage());
                }
            }
        }
    }

    public function test_component_documents_preserve_json_list_container_types(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $row = DB::table('component_evidence')->first();
        $original = $row->document;
        $document = json_decode($original, true);
        foreach ([ComponentEvidence::PARSER, 'historical-components-0.9'] as $parser) {
            $row->parser_version = $document['parser_version'] = $parser;
            foreach (['facts', 'warnings', 'location.warnings'] as $path) {
                $bad = $document;
                Arr::set($bad, $path, (object) Arr::get($bad, $path));
                $row->document = json_encode($bad, JSON_THROW_ON_ERROR);
                $row->content_hash = hash('sha256', $row->document);
                try {
                    app(Components::class)->document($row);
                    $this->fail('A JSON object must not become a list: '.$path);
                } catch (WorkflowFailure $failure) {
                    $this->assertSame('malformed_result', $failure->getMessage());
                }
            }
        }
        $this->assertSame($original, DB::table('component_evidence')->where('id', $row->id)->value('document'));
        $this->assertSame(1, DB::table('component_evidence')->count());
    }

    public function test_malformed_component_document_shapes_are_structured_failures(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $row = DB::table('component_evidence')->first();
        $document = json_decode($row->document, true);
        foreach (['missing_facts', 'scalar_facts', 'scalar_fact', 'missing_light', 'scalar_light', 'invalid_json'] as $shape) {
            $bad = $document;
            switch ($shape) {
                case 'missing_facts': unset($bad['facts']);
                    break;
                case 'scalar_facts': $bad['facts'] = false;
                    break;
                case 'scalar_fact': $bad['facts'] = [false];
                    break;
                case 'missing_light': unset($bad['location']['identify_light']);
                    break;
                case 'scalar_light': $bad['location']['identify_light'] = 'bad';
                    break;
            }
            $row->document = $shape === 'invalid_json' ? '{' : json_encode($bad, JSON_THROW_ON_ERROR);
            $row->content_hash = hash('sha256', $row->document);
            try {
                app(Components::class)->document($row);
                $this->fail('Malformed imported documents must return the workflow failure contract.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
    }

    public static function retainedEvidenceCases(): array
    {
        return [
            'valid cancellation' => ['cancel', 'valid', true, true],
            'parser case collision' => ['cancel', 'parser_case', false, false],
            'parser space collision' => ['cancel', 'parser_space', false, false],
            'schema case collision' => ['cancel', 'schema_case', false, false],
            'schema space collision' => ['cancel', 'schema_space', false, false],
            'malformed sample cancellation' => ['cancel', 'sample', false, false],
            'malformed component cancellation' => ['cancel', 'component', true, false],
            'valid failure' => ['failure', 'valid', true, true],
            'malformed sample failure' => ['failure', 'sample', false, false],
            'malformed component failure' => ['failure', 'component', true, false],
        ];
    }

    #[DataProvider('retainedEvidenceCases')]
    public function test_cancellation_and_failure_validate_retained_references(string $operation, string $corruption, bool $keepSample, bool $keepComponent): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $componentId = app(Components::class)->extract($sampleId);
        if (str_starts_with($corruption, 'parser_') || str_starts_with($corruption, 'schema_')) {
            $field = str_starts_with($corruption, 'parser_') ? 'parser_version' : 'schema_version';
            $sample = DB::table('telemetry_samples')->where('id', $sampleId)->first();
            $document = json_decode($sample->document, true);
            $value = str_ends_with($corruption, '_case') ? strtoupper($sample->{$field}) : $sample->{$field}.' ';
            $document[$field] = $value;
            $json = json_encode($document, JSON_THROW_ON_ERROR);
            $this->importEvidence('telemetry_samples', fn () => DB::table('telemetry_samples')->where('id', $sampleId)->update([$field => $value, 'document' => $json, 'content_hash' => hash('sha256', $json)]));
        } elseif (in_array($corruption, ['sample', 'component'], true)) {
            $table = $corruption === 'sample' ? 'telemetry_samples' : 'component_evidence';
            $this->importEvidence($table, fn () => DB::table($table)->where('id', $corruption === 'sample' ? $sampleId : $componentId)->update(['document' => '{}', 'content_hash' => hash('sha256', '{}')]));
        }
        if ($operation === 'cancel') {
            app(WorkflowScheduler::class)->cancel($target['actor'], $id);
        } else {
            DB::table('workflow_actions')->where('id', $id)->update(['attempts' => 3]);
            Carbon::setTestNow(now()->addSeconds(11));
            app(WorkflowScheduler::class)->reconcile();
        }
        $result = json_decode(DB::table('workflow_action_results')->where('action_id', $id)->value('document'), true)['result'];
        $this->assertSame($keepSample ? $sampleId : null, $result['sample_id'] ?? null);
        $this->assertSame($keepSample ? DB::table('telemetry_samples')->where('id', $sampleId)->value('content_hash') : null, $result['sample_sha256'] ?? null);
        $this->assertSame($keepComponent ? $componentId : null, $result['component_id'] ?? null);
        $this->assertSame($keepComponent ? DB::table('component_evidence')->where('id', $componentId)->value('content_hash') : null, $result['component_sha256'] ?? null);
        $this->assertSame($operation === 'cancel' ? 'cancelled' : 'failed', DB::table('workflow_actions')->where('id', $id)->value('state'));
        $this->assertSame(0, DB::table('test_timing_events')->where('workflow_id', $run->id)->count());
    }

    public function test_sample_read_checks_the_source_actions_workflow_operation_and_version(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $original = (array) DB::table('workflow_actions')->where('id', $sample->action_id)->first();
        $other = $this->workflowTarget(['mac_address' => '020000000099', 'serial_number' => 'synthetic-other-serial', 'controller_id' => 'synthetic-other-controller']);
        $otherRun = app(Workflows::class)->create($other['actor'], $other['miner'], $other['slot'], $other['profile'], (string) Str::uuid());
        foreach (['id' => strtolower($sample->action_id), 'workflow_id' => $otherRun, 'operation' => 'read', 'workflow_version' => $sample->workflow_version + 1] as $field => $value) {
            $this->importActionRequest(fn () => DB::table('workflow_actions')->where('id', $sample->action_id)->update([$field => $value]));
            try {
                app(Telemetry::class)->document($sample);
                $this->fail('The source action must match the capture workflow and sampling version.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            } finally {
                $this->importActionRequest(fn () => DB::table('workflow_actions')->where('id', $sample->action_id)->update([$field => $original[$field]]));
            }
        }
    }

    public function test_component_reads_require_the_exact_selected_workflow(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $sample = DB::table('telemetry_samples')->first();
        $component = DB::table('component_evidence')->first();
        $colliding = strtolower($target['run']);
        $this->assertNotSame($target['run'], $colliding);
        // Model an imported collating identifier without changing the production guards.
        $trigger = DB::selectOne('SHOW CREATE TRIGGER freeze_workflow_context')->{'SQL Original Statement'};
        DB::unprepared('DROP TRIGGER freeze_workflow_context');
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('workflow_runs')->where('id', $target['run'])->update(['id' => $colliding]);
            $this->assertSame($colliding, DB::table('workflow_runs')->where('id', $sample->workflow_id)->value('id'));
            $reads = [fn () => app(Components::class)->extract($sample->id), fn () => app(Components::class)->document($component)];
            $historical = clone $component;
            $document = json_decode($historical->document, true);
            $historical->parser_version = $document['parser_version'] = 'historical-components-0.9';
            $historical->document = json_encode($document, JSON_THROW_ON_ERROR);
            $historical->content_hash = hash('sha256', $historical->document);
            $reads[] = fn () => app(Components::class)->document($historical);
            foreach ($reads as $read) {
                try {
                    $read();
                    $this->fail('The selected workflow must match the saved reference exactly.');
                } catch (WorkflowFailure $failure) {
                    $this->assertSame('malformed_result', $failure->getMessage());
                }
            }
            $this->assertSame((array) $component, (array) DB::table('component_evidence')->first());
            $this->assertSame((array) $sample, (array) DB::table('telemetry_samples')->first());
            $this->assertSame(1, DB::table('component_evidence')->count());
        } finally {
            DB::table('workflow_runs')->where('id', $colliding)->update(['id' => $target['run']]);
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            DB::unprepared($trigger);
        }
        $this->assertSame($component->id, app(Components::class)->extract($sample->id));
    }

    public function test_historical_component_reads_reject_collating_sample_references(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $original = DB::table('component_evidence')->first();
        $colliding = strtolower($original->sample_id);
        $this->assertNotSame($original->sample_id, $colliding);
        $this->assertSame($original->sample_id, DB::table('telemetry_samples')->where('id', $colliding)->value('id'));
        foreach ([ComponentEvidence::PARSER, 'asicrs-components-1.4'] as $parser) {
            $row = clone $original;
            $row->sample_id = $colliding;
            $row->parser_version = $parser;
            $document = json_decode($row->document, true);
            $document['sample_id'] = $colliding;
            $document['parser_version'] = $parser;
            $row->document = json_encode($document, JSON_THROW_ON_ERROR);
            $row->content_hash = hash('sha256', $row->document);
            try {
                app(Components::class)->document($row);
                $this->fail('Historical documents must retain the exact selected sample ID.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
        }
        $this->assertSame((array) $original, (array) DB::table('component_evidence')->first());
        $this->assertSame(1, DB::table('component_evidence')->count());
    }

    public function test_current_component_document_rejects_unknown_top_level_fields(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $row = DB::table('component_evidence')->first();
        $document = json_decode($row->document, true);
        $document['outcome'] = 'PASS';
        $row->document = json_encode($document, JSON_THROW_ON_ERROR);
        $row->content_hash = hash('sha256', $row->document);
        $this->expectException(WorkflowFailure::class);
        app(Components::class)->document($row);
    }

    public function test_case_colliding_component_parser_cannot_be_reused_as_current(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $raw = DB::table('telemetry_artifacts')->first();
        DB::table('component_evidence')->insert(['id' => (string) Str::ulid(), 'sample_id' => $sampleId, 'artifact_id' => $raw->id, 'schema_version' => ComponentEvidence::VERSION, 'parser_version' => strtoupper(ComponentEvidence::PARSER).' ', 'document' => '{}', 'content_hash' => hash('sha256', '{}'), 'recorded_at' => now()]);
        try {
            app(Components::class)->extract($sampleId);
            $this->fail('Database collation cannot grant current parser compatibility.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('unsupported', $failure->getMessage());
        }
    }

    public function test_worker_extraction_rejects_collating_telemetry_versions_before_writing_components(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        $id = DB::table('workflow_actions')->where('operation', 'sample')->value('id');
        DB::table('workflow_actions')->where('id', $id)->update(['state' => 'running', 'attempts' => 1, 'attempt_token' => (string) Str::uuid(), 'attempt_deadline_at' => now()->addSeconds(10)]);
        $action = DB::table('workflow_actions')->where('id', $id)->first();
        $run = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $sampleId = app(Telemetry::class)->store($action, $run, app(ReplayTelemetry::class)->collect($run->id, 10000, fn () => false));
        $original = DB::table('telemetry_samples')->where('id', $sampleId)->first();
        foreach ([
            [strtoupper(TelemetrySample::PARSER), TelemetrySample::VERSION],
            [TelemetrySample::PARSER.' ', TelemetrySample::VERSION],
            [strtoupper(TelemetrySample::PARSER), strtoupper(TelemetrySample::VERSION)],
            [strtoupper(TelemetrySample::PARSER), TelemetrySample::VERSION.' '],
            [TelemetrySample::PARSER, strtoupper(TelemetrySample::VERSION)],
            [TelemetrySample::PARSER, TelemetrySample::VERSION.' '],
        ] as [$parser, $schema]) {
            $document = json_decode($original->document, true);
            $document['parser_version'] = $parser;
            $document['schema_version'] = $schema;
            $json = json_encode($document, JSON_THROW_ON_ERROR);
            $this->importEvidence('telemetry_samples', fn () => DB::table('telemetry_samples')->where('id', $sampleId)->update(['parser_version' => $parser, 'schema_version' => $schema, 'document' => $json, 'content_hash' => hash('sha256', $json)]));
            $this->assertSame($sampleId, DB::table('telemetry_samples')->where('action_id', $id)->where('parser_version', TelemetrySample::PARSER)->where('schema_version', TelemetrySample::VERSION)->value('id'));
            foreach ([fn () => app(Telemetry::class)->execute($action, $run, 10000, fn () => false), fn () => app(Telemetry::class)->reparse($target['actor'], $original->artifact_id)] as $read) {
                try {
                    $read();
                    $this->fail('Database collation cannot grant current telemetry compatibility.');
                } catch (WorkflowFailure $failure) {
                    $this->assertSame('unsupported', $failure->getMessage());
                }
            }
            $this->assertSame(0, DB::table('component_evidence')->count());
            $this->assertSame(0, DB::table('test_timing_events')->count());
            $this->assertSame($json, DB::table('telemetry_samples')->where('id', $sampleId)->value('document'));
        }
        $this->importEvidence('telemetry_samples', fn () => DB::table('telemetry_samples')->where('id', $sampleId)->update(['parser_version' => $original->parser_version, 'schema_version' => $original->schema_version, 'document' => $original->document, 'content_hash' => $original->content_hash]));
        $result = app(Telemetry::class)->execute($action, $run, 10000, fn () => false);
        $this->assertSame($sampleId, $result['sample_id']);
        $this->assertSame($sampleId, app(Telemetry::class)->reparse($target['actor'], $original->artifact_id));
        $this->assertSame(1, DB::table('component_evidence')->count());
        $this->assertSame(1, DB::table('test_timing_events')->count());
    }

    public function test_imported_ordering_and_profile_mismatches_fail_before_extraction(): void
    {
        $target = $this->timedWorkflow();
        app(Telemetry::class)->scheduleNext($target['run']);
        app(WorkflowScheduler::class)->run(DB::table('workflow_actions')->where('operation', 'sample')->value('id'));
        $profile = app(Profiles::class)->create($target['actor'], 'Synthetic foreign component profile', config('profiles.defaults'));
        $foreign = DB::table('profile_versions')->where('profile_id', $profile)->value('id');
        foreach (['ordering', 'profile_version_id'] as $field) {
            $sample = (array) DB::table('telemetry_samples')->orderBy('sequence')->first();
            unset($sample['sequence']);
            $sample['id'] = (string) Str::ulid();
            $sample['parser_version'] = 'synthetic-imported-'.$field;
            $sample[$field] = $field === 'ordering' ? 'unexpected' : $foreign;
            $document = json_decode($sample['document'], true);
            $document[$field] = $sample[$field];
            $document['parser_version'] = $sample['parser_version'];
            $sample['document'] = json_encode($document, JSON_THROW_ON_ERROR);
            $sample['content_hash'] = hash('sha256', $sample['document']);
            DB::table('telemetry_samples')->insert($sample);
            try {
                app(Components::class)->extract($sample['id']);
                $this->fail('Imported provenance must match the frozen workflow.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('malformed_result', $failure->getMessage());
            }
            $this->assertFalse(DB::table('component_evidence')->where('sample_id', $sample['id'])->exists());
        }
    }
}
