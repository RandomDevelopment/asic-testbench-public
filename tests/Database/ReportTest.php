<?php

namespace Tests\Database;

use App\Application\ChassisFacts;
use App\Application\ReportArtifacts;
use App\Application\Reports;
use App\Application\Telemetry;
use App\Application\TerminalSafety;
use App\Application\Workflows;
use App\Application\WorkflowScheduler;
use App\Domain\CanonicalJson;
use App\Infrastructure\MinerAgent\ReplayTelemetry;
use App\Jobs\GenerateReports;
use App\Livewire\ReportIndex;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\TimedWorkflowFixtures;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use ReusesDatabaseSchema;
    use TimedWorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-15T06:00:00.000Z'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function abortedReport(): array
    {
        $target = $this->workflowTarget();
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        app(Workflows::class)->abort($target['actor'], $run, 1, (string) Str::uuid());

        return $target + ['run' => $run];
    }

    public function test_finalization_is_persisted_before_reporting_and_safety_has_its_own_request(): void
    {
        $target = $this->abortedReport();
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $this->assertTrue(DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->exists());
        $this->assertSame(0, DB::table('report_versions')->count());
        app(Reports::class)->enqueue();
        Queue::assertPushed(GenerateReports::class);
        app(Reports::class)->reconcile($target['run']);
        $rows = DB::table('report_versions')->orderBy('version')->get();
        $initial = app(Reports::class)->document($rows[0]);
        $this->assertSame('pending', $initial['safety']['state']);
        $this->assertSame('unavailable', $initial['evaluation']['state']);
        $this->assertCount(2, $rows);
        app(Reports::class)->reconcile($target['run']);
        $this->assertSame(2, DB::table('report_versions')->count());
        app(TerminalSafety::class)->run($target['run']);
        app(Reports::class)->reconcile($target['run']);
        $current = app(Reports::class)->document(DB::table('report_versions')->orderByDesc('version')->first());
        $this->assertSame('verified_stopped', $current['safety']['state']);
        $this->assertSame('ABORTED', $current['run']['outcome']);
        $this->assertSame($rows[0]->document, DB::table('report_versions')->where('id', $rows[0]->id)->value('document'));
    }

    public function test_evaluated_terminal_report_freezes_owned_components_and_bound_firmware_readback(): void
    {
        $target = $this->timedWorkflow();
        $this->app->instance(ReplayTelemetry::class, new class extends ReplayTelemetry
        {
            public function collect(string $runId, int $remainingMs, \Closure $cancelled): array
            {
                $capture = parent::collect($runId, $remainingMs, $cancelled);
                $raw = json_decode($capture['raw'], true);
                $raw['temperature_c'] = 99;
                $capture['raw'] = json_encode($raw, JSON_THROW_ON_ERROR);

                return $capture;
            }
        });
        app(Telemetry::class)->scheduleNext($target['run']);
        $action = DB::table('workflow_actions')->where('workflow_id', $target['run'])->where('operation', 'sample')->value('id');
        app(WorkflowScheduler::class)->run($action);
        $this->assertSame('FAIL', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
        $evaluation = DB::table('test_evaluations')->where('workflow_id', $target['run'])->first();
        $saved = CanonicalJson::decode($evaluation->document);
        app(Reports::class)->reconcile($target['run']);
        $report = app(Reports::class)->document(DB::table('report_versions')->where('workflow_id', $target['run'])->where('version', 1)->first());
        $this->assertSame($saved, $report['evaluation']['value']);
        $this->assertNotEmpty($report['components']);
        foreach ($report['components'] as $component) {
            $row = DB::table('component_evidence')->where('sample_id', $component['sample_id'])->where('parser_version', $component['parser_version'])->first();
            $this->assertSame(CanonicalJson::decode($row->document), $component);
            $this->assertContains(['ref' => 'component-evidence/'.$row->id, 'sha256' => $row->content_hash], $report['evidence']);
            $this->assertSame($target['run'], DB::table('telemetry_samples')->where('id', $row->sample_id)->value('workflow_id'));
        }
        $this->assertSame(['state' => 'known', 'value' => $saved['inputs']['configuration_proof']['readback']['firmware_version']], $report['firmware']['version']);
    }

    public function test_same_millisecond_correction_does_not_enter_an_aborted_snapshot(): void
    {
        $target = $this->abortedReport();
        $chassis = DB::table('workflow_runs')->where('id', $target['run'])->value('chassis_id');
        app(ChassisFacts::class)->record($target['actor'], $chassis, ['sticker_model' => 'S21', 'sticker_hashrate_ths' => 200, 'owner' => 'Synthetic', 'visual_condition' => null], 'Changed after finalization in the same millisecond.', null);
        app(Reports::class)->reconcile($target['run']);
        $data = app(Reports::class)->document(DB::table('report_versions')->where('version', 1)->first());
        $this->assertSame(['state' => 'unavailable', 'value' => null], $data['physical_facts']['sticker_hashrate_ths']);
        $this->assertSame('unavailable', $data['physical_source']['state']);
    }

    public function test_nonzero_millisecond_issuance_remains_readable_through_safety_successors(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15T06:00:00.123Z'));
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        foreach (DB::table('report_versions')->get() as $row) {
            $data = app(Reports::class)->document($row);
            $this->assertSame('2026-10-15T06:00:00.123Z', $data['issued_at']);
        }
        $this->assertSame(2, DB::table('report_versions')->count());
    }

    public function test_finalizing_event_remains_valid_when_its_timestamp_crosses_a_second(): void
    {
        $target = $this->workflowTarget();
        $id = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $counter = 0;
        Carbon::setTestNow(function () use (&$counter) {
            return new \DateTimeImmutable('@'.(1792044000 + $counter++));
        });
        app(Workflows::class)->abort($target['actor'], $id, 1, (string) Str::uuid());
        Carbon::setTestNow(Carbon::parse('2026-10-15T06:00:30.000Z'));
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $event = DB::table('workflow_events')->where('workflow_id', $id)->where('to_state', 'finalizing')->first();
        $this->assertNotSame($run->result_at, $event->recorded_at);
        app(Reports::class)->reconcile($id);
        $this->assertSame(2, DB::table('report_versions')->where('workflow_id', $id)->count());
    }

    public function test_blocked_finalization_accepts_the_selected_frozen_profile_reference(): void
    {
        $target = $this->workflowTarget();
        $id = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $hash = DB::table('profile_versions')->where('id', $target['profile'])->value('content_hash');
        app(Workflows::class)->advance($id, 1, 'finalizing', 'internal_error', (string) Str::uuid(), [['ref' => 'profile-versions/'.$target['profile'], 'sha256' => $hash]], 'BLOCKED', (string) Str::uuid());
        app(Reports::class)->reconcile($id);
        $data = app(Reports::class)->document(DB::table('report_versions')->where('version', 1)->first());
        $this->assertSame('BLOCKED', $data['run']['outcome']);
        $this->assertSame('unavailable', $data['evaluation']['state']);
    }

    public function test_report_failure_cannot_undo_result_or_the_independent_safety_request(): void
    {
        $target = $this->abortedReport();
        $reports = new class extends Reports
        {
            protected function append(array $data, string $sourceKey, ?int $safetySequence = null): void
            {
                throw new \RuntimeException('Synthetic report database failure');
            }
        };
        try {
            $reports->reconcile($target['run']);
            $this->fail('Expected report failure.');
        } catch (\RuntimeException) {
            $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
            $this->assertTrue(DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->exists());
        }
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
    }

    public function test_report_rows_cannot_be_updated_or_deleted(): void
    {
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        foreach (['update', 'delete'] as $operation) {
            try {
                $query = DB::table('report_versions')->where('version', 1);
                $operation === 'update' ? $query->update(['content_hash' => str_repeat('0', 64)]) : $query->delete();
                $this->fail('Reports must be immutable.');
            } catch (QueryException $failure) {
                $this->assertStringContainsString('immutable', $failure->getMessage());
            }
        }
    }

    public function test_history_rejects_head_rewind_and_destructive_rollback(): void
    {
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        $rows = DB::table('report_versions')->orderBy('version')->get();
        foreach ([['current_id' => $rows[0]->id], ['current_id' => null], ['safety_sequence' => 0]] as $update) {
            try {
                DB::table('report_heads')->where('workflow_id', $target['run'])->update($update);
                $this->fail('Report history must not rewind.');
            } catch (QueryException $failure) {
                $this->assertStringContainsString('successor', $failure->getMessage());
            }
        }
        $migration = require database_path('migrations/2026_10_15_020000_create_reports.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve issued reports.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('forward recovery', $failure->getMessage());
        }
        $this->assertSame($rows->pluck('document')->all(), DB::table('report_versions')->orderBy('version')->pluck('document')->all());
        $this->assertSame($rows[1]->id, DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id'));
    }

    public function test_text_artifacts_are_stable_integrity_checked_and_authorized(): void
    {
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        $artifacts = app(ReportArtifacts::class);
        $this->assertTrue($artifacts->pending($target['run']));
        $artifacts->render($target['run']);
        $this->assertFalse($artifacts->pending($target['run']));
        $rows = DB::table('report_artifacts')->orderBy('id')->get();
        $artifacts->render($target['run']);
        $this->assertSame($rows->count(), DB::table('report_artifacts')->count());
        $row = $rows->first(fn ($artifact) => $artifact->audience === 'customer' && $artifact->format === 'text');
        $url = route('reports.download', ['report' => $row->report_version_id, 'audience' => 'customer', 'format' => 'text']);
        $this->get($url)->assertRedirect('/login');
        $response = $this->actingAs($target['actor'])->get($url)->assertOk()->assertContent($artifacts->bytes($row));
        $response->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $pdfRow = $rows->first(fn ($artifact) => $artifact->audience === 'customer' && $artifact->format === 'pdf');
        $this->actingAs($target['actor'])->get(str_replace('/text', '/pdf', $url))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent($artifacts->bytes($pdfRow));
        $this->actingAs($target['actor'])->get(str_replace('customer', 'unapproved', $url))->assertNotFound();
        $row->payload = base64_encode('tampered');
        $this->expectException(\InvalidArgumentException::class);
        $artifacts->bytes($row);
    }

    public function test_saved_artifacts_reject_changes_deletion_and_destructive_rollback(): void
    {
        $target = $this->abortedReport();
        app(GenerateReports::class, ['workflowId' => $target['run']])->handle(app(Reports::class));
        $this->assertSame(8, DB::table('report_artifacts')->count());
        $this->assertFalse(app(ReportArtifacts::class)->pending($target['run']));
        foreach (['update', 'delete'] as $operation) {
            try {
                $query = DB::table('report_artifacts');
                $operation === 'update' ? $query->update(['payload' => 'changed']) : $query->delete();
                $this->fail('Report artifacts must be immutable.');
            } catch (QueryException $failure) {
                $this->assertStringContainsString('immutable', $failure->getMessage());
            }
        }
        $migration = require database_path('migrations/2026_10_15_030000_create_report_artifacts.php');
        try {
            $migration->down();
            $this->fail('Rollback must retain issued artifacts.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('forward recovery', $failure->getMessage());
        }
        $this->assertSame(8, DB::table('report_artifacts')->count());
        $row = DB::table('report_artifacts')->first();
        Gate::define('report-export', fn () => false);
        $this->actingAs($target['actor'])->get(route('reports.download', ['report' => $row->report_version_id, 'audience' => $row->audience, 'format' => 'text']))->assertForbidden();
        Queue::fake();
        app(Reports::class)->enqueue();
        Queue::assertNotPushed(GenerateReports::class);
    }

    public function test_rendering_failure_leaves_saved_results_and_safety_independent(): void
    {
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        $this->app->instance(ReportArtifacts::class, new class extends ReportArtifacts
        {
            public function render(string $workflowId): void
            {
                throw new \RuntimeException('Synthetic render failure');
            }
        });
        try {
            app(GenerateReports::class, ['workflowId' => $target['run']])->handle(app(Reports::class));
            $this->fail('Expected rendering failure.');
        } catch (\RuntimeException) {
            $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $target['run'])->value('outcome'));
            $this->assertGreaterThan(0, DB::table('report_versions')->count());
        }
        app(Reports::class)->enqueue();
        Queue::assertPushed(GenerateReports::class);
        app(TerminalSafety::class)->run($target['run']);
        $this->assertSame('verified_stopped', DB::table('terminal_safety_requests')->where('workflow_id', $target['run'])->value('state'));
    }

    public function test_reports_page_keeps_runs_older_than_fifty_reachable_for_history_and_correction(): void
    {
        $target = $this->workflowTarget();
        $runs = [];
        for ($i = 0; $i < 51; $i++) {
            $run = $this->completedWorkflow($target);
            app(Reports::class)->reconcile($run);
            $runs[] = $run;
        }
        $oldest = $runs[0];
        $current = DB::table('report_heads')->where('workflow_id', $oldest)->value('current_id');

        Livewire::actingAs($target['actor'])->test(ReportIndex::class)
            ->assertSee($runs[50])->assertDontSee($oldest)->assertSee('Next')
            ->call('nextPage')->assertSee($oldest)->assertDontSee($runs[50])
            ->call('inspect', $oldest)->assertSee('Superseded, original')->assertSee('Current')
            ->assertSee(route('reports.history', ['workflow' => $oldest, 'audience' => 'customer']), false)
            ->call('edit')->assertSet('expectedCurrent', $current)
            ->call('previousPage')->assertSee($runs[50]);
    }

    public function test_multiple_corrections_keep_prior_versions_artifacts_and_export_lineage(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        app(ReportArtifacts::class)->render($target['run']);
        $before = DB::table('report_versions')->orderBy('version')->get();
        $artifacts = DB::table('report_artifacts')->orderBy('id')->get();
        $current = $before->last();
        $a = $reports->correct($target['actor'], $target['run'], $current->id, ['sticker_hashrate_ths' => 200], 'Read physical label.');
        $b = $reports->correct($target['actor'], $target['run'], $a, ['owner' => 'Synthetic corrected owner'], 'Checked owner record.');
        $history = $reports->history($target['run'], 'internal');
        $this->assertTrue($history[0]['original']);
        $this->assertTrue($history[0]['superseded']);
        $this->assertTrue($history[array_key_last($history)]['current']);
        $this->assertSame($b, $history[array_key_last($history)]['snapshot']['report_id']);
        foreach ($before as $row) {
            $this->assertSame($row->document, DB::table('report_versions')->where('id', $row->id)->value('document'));
        }
        $this->assertEquals($artifacts, DB::table('report_artifacts')->orderBy('id')->get());
        $latest = $reports->document(DB::table('report_versions')->where('id', $b)->first());
        $this->assertSame($reports->document($current)['evaluation'], $latest['evaluation']);
        $this->assertSame($reports->document($current)['profile'], $latest['profile']);
        $this->assertSame(2, DB::table('report_corrections')->count());
        $this->assertSame(0, DB::table('workflow_actions')->whereIn('operation', ['print', 'resume'])->count());
        $url = route('reports.history', ['workflow' => $target['run'], 'audience' => 'customer']);
        $this->get($url)->assertRedirect('/login');
        $this->actingAs($target['actor'])->get($url)->assertOk()->assertJsonPath('versions.0.original', true)->assertDontSee('Synthetic corrected owner');
        Livewire::actingAs($target['actor'])->test(ReportIndex::class)->call('inspect', $target['run'])->assertSee('Superseded, original')->assertSee('Current')->assertSee('Checked owner record.');
    }

    public function test_stale_correction_is_rejected_after_another_writer_advances_the_head(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        $current = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $reports->correct($target['actor'], $target['run'], $current, ['sticker_hashrate_ths' => 188], 'First operator entry.');
        try {
            $reports->correct($target['actor'], $target['run'], $current, ['sticker_hashrate_ths' => 200], 'Concurrent stale entry.');
            $this->fail('A stale concurrent correction must not fork history.');
        } catch (ValidationException) {
            $this->assertSame(1, DB::table('report_corrections')->count());
            $this->assertSame(3, DB::table('report_versions')->count());
        }
    }

    public function test_concurrent_correction_processes_commit_one_successor(): void
    {
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        $current = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $processes = [];
        foreach (['Synthetic owner A', 'Synthetic owner B'] as $owner) {
            $process = new Process([PHP_BINARY, base_path('tests/Fixtures/correct-report.php'), (string) $target['actor']->getKey(), $target['run'], $current, $owner]);
            $process->start();
            $processes[] = $process;
        }
        $codes = [];
        foreach ($processes as $process) {
            $codes[] = $process->wait();
            $this->assertContains($process->getExitCode(), [0, 3], $process->getErrorOutput());
        }
        sort($codes);
        $this->assertSame([0, 3], $codes);
        $this->assertSame(1, DB::table('report_corrections')->count());
        $this->assertSame(3, DB::table('report_versions')->count());
        $this->assertSame($current, DB::table('report_versions')->where('version', 3)->value('supersedes_id'));
    }

    public function test_failed_correction_rolls_back_the_new_snapshot_and_head(): void
    {
        $target = $this->abortedReport();
        app(Reports::class)->reconcile($target['run']);
        $current = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $reports = new class extends Reports
        {
            protected function append(array $data, string $sourceKey, ?int $safetySequence = null): void
            {
                parent::append($data, $sourceKey, $safetySequence);
                throw new \RuntimeException('Synthetic correction transaction failure');
            }
        };
        try {
            $reports->correct($target['actor'], $target['run'], $current, ['owner' => 'Synthetic owner'], 'Confirmed owner.');
            $this->fail('Expected correction transaction failure.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('Synthetic correction transaction failure', $failure->getMessage());
        }
        $this->assertSame($current, DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id'));
        $this->assertSame(2, DB::table('report_versions')->count());
        $this->assertSame(0, DB::table('report_corrections')->count());
    }

    public function test_unrendered_correction_shows_pending_exports_without_broken_download_links(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        app(ReportArtifacts::class)->render($target['run']);
        $current = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $next = $reports->correct($target['actor'], $target['run'], $current, ['owner' => 'Synthetic owner'], 'Confirmed owner.');
        $component = Livewire::actingAs($target['actor'])->test(ReportIndex::class)->call('inspect', $target['run']);
        $component->assertSee('Exports are being prepared.')->assertDontSee(route('reports.download', ['report' => $next, 'audience' => 'customer', 'format' => 'pdf']), false);
        app(ReportArtifacts::class)->render($target['run']);
        $component->call('$refresh')->assertDontSee('Exports are being prepared.')->assertSee(route('reports.download', ['report' => $next, 'audience' => 'customer', 'format' => 'pdf']), false);
    }

    public function test_history_uses_a_captured_head_when_a_writer_commits_between_reads(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        $before = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $interleaved = false;
        DB::listen(function ($query) use (&$interleaved, $reports, $target, $before): void {
            if (! $interleaved && str_contains($query->sql, 'from `report_versions`') && str_contains($query->sql, 'order by `version`')) {
                $interleaved = true;
                $reports->correct($target['actor'], $target['run'], $before, ['owner' => 'Synthetic interleaved writer'], 'Committed after history rows were selected.');
            }
        });
        $history = $reports->history($target['run'], 'internal');
        $this->assertTrue($interleaved);
        $this->assertCount(1, array_filter($history, fn ($version) => $version['current']));
        $this->assertTrue($history[array_key_last($history)]['current']);
        $this->assertSame($before, $history[array_key_last($history)]['snapshot']['report_id']);
        $this->assertNotSame($before, DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id'));
    }

    public function test_unchanged_numeric_rating_in_the_livewire_form_does_not_issue_a_version(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        $before = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $reports->correct($target['actor'], $target['run'], $before, ['sticker_hashrate_ths' => 200], 'Initial rating.');
        $count = DB::table('report_versions')->count();
        Livewire::actingAs($target['actor'])->test(ReportIndex::class)->call('inspect', $target['run'])->call('edit')->set('confirmed', true)->set('reason', 'No values changed.')->call('correct')->assertHasErrors('correction');
        $this->assertSame($count, DB::table('report_versions')->count());
    }

    public function test_correction_authorization_and_retained_attribution_do_not_depend_on_a_live_user_name(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        $current = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $actor = $this->operator();
        $name = $actor->name;
        $new = $reports->correct($actor, $target['run'], $current, ['owner' => 'Synthetic'], 'Confirmed owner.');
        $actor->update(['name' => 'Changed display name']);
        $this->assertSame($name, $reports->document(DB::table('report_versions')->where('id', $new)->first())['change']['actor']['name']);
        try {
            $actor->delete();
            $this->fail('Attributed report history must retain the actor.');
        } catch (QueryException) {
            $this->assertTrue(DB::table('users')->where('id', $actor->getKey())->exists());
        }
        Gate::define('report-correction', fn () => false);
        $this->expectException(AuthorizationException::class);
        $reports->correct($actor, $target['run'], $new, ['owner' => 'Unauthorized'], 'Should be rejected.');
    }

    public function test_history_heads_corrections_and_artifacts_reject_rollback_or_mutation(): void
    {
        $target = $this->abortedReport();
        $reports = app(Reports::class);
        $reports->reconcile($target['run']);
        $original = DB::table('report_versions')->where('version', 1)->value('id');
        $current = DB::table('report_heads')->where('workflow_id', $target['run'])->value('current_id');
        $reports->correct($target['actor'], $target['run'], $current, ['owner' => 'Synthetic'], 'Confirmed owner.');
        app(ReportArtifacts::class)->render($target['run']);
        foreach (['report_heads', 'report_corrections', 'report_artifacts'] as $table) {
            try {
                $table === 'report_heads' ? DB::table($table)->update(['current_id' => $original]) : DB::table($table)->delete();
                $this->fail('Issued history cannot be rolled back or deleted.');
            } catch (QueryException $failure) {
                $this->assertStringContainsString('45000', $failure->getMessage());
            }
        }
        try {
            DB::table('report_artifacts')->update(['byte_count' => 0]);
            $this->fail('Issued artifacts cannot be rewritten.');
        } catch (QueryException $failure) {
            $this->assertStringContainsString('immutable', $failure->getMessage());
        }
    }
}
