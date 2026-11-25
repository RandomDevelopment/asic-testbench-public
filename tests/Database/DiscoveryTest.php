<?php

namespace Tests\Database;

use App\Application\Discovery;
use App\Domain\DiscoveryScope;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayDiscovery;
use App\Jobs\DiscoverAddress;
use App\Livewire\Bench;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    private QueueManager $realQueue;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->realQueue = Queue::getFacadeRoot();
        Queue::fake();
    }

    public function test_discovery_persists_scope_progress_candidates_and_safe_evidence(): void
    {
        $actor = User::create(['name' => 'Synthetic', 'email' => 'discovery@example.invalid', 'password' => 'synthetic-password-42']);
        $discovery = app(Discovery::class);
        $id = $discovery->start($actor, '192.0.2.0/30', 10000);
        Queue::assertPushed(DiscoverAddress::class);
        $this->assertSame('pending', DB::table('discovery_runs')->where('id', $id)->value('state'));
        for ($index = 0; $index < 4; $index++) {
            $discovery->advance($id);
        }
        $run = DB::table('discovery_runs')->where('id', $id)->first();
        $this->assertSame('completed', $run->state);
        $this->assertSame(4, $run->processed);
        $this->assertSame($actor->getKey(), $run->requested_by);
        $this->assertSame(2, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $candidate = DB::table('discovery_candidates')->where('run_id', $id)->first();
        $this->assertSame('synthetic-mac-000', json_decode($candidate->observation, true)['mac_address']);
        $this->assertSame('synthetic', json_decode($candidate->artifact, true)['source_class']);
        $discovery->advance($id);
        $this->assertSame(2, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $this->assertSame(0, DB::table('miners')->count());
    }

    public function test_larger_subnets_and_dash_ranges_process_every_address(): void
    {
        Http::preventStrayRequests();
        $actor = $this->actor();
        $service = app(Discovery::class);
        foreach (['10.0.0.1/27' => 32, '192.0.1.254-192.0.2.2' => 5, '192.0.2.1-20' => 20] as $scope => $count) {
            $id = $service->start($actor, $scope, 30000);
            for ($index = 0; $index < $count; $index++) {
                $service->advance($id);
            }
            $run = DB::table('discovery_runs')->where('id', $id)->first();
            $this->assertSame('completed', $run->state);
            $this->assertSame($count, $run->processed);
            $this->assertSame((new DiscoveryScope($scope, 30000))->bounds(), json_decode($run->addresses, true));
            $this->assertSame(str_starts_with($scope, '192.') ? 2 : 0, DB::table('discovery_candidates')->where('run_id', $id)->count());
        }
        Http::assertNothingSent();
    }

    public function test_full_ipv4_scope_stays_compact_and_preserves_deadlines_and_progress(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $id = $service->start($actor, '0.0.0.0/0', 1000);
        $this->assertLessThan(100, strlen(DB::table('discovery_runs')->where('id', $id)->value('addresses')));
        $service->advance($id);
        Livewire::actingAs($actor)->test(Bench::class)->set('selectedRun', $id)->call('loadDiscovery')
            ->assertSee('1 of 4294967296 addresses checked.');
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            $service->advance($id);
            $run = DB::table('discovery_runs')->where('id', $id)->first();
            $this->assertSame('timed_out', $run->state);
            $this->assertSame(1, $run->processed);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_legacy_saved_address_lists_resume_without_rewriting_history(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        foreach ([['192.0.2.0/30', 1, 2], ['192.0.2.0/24', 255, 0]] as [$input, $cursor, $newCandidates]) {
            $id = $service->start($actor, $input, 30000);
            $original = (array) DB::table('discovery_runs')->where('id', $id)->first();
            $service->cancel($actor, $id);
            $legacy = (string) Str::ulid();
            $scope = new DiscoveryScope($input, 30000);
            $addresses = json_encode(array_map($scope->addressAt(...), range(0, $scope->count - 1)));
            DB::table('discovery_runs')->insert(array_replace($original, ['id' => $legacy, 'addresses' => $addresses, 'processed' => $cursor]));
            for ($index = $cursor; $index < $scope->count; $index++) {
                $service->advance($legacy);
            }
            $run = DB::table('discovery_runs')->where('id', $legacy)->first();
            $this->assertSame('completed', $run->state);
            $this->assertSame($scope->count, $run->processed);
            $this->assertSame($addresses, $run->addresses);
            $this->assertSame($newCandidates, DB::table('discovery_candidates')->where('run_id', $legacy)->count());
            Livewire::actingAs($actor)->test(Bench::class)->set('selectedRun', $legacy)->call('loadDiscovery')
                ->assertSee($scope->count.' of '.$scope->count.' addresses checked.');
        }
    }

    public function test_empty_scope_completes_and_never_sends_network_requests(): void
    {
        Http::preventStrayRequests();
        $actor = $this->actor();
        $service = app(Discovery::class);
        $id = $service->start($actor, '198.51.100.1', 30000);
        $service->advance($id);
        $this->assertSame('completed', DB::table('discovery_runs')->where('id', $id)->value('state'));
        $this->assertSame(0, DB::table('discovery_candidates')->count());
        $id = $service->start($actor, '192.0.2.1', 30000);
        $service->advance($id);
        $this->assertSame(1, DB::table('discovery_candidates')->count());
        Http::assertNothingSent();
    }

    public function test_cancellation_and_deadline_preserve_committed_partial_results(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $id = $service->start($actor, '192.0.2.0/30', 30000);
        $service->advance($id);
        $service->advance($id);
        $service->cancel($actor, $id);
        $service->advance($id);
        $this->assertSame('cancelled', DB::table('discovery_runs')->where('id', $id)->value('state'));
        $this->assertSame($actor->getKey(), DB::table('discovery_runs')->where('id', $id)->value('cancelled_by'));
        $this->assertSame(1, DB::table('discovery_candidates')->count());
        $id = $service->start($actor, '192.0.2.0/30', 1000);
        $service->advance($id);
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            $service->advance($id);
            $this->assertSame('timed_out', DB::table('discovery_runs')->where('id', $id)->value('state'));
            $this->assertSame(1, DB::table('discovery_runs')->where('id', $id)->value('processed'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_malformed_results_and_per_target_failures_are_recorded_without_inventing_identity(): void
    {
        $backend = \Mockery::mock(ReplayDiscovery::class);
        $backend->shouldReceive('read')->once()->andThrow(new Failure('timeout'));
        $backend->shouldReceive('read')->once()->andReturn(['unexpected' => 'secret-input-never-stored']);
        $service = new Discovery($backend);
        $id = $service->start($this->actor(), '192.0.2.0/31', 30000);
        $service->advance($id);
        $service->advance($id);
        $this->assertSame(['timeout', 'malformed_result'], DB::table('discovery_errors')->orderBy('address')->pluck('code')->all());
        $this->assertSame(0, DB::table('discovery_candidates')->count());
        $this->assertSame('completed', DB::table('discovery_runs')->where('id', $id)->value('state'));
    }

    public function test_partial_observations_remain_unknown_and_candidate_lists_cannot_invoke_writes(): void
    {
        $backend = \Mockery::mock(ReplayDiscovery::class);
        $backend->shouldReceive('read')->andReturnUsing(function ($address, $correlation, $timeout, $cancelled) {
            $response = (new ReplayDiscovery)->read($address, $correlation, $timeout, $cancelled);
            $response['data'] = ['model' => null, 'mac_address' => null, 'serial_number' => null, 'controller_id' => null];

            return $response;
        });
        $service = new Discovery($backend);
        $id = $service->start($this->actor(), '192.0.2.1', 30000);
        $service->advance($id);
        $this->assertNull(json_decode(DB::table('discovery_candidates')->value('observation'), true)['mac_address']);
        foreach (['pools_write', 'settings', 'pause', 'resume', 'firmware'] as $operation) {
            try {
                Contract::request(['api_version' => '1.0', 'correlation_id' => '00000000-0000-4000-8000-000000000000', 'operation' => $operation, 'target' => ['192.0.2.1'], 'deadline_ms' => 101, 'timeout_ms' => 1, 'cancelled' => false, 'replay_time_ms' => 366000, 'max_age_ms' => 30000], 100);
                $this->fail('A discovery candidate was accepted as a mutation target.');
            } catch (Failure $failure) {
                $this->assertSame('unsupported_operation', $failure->getMessage());
            }
        }
    }

    public function test_browser_can_start_cancel_and_recover_progress_after_queue_loss(): void
    {
        $actor = $this->actor();
        $component = Livewire::actingAs($actor)->test(Bench::class)->set('scope', '192.0.2.1')->call('startDiscovery')->assertHasNoErrors();
        $id = DB::table('discovery_runs')->value('id');
        $component->assertSet('runId', $id)->assertSee('Discovery pending. 0 of 1 addresses checked. 0 found.')->call('refreshProgress');
        Queue::assertPushed(DiscoverAddress::class, 2);
        $component->call('cancelDiscovery')->assertSee('Discovery cancelled');
        $component->set('scope', '0.0.0.0/33')->call('startDiscovery')->assertHasErrors('scope');
    }

    public function test_browser_can_submit_the_dhcp_subnet_and_override_it_after_cancellation(): void
    {
        config(['discovery.dhcp_lease_directory' => base_path('tests/Fixtures/dhcp-leases')]);
        $component = Livewire::actingAs($this->actor())->test(Bench::class)
            ->assertSet('scope', '192.0.2.0/24')->call('startDiscovery')->assertHasNoErrors();
        $run = DB::table('discovery_runs')->first();
        $this->assertSame('192.0.2.0/24', $run->scope);
        $scope = new DiscoveryScope($run->scope, $run->timeout_ms);
        $this->assertSame(256, $scope->count);
        $this->assertSame($scope->bounds(), json_decode($run->addresses, true, flags: JSON_THROW_ON_ERROR));
        $component->call('cancelDiscovery')->set('scope', '198.51.100.0/28')
            ->call('startDiscovery')->assertHasNoErrors()->call('refreshProgress')
            ->assertSet('scope', '198.51.100.0/28');
        $this->assertSame(1, DB::table('discovery_runs')->where('scope', '198.51.100.0/28')->count());
    }

    public function test_evidence_is_immutable_and_migration_can_resume_and_roll_back(): void
    {
        $this->test_discovery_persists_scope_progress_candidates_and_safe_evidence();
        $saved = [];
        foreach (['users', 'discovery_runs', 'discovery_candidates'] as $table) {
            $saved[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }
        Artisan::call('migrate:fresh', ['--force' => true, '--realpath' => true, '--path' => array_filter(glob(database_path('migrations/*.php')), fn ($path) => basename($path) <= '2026_10_11_000002_add_discovery_failure_code.php')]);
        // Replay only historical columns without invoking newer application services.
        foreach ($saved as $table => $rows) {
            $columns = array_flip(Schema::getColumnListing($table));
            DB::table($table)->insert(array_map(fn ($row) => array_intersect_key($row, $columns), $rows));
        }
        $migration = require database_path('migrations/2026_10_11_000000_create_discovery.php');
        $migration->up();
        foreach (['discovery_candidates', 'discovery_runs'] as $table) {
            try {
                DB::table($table)->update($table === 'discovery_runs' ? ['scope' => '192.0.2.9'] : ['address' => '192.0.2.9']);
                $this->fail('Discovery evidence was overwritten.');
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(0, DB::table('discovery_runs')->count());
    }

    public function test_unpersisted_users_cannot_start_discovery(): void
    {
        $this->expectException(AuthorizationException::class);
        app(Discovery::class)->start(new User, '192.0.2.1', 30000);
    }

    public function test_interrupted_first_read_retains_the_total_deadline_on_retry(): void
    {
        $backend = \Mockery::mock(ReplayDiscovery::class);
        $backend->shouldReceive('read')->once()->andThrow(new \RuntimeException('Synthetic interruption'));
        $service = new Discovery($backend);
        $id = $service->start($this->actor(), '192.0.2.1', 1000);
        try {
            $service->advance($id);
            $this->fail('The first attempt did not interrupt.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('Synthetic interruption', $failure->getMessage());
        }
        $run = DB::table('discovery_runs')->where('id', $id)->first();
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->deadline_at);
        $this->assertSame(0, $run->processed);
        Carbon::setTestNow(Carbon::parse($run->deadline_at)->addMillisecond());
        try {
            $service->advance($id);
            $retried = DB::table('discovery_runs')->where('id', $id)->first();
            $this->assertSame('timed_out', $retried->state);
            $this->assertSame($run->deadline_at, $retried->deadline_at);
            $this->assertSame(0, $retried->processed);
            $this->assertSame(0, DB::table('discovery_candidates')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_active_overlapping_scopes_are_rejected_but_disjoint_scopes_are_allowed(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $id = $service->start($actor, '192.0.2.0/30', 30000);
        foreach (['192.0.2.0/30', '192.0.2.1', '192.0.2.0/28', '192.0.1.254-192.0.2.0', '192.0.2.3-20', '0.0.0.0/0'] as $scope) {
            try {
                $service->start($actor, $scope, 30000);
                $this->fail('An overlapping scan was allowed.');
            } catch (ValidationException $failure) {
                $this->assertArrayHasKey('scope', $failure->errors());
            }
        }
        $service->start($actor, '192.0.2.4/30', 30000);
        $this->assertSame(2, DB::table('discovery_runs')->count());
        Queue::assertPushed(DiscoverAddress::class, 2);
        $service->advance($id);
        $this->expectException(ValidationException::class);
        $service->start($actor, '192.0.2.1', 30000);
    }

    public function test_terminal_runs_release_their_scopes_and_failure_callbacks_preserve_terminal_states(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        foreach (['completed', 'cancelled', 'timed_out', 'failed'] as $state) {
            $id = $service->start($actor, '192.0.2.1', 30000);
            if ($state === 'completed') {
                $service->advance($id);
            } elseif ($state === 'cancelled') {
                $service->cancel($actor, $id);
            } elseif ($state === 'timed_out') {
                DB::table('discovery_runs')->where('id', $id)->update(['started_at' => now()->subMinute(), 'deadline_at' => now()->subSecond()]);
                $service->advance($id);
            } else {
                (new DiscoverAddress($id))->failed(null);
            }
            $before = DB::table('discovery_runs')->where('id', $id)->first();
            $this->assertSame($state, $before->state);
            $this->assertNotNull($before->finished_at);
            (new DiscoverAddress($id))->failed(new \RuntimeException('Synthetic failure'));
            $this->assertEquals($before, DB::table('discovery_runs')->where('id', $id)->first());
        }
        $this->assertNotEmpty($service->start($actor, '192.0.2.1', 30000));
    }

    public function test_exhausted_retries_mark_the_run_failed_and_retain_partial_evidence(): void
    {
        $backend = \Mockery::mock(ReplayDiscovery::class);
        $backend->shouldReceive('read')->twice()->andReturnUsing(fn ($address, $correlation, $timeout, $cancelled) => (new ReplayDiscovery)->read($address, $correlation, $timeout, $cancelled));
        $backend->shouldReceive('read')->times(3)->andThrow(new \RuntimeException('Synthetic private failure'));
        $service = new Discovery($backend);
        $actor = $this->actor();
        $id = $service->start($actor, '192.0.2.0/30', 30000);
        $service->advance($id);
        $service->advance($id);
        $job = new DiscoverAddress($id);
        for ($attempt = 0; $attempt < $job->tries; $attempt++) {
            try {
                $job->handle($service);
                $this->fail('The synthetic queue attempt did not fail.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('Synthetic private failure', $failure->getMessage());
            }
        }
        $job->failed($failure);
        $run = DB::table('discovery_runs')->where('id', $id)->first();
        $this->assertSame('failed', $run->state);
        $this->assertSame('internal_error', $run->failure_code);
        Livewire::actingAs($actor)->test(Bench::class)->set('selectedRun', $id)->call('loadDiscovery')
            ->assertSee('Discovery could not finish because of an internal error. Start a new discovery run.')
            ->assertDontSee('Synthetic private failure');
        $this->assertNotNull($run->finished_at);
        $this->assertSame(2, $run->processed);
        $this->assertSame(1, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $this->assertSame(0, DB::table('discovery_errors')->count());
        $service->advance($id);
        $this->assertEquals($run, DB::table('discovery_runs')->where('id', $id)->first());
        $broken = (string) Str::ulid();
        DB::table('discovery_runs')->insert(array_replace((array) $run, ['id' => $broken, 'state' => 'running', 'processed' => (new DiscoveryScope($run->scope, $run->timeout_ms))->count, 'failure_code' => null, 'finished_at' => null]));
        $service->advance($broken);
        $this->assertSame('failed', DB::table('discovery_runs')->where('id', $broken)->value('state'));
        $this->assertSame('internal_error', DB::table('discovery_runs')->where('id', $broken)->value('failure_code'));
    }

    public function test_concurrent_overlapping_starts_create_only_one_run(): void
    {
        $actor = $this->actor();
        $processes = [new Process([PHP_BINARY, base_path('tests/Fixtures/start-discovery.php'), (string) $actor->getKey()]), new Process([PHP_BINARY, base_path('tests/Fixtures/start-discovery.php'), (string) $actor->getKey()])];
        foreach ($processes as $process) {
            $process->start();
        }
        $codes = [];
        foreach ($processes as $process) {
            $codes[] = $process->wait();
            $this->assertContains($process->getExitCode(), [0, 3], $process->getErrorOutput());
        }
        sort($codes);
        $this->assertSame([0, 3], $codes);
        $this->assertSame(1, DB::table('discovery_runs')->count());
        $this->assertSame(4, DB::table('jobs')->count());
    }

    public function test_reopened_terminal_runs_display_their_persisted_duration(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        Carbon::setTestNow('2026-10-11 10:00:00.125');
        try {
            foreach (['completed', 'cancelled', 'timed_out', 'failed'] as $state) {
                $id = $service->start($actor, '198.51.100.0/31', 30000);
                $service->advance($id);
                Carbon::setTestNow(now()->addMilliseconds($state === 'timed_out' ? 31125 : 2125));
                if ($state === 'cancelled') {
                    $service->cancel($actor, $id);
                } elseif ($state === 'failed') {
                    (new DiscoverAddress($id))->failed(null);
                } else {
                    $service->advance($id);
                }
                $expected = $state === 'timed_out' ? '31.125' : '2.125';
                $this->assertSame($state, DB::table('discovery_runs')->where('id', $id)->value('state'));
                Carbon::setTestNow(now()->addMinute());
                Livewire::actingAs($actor)->test(Bench::class)->set('selectedRun', $id)->call('loadDiscovery')
                    ->assertSee('Discovery '.$state)->assertSee('Duration '.$expected.' seconds.');
            }
            $id = $service->start($actor, '198.51.100.1', 30000);
            $service->cancel($actor, $id);
            Livewire::actingAs($actor)->test(Bench::class)->set('selectedRun', $id)->call('loadDiscovery')
                ->assertSee('Duration unavailable. Discovery did not start.');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_discovery_keeps_its_fractional_total_deadline(): void
    {
        $actor = $this->actor();
        Carbon::setTestNow('2026-10-11 10:00:00.125');
        try {
            $service = app(Discovery::class);
            $run = $service->start($actor, '198.51.100.0/30', 1500);
            $service->advance($run);
            Carbon::setTestNow(now()->addMilliseconds(1400));
            $service->advance($run);
            $this->assertSame('running', DB::table('discovery_runs')->where('id', $run)->value('state'));
            $this->assertSame(2, DB::table('discovery_runs')->where('id', $run)->value('processed'));
            Carbon::setTestNow(now()->addMilliseconds(100));
            $service->advance($run);
            $this->assertSame('timed_out', DB::table('discovery_runs')->where('id', $run)->value('state'));
            $this->assertSame('2026-10-11 10:00:01.625', DB::table('discovery_runs')->where('id', $run)->value('finished_at'));
            $this->assertSame('2026-10-11 10:00:00.125', DB::table('discovery_runs')->where('id', $run)->value('started_at'));
            $this->assertSame('2026-10-11 10:00:01.625', DB::table('discovery_runs')->where('id', $run)->value('deadline_at'));
            $short = $service->start($actor, '198.51.100.1', 1);
            $service->advance($short);
            $this->assertSame('completed', DB::table('discovery_runs')->where('id', $short)->value('state'));
            $this->assertSame('2026-10-11 10:00:01.626', DB::table('discovery_runs')->where('id', $short)->value('deadline_at'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_active_discovery_remains_selectable_after_twenty_newer_terminal_runs(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $old = $service->start($actor, '192.0.2.1', 30000);
        $running = $service->start($actor, '192.0.2.2/31', 30000);
        $service->advance($running);
        for ($index = 0; $index < 20; $index++) {
            $new = $service->start($actor, '198.51.100.1', 30000);
            $service->advance($new);
        }
        Livewire::actingAs($actor)->test(Bench::class)->assertSeeHtml('value="'.$old.'"')
            ->set('selectedRun', $old)->call('loadDiscovery')->call('cancelDiscovery')->assertSee('Discovery cancelled');
        Livewire::actingAs($actor)->test(Bench::class)->assertSeeHtml('value="'.$running.'"')
            ->set('selectedRun', $running)->call('loadDiscovery')->call('cancelDiscovery')->assertSee('Discovery cancelled');
        $this->assertNotEmpty($service->start($actor, '192.0.2.1', 30000));
        $this->assertNotEmpty($service->start($actor, '192.0.2.2/31', 30000));
    }

    public function test_polling_deduplicates_database_jobs_and_recovers_only_lost_work(): void
    {
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $actor = $this->actor();
        $component = Livewire::actingAs($actor)->test(Bench::class)->set('scope', '192.0.2.0/30')->call('startDiscovery');
        $run = DB::table('discovery_runs')->value('id');
        for ($index = 0; $index < 20; $index++) {
            $component->call('refreshProgress');
        }
        $this->assertSame(4, DB::table('jobs')->count());
        DB::table('jobs')->orderBy('id')->limit(1)->delete();
        $component->call('refreshProgress');
        $this->assertSame(4, DB::table('jobs')->count());
        $job = Queue::connection()->pop();
        $this->assertNotNull($job);
        for ($index = 0; $index < 20; $index++) {
            $component->call('refreshProgress');
        }
        $this->assertSame(4, DB::table('jobs')->count());
        $job->fire();
        $this->assertSame(3, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('discovery_runs')->where('id', $run)->value('processed'));
        for ($index = 0; $index < 3; $index++) {
            $job = Queue::connection()->pop();
            $this->assertNotNull($job);
            $job->fire();
        }
        $this->assertSame('completed', DB::table('discovery_runs')->where('id', $run)->value('state'));
        $this->assertSame(2, DB::table('discovery_candidates')->where('run_id', $run)->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $component->call('refreshProgress');
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_scheduler_recovers_lost_active_jobs_without_a_browser(): void
    {
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-10-12 10:00:00');
        try {
            $actor = $this->actor();
            $service = app(Discovery::class);
            $pending = $service->start($actor, '192.0.2.0/31', 30000);
            $running = $service->start($actor, '192.0.2.2/31', 30000);
            $service->advance($running);
            $before = DB::table('discovery_runs')->where('id', $running)->first();
            $candidate = DB::table('discovery_candidates')->where('run_id', $running)->first();
            $terminal = $service->start($actor, '198.51.100.1', 30000);
            $service->advance($terminal);
            $terminal = $service->start($actor, '198.51.100.2', 30000);
            $service->cancel($actor, $terminal);
            $terminal = $service->start($actor, '198.51.100.3', 30000);
            $service->fail($terminal);
            $terminal = $service->start($actor, '198.51.100.4/31', 30000);
            $service->advance($terminal);
            Carbon::setTestNow(now()->addSeconds(31));
            $service->advance($terminal);
            Carbon::setTestNow('2026-10-12 10:00:00');
            DB::table('jobs')->delete();

            // Exercise one cycle; a frozen clock cannot finish sub-minute repetition.
            $this->assertSame(0, Artisan::call('schedule:interrupt'));
            $this->assertSame(0, Artisan::call('schedule:run'));
            $this->assertSame(3, DB::table('jobs')->count());
            $this->assertEqualsCanonicalizing([$pending, $pending, $running], DB::table('jobs')->get()->map(fn ($job) => json_decode($job->payload, true)['discovery_run_id'])->all());
            $this->assertEquals($before, DB::table('discovery_runs')->where('id', $running)->first());
            $this->assertEquals($candidate, DB::table('discovery_candidates')->where('run_id', $running)->first());
            $job = Queue::connection()->pop();
            $this->assertNotNull($job);
            $this->assertSame(0, Artisan::call('schedule:run'));
            $this->assertSame(3, DB::table('jobs')->count());
            $job->fire();
            for ($index = 0; $index < 2; $index++) {
                $job = Queue::connection()->pop();
                $this->assertNotNull($job);
                $job->fire();
            }
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame('completed', DB::table('discovery_runs')->where('id', $pending)->value('state'));
            $this->assertSame('completed', DB::table('discovery_runs')->where('id', $running)->value('state'));
            $this->assertSame(2, DB::table('discovery_candidates')->count());
            $this->assertSame(0, Artisan::call('schedule:run'));
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertNotEmpty($service->start($actor, '192.0.2.0/31', 30000));
            $this->assertNotEmpty($service->start($actor, '192.0.2.2/31', 30000));
            Http::assertNothingSent();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_concurrent_queue_recovery_admits_only_one_database_job_per_lane(): void
    {
        config(['queue.default' => 'database']);
        Queue::swap($this->realQueue);
        $id = app(Discovery::class)->start($this->actor(), '192.0.2.0/30', 30000);
        DB::table('jobs')->delete();
        $processes = [new Process([PHP_BINARY, base_path('tests/Fixtures/enqueue-discovery.php'), $id]), new Process([PHP_BINARY, base_path('tests/Fixtures/enqueue-discovery.php'), $id])];
        foreach ($processes as $process) {
            $process->start();
        }
        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        }
        $this->assertEqualsCanonicalizing([0, 1, 2, 3], DB::table('jobs')->pluck('payload')->map(fn ($payload) => json_decode($payload, true)['discovery_lane'])->all());
    }

    public function test_concurrent_lanes_show_progress_and_resume_only_unchecked_addresses(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $input = [new InputStream, new InputStream];
        $time = '2026-11-24 10:00:00.125';
        $probes = [];
        Carbon::setTestNow($time);
        try {
            $bench = Livewire::actingAs($actor)->test(Bench::class)->set('scope', '192.0.2.0/29')->set('timeoutMs', 1000)
                ->call('startDiscovery')->assertSee('0 of 8 addresses checked. 0 found.');
            $id = $bench->get('runId');
            foreach (['192.0.2.0', '192.0.2.2'] as $lane => $address) {
                $probes[$lane] = new Process([PHP_BINARY, base_path('tests/Fixtures/probe-discovery-lane.php'), $id, (string) $lane, $time], input: $input[$lane], timeout: 10);
                $probes[$lane]->start();
                $this->assertTrue($probes[$lane]->waitUntil(fn ($type, $output) => str_contains($output, $address)));
            }
            $input[1]->write("continue\n");
            $input[1]->close();
            $this->assertSame(0, $probes[1]->wait(), $probes[1]->getErrorOutput());
            $bench->call('refreshProgress')->assertSee('Discovery running. 1 of 8 addresses checked. 1 found.');
            $input[0]->write("continue\n");
            $input[0]->close();
            $this->assertSame(0, $probes[0]->wait(), $probes[0]->getErrorOutput());

            Carbon::setTestNow(now()->addSecond());
            $service->advance($id);
            $timedOut = DB::table('discovery_runs')->where('id', $id)->first();
            $bench->call('refreshProgress')->assertSee('Discovery timed_out. 2 of 8 addresses checked. 1 found.')
                ->assertSee('Unchecked addresses')->assertSee('192.0.2.3')->assertSee('192.0.2.6 to 192.0.2.7')->assertSee('Resume discovery');
            $this->assertSame([
                ['start' => '192.0.2.1', 'end' => '192.0.2.1'],
                ['start' => '192.0.2.3', 'end' => '192.0.2.3'],
                ['start' => '192.0.2.4', 'end' => '192.0.2.5'],
                ['start' => '192.0.2.6', 'end' => '192.0.2.7'],
            ], $service->remainingRanges($timedOut));
            $migration = require database_path('migrations/2026_11_24_000000_add_discovery_lanes.php');
            try {
                $migration->down();
                $this->fail('The downgrade discarded out-of-order progress.');
            } catch (\RuntimeException $failure) {
                $this->assertStringContainsString('Discovery history requires the lane schema', $failure->getMessage());
            }
            $overlap = $service->start($actor, '192.0.2.6', 30000);
            $bench->call('resumeDiscovery')->assertHasErrors('resume')->assertSet('runId', $id);
            $service->cancel($actor, $overlap);

            // The editable start form cannot replace the saved scope or deadline budget.
            $bench->set('scope', '0.0.0.0/0')->set('timeoutMs', 30000)
                ->call('resumeDiscovery')->assertHasNoErrors()->assertSee('Discovery pending. 2 of 8 addresses checked. 1 found.');
            $resumed = $bench->get('runId');
            $this->assertNotSame($id, $resumed);
            $this->assertSame($resumed, $service->resume($actor, $id));
            $run = DB::table('discovery_runs')->where('id', $resumed)->first();
            $this->assertSame($id, $run->resumed_from);
            $this->assertSame($timedOut->scope, $run->scope);
            $this->assertSame($timedOut->timeout_ms, $run->timeout_ms);

            $read = [];
            $backend = \Mockery::mock(ReplayDiscovery::class);
            $backend->shouldReceive('read')->andReturnUsing(function ($address, $correlation, $timeout, $cancelled) use (&$read) {
                $read[] = $address;

                return (new ReplayDiscovery)->read($address, $correlation, $timeout, $cancelled);
            });
            $discovery = new Discovery($backend);
            for ($lane = 0; $lane < 4; $lane++) {
                $discovery->advance($resumed, $lane, 32);
            }
            $this->assertSame(['192.0.2.1', '192.0.2.3', '192.0.2.4', '192.0.2.5', '192.0.2.6', '192.0.2.7'], $read);
            $this->assertEquals($timedOut, DB::table('discovery_runs')->where('id', $id)->first());
            $bench->call('refreshProgress')->assertSee('Discovery completed. 8 of 8 addresses checked. 2 found.')
                ->assertDontSee('Resume discovery')->call('resumeDiscovery')->assertHasErrors('resume');
        } finally {
            foreach ($probes as $probe) {
                if ($probe->isRunning()) {
                    $probe->stop(0);
                }
            }
            Carbon::setTestNow();
        }
    }

    public function test_cancellation_drains_admitted_probes_without_starting_more(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $id = $service->start($actor, '192.0.2.0/29', 30000);
        $script = base_path('tests/Fixtures/probe-discovery-lane.php');
        $time = now()->format('Y-m-d H:i:s.v');
        $input = [new InputStream, new InputStream];
        $probes = [
            new Process([PHP_BINARY, $script, $id, '0', $time], input: $input[0], timeout: 10),
            new Process([PHP_BINARY, $script, $id, '1', $time, '2'], input: $input[1], timeout: 10),
        ];
        $cancel = new Process([PHP_BINARY, $script, $id, 'cancel', (string) $actor->getKey(), $time], timeout: 10);
        try {
            foreach (['192.0.2.0', '192.0.2.2'] as $lane => $address) {
                $probes[$lane]->start();
                $this->assertTrue($probes[$lane]->waitUntil(fn ($type, $output) => str_contains($output, $address)));
            }
            $cancel->start();
            $this->assertTrue($cancel->waitUntil(fn ($type, $output) => str_contains($output, 'cancel requested')));
            $migration = require database_path('migrations/2026_11_24_000000_add_discovery_lanes.php');
            try {
                $migration->down();
                $this->fail('The downgrade discarded a pending cancellation.');
            } catch (\RuntimeException $failure) {
                $this->assertSame('Finish the pending discovery cancellation before downgrading.', $failure->getMessage());
            }
            $input[1]->write("continue\n");
            $input[1]->close();
            $this->assertSame(0, $probes[1]->wait(), $probes[1]->getErrorOutput());
            $draining = DB::table('discovery_runs')->where('id', $id)->first();
            $this->assertSame('running', $draining->state);
            $this->assertSame(1, $draining->processed);
            $this->assertNotNull($draining->cancelled_at);
            $input[0]->write("continue\n");
            $input[0]->close();
            $this->assertSame(0, $probes[0]->wait(), $probes[0]->getErrorOutput());
            $this->assertSame(0, $cancel->wait(), $cancel->getErrorOutput());
            $run = DB::table('discovery_runs')->where('id', $id)->first();
            $this->assertSame('cancelled', $run->state);
            $this->assertSame(2, $run->processed);
            $this->assertSame($actor->getKey(), $run->cancelled_by);
        } finally {
            foreach ([$cancel, ...$probes] as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
    }

    public function test_a_22_completes_on_the_discovery_queue_with_the_default_deadline(): void
    {
        config(['queue.default' => 'database', 'discovery.queue' => 'discovery']);
        Queue::swap($this->realQueue);
        $id = app(Discovery::class)->start($this->actor(), '10.0.0.1/22', 30000);
        $this->assertSame(['discovery'], DB::table('jobs')->distinct()->pluck('queue')->all());
        $workers = [];
        try {
            for ($lane = 0; $lane < 4; $lane++) {
                $workers[$lane] = new Process([PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--queue=discovery', '--stop-when-empty', '--sleep=0'], base_path(), ['DISCOVERY_QUEUE' => 'discovery'], timeout: 40);
                $workers[$lane]->start();
            }
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(0);
                }
            }
        }
        $run = DB::table('discovery_runs')->where('id', $id)->first();
        $this->assertSame('completed', $run->state);
        $this->assertSame(1024, $run->processed);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $elapsed = Carbon::parse($run->started_at)->diffInMilliseconds(Carbon::parse($run->finished_at));
        fwrite(STDOUT, sprintf("Replay /22 checked 1024 addresses in %.0f ms with four workers.\n", $elapsed));
    }

    public function test_incompatible_run_versions_fail_before_reading(): void
    {
        $actor = $this->actor();
        $id = app(Discovery::class)->start($actor, '192.0.2.0/30', 30000);
        $original = (array) DB::table('discovery_runs')->where('id', $id)->first();
        $backend = \Mockery::mock(ReplayDiscovery::class);
        $backend->shouldReceive('read')->never();
        $service = new Discovery($backend);
        foreach ([['contract_version', 'unsupported-contract'], ['agent_version', 'unsupported-agent'], ['parser_version', 'unsupported-parser'], ['parser_version', null]] as [$field, $version]) {
            $copy = (string) Str::ulid();
            DB::table('discovery_runs')->insert(array_replace($original, ['id' => $copy, $field => $version]));
            $service->advance($copy);
            $run = DB::table('discovery_runs')->where('id', $copy)->first();
            $this->assertSame('failed', $run->state);
            $this->assertSame('incompatible_version', $run->failure_code);
            Livewire::actingAs($actor)->test(Bench::class)->set('selectedRun', $copy)->call('loadDiscovery')
                ->assertSee('Discovery failed')->assertSee('The saved discovery versions are incompatible. Start a new discovery run.');
            $service->advance($copy);
            $this->assertSame('incompatible_version', DB::table('discovery_runs')->where('id', $copy)->value('failure_code'));
            $this->assertSame(0, $run->processed);
            $this->assertNull($run->started_at);
            $this->assertNotNull($run->finished_at);
        }
    }

    public function test_parser_mismatch_keeps_partial_evidence_and_migration_does_not_guess_legacy_versions(): void
    {
        $actor = $this->actor();
        $service = app(Discovery::class);
        $id = $service->start($actor, '192.0.2.0/30', 30000);
        $service->advance($id);
        $service->advance($id);
        $original = (array) DB::table('discovery_runs')->where('id', $id)->first();
        $candidate = (array) DB::table('discovery_candidates')->where('run_id', $id)->first();
        $copy = (string) Str::ulid();
        DB::table('discovery_runs')->insert(array_replace($original, ['id' => $copy, 'parser_version' => 'old-parser']));
        DB::table('discovery_candidates')->insert(array_replace($candidate, ['id' => (string) Str::ulid(), 'run_id' => $copy]));
        $backend = \Mockery::mock(ReplayDiscovery::class);
        $backend->shouldReceive('read')->never();
        (new Discovery($backend))->advance($copy);
        $this->assertSame('failed', DB::table('discovery_runs')->where('id', $copy)->value('state'));
        $this->assertSame('incompatible_version', DB::table('discovery_runs')->where('id', $copy)->value('failure_code'));
        $this->assertSame(2, DB::table('discovery_runs')->where('id', $copy)->value('processed'));
        $this->assertSame($original['deadline_at'], DB::table('discovery_runs')->where('id', $copy)->value('deadline_at'));
        $this->assertSame($candidate['artifact'], DB::table('discovery_candidates')->where('run_id', $copy)->value('artifact'));
        try {
            DB::table('discovery_runs')->where('id', $id)->update(['parser_version' => 'forged-parser']);
            $this->fail('Pinned parser metadata was overwritten.');
        } catch (QueryException $failure) {
            $this->assertSame('45000', $failure->errorInfo[0]);
        }
        $migration = require database_path('migrations/2026_10_11_000001_pin_discovery_parser.php');
        $migration->down();
        $migration->up();
        $this->assertNull(DB::table('discovery_runs')->where('id', $id)->value('parser_version'));
        (new Discovery($backend))->advance($id);
        $this->assertSame('failed', DB::table('discovery_runs')->where('id', $id)->value('state'));
        $this->assertSame(1, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $beforeUpgrade = (array) DB::table('discovery_runs')->where('id', $id)->first();
        $failureMigration = require database_path('migrations/2026_10_11_000002_add_discovery_failure_code.php');
        $failureMigration->down();
        $failureMigration->up();
        $this->assertEquals(array_replace($beforeUpgrade, ['failure_code' => null]), (array) DB::table('discovery_runs')->where('id', $id)->first());
        $this->assertSame(1, DB::table('discovery_candidates')->where('run_id', $id)->count());
    }

    private function actor(): User
    {
        return User::create(['name' => 'Synthetic', 'email' => 'discovery-operator@example.invalid', 'password' => 'synthetic-password-42']);
    }
}
