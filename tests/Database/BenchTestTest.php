<?php

namespace Tests\Database;

use App\Application\Benches;
use App\Application\BenchTests;
use App\Application\Printing;
use App\Application\Profiles;
use App\Domain\CanonicalJson;
use App\Domain\ObservationText;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReusesDatabaseSchema;
use Tests\TestCase;

class BenchTestTest extends TestCase
{
    use ReusesDatabaseSchema;

    public function test_full_interval_remembers_early_underperformance_and_waits_for_stopped_readback(): void
    {
        [$actor, $slot] = $this->setupBench();
        $operations = [];
        $measuring = false;
        $stopped = false;
        $below = true;
        $begin = now()->timestamp;
        Http::preventStrayRequests();
        Http::fake(['http://observation-agent:8082/v1/bench' => function (Request $request) use (&$operations, &$measuring, &$stopped, &$below, $begin) {
            $input = $request->data();
            $operation = $input['operation'];
            $operations[] = $operation;
            $age = now()->timestamp - $begin;
            $data = match ($operation) {
                'identify' => ['identity' => $this->identity()],
                'pools', 'sensors', 'prepared' => ['apply' => null, 'misc_digest' => hash('sha256', 'test')],
                'resume' => ['already' => false],
                'pause', 'sample' => ['sample' => $this->sample($age, $measuring && $below ? 160 : 200, $stopped)],
            };

            return Http::response(['data' => $data, 'error' => null, 'events' => []]);
        }]);
        $service = app(BenchTests::class);
        $input = ['owner' => 'DS1', 'rating' => '188', 'minutes' => 30, 'keep_running' => false, 'authorized' => true];
        $run = $service->start($actor, '192.168.20.10', $slot, $input, null);
        $service->advance($run);
        $this->travel(14)->seconds();
        $service->advance($run);
        self::assertSame(['identify'], $operations);
        $this->travel(1)->seconds();
        $service->advance($run);
        self::assertSame('pools', $this->runRow($run)->stage);
        foreach (['pools', 'sensors', 'prepared', 'resume'] as $step) {
            $service->advance($run);
            self::assertSame($step, end($operations));
        }

        for ($i = 0; $i <= 6; $i++) {
            $measuring = $i === 6;
            $service->advance($run);
            if (! $measuring) {
                $this->travel(60)->seconds();
            }
        }
        self::assertSame('measuring', $this->runRow($run)->stage);
        $this->actingAs($actor)->get('/bench')->assertOk()->assertSeeInOrder([
            'Identify and authenticate. Complete.', 'Set and verify bench pools. Complete.',
            'Warm up. Complete.', 'Measure hashrate. In progress.', '0 of 1800 measured seconds.',
        ])->assertSeeHtml('aria-current="step"');
        $below = false;
        for ($i = 1; $i <= 10; $i++) {
            // These are lease heartbeats, not extra miner samples.
            $this->travel(85)->seconds();
            $service->advance($run);
            $this->travel(85)->seconds();
            $service->advance($run);
            $this->travel(10)->seconds();
            $service->advance($run);
        }
        self::assertSame('pause', $this->runRow($run)->stage);
        self::assertNull($this->runRow($run)->report);
        $service->advance($run);
        self::assertSame('verify_stop', $this->runRow($run)->stage);
        self::assertNull($this->runRow($run)->ended_at);
        $stopped = true;
        $this->travel(10)->seconds();
        $service->advance($run);

        $row = $this->runRow($run);
        self::assertSame('complete', $row->state);
        self::assertEquals(1, $row->print_ready);
        $report = CanonicalJson::decode($row->report);
        $sheet = ObservationText::read($report);
        self::assertSame('FAIL', $report['outcome']);
        self::assertSame(1800, $report['elapsed_seconds']);
        self::assertSame(1, CanonicalJson::decode($row->bench_progress)['low_samples']);
        self::assertStringContainsString("Runtime: 30 min\nStatus: FAIL\nHashrate: 200.00 TH/s current / 188.00 TH/s target", $sheet);
        self::assertStringContainsString('Result: Hashrate below 90% of sticker rating', $sheet);
        self::assertStringNotContainsString('pool', $sheet);
        self::assertSame('released', DB::table('workflow_lease_claims')->where('id', $row->bench_claim_id)->value('state'));

        $this->actingAs($actor)->get('/observe/diagnostics?runs[]='.$run.'&preview=1')->assertOk();
        $download = $this->get('/appliance/debug-logs?run='.$run)->assertOk();
        $log = $download->streamedContent();
        self::assertStringContainsString('bench_mutation_intent_persisted', $log);
        self::assertStringContainsString('verified_stopped', $log);
        self::assertStringContainsString('bench_observation_diagnostics_previewed', $log);

        $bundle = $this->get('/observe/diagnostics?'.http_build_query([
            'runs' => [$run], 'categories' => ['reports', 'samples', 'logs'],
        ]))->assertOk()->streamedContent();
        $tar = gzdecode($bundle);
        self::assertStringContainsString('"protocol":"megaminer-bench-1.0"', $tar);
        self::assertStringContainsString('"text_report"', $row->report);
        self::assertStringNotContainsString('"text_report"', $tar);
        self::assertStringContainsString('"phase":"closeout"', $tar);
        self::assertStringContainsString('"safety_state":"verified_stopped"', $tar);
        self::assertStringNotContainsString($run, $tar);
        self::assertStringNotContainsString('192.168.20.10', $tar);
        Queue::fake();
        $printing = app(Printing::class);
        $printer = $printing->configure($actor, ['name' => 'HP_DeskJet_2700', 'backend' => 'direct_ipp',
            'uri' => 'ipp://192.168.20.20:631/printers/HP_DeskJet_2700', 'replay_scenario' => 'ready']);
        $job = $printing->request($actor, $printer, null, observationRun: $run);
        self::assertSame($job, $printing->request($actor, $printer, null, observationRun: $run));
        self::assertSame('requested', DB::table('print_jobs')->where('id', $job)->value('state'));
        self::assertStringStartsWith('%PDF-', $printing->jobArtifact(DB::table('print_jobs')->where('id', $job)->sole()));

    }

