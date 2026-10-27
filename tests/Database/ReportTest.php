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
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
}
