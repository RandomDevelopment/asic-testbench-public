<?php

namespace Tests\Database;

use App\Application\AppliancePrinterBridge;
use App\Application\Observations;
use App\Application\Printing;
use App\Application\ReportArtifacts;
use App\Application\Reports;
use App\Application\Workflows;
use App\Domain\CanonicalJson;
use App\Infrastructure\Printing\Ipp;
use App\Infrastructure\Printing\PrinterBackend;
use App\Infrastructure\Printing\ReplayIpp;
use App\Jobs\SubmitPrint;
use App\Livewire\Observation;
use App\Livewire\Printers;
use App\Livewire\ReportIndex;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class PrintingTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        $target = $this->workflowTarget();
        $run = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        app(Workflows::class)->abort($target['actor'], $run, 1, (string) Str::uuid());
        app(Reports::class)->reconcile($run);
        app(ReportArtifacts::class)->render($run);
        $report = DB::table('report_versions')->where('workflow_id', $run)->orderBy('version')->value('id');
        $artifact = DB::table('report_artifacts')->where('report_version_id', $report)->where('audience', 'customer')->where('format', 'pdf')->value('id');

        return $target + ['run' => $run, 'report' => $report, 'artifact' => $artifact];
    }

    private function printer(User $actor, string $scenario = 'ready'): string
    {
        return app(Printing::class)->configure($actor, ['name' => 'Synthetic '.$scenario, 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'credential_ref' => null, 'replay_scenario' => $scenario]);
    }

    public function test_submits_exact_immutable_pdf_once_and_keeps_outcome_safety_and_reports_unchanged(): void
    {
        $target = $this->report();
        $printer = $this->printer($target['actor']);
        $replay = new class extends ReplayIpp
        {
            public array $writes = [];

            public function exchange(array $printer, string $body): string
            {
                if (unpack('n', substr($body, 2, 2))[1] === 2) {
                    $this->writes[] = $body;
                }

                return parent::exchange($printer, $body);
            }
        };
        $this->app->instance(ReplayIpp::class, $replay);
        $runBefore = DB::table('workflow_runs')->where('id', $target['run'])->first();
        $snapshotBefore = DB::table('report_versions')->where('id', $target['report'])->value('document');
        $artifact = DB::table('report_artifacts')->where('id', $target['artifact'])->first();
        $bytes = app(ReportArtifacts::class)->bytes($artifact);
        $printing = app(Printing::class);
        $id = $printing->request($target['actor'], $printer, $artifact->id);
        $this->assertSame($id, $printing->request($target['actor'], $printer, $artifact->id));
        Queue::assertPushed(SubmitPrint::class);
        (new SubmitPrint($id))->handle($printing);
        $printing->submit($id);
        $this->assertSame($id, $printing->request($target['actor'], $printer, $artifact->id));
        $job = DB::table('print_jobs')->where('id', $id)->first();
        $this->assertSame('accepted', $job->state);
        $this->assertSame(42, $job->external_job_id);
        $this->assertSame($artifact->content_hash, $job->document_hash);
        $this->assertSame($artifact->byte_count, $job->byte_count);
        $this->assertCount(1, $replay->writes);
        $this->assertStringEndsWith(chr(3).$bytes, $replay->writes[0]);
        $this->assertSame($snapshotBefore, DB::table('report_versions')->where('id', $target['report'])->value('document'));
        $this->assertEquals($runBefore, DB::table('workflow_runs')->where('id', $target['run'])->first());
        $this->assertCount(3, DB::table('print_events')->where('print_job_id', $id)->get());
        foreach (DB::table('print_events')->get() as $event) {
            $this->assertSame(hash('sha256', $event->document), $event->content_hash);
            $this->assertSame($artifact->content_hash, CanonicalJson::decode($event->document)['document_hash']);
        }
    }

    public function test_unavailable_rejected_malformed_and_timeout_responses_have_distinct_safe_states(): void
    {
        $actor = $this->operator(true);
        foreach (['unavailable' => ['failed', 'printer_unavailable'], 'rejected' => ['failed', 'job_rejected'], 'malformed' => ['unknown', 'malformed_response'], 'timeout' => ['unknown', 'transport_failed']] as $scenario => [$state, $reason]) {
            $printer = $this->printer($actor, $scenario);
            $id = app(Printing::class)->request($actor, $printer, null);
            app(Printing::class)->submit($id);
            app(Printing::class)->submit($id);
            $job = DB::table('print_jobs')->where('id', $id)->first();
            $this->assertSame($state, $job->state);
            $this->assertSame($reason, $job->reason);
            $this->assertNull($job->external_job_id);
            $this->assertSame(3, DB::table('print_events')->where('print_job_id', $id)->count());
        }
    }

    public function test_an_initial_completed_claim_is_still_only_submission_acceptance(): void
    {
        $actor = $this->operator(true);
        $printer = $this->printer($actor);
        $this->app->instance(ReplayIpp::class, new class extends ReplayIpp
        {
            public function exchange(array $printer, string $body): string
            {
                $header = unpack('noperation/Nid', substr($body, 2, 6));
                if ($header['operation'] === 2) {
                    return pack('CCnN', 1, 1, 0, $header['id']).Ipp::group(1, Ipp::LANGUAGE_ATTRIBUTES).Ipp::group(2, ['job-id' => [0x21, [91]], 'job-state' => [0x23, [9]]]).chr(3);
                }

                return parent::exchange($printer, $body);
            }
        });
        $id = app(Printing::class)->request($actor, $printer, null);
        app(Printing::class)->submit($id);
        $this->assertSame('accepted', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertSame(91, DB::table('print_jobs')->where('id', $id)->value('external_job_id'));
        $receipt = CanonicalJson::decode(DB::table('print_events')->where('print_job_id', $id)->orderByDesc('id')->value('document'));
        $this->assertSame(9, $receipt['detail']['initial_job_state']);
    }

    public function test_bench_prints_only_a_frozen_live_observation_and_waits_for_completion(): void
    {
        config(['development.live_enabled' => true, 'printing.live_enabled' => true, 'printing.topology_reviewed' => true, 'printing.denied_networks' => ['127.0.0.0/8']]);
        $actor = $this->operator(true);
        $observations = app(Observations::class);
        $run = $observations->start($actor, 'live', '192.0.2.21', 1, true);
        $observations->stop($actor, $run);
        $printing = app(Printing::class);
        $configuration = ['backend' => 'direct_ipp', 'credential_ref' => null, 'replay_scenario' => 'ready'];
        $printer = $printing->configure($actor, $configuration + ['name' => 'First printer', 'uri' => 'ipp://192.0.2.10:631/ipp/print']);
        $alternate = $printing->configure($actor, $configuration + ['name' => 'Alternate printer', 'uri' => 'ipp://192.0.2.11:631/ipp/print']);
        DB::table('appliance_control')->where('id', 1)->update(['bench_printer_id' => $printer]);
        $backend = new class extends PrinterBackend
        {
            public string $printed = '';

            public function check(array $printer): array
            {
                return ['ready' => true];
            }

            public function submit(array $printer, string $name, string $bytes): array
            {
                $this->printed = $bytes;

                return ['external_job_id' => 42, 'initial_job_state' => 9];
            }

            public function status(array $printer, int $jobId, string $name): array
            {
                return ['external_job_id' => $jobId, 'job_state' => 9];
            }
        };
        $this->app->instance(PrinterBackend::class, $backend);
        $bench = Livewire::actingAs($actor)->test(Observation::class)->call('printReport', $run)->assertHasNoErrors();
        $job = DB::table('print_jobs')->sole();
        self::assertSame($run, $job->observation_run_id);
        self::assertSame($job->id, $printing->request($actor, $alternate, null, observationRun: $run));
        Queue::assertPushed(SubmitPrint::class, 1);
        $printing->submit($job->id);
        self::assertStringStartsWith('%PDF-', $backend->printed);
        self::assertSame($backend->printed, $printing->jobArtifact($job));
        $bench->call('$refresh')->assertSee('Print job accepted')->assertDontSee('The printer confirmed job completion.');
        $printing->poll($job->id);
        $bench->call('$refresh')->assertSee('The printer confirmed job completion.');
    }

    public function test_live_backend_is_disabled_by_default_and_does_not_claim_a_submission(): void
    {
        $actor = $this->operator(true);
        $printer = app(Printing::class)->configure($actor, ['name' => 'Disabled live printer', 'backend' => 'direct_ipp', 'uri' => 'ipps://192.0.2.10:631/ipp/print', 'credential_ref' => 'primary', 'replay_scenario' => 'ready']);
        $check = app(Printing::class)->check($actor, $printer);
        $this->assertSame(['ready' => false, 'reason' => 'live_printing_disabled'], $check);
        $id = app(Printing::class)->request($actor, $printer, null);
        app(Printing::class)->submit($id);
        $this->assertSame('failed', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertNull(DB::table('print_jobs')->where('id', $id)->value('external_job_id'));
    }

    public function test_scheduler_recovers_queued_work_and_marks_interrupted_submission_unknown_without_resubmit(): void
    {
        $actor = $this->operator(true);
        $printer = $this->printer($actor);
        $id = app(Printing::class)->request($actor, $printer, null);
        Queue::fake();
        app(Printing::class)->enqueue();
        Queue::assertPushed(SubmitPrint::class, fn ($job) => $job->jobId === $id);
        DB::table('print_jobs')->where('id', $id)->update(['state' => 'submitting', 'submission_deadline' => now()->subMinute()]);
        Queue::fake();
        app(Printing::class)->enqueue();
        app(Printing::class)->submit($id);
        Queue::assertNotPushed(SubmitPrint::class);
        $this->assertSame('unknown', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertSame('submission_interrupted', DB::table('print_jobs')->where('id', $id)->value('reason'));
    }

    public function test_raw_backend_errors_and_credentials_never_enter_saved_checks_events_or_jobs(): void
    {
        $actor = $this->operator(true);
        $printer = $this->printer($actor);
        $this->app->instance(PrinterBackend::class, new class extends PrinterBackend
        {
            public function check(array $printer): array
            {
                throw new \RuntimeException('password=synthetic-private-value https://private.invalid/');
            }
        });
        $result = app(Printing::class)->check($actor, $printer);
        $this->assertSame('internal_print_error', $result['reason']);
        $id = app(Printing::class)->request($actor, $printer, null);
        app(Printing::class)->submit($id);
        foreach (['printer_checks', 'print_events', 'print_jobs'] as $table) {
            $saved = json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString('synthetic-private-value', $saved);
            $this->assertStringNotContainsString('private.invalid', $saved);
        }
    }

    public function test_ui_configuration_checks_test_page_submission_and_permissions(): void
    {
        $actor = $this->operator(true);
        $this->get('/printers')->assertRedirect('/login');
        Livewire::actingAs($actor)->test(Printers::class)->set('name', 'Synthetic printer')->call('save')->assertHasNoErrors()->assertSee('Synthetic printer');
        $printer = DB::table('printers')->value('id');
        Livewire::actingAs($actor)->test(Printers::class)->call('check', $printer)->assertSee('printer_ready')->call('testPage', $printer)->assertHasNoErrors()->assertSee('requested');
        $operator = $this->operator();
        Livewire::actingAs($operator)->test(Printers::class)->assertDontSee('Save printer')->call('check', $printer)->assertForbidden();
        Livewire::actingAs($operator)->test(Printers::class)->call('testPage', $printer)->assertForbidden();
        Livewire::actingAs($operator)->test(Printers::class)->set('name', 'Forbidden printer')->call('save')->assertForbidden();
        $this->assertSame(1, DB::table('printers')->count());
    }

    public function test_reports_submit_the_selected_historical_version_and_audience(): void
    {
        $target = $this->report();
        $printer = $this->printer($target['actor']);
        Livewire::actingAs($target['actor'])->test(ReportIndex::class)->call('inspect', $target['run'])->set('printer', $printer)->call('printReport', $target['report'], 'customer')->assertHasNoErrors()->assertSee('View Printers for submission status');
        $this->assertSame($target['artifact'], DB::table('print_jobs')->value('artifact_id'));
        Livewire::actingAs($target['actor'])->test(ReportIndex::class)->set('printer', $printer)->call('printReport', $target['report'], 'customer')->assertNotFound();
    }

    public function test_invalid_destination_configuration_fails_without_connecting(): void
    {
        $actor = $this->operator(true);
        foreach (['http://192.0.2.10:631/ipp/print', 'ipp://localhost:631/ipp/print', 'ipp://127.0.0.1:631/ipp/print', 'ipp://192.0.2.10/ipp/print', 'ipp://user:private@192.0.2.10:631/ipp/print', 'ipp://192.0.2.10:3306/ipp/print', 'ipp://192.0.2.10:631/ipp/print?secret=private'] as $uri) {
            Livewire::actingAs($actor)->test(Printers::class)->set('name', 'Invalid printer')->set('uri', $uri)->call('save')->assertHasErrors('uri');
        }
        Livewire::actingAs($actor)->test(Printers::class)->set('name', 'Invalid credentials')->set('credentialRef', 'primary')->call('save')->assertHasErrors('uri');
        $this->assertSame(0, DB::table('printers')->count());
    }

    public function test_database_protects_request_identity_configuration_and_append_only_audit_history(): void
    {
        $actor = $this->operator(true);
        $printer = $this->printer($actor);
        $id = app(Printing::class)->request($actor, $printer, null);
        app(Printing::class)->submit($id);
        foreach ([fn () => DB::table('printers')->where('id', $printer)->update(['uri' => 'ipp://192.0.2.11:631/ipp/print']), fn () => DB::table('print_jobs')->where('id', $id)->update(['state' => 'requested']), fn () => DB::table('print_jobs')->where('id', $id)->update(['document_hash' => str_repeat('0', 64)]), fn () => DB::table('print_jobs')->where('id', $id)->delete(), fn () => DB::table('print_events')->delete(), fn () => DB::table('printer_checks')->update(['document' => '{}'])] as $mutation) {
            try {
                $mutation();
                $this->fail('Print history mutation accepted');
            } catch (QueryException $failure) {
                $this->assertSame('45000', $failure->errorInfo[0]);
            }
        }
    }

    public function test_cups_printer_bridge_configures_queue_and_registers_direct_ipp_printer(): void
    {
        $dir = sys_get_temp_dir().'/tb-cups-bridge-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $queueFile = $dir.'/queue.json';
        $statusFile = $dir.'/status.json';
        file_put_contents($queueFile, "{}\n");
        file_put_contents($statusFile, json_encode(['state' => 'unconfigured', 'queue' => null, 'target_uri' => null, 'error' => null])."\n");

        try {
            config([
                'development.appliance_mode' => true,
                'appliance.printer_bridge' => $queueFile,
                'appliance.printer_bridge_status' => $statusFile,
            ]);

            $operator = $this->operator();
            Livewire::actingAs($operator)->test(Printers::class)
                ->assertDontSee('Save CUPS bridge')
                ->set('bridgeTargetUri', 'ipp://192.0.2.20:631/ipp/print')
                ->call('saveBridge')
                ->assertForbidden();

            $admin = $this->operator(true);
            config([
                'printing.live_enabled' => false,
                'printing.topology_reviewed' => false,
                'printing.denied_networks' => [],
            ]);
            Livewire::actingAs($admin)->test(Printers::class)
                ->set('bridgeTargetUri', 'ipp://192.0.2.20:631/ipp/print')
                ->call('saveBridge')
                ->assertHasErrors('bridgeTargetUri');

            config([
                'printing.live_enabled' => true,
                'printing.topology_reviewed' => true,
                'printing.denied_networks' => ['127.0.0.0/8', '198.51.100.0/24'],
                'printing.denied_hosts' => ['192.0.2.99'],
            ]);
            foreach ([
                'ipp://127.0.0.1:631/ipp/print',
                'ipp://172.30.88.1:631/printers/HP_DeskJet_2700',
                'ipp://198.51.100.10:631/ipp/print',
                'ipp://192.0.2.99:631/ipp/print',
                'ipp://printer.local:631/ipp/print',
                'ipp://192.0.2.20:631/ipp/print?bad=1',
            ] as $badUri) {
                Livewire::actingAs($admin)->test(Printers::class)
                    ->set('bridgeTargetUri', $badUri)
                    ->call('saveBridge')
                    ->assertHasErrors('bridgeTargetUri');
            }
            self::assertSame('{}', trim((string) file_get_contents($queueFile)));

            Livewire::actingAs($admin)->test(Printers::class)
                ->assertSet('bridgeName', 'HP_DeskJet_2700')
                ->assertSet('bridgeQueue', 'HP_DeskJet_2700')
                ->set('bridgeTargetUri', 'ipp://192.0.2.20:631/ipp/print')
                ->call('saveBridge')
                ->assertHasNoErrors()
                ->assertSee('pending');

            $queued = json_decode((string) file_get_contents($queueFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['queues' => ['HP_DeskJet_2700' => 'ipp://192.0.2.20:631/ipp/print']], $queued);
            $printer = DB::table('printers')->sole();
            self::assertSame('HP_DeskJet_2700', $printer->name);
            self::assertSame('direct_ipp', $printer->backend);
            self::assertSame('ipp://172.30.88.1:631/printers/HP_DeskJet_2700', $printer->uri);

            file_put_contents($statusFile, json_encode([
                'state' => 'ready',
                'queue' => 'HP_DeskJet_2700',
                'target_uri' => 'ipp://192.0.2.20:631/ipp/print',
                'queues' => [
                    'HP_DeskJet_2700' => [
                        'state' => 'ready',
                        'target_uri' => 'ipp://192.0.2.20:631/ipp/print',
                        'error' => null,
                    ],
                ],
                'updated_at' => 1790812800,
                'error' => null,
            ]));

            Livewire::actingAs($admin)->test(Printers::class)
                ->assertSee('ready')
                ->set('bridgeTargetUri', 'ipp://192.0.2.20:631/ipp/print')
                ->call('saveBridge')
                ->assertHasNoErrors();
            self::assertSame(1, DB::table('printers')->count());

            Livewire::actingAs($admin)->test(Printers::class)
                ->set('bridgeQueue', 'HP_DeskJet_2700')
                ->set('bridgeTargetUri', 'ipp://192.0.2.30:631/ipp/print')
                ->call('saveBridge')
                ->assertHasErrors('bridgeQueue');
            Livewire::actingAs($admin)->test(Printers::class)
                ->set('bridgeQueue', 'hp_deskjet_2700')
                ->set('bridgeTargetUri', 'ipp://192.0.2.30:631/ipp/print')
                ->call('saveBridge')
                ->assertHasErrors('bridgeQueue');
            $queuedAfterConflict = json_decode((string) file_get_contents($queueFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['queues' => ['HP_DeskJet_2700' => 'ipp://192.0.2.20:631/ipp/print']], $queuedAfterConflict);
            self::assertSame(1, DB::table('printers')->count());

            Livewire::actingAs($admin)->test(Printers::class)
                ->set('bridgeName', 'HP_DeskJet_2700_2')
                ->set('bridgeQueue', 'HP_DeskJet_2700_2')
                ->set('bridgeTargetUri', 'ipp://192.0.2.30:631/ipp/print')
                ->call('saveBridge')
                ->assertHasNoErrors();
            $queuedTwo = json_decode((string) file_get_contents($queueFile), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([
                'queues' => [
                    'HP_DeskJet_2700' => 'ipp://192.0.2.20:631/ipp/print',
                    'HP_DeskJet_2700_2' => 'ipp://192.0.2.30:631/ipp/print',
                ],
            ], $queuedTwo);
            self::assertSame(2, DB::table('printers')->count());
            self::assertTrue(DB::table('printers')->where('uri', 'ipp://172.30.88.1:631/printers/HP_DeskJet_2700_2')->exists());

            // Numeric queue name '0' must stay a JSON object in queue.json and preserve string key '0' across status reads.
            $numericDir = sys_get_temp_dir().'/tb-cups-num-'.bin2hex(random_bytes(6));
            mkdir($numericDir, 0700, true);
            $numQueue = $numericDir.'/queue.json';
            $numStatus = $numericDir.'/status.json';
            file_put_contents($numQueue, "{}\n");
            file_put_contents($numStatus, json_encode(['state' => 'unconfigured', 'queue' => null, 'target_uri' => null, 'queues' => (object) [], 'error' => null])."\n");
            try {
                config([
                    'appliance.printer_bridge' => $numQueue,
                    'appliance.printer_bridge_status' => $numStatus,
                ]);
                Livewire::actingAs($admin)->test(Printers::class)
                    ->set('bridgeName', 'Numeric zero printer')
                    ->set('bridgeQueue', '0')
                    ->set('bridgeTargetUri', 'ipp://192.0.2.40:631/ipp/print')
                    ->call('saveBridge')
                    ->assertHasNoErrors()
                    ->assertSee('CUPS queue 0')
                    ->assertSee('pending');
                self::assertSame('{"queues":{"0":"ipp://192.0.2.40:631/ipp/print"}}', trim((string) file_get_contents($numQueue)));
                $targetUri = 'ipp://192.0.2.40:631/ipp/print';
                $readyQueues = ['0' => ['state' => 'ready', 'target_uri' => $targetUri]];
                for ($i = 1; $i < 16; $i++) {
                    $readyQueues['queue_'.$i] = ['state' => 'ready', 'target_uri' => $targetUri.str_repeat('p', 230)];
                }
                $hostStatus = json_encode(['state' => 'ready', 'queues' => (object) $readyQueues], JSON_THROW_ON_ERROR);
                self::assertGreaterThan(4096, strlen($hostStatus));
                file_put_contents($numStatus, $hostStatus);
                $bridgeStatus = app(AppliancePrinterBridge::class)->status();
                self::assertSame('0', $bridgeStatus['queue']);
                self::assertSame('ready', $bridgeStatus['state']);
                self::assertSame('ipp://192.0.2.40:631/ipp/print', $bridgeStatus['target_uri']);
                Livewire::actingAs($admin)->test(Printers::class)
                    ->set('bridgeQueue', '0')
                    ->set('bridgeTargetUri', 'ipp://192.0.2.41:631/ipp/print')
                    ->call('saveBridge')
                    ->assertHasErrors('bridgeQueue');
            } finally {
                @unlink($numQueue);
                @unlink($numStatus);
                @rmdir($numericDir);
            }
        } finally {
            @unlink($queueFile);
            @unlink($statusFile);
            @rmdir($dir);
        }
    }
}
