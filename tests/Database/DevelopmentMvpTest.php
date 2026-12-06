<?php

namespace Tests\Database;

use App\Application\Accounts;
use App\Application\ApplianceEvidence;
use App\Application\Maintenance;
use App\Application\Observations;
use App\Domain\BenchTiming;
use App\Domain\ObservationText;
use App\Livewire\FirmwarePlanning;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PharData;
use Tests\Support\CatalogArtifacts;
use Tests\Support\FirmwareFixtures;
use Tests\TestCase;

class DevelopmentMvpTest extends TestCase
{
    use FirmwareFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_console_code_is_required_and_setup_locks_after_first_administrator(): void
    {
        config(['development.setup_code' => str_repeat('x', 32)]);
        $input = ['setup_code' => 'wrong', 'name' => 'Operator', 'email' => 'operator@example.invalid', 'password' => 'unique-test-password-123', 'password_confirmation' => 'unique-test-password-123'];
        $this->post('/setup', $input)->assertForbidden();
        self::assertSame(0, DB::table('users')->count());
        $input['setup_code'] = str_repeat('x', 32);
        $this->get('/setup')->assertSee('Target firmware');
        $this->post('/setup', $input + ['target_firmware' => 'public-vnish'])->assertSessionHasErrors('target_firmware');
        $this->post('/setup', $input + ['target_firmware' => 'luxos'])->assertRedirect('/bench');
        self::assertSame('luxos', DB::table('appliance_control')->value('target_firmware'));
        $this->get('/settings/firmware-planning')->assertSee('Use saved preference (LuxOS)')->assertDontSee('sample replay');
        $this->post('/administration/target-firmware', ['target_firmware' => 'braiins'])->assertSessionHasNoErrors();
        self::assertSame('braiins', DB::table('appliance_control')->value('target_firmware'));
        $this->post('/logout');
        $this->post('/setup', $input)->assertNotFound();
    }

