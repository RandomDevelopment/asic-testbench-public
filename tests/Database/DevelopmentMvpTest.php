<?php

namespace Tests\Database;

use App\Application\Accounts;
use App\Application\Maintenance;
use App\Application\Observations;
use App\Domain\ObservationText;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PharData;
use Tests\TestCase;

class DevelopmentMvpTest extends TestCase
{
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
        $this->post('/setup', $input)->assertRedirect('/observe');
        $this->post('/logout');
        $this->post('/setup', $input)->assertNotFound();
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
        Http::fake(['observation-agent:8082/*' => Http::response([], 422)]);
        $id = app(Observations::class)->start($actor, 'live', '192.0.2.21', 30, true);
        app(Observations::class)->tick();
        self::assertSame('unavailable', DB::table('observation_samples')->where('run_id', $id)->value('mode'));
        self::assertContains('observation_active', app(Maintenance::class)->blockers());
        Http::assertSentCount(1);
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