    public function test_contradicting_identity_refuses_all_writes_and_detected_unsupported_firmware_is_shown(): void
    {
        [$actor, $slot] = $this->setupBench();
        $address = '192.168.20.10';
        Http::preventStrayRequests();
        Http::fake(['http://observation-agent:8082/v1/bench' => Http::sequence()
            ->push(['data' => ['identity' => $this->identity()]])
            ->push(['data' => ['identity' => array_replace($this->identity(), ['mac' => '02:d8:47:2b:0a:aa'])]])
            ->push(['data' => ['identity' => array_replace($this->identity(), ['supported' => false, 'brand' => 'other-vnish-build'])]])]);
        $service = app(BenchTests::class);
        $input = ['owner' => '', 'rating' => '', 'minutes' => 30, 'keep_running' => false, 'authorized' => true];
        $run = $service->start($actor, $address, $slot, $input, null);
        $service->advance($run);
        $this->travel(15)->seconds();
        $service->advance($run);
        self::assertSame('BLOCKED', CanonicalJson::decode($this->runRow($run)->bench_progress)['outcome']);
        self::assertNull($this->runRow($run)->bench_claim_id);
        $this->actingAs($actor)->get('/bench')->assertOk()->assertSee('The live identity changed.')->assertDontSee('SERIAL123');
        $run = $service->start($actor, $address, $slot, $input, null);
        $service->advance($run);
        $progress = CanonicalJson::decode($this->runRow($run)->bench_progress);
        self::assertSame('UNSUPPORTED', $progress['outcome']);
        self::assertSame('unsupported_firmware', $progress['error_code']);
        self::assertStringContainsString('other-vnish-build VNish', $progress['reason']);
        Http::assertSentCount(3);
    }

    public function test_auth_failure_blocks_the_run_and_explains_what_to_check_on_bench(): void
    {
        [$actor, $slot] = $this->setupBench();
        Http::preventStrayRequests();
        Http::fake(['http://observation-agent:8082/v1/bench' => Http::response(['data' => null, 'error' => 'auth_failed'], 422)]);
        $service = app(BenchTests::class);
        $run = $service->start($actor, '192.168.20.10', $slot, [
            'owner' => '', 'rating' => '', 'minutes' => 30, 'keep_running' => false, 'authorized' => true,
        ], null);
        $service->advance($run);
        $row = $this->runRow($run);
        $progress = CanonicalJson::decode($row->bench_progress);
        self::assertSame('BLOCKED', $progress['outcome']);
        self::assertSame('auth_failed', $progress['error_code']);
        self::assertSame('no_effect', $progress['safety']);
        self::assertNull($row->bench_claim_id);
        Http::assertSentCount(1);

        $this->actingAs($actor)->get('/bench')->assertOk()
            ->assertSeeInOrder(['Identify and authenticate. Failed.', 'BLOCKED.', 'auth_failed', 'Verify the address and the credentials'])
            ->assertSee('Bench made no changes to the miner.')->assertDontSee('UNSUPPORTED');
    }

