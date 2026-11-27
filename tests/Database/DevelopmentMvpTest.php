<?php

namespace Tests\Database;

use App\Application\Accounts;
use App\Application\Maintenance;
use App\Application\Observations;
use App\Domain\ObservationText;
use App\Livewire\FirmwarePlanning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('Target release 1.10.0')
            ->assertSee('separate NAND archive')->assertSet('firmwarePlan.package', null);
        $start->call('plan')->assertSet('firmwarePlan.status', 'refused')->assertSee('identity read failed');
        self::assertNull(DB::table('appliance_control')->value('target_firmware'));
        self::assertSame(0, DB::table('observation_runs')->count());
        Http::assertSentCount(13);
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
        $service->start($actor, 'replay', '', 1, true);
        $response = $this->get('/observe/diagnostics?runs[]='.$id)
            ->assertOk()
            ->assertDownload('asic-testbench-diagnostics.tar.gz')
            ->assertHeader('Content-Type', 'application/gzip');
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $archive = new PharData($path);
            $files = [];
            foreach ($archive as $file) {
                $files[] = $file->getFilename();
            }
            self::assertEqualsCanonicalizing(['manifest.json', 'version.json', 'observations.json', 'errors.json'], $files);
            $manifest = json_decode($archive['manifest.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $observations = json_decode($archive['observations.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $manifest['included_run_count']);
            self::assertSame([$id], array_column($observations, 'id'));
        } finally {
            unset($archive);
            unlink($path);
        }
    }

    public function test_diagnostics_rejects_requests_without_any_exportable_run(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        app(Observations::class)->start($actor, 'replay', '', 1, true);
        $this->actingAs($actor)->get('/observe/diagnostics')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Select at least one run.')
            ->assertJsonPath('included_run_count', 0);
        $this->call('GET', '/observe/diagnostics', ['runs' => []])
            ->assertUnprocessable()
            ->assertJsonPath('included_run_count', 0);
        $this->get('/observe/diagnostics?runs[]='.Str::ulid())
            ->assertUnprocessable()
            ->assertJsonPath('included_run_count', 0);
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
        Http::fake(['observation-agent:8082/*' => Http::response(['mode' => 'unsupported', 'data' => null, 'error' => 'unsupported'], 422)]);
        $id = app(Observations::class)->start($actor, 'live', '192.0.2.21', 1, true);
        app(Observations::class)->tick();
        self::assertSame('unsupported', DB::table('observation_samples')->where('run_id', $id)->value('mode'));
    }

    public function test_diagnostics_rejects_an_export_above_the_memory_budget(): void
    {
        $actor = app(Accounts::class)->bootstrap('operator@example.invalid', 'Operator', 'unique-test-password-123');
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $id = app(Observations::class)->start($actor, 'replay', '', 1, true);
            app(Observations::class)->stop($actor, $id);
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
