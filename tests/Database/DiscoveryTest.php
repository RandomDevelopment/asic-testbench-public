<?php

namespace Tests\Database;

use App\Application\Discovery;
use App\Infrastructure\MinerAgent\Contract;
use App\Infrastructure\MinerAgent\Failure;
use App\Infrastructure\MinerAgent\ReplayDiscovery;
use App\Jobs\DiscoverAddress;
use App\Livewire\Bench;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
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
        $component->assertSet('runId', $id)->assertSee('Discovery pending')->call('refreshProgress');
        Queue::assertPushed(DiscoverAddress::class, 2);
        $component->call('cancelDiscovery')->assertSee('Discovery cancelled');
        $component->set('scope', '0.0.0.0/0')->call('startDiscovery')->assertHasErrors('scope');
    }

    public function test_evidence_is_immutable_and_migration_can_resume_and_roll_back(): void
    {
        $this->test_discovery_persists_scope_progress_candidates_and_safe_evidence();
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
        foreach (['192.0.2.0/30', '192.0.2.1', '192.0.2.0/28'] as $scope) {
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
        $id = $service->start($this->actor(), '192.0.2.0/30', 30000);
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
        $this->assertNotNull($run->finished_at);
        $this->assertSame(2, $run->processed);
        $this->assertSame(1, DB::table('discovery_candidates')->where('run_id', $id)->count());
        $this->assertSame(0, DB::table('discovery_errors')->count());
        $service->advance($id);
        $this->assertEquals($run, DB::table('discovery_runs')->where('id', $id)->first());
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
        $this->assertSame(1, DB::table('jobs')->count());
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

    private function actor(): User
    {
        return User::create(['name' => 'Synthetic', 'email' => 'discovery-operator@example.invalid', 'password' => 'synthetic-password-42']);
    }
}