    public function test_firmware_planning_reads_only_from_live_evidence_and_an_exact_megaminer_package(): void
    {
        config(['development.live_enabled' => true, 'development.observation_token' => str_repeat('x', 32)]);
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $storage = app()->storagePath();
        $temporary = sys_get_temp_dir().'/firmware-catalog-'.Str::uuid();
        File::makeDirectory($temporary, 0700);
        $this->beforeApplicationDestroyed(function () use ($storage, $temporary): void {
            app()->useStoragePath($storage);
            File::deleteDirectory($temporary);
        });
        app()->useStoragePath($temporary);
        foreach (['1.9.0' => 'MegaMiner', '1.10.0' => 'MegaMiner', '2.0.0' => 'Public'] as $version => $distributor) {
            $bytes = "Local test catalog bytes for $version";
            $this->intakeFirmware($actor, array_replace(CatalogArtifacts::manifest(), [
                'version' => $version, 'distributor' => $distributor, 'source_class' => 'user-supplied',
                'verification_policy' => 'operator-sha256-1.0', 'support_status' => 'unsupported',
                'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes), 'control_boards' => ['aml'],
            ]), $bytes);
        }
        $endpoint = 'http://observation-agent:8082/v1/firmware';
        $vnish = ['fw_name' => 'vnish', 'build_name' => 'megaminer', 'fw_version' => '1.10.0', 'platform' => 'aml', 'model' => 'Antminer S21'];
        $stock = [
            'fw_name' => 'stock', 'system_filesystem_version' => 'FR-1.3.0(240101-s21)', 'minertype' => 'Antminer S21', 'platform' => 'aml',
            'build_name' => 'must-not-retain-private-value', 'password' => 'must-not-retain-password',
        ];
        $read = static fn (array $evidence): array => ['status' => 200, 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR)];
        $s19 = array_replace($vnish, ['model' => 'Antminer S19j Pro', 'platform' => 'bb']);
        foreach (['1.9.0' => 'vnish', '1.10.0' => 'stock'] as $version => $source) {
            $bytes = "Local S19j Pro test catalog bytes for $version";
            $this->intakeFirmware($actor, array_replace(CatalogArtifacts::manifest(), [
                'version' => $version, 'distributor' => 'MegaMiner', 'source_class' => 'user-supplied',
                'verification_policy' => 'operator-sha256-1.0', 'support_status' => 'unsupported',
                'sha256' => hash('sha256', $bytes), 'size_bytes' => strlen($bytes),
                'models' => ['s19j-pro'], 'control_boards' => ['beaglebone-black'],
                'transition_requirements' => ['source_families' => [$source], 'requires_stock' => false, 'credentials' => [], 'physical_preparation' => []],
            ]), $bytes);
        }
        Http::preventStrayRequests();
        Http::fake([$endpoint => Http::sequence()
            ->push(['mode' => 'live', 'data' => ['bitmain-system-info' => $read($stock)]])
            ->push(['mode' => 'live', 'data' => ['vnish-info' => $read($vnish)]])
            ->push(['mode' => 'live', 'data' => ['vnish-info' => $read(array_replace($vnish, ['build_name' => 'other-reseller', 'fw_version' => '1.10.0-must-not-retain']))]])
            ->push(['mode' => 'live', 'data' => ['braiins' => $read(['firmware' => 'braiins', 'firmware_version' => '3.0.0', 'model' => 'Antminer S19j Pro'])]])
            ->push(['mode' => 'live', 'data' => ['bitmain-system-info' => $read($stock)]])
            ->push(['mode' => 'live', 'data' => ['bitmain-system-info' => $read($stock), 'vnish-info' => $read($vnish)]])
            ->push(['mode' => 'live', 'data' => ['bitmain-system-info' => ['status' => 401, 'evidence' => null]]])
            ->push(['mode' => 'live', 'data' => ['braiins' => $read(['major' => 3, 'minor' => 0, 'patch' => 1])]])
            ->push(['mode' => 'live', 'data' => ['vnish-info' => $read($s19)]])
            ->push(['mode' => 'live', 'data' => ['vnish-info' => $read(array_replace($vnish, ['fw_version' => '1.11.0']))]])
            ->push(['mode' => 'live', 'data' => ['bitmain-system-info' => $read(array_replace($stock, ['platform' => null]))]])
            ->push(['mode' => 'live', 'data' => ['vnish-info' => $read(array_replace($s19, ['fw_version' => '1.9.0']))]])
            ->push(['mode' => 'live', 'data' => ['asicrs' => $read(['firmware' => 'braiins', 'firmware_version' => '3.0.0', 'model' => 'Antminer S19j Pro'])]])
            ->push(['mode' => 'unavailable', 'data' => null, 'error' => 'auth_failed'], 422)
            ->pushFailedConnection(),
        ]);
        $start = Livewire::actingAs($actor)->test(FirmwarePlanning::class)
            ->set('address', '192.0.2.21')->set('authorized', true);
        $start->call('plan')->assertSet('firmwarePlan.status', 'planned')->assertSee('HashCore Toolkit')
            ->assertSet('firmwarePlan.package.version', '1.10.0');
        $run = $start->get('firmwarePlan')['run'];
        $events = DB::table('appliance_events')->where('operation_id', $run)->get();
        self::assertSame(7, $events->count());
        $fact = json_decode($events->firstWhere('kind', 'firmware_plan_classified')->document, true, flags: JSON_THROW_ON_ERROR)['detail'];
        $artifact = $events->firstWhere('id', $fact['read_event_id']);
        $evidence = json_decode($artifact->document, true, flags: JSON_THROW_ON_ERROR)['detail'];
        self::assertSame('firmware_plan_read', $artifact->kind);
        self::assertSame(hash('sha256', $artifact->document), $artifact->content_hash);
        self::assertSame(hash('sha256', $read($stock)['evidence']), $evidence['source_sha256']);
        self::assertSame('stock', $evidence['response_fields']['$.fw_name']);
        self::assertSame('[redacted]', $evidence['response_fields']['$.build_name']);
        self::assertStringNotContainsString('must-not-retain', $events->pluck('document')->implode(''));
        self::assertSame(['path' => '$.minertype', 'state' => 'present', 'value' => 'Antminer S21'], $fact['facts']['model']);
        $start->call('plan')->assertSet('firmwarePlan.status', 'keep')->assertSee('Apply and verify the approved settings and pools');
        $start->call('plan')->assertSet('firmwarePlan.status', 'planned')->assertSet('firmwarePlan.source', 'other-vnish')
            ->assertSet('firmwarePlan.version', null);
        $untrustedVersionRun = $start->get('firmwarePlan')['run'];
        self::assertStringNotContainsString('must-not-retain', DB::table('appliance_events')->where('operation_id', $untrustedVersionRun)->pluck('document')->implode(''));
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('Stop before vendor removal or HashCore');
        $start->set('targetOverride', 'luxos')->call('plan')->assertSet('firmwarePlan.status', 'unverified');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('responses conflict');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('Bitmain system information requires authentication');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('unverified response shape');
        $start->set('targetOverride', '')->call('plan')->assertSet('firmwarePlan.status', 'keep')->assertSet('firmwarePlan.package.version', '1.10.0');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('newer than the latest compatible catalog release');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSet('firmwarePlan.path.status', 'verified')
            ->assertSee('Confirm the control board');
        $start->set('targetOverride', '')->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('Target release 1.10.0')
            ->assertSee('separate NAND archive')->assertSet('firmwarePlan.package', null);
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('Stop before vendor removal or HashCore');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('Miner authentication failed');
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('identity read failed');
        self::assertNull(DB::table('appliance_control')->value('target_firmware'));
        self::assertSame(0, DB::table('observation_runs')->count());
        Http::assertSentCount(15);
    }

    public function test_replay_observation_is_saved_as_a_diagnostic_and_never_a_pass(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        Http::preventStrayRequests();
        $service = app(Observations::class);
        $id = $service->start($actor, 'replay', '', 1, true);
        $service->tick();
        self::assertSame('replay', DB::table('observation_samples')->where('run_id', $id)->value('mode'));
        $this->travel(61)->seconds();
        $service->tick();
        $run = DB::table('observation_runs')->where('id', $id)->first();
        self::assertSame('complete', $run->state);
        self::assertStringContainsString('DIAGNOSTIC_COMPLETE', $run->report);
        $this->actingAs($actor)->get('/observe/'.$id.'/report')->assertOk();
        $document = json_decode($run->report, true);
        $this->get('/observe/'.$id.'/report?format=text')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertContent($document['text_report']['content']);
        $this->get('/observe/'.$id.'/report?format=html')->assertOk()->assertSee('MINER TEST REPORT')->assertSee('SAMPLE REPLAY')->assertDontSee('Status: PASS');
        self::assertSame($run->report, DB::table('observation_runs')->where('id', $id)->value('report'));
        $this->get('/observe/diagnostics?runs[]='.$id)->assertUnprocessable();
    }

    public function test_diagnostics_projects_selected_evidence_and_records_omissions(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $id = $this->diagnosticRun($actor->getKey());
        $missing = (string) Str::ulid();
        $malformed = $this->diagnosticRun($actor->getKey(), 'invalid JSON');
        $oversized = $this->diagnosticRun($actor->getKey(), str_repeat(' ', 1024 * 1024 + 1));
        $address = '192.0.2.21';
        $mac = '02:12:34:56:78:90';
        $worker = 'customer1.miner-021234567890';
        $customer = 'Example Customer';
        $serial = 'S21-EXAMPLE-000123';
        $secret = 'credential-from-untrusted-evidence';
        $token = 'header-token-should-be-omitted';
        $numericIdentifier = 987654321012;
        $report = json_encode([
            'schema_version' => 1, 'id' => $id, 'mode' => 'live', 'address' => $address, 'outcome' => 'DIAGNOSTIC_COMPLETE',
            'protocol' => BenchTiming::VERSION,
            'owner' => $customer, 'elapsed_seconds' => 600, 'text_report' => ['content' => "Authorization: Bearer $token"],
            'samples' => [['data' => ['password' => $secret]]],
        ], JSON_THROW_ON_ERROR);
        DB::table('observation_runs')->where('id', $id)->update(['report' => $report]);
        $reading = [
            'adapter' => 's21-cgminer-read-1.1', 'model' => "Antminer S21 Password: $secret", 'firmware_version' => '1.3.6',
            'mac' => strtoupper($mac), 'serial' => strtolower($serial), 'address' => $address, 'pool_worker' => $worker,
            'hashrate_ths' => 103.25, 'power_w' => 1600,
            'boards' => [['chain' => 2, 'id' => $numericIdentifier, 'chips' => 0, 'reported_fault' => 'Failed to detect ASIC chips']],
            'fans' => [['id' => 15, 'rpm' => 3200], ['id' => 16, 'rpm' => 3210]],
            'pools' => [['id' => $numericIdentifier, 'worker' => $worker, 'accepted' => 14, 'url' => "stratum+tcp://miner:$secret@pool.example:3333"]],
            'reported_state' => "token=$token",
        ];
        foreach (['12:00:00' => $reading, '12:10:00' => ['unverifiable' => $secret]] as $time => $data) {
            DB::table('observation_samples')->insert([
                'id' => (string) Str::ulid(), 'run_id' => $id, 'mode' => 'live', 'observed_at' => '2026-10-10 '.$time,
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
            ]);
        }
        $this->travelTo(Carbon::parse('2026-10-10 12:03:00 UTC'));
        $event = [
            'address' => $address, 'serial' => $serial, 'mac' => $mac, 'customer' => strtoupper($customer), 'pool_worker' => $worker,
            'error_code' => "password=$secret", 'endpoint' => 'https://example.invalid/private?token='.$token, 'http_status' => 422,
        ];
        $evidence = app(ApplianceEvidence::class);
        $evidence->record($id, 'bench_agent_response', $event);
        $evidence->record($id, 'bench_reading_saved', ['faults' => ['Firmware reported a critical error']]);
        $evidence->record($missing, 'bench_agent_response', $event);
        DB::table('appliance_events')->insert(['id' => (string) Str::ulid(), 'operation_id' => $id, 'kind' => 'bench_agent_response',
            'recorded_at' => now(), 'document' => json_encode(['detail' => $event]), 'content_hash' => str_repeat('0', 64)]);
        $query = ['runs' => [$id, $missing, $malformed, $oversized], 'categories' => ['reports', 'samples', 'logs']];
        $url = '/observe/diagnostics?'.http_build_query($query);
        $this->get($url)->assertRedirect('/login');
        $this->actingAs($actor);
        $statusFile = tempnam(sys_get_temp_dir(), 'diagnostic-version-');
        $revision = str_repeat('a', 40);
        file_put_contents($statusFile, json_encode(['version' => '0.1.0-dev.5', 'source_sha' => $revision, 'error' => $secret]));
        $this->beforeApplicationDestroyed(static fn () => unlink($statusFile));
        config(['app.revision' => $revision, 'development.appliance_mode' => true, 'appliance.update_status' => $statusFile]);
        Log::spy();
        $this->get($url.'&preview=1')->assertOk()->assertSee('Showing 3 of 4 selected runs.')
            ->assertSee('1 telemetry reading')->assertSee('2 run application log entries and 3 errors')
            ->assertSee('Unverifiable saved reports (1)')->assertSee('Unavailable run selections (1)')->assertDontSee($address);
        Log::shouldHaveReceived('info')->with('Bench observation diagnostics previewed', \Mockery::on(
            fn (array $detail) => $detail['run_id'] === $id && $detail['operator_id'] === $actor->getKey()
                && $detail['categories'] === ['reports', 'samples', 'logs'] && str_ends_with($detail['at'], 'Z')
        ))->once();
        config(['database.connections.diagnostics_peer' => config('database.connections.mariadb')]);
        $arrived = false;
        DB::listen(function (QueryExecuted $event) use ($id, $reading, &$arrived): void {
            if (! $arrived && str_starts_with($event->sql, 'SET STATEMENT') && str_contains($event->sql, 'has_report')) {
                $arrived = true;
                DB::connection('diagnostics_peer')->table('observation_samples')->insert([
                    'id' => (string) Str::ulid(), 'run_id' => $id, 'mode' => 'live', 'observed_at' => '2026-10-10 12:10:00',
                    'data' => json_encode($reading, JSON_THROW_ON_ERROR),
                ]);
            }
        });
        $response = $this->get($url)->assertOk()->assertDownload('asic-testbench-diagnostics.tar.gz')
            ->assertHeader('Content-Type', 'application/gzip')->assertHeader('Cache-Control', 'no-store, private');
        $bundle = $this->diagnosticsArchive($response);
        self::assertTrue($arrived);
        self::assertSame(3, DB::table('observation_samples')->where('run_id', $id)->count());
        $manifest = $bundle['manifest.json'];
        $log = array_column($bundle['application-logs.json'], null, 'action')['bench_agent_response'];
        $observation = array_column($bundle['observations.json'], null, 'id')[$log['run']];
        self::assertCount(1, $observation['samples']);
        $sample = $observation['samples'][0]['data'];
        self::assertSame(2, $manifest['schema_version']);
        self::assertTrue($manifest['partial']);
        self::assertCount(1, $manifest['missing_selections']);
        self::assertSame(1, $manifest['omissions']['report_unverifiable']);
        self::assertSame(1, $manifest['omissions']['reports_oversized']);
        self::assertSame(1, $manifest['omissions']['sample_unverifiable']);
        self::assertSame(1, $manifest['omissions']['log_unverifiable']);
        self::assertContains('reports_document_bytes', $manifest['limits_reached']);
        self::assertSame('observe-export-1', $manifest['redaction_policy_version']);
        self::assertSame(['s21-cgminer-read-1.1'], $manifest['component_versions']['observation_adapters']);
        self::assertSame('0.1.0-dev.5', $manifest['component_versions']['appliance']);
        self::assertMatchesRegularExpression('/^run-[a-f0-9]{24}$/D', $log['run']);
        self::assertSame($log['address'], $observation['address']);
        self::assertSame($log['address'], $observation['report']['address']);
        self::assertSame($log['mac'], $sample['mac']);
        self::assertSame($log['serial'], $sample['serial']);
        self::assertSame($log['pool_worker'], $sample['pools'][0]['worker']);
        self::assertSame($log['customer'], $observation['report']['owner']);
        self::assertSame(103.25, $sample['hashrate_ths']);
        self::assertArrayNotHasKey('protocol', $observation['report']);
        self::assertSame([15, null], array_column($sample['fans'], 'id'));
        self::assertEqualsCanonicalizing(['unrecognized_error', 'HB2 Failed to detect ASIC chips', 'Firmware reported a critical error'], array_column($bundle['errors.json'], 'code'));
        $serialized = json_encode($bundle, JSON_THROW_ON_ERROR);
        foreach ([$id, $missing, $address, $mac, $worker, $customer, $serial, $secret, $token, (string) $numericIdentifier] as $private) {
            self::assertStringNotContainsStringIgnoringCase($private, $serialized);
        }

        config(['app.revision' => str_repeat('b', 40)]);
        $limited = $this->diagnosticsArchive($this->get('/observe/diagnostics?'.http_build_query([
            'runs' => [$id], 'categories' => ['samples'], 'from' => '2026-10-10T12:00', 'until' => '2026-10-10T12:10',
        ]))->assertOk());
        self::assertEqualsCanonicalizing(['manifest.json', 'version.json', 'observations.json'], array_keys($limited));
        self::assertNull($limited['observations.json'][0]['report']);
        self::assertNull($limited['version.json']['appliance']);
        self::assertCount(1, $limited['observations.json'][0]['samples']);
        self::assertNotSame($sample['mac'], $limited['observations.json'][0]['samples'][0]['data']['mac']);
        $logsOnly = $this->diagnosticsArchive($this->get('/observe/diagnostics?'.http_build_query([
            'runs' => [$id], 'categories' => ['logs'],
        ]))->assertOk());
        self::assertSame([], $logsOnly['observations.json'][0]['samples']);
        self::assertContains('Firmware reported a critical error', array_column($logsOnly['errors.json'], 'code'));
        self::assertSame($report, DB::table('observation_runs')->where('id', $id)->value('report'));
    }

    public function test_diagnostic_download_releases_its_lock_after_interruption(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $id = $this->diagnosticRun($actor->getKey(), 'invalid JSON');
        $url = '/observe/diagnostics?runs[]='.$id;
        $response = $this->actingAs($actor)->get($url)->assertOk();
        $this->get($url.'&preview=1')->assertStatus(429);
        ob_start();
        ob_start(static function (): never {
            throw new \RuntimeException('Simulated disconnected output');
        }, 1);
        try {
            $response->baseResponse->sendContent();
            self::fail('Expected the output interruption.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Simulated disconnected output', $failure->getMessage());
        } finally {
            ob_end_clean();
            ob_end_clean();
        }

        $this->get($url.'&preview=1')->assertOk();
        self::assertSame('invalid JSON', DB::table('observation_runs')->where('id', $id)->value('report'));
    }

    private function diagnosticRun(int $actor, ?string $report = null): string
    {
        $id = (string) Str::ulid();
        DB::table('observation_runs')->insert([
            'id' => $id, 'user_id' => $actor, 'address' => '192.0.2.21', 'mode' => 'live', 'state' => 'complete',
            'duration_seconds' => 600, 'started_at' => '2026-10-10 12:00:00', 'ended_at' => '2026-10-10 12:10:00',
            'report' => $report,
        ]);

        return $id;
    }

    private function diagnosticsArchive(TestResponse $response): array
    {
        $bytes = $response->streamedContent();
        self::assertSame(strlen($bytes), (int) $response->headers->get('Content-Length'));
        $temporary = sys_get_temp_dir().'/diagnostic-test-'.Str::uuid();
        File::makeDirectory($temporary, 0700);
        $path = $temporary.'/diagnostics.tar.gz';
        try {
            file_put_contents($path, $bytes);
            $archive = new PharData($path);
            $files = [];
            foreach ($archive as $file) {
                self::assertSame(0600, $file->getPerms() & 0777);
                $files[$file->getFilename()] = json_decode($file->getContent(), true, flags: JSON_THROW_ON_ERROR);
            }

            return $files;
        } finally {
            unset($archive);
            File::deleteDirectory($temporary);
        }
    }

    public function test_diagnostics_rejects_requests_without_any_exportable_run(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $replay = app(Observations::class)->start($actor, 'replay', '', 1, true);
        $operator = User::query()->create(['name' => 'Operator', 'email' => 'export-operator@example.invalid', 'password' => 'unique-test-password-123']);
        $this->actingAs($operator)->get('/observe/diagnostics')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Select at least one run.')
            ->assertJsonPath('included_run_count', 0);
        $this->call('GET', '/observe/diagnostics', ['runs' => []])
            ->assertUnprocessable()
            ->assertJsonPath('included_run_count', 0);
        $this->get('/observe/diagnostics?runs[]='.Str::ulid())
            ->assertUnprocessable()
            ->assertJsonPath('included_run_count', 0);
        $exportable = $this->diagnosticRun($actor->getKey());
        $this->get('/settings/diagnostics')->assertOk()->assertSee($exportable)->assertDontSee($replay);
        Gate::define('report-export', static fn () => false);
        $this->get('/settings/diagnostics')->assertForbidden();
        $this->get('/observe/diagnostics?runs[]='.$exportable)->assertForbidden();
        $this->get('/observe/diagnostics?runs[]='.$exportable.'&preview=1')->assertForbidden();
    }

    public function test_live_failure_is_unavailable_without_replay_fallback_and_blocks_maintenance(): void
    {
        config(['development.live_enabled' => true, 'development.observation_token' => str_repeat('x', 32)]);
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        DB::table('appliance_control')->where('id', 1)->update(['miner_scope' => '192.0.2.16/28']);
        Log::spy();
        Http::preventStrayRequests();
        Http::fake(['observation-agent:8082/*' => Http::response([], 422)]);
        $id = app(Observations::class)->start($actor, 'live', '192.0.2.21', 30, true);
        app(Observations::class)->tick();
        self::assertSame('unavailable', DB::table('observation_samples')->where('run_id', $id)->value('mode'));
        self::assertContains('observation_active', app(Maintenance::class)->blockers());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('X-Testbench-Run', $id));
        Log::shouldHaveReceived('info')->with('Bench miner read response', \Mockery::on(
            fn ($context) => $context['run_id'] === $id && $context['http_status'] === 422 && str_ends_with($context['at'], 'Z')
        ))->once();
        Log::shouldHaveReceived('info')->with('Bench observation reading saved', \Mockery::on(
            fn ($context) => $context['run_id'] === $id && $context['error_code'] === 'unavailable'
        ))->once();
    }

    public function test_unsupported_is_distinct_from_unavailable(): void
    {
        config(['development.live_enabled' => true, 'development.observation_token' => str_repeat('x', 32)]);
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        Http::fake(['observation-agent:8082/*' => Http::sequence()
            ->push(['mode' => 'unsupported', 'data' => null, 'error' => 'unsupported'], 422)
            ->push(['mode' => 'unavailable', 'data' => null, 'error' => 'auth_failed'], 422)]);
        $id = app(Observations::class)->start($actor, 'live', '192.0.2.21', 1, true);
        app(Observations::class)->tick();
        self::assertSame('unsupported', DB::table('observation_samples')->where('run_id', $id)->value('mode'));
        $authRun = app(Observations::class)->start($actor, 'live', '192.0.2.22', 1, true);
        app(Observations::class)->tick();
        $authSample = DB::table('observation_samples')->where('run_id', $authRun)->first();
        self::assertSame('unavailable', $authSample->mode);
        self::assertSame('auth_failed', $authSample->error);

        // Diagnostic export must preserve asic-rs-0.8.11 samples and auth_failed error codes without leaking identifiers.
        $asicRsRun = $this->diagnosticRun($actor->getKey());
        $asicRsAddress = '192.0.2.23';
        $asicRsMac = '02:aa:bb:cc:dd:23';
        $asicRsSerial = 'S21PRO-SER-0023';
        $asicRsWorker = 'customer-acct.worker23';
        DB::table('observation_runs')->where('id', $asicRsRun)->update([
            'mode' => 'live',
            'address' => $asicRsAddress,
            'report' => null,
        ]);
        DB::table('observation_samples')->insert([
            [
                'id' => (string) Str::ulid(),
                'run_id' => $asicRsRun,
                'mode' => 'live',
                'observed_at' => '2026-10-10 12:01:00',
                'data' => json_encode([
                    'adapter' => 'asic-rs-0.8.11',
                    'address' => $asicRsAddress,
                    'make' => 'AntMiner',
                    'model' => 'Antminer S21 Pro',
                    'firmware' => 'AntMiner Stock',
                    'firmware_family' => 'stock',
                    'firmware_version' => '1.3.6',
                    'mac' => $asicRsMac,
                    'serial' => $asicRsSerial,
                    'hostname' => 'miner-host-secret',
                    'control_board' => 'aml',
                    'hashrate_ths' => 234.5,
                    'expected_hashrate_ths' => 234.0,
                    'power_w' => 3510.0,
                    'efficiency' => 15.0,
                    'is_mining' => true,
                    'reported_state' => 'mining',
                    'supports_pools_config' => true,
                    'boards' => [[
                        'chain' => 1,
                        'position' => 0,
                        'chips' => 108,
                        'expected_chips' => 108,
                        'hashrate_ths' => 78.1,
                        'active' => true,
                        'tuned' => true,
                        'reported_state' => 'active',
                        'serial' => 'BOARD-SER-01',
                    ]],
                    'fans' => [['id' => 0, 'rpm' => 4200]],
                    'fans_rpm' => [4200],
                    'pools' => [[
                        'position' => 0,
                        'url' => 'stratum+tcp://pool.secret-host.invalid:3333',
                        'user' => $asicRsWorker,
                        'active' => true,
                        'alive' => true,
                        'accepted' => 100,
                        'rejected' => 1,
                    ]],
                    'messages' => [[
                        'timestamp' => 1700000000,
                        'code' => 1,
                        'severity' => 'error',
                        'message' => 'Firmware reported a critical error',
                    ]],
                ], JSON_THROW_ON_ERROR),
                'error' => null,
            ],
            [
                'id' => (string) Str::ulid(),
                'run_id' => $asicRsRun,
                'mode' => 'unavailable',
                'observed_at' => '2026-10-10 12:02:00',
                'data' => null,
                'error' => 'auth_failed',
            ],
        ]);

        $bundle = $this->diagnosticsArchive(
            $this->actingAs($actor)->get('/observe/diagnostics?'.http_build_query([
                'runs' => [$asicRsRun],
                'categories' => ['samples', 'logs'],
            ]))->assertOk()
        );
        self::assertSame(['asic-rs-0.8.11'], $bundle['manifest.json']['component_versions']['observation_adapters']);
        self::assertCount(1, $bundle['observations.json'][0]['samples']);
        self::assertSame(234.5, $bundle['observations.json'][0]['samples'][0]['data']['hashrate_ths']);
        self::assertSame([4200], array_column($bundle['observations.json'][0]['samples'][0]['data']['fans'], 'rpm'));
        $errorCodes = array_column($bundle['errors.json'], 'code');
        self::assertContains('auth_failed', $errorCodes);
        self::assertContains('Firmware reported a critical error', $errorCodes);
        $rawBundle = json_encode($bundle, JSON_THROW_ON_ERROR);
        foreach ([$asicRsAddress, $asicRsMac, $asicRsSerial, $asicRsWorker, 'miner-host-secret', 'BOARD-SER-01', 'pool.secret-host.invalid'] as $private) {
            self::assertStringNotContainsString($private, $rawBundle);
        }
    }

    public function test_diagnostics_rejects_an_export_above_the_memory_budget(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $id = $this->diagnosticRun($actor->getKey());
            DB::table('observation_runs')->where('id', $id)->update(['report' => DB::raw("REPEAT('x', 9000000)")]);
            $ids[] = $id;
        }
        $this->actingAs($actor)->get('/observe/diagnostics?'.http_build_query(['runs' => $ids]))->assertStatus(413);
    }

    public function test_legacy_report_view_preserves_json_and_failed_integrity_never_renders_new_results(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $id = app(Observations::class)->start($actor, 'replay', '', 1, true);
        app(Observations::class)->tick();
        app(Observations::class)->stop($actor, $id);
        $document = json_decode(DB::table('observation_runs')->where('id', $id)->value('report'), true);
        unset($document['text_report']);
        $legacy = json_encode($document);
        DB::table('observation_runs')->where('id', $id)->update(['report' => $legacy]);
        $this->actingAs($actor)->get('/observe/'.$id.'/report?format=html')->assertOk()->assertSee('Legacy saved outcome');
        $this->get('/observe/'.$id.'/report')->assertContent($legacy);
        $this->get('/observe/'.$id.'/report?format=other')->assertNotFound();
        $document['text_report'] = ObservationText::freeze($document);
        $document['text_report']['content'] .= 'tampered';
        DB::table('observation_runs')->where('id', $id)->update(['report' => json_encode($document)]);
        $this->get('/observe/'.$id.'/report?format=text')->assertStatus(409);
        $this->get('/observe/'.$id.'/report')->assertOk();
    }
}