    public function test_detected_stock_bench_model_reaches_preflight_and_blocks_before_any_write(): void
    {
        [$actor, $slot] = $this->setupBench();
        Http::preventStrayRequests();
        $stock = array_replace($this->identity(), ['supported' => false, 'family' => 'AntMiner Stock', 'brand' => null]);
        Http::fake(['http://observation-agent:8082/v1/bench' => Http::sequence()
            ->push(['data' => ['identity' => $stock]])
            ->push(['data' => null, 'error' => 'miner_unavailable'], 422)
            ->push(['data' => ['identity' => $stock]])]);
        $service = app(BenchTests::class);
        $run = $service->start($actor, '192.168.20.10', $slot, [
            'owner' => '', 'rating' => '', 'minutes' => 30, 'keep_running' => false, 'authorized' => true,
        ], null);
        $service->advance($run);
        $this->travel(15)->seconds();
        $service->advance($run);
        self::assertSame('identify', $this->runRow($run)->stage);
        $this->travel(15)->seconds();
        $service->advance($run);
        self::assertSame('firmware_preflight', $this->runRow($run)->stage);

        $service->advance($run);
        $row = $this->runRow($run);
        $progress = CanonicalJson::decode($row->bench_progress);
        self::assertSame('BLOCKED', $progress['outcome']);
        self::assertSame('firmware_install_unavailable', $progress['error_code']);
        self::assertSame('no_effect', $progress['safety']);
        self::assertSame($stock['serial'], $progress['installed']['serial']);
        self::assertNull($row->bench_claim_id);
        Http::assertSentCount(3);
    }

    public function test_interrupted_pool_intent_requires_independent_pause_and_missing_metadata_refuses_print(): void
    {
        [$actor, $slot] = $this->setupBench();
        $service = app(BenchTests::class);
        Http::preventStrayRequests();
        Http::fake(['http://observation-agent:8082/v1/bench' => Http::sequence()
            ->push(['data' => ['identity' => $this->identity()]])
            ->push(['data' => ['identity' => $this->identity()]])
            ->push(['error' => 'miner_unavailable'], 422)
            ->push(['data' => ['sample' => $this->sample(50, 200, false)]])
            ->push(['error' => 'miner_unavailable'], 422)
            ->push(['data' => ['sample' => $this->sample(90, 0, true)]])]);
        $run = $service->start($actor, '192.168.20.10', $slot,
            ['owner' => '', 'rating' => '', 'minutes' => 30, 'keep_running' => false, 'authorized' => true], null);
        $service->advance($run);
        $this->travel(15)->seconds();
        $service->advance($run);
        DB::table('observation_runs')->where('id', $run)->update(['step_token' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'due_at' => now()]);
        $service->advance($run);
        self::assertSame('pause', $this->runRow($run)->stage);
        $service->advance($run);
        $this->travel(10)->seconds();
        $service->advance($run);
        self::assertSame('pause', $this->runRow($run)->stage);
        $service->advance($run);
        $this->travel(10)->seconds();
        $service->advance($run);
        self::assertSame('complete', $this->runRow($run)->state);
        $progress = CanonicalJson::decode($this->runRow($run)->bench_progress);
        self::assertSame('BLOCKED', $progress['outcome']);
        self::assertSame('verified_stopped', $progress['safety']);
        self::assertSame(['Failed', 'Failed', 'Failed', 'Complete'], array_column(array_slice($progress['timeline'], -4), 'status'));
        Http::assertSentCount(6);
        self::assertSame(0, (int) $this->runRow($run)->print_ready);

        $printing = app(Printing::class);
        $printer = $printing->configure($actor, ['name' => 'HP_DeskJet_2700', 'backend' => 'direct_ipp',
            'uri' => 'ipp://192.168.20.20:631/printers/HP_DeskJet_2700', 'replay_scenario' => 'ready']);
        $this->expectException(ValidationException::class);
        $printing->request($actor, $printer, null, observationRun: $run);
    }

    public function test_bench_keeps_unresolved_runs_visible_after_newer_runs_fill_history(): void
    {
        [$actor, $attentionSlot] = $this->setupBench();
        $site = DB::table('bench_slots')->where('id', $attentionSlot)->value('site_id');
        $benches = app(Benches::class);
        $activeSlot = $benches->createSlot($actor, $site, 'Position 2');
        $historySlot = $benches->createSlot($actor, $site, 'Position 3');
        $attention = (string) Str::ulid(now()->subMinutes(2));
        $active = (string) Str::ulid(now()->subMinute());
        $newest = (string) Str::ulid(now()->addMinutes(21));
        $base = ['user_id' => $actor->getKey(), 'mode' => 'live', 'duration_seconds' => 1800];
        $rows = [
            $base + ['id' => $attention, 'address' => '192.168.20.10', 'bench_slot_id' => $attentionSlot,
                'state' => 'safety_attention', 'stage' => 'complete', 'started_at' => now()->subMinutes(40), 'ended_at' => now()->subMinutes(2),
                'bench_progress' => CanonicalJson::encode(['outcome' => 'BLOCKED', 'reason' => 'Closeout could not verify a stop.', 'safety' => 'attention'])],
            $base + ['id' => $active, 'address' => '192.168.20.11', 'bench_slot_id' => $activeSlot,
                'state' => 'active', 'stage' => 'measuring', 'started_at' => now()->subMinute(), 'ended_at' => null,
                'bench_progress' => CanonicalJson::encode(['elapsed' => 0])],
            $base + ['id' => $newest, 'address' => '192.168.20.12', 'bench_slot_id' => $historySlot,
                'state' => 'active', 'stage' => 'identify', 'started_at' => now()->addMinutes(21), 'ended_at' => null,
                'bench_progress' => CanonicalJson::encode(['identity_reads' => 0])],
        ];
        for ($i = 0; $i < 21; $i++) {
            $at = now()->addMinutes($i);
            $rows[] = $base + ['id' => (string) Str::ulid($at), 'address' => '192.168.20.12', 'bench_slot_id' => $historySlot,
                'state' => 'complete', 'stage' => 'complete', 'started_at' => $at, 'ended_at' => $at,
                'bench_progress' => CanonicalJson::encode(['outcome' => 'UNSUPPORTED', 'reason' => 'Not supported yet.', 'safety' => 'no_effect'])];
        }
        DB::table('observation_runs')->insert($rows);

        $bench = $this->actingAs($actor)->get('/bench')->assertOk()
            ->assertSeeHtml('wire:click="verifyStopped(\''.$attention.'\')"')
            ->assertSee('Verify stopped state')
            ->assertSeeHtml('wire:click="stop(\''.$active.'\')"')
            ->assertDontSee($rows[3]['id']);
        self::assertSame(1, substr_count($bench->getContent(), 'wire:key="observation-'.$newest.'"'));
        self::assertSame(22, substr_count($bench->getContent(), 'class="bench-run"'));
    }

    /** @return array{User,string} */
    private function setupBench(): array
    {
        $this->freezeTime();
        config(['development.live_enabled' => true, 'development.bench_enabled' => true, 'development.observation_token' => str_repeat('t', 48)]);
        $actor = User::query()->create(['name' => 'Bench operator', 'email' => 'bench@example.invalid', 'password' => 'offline-test-password', 'administrator' => true]);
        $benches = app(Benches::class);
        $site = $benches->createSite($actor, 'Garage', 'America/Chicago');
        $slot = $benches->createSlot($actor, $site, 'Position 1');
        $profiles = app(Profiles::class);
        $defaults = config('profiles.defaults');
        $defaults['pools'] = array_map(fn ($i) => ['url' => 'stratum+tcp://pool'.$i.'.example.invalid:3333', 'worker_template' => 'bench.{{miner}}'], [1, 2, 3]);
        $profile = $profiles->create($actor, 'MegaMiner', $defaults);
        $version = DB::table('profile_versions')->where('profile_id', $profile)->value('id');
        $profiles->select($actor, $site, $version);
        DB::table('appliance_control')->where('id', 1)->update(['bench_site_id' => $site, 'miner_scope' => '192.168.20.0/24']);

        return [$actor, $slot];
    }

    private function runRow(string $run): \stdClass
    {
        return DB::table('observation_runs')->where('id', $run)->sole();
    }

    private function identity(): array
    {
        return ['address' => '192.168.20.10', 'supported' => true, 'label' => 'Bitmain Antminer S21', 'model' => 's21',
            'mac' => '02:d8:47:2b:0a:de', 'serial' => 'SERIAL123', 'family' => 'vnish', 'brand' => 'megaminer', 'version' => '1.3.6',
            'board' => 'aml', 'unit' => 'GH/s', 'expected_boards' => 3, 'chips_per_board' => 108];
    }

    private function sample(int $age, int $hashrate, bool $stopped): array
    {
        $state = $stopped ? 'stopped' : 'mining';

        return ['reported_state' => $state, 'summary_state' => $state, 'mining_seconds' => $age, 'runtime_seconds' => $age + 600,
            'restart_count' => 0, 'hashrate_ths' => $stopped ? 0 : $hashrate, 'power_w' => $stopped ? 0 : 3500, 'efficiency' => null,
            'boards' => array_map(fn ($id) => ['id' => $id, 'active' => ! $stopped, 'hashrate_ths' => $stopped ? 0 : $hashrate / 3,
                'chips' => 107, 'expected_chips' => 108, 'pcb' => null, 'chip' => null], [1, 2, 3]),
            'fans' => [], 'active_pool' => ! $stopped, 'faults' => [], 'messages' => []];
    }
}
