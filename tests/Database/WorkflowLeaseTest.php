<?php

namespace Tests\Database;

use App\Application\MinerIdentity;
use App\Application\WorkflowLeases;
use App\Domain\LeaseFailure;
use App\Livewire\Bench;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class WorkflowLeaseTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    public function test_invalid_acquisition_targets_are_audited_without_storing_raw_input(): void
    {
        $actor = $this->operator();
        $service = app(WorkflowLeases::class);
        $workflow = (string) Str::ulid();
        foreach ([['private-invalid-mac', 30], ['02:00:00:00:00:01', 121]] as [$mac, $ttl]) {
            try {
                $service->acquire($actor, 'unused-miner', 'unused-slot', $mac, $workflow, $ttl);
                $this->fail('An invalid target was accepted.');
            } catch (\InvalidArgumentException $failure) {
                $this->assertStringContainsString('Leases require', $failure->getMessage());
            }
        }
        $events = DB::table('workflow_lease_events')->where('workflow_id', $workflow)->get();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertSame('rejected', $event->action);
            $this->assertSame('invalid_target', $event->reason);
            $this->assertSame($actor->getKey(), $event->actor_id);
            $this->assertNull($event->claim_id);
        }
        $this->assertSame(0, DB::table('workflow_lease_claims')->count());
        $this->assertSame(0, DB::table('workflow_leases')->count());
        try {
            $service->acquire($actor, 'unused-miner', 'unused-slot', '02:00:00:00:00:01', 'invalid-private-workflow', 30);
            $this->fail('An invalid workflow reference was accepted.');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(2, DB::table('workflow_lease_events')->count());
        }
    }

    public function test_both_leases_are_required_and_duplicate_dispatch_keeps_the_same_fences(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $workflow = (string) Str::ulid();
        $a = $service->acquire($actor, $miner, $slot, '020000000001', $workflow, 30);
        $b = $service->acquire($actor, $miner, $slot, '02:00:00:00:00:01', $workflow, 30);
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(1, $a['mac_fence']);
        $this->assertSame(1, $a['slot_fence']);
        $this->assertSame(2, DB::table('workflow_leases')->where('claim_id', $a['id'])->count());
        $this->assertSame('performed', $service->run($a['id'], 1, 1, fn () => 'performed'));
        $service->renew($a['id'], 1, 1, 30);
        $service->release($a['id'], 1, 1);
        $this->assertSame(0, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
        $this->assertSame(['acquired', 'renewed', 'released'], DB::table('workflow_lease_events')->orderBy('id')->pluck('action')->all());
    }

    public function test_expired_workers_cannot_renew_release_or_commit_after_replacement(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $old = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 1);
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            $new = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 30);
            $this->assertSame(2, $new['mac_fence']);
            $this->assertSame(2, $new['slot_fence']);
            $this->assertSame(1, DB::table('workflow_lease_events')->where('action', 'expired')->count());
            foreach ([fn () => $service->renew($old['id'], 1, 1, 30), fn () => $service->release($old['id'], 1, 1), fn () => $service->run($old['id'], 1, 1, fn () => $this->fail('A stale worker executed.')), fn () => $service->run($new['id'], 1, 2, fn () => $this->fail('A mismatched fence executed.'))] as $attempt) {
                try {
                    $attempt();
                    $this->fail('A stale operation succeeded.');
                } catch (LeaseFailure $failure) {
                    $this->assertSame('stale', $failure->getMessage());
                }
            }
            $this->assertSame(2, DB::table('workflow_leases')->where('claim_id', $new['id'])->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_busy_pair_rejects_other_workflows_and_audits_the_rejection(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 30);
        try {
            $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 30);
            $this->fail('A competing workflow acquired the same pair.');
        } catch (LeaseFailure $failure) {
            $this->assertSame('busy', $failure->getMessage());
        }
        $this->assertSame(1, DB::table('workflow_lease_claims')->count());
        $this->assertSame('busy', DB::table('workflow_lease_events')->where('action', 'rejected')->value('reason'));
    }

    public function test_stage_that_outlives_its_lease_rolls_back_its_database_effect(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $claim = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 1);
        try {
            $service->run($claim['id'], 1, 1, function () use ($slot): void {
                DB::table('bench_slots')->where('id', $slot)->update(['name' => 'Uncommitted expired effect']);
                Carbon::setTestNow(now()->addSeconds(2));
            });
            $this->fail('An expired stage committed.');
        } catch (LeaseFailure $failure) {
            $this->assertSame('stale', $failure->getMessage());
            $this->assertSame('Synthetic slot', DB::table('bench_slots')->where('id', $slot)->value('name'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_identity_conflicts_block_the_stage(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $claim = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 30);
        app(MinerIdentity::class)->match($actor, $this->observation($actor, ['controller_id' => 'replacement']));
        $this->expectException(LeaseFailure::class);
        $service->run($claim['id'], 1, 1, fn () => $this->fail('Conflicting identity reached a stage.'));
    }

    public function test_a_changed_slot_association_blocks_a_previously_valid_lease(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $claim = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 30);
        DB::table('bench_slots')->where('id', $slot)->update(['active_miner_id' => null]);
        $this->expectException(LeaseFailure::class);
        $service->run($claim['id'], 1, 1, fn () => $this->fail('A reassigned slot reached a stage.'));
    }

    public function test_administrator_recovery_is_expired_only_and_never_grants_mutation_authority(): void
    {
        $actor = $this->operator(true);
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $service = app(WorkflowLeases::class);
        $claim = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 1);
        try {
            $service->recover($actor, $claim['id'], 'Attempted early recovery.');
            $this->fail('An active lease was forcefully recovered.');
        } catch (LeaseFailure $failure) {
            $this->assertSame('not_expired', $failure->getMessage());
        }
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            Livewire::actingAs($actor)->test(Bench::class)->assertSee('Synthetic slot')->set('leaseClaim', $claim['id'])->set('leaseReason', 'Worker disappeared after its lease expired.')->call('recoverLease')->assertHasNoErrors()->assertSee('Expired workflow lease recovered.');
        } finally {
            Carbon::setTestNow();
        }
        $this->assertSame('recovered', DB::table('workflow_lease_claims')->where('id', $claim['id'])->value('state'));
        $this->assertSame(0, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
        $this->assertTrue(Gate::forUser($actor)->denies('safety-mutation'));
    }

    public function test_ordinary_operator_cannot_recover_a_lease(): void
    {
        $this->expectException(AuthorizationException::class);
        app(WorkflowLeases::class)->recover($this->operator(), 'untrusted', 'Not an administrator.');
    }

    public function test_concurrent_starts_acquire_one_pair_only(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $processes = [];
        for ($index = 0; $index < 2; $index++) {
            $processes[] = new Process([PHP_BINARY, base_path('tests/Fixtures/acquire-workflow-lease.php'), (string) $actor->getKey(), $miner, $slot, (string) Str::ulid()]);
        }
        foreach ($processes as $process) {
            $process->start();
        }
        $codes = [];
        foreach ($processes as $process) {
            $codes[] = $process->wait();
        }
        sort($codes);
        $this->assertSame([0, 3], $codes, implode('', array_map(fn ($process) => $process->getErrorOutput(), $processes)));
        $this->assertSame(1, DB::table('workflow_lease_claims')->where('state', 'active')->count());
        $this->assertSame(2, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
    }

    public function test_fencing_counters_and_audit_cannot_be_deleted_or_reset(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $claim = app(WorkflowLeases::class)->acquire($actor, $miner, $this->slot($miner), '020000000001', (string) Str::ulid(), 30);
        $migration = require database_path('migrations/2026_10_11_040000_create_workflow_leases.php');
        $migration->up();
        foreach (['workflow_lease_events', 'workflow_leases', 'workflow_lease_claims'] as $table) {
            try {
                DB::table($table)->delete();
                $this->fail('Lease history was deleted.');
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }
        $this->expectException(QueryException::class);
        DB::table('workflow_leases')->where('claim_id', $claim['id'])->update(['fencing_token' => 0]);
    }

    public function test_expired_active_claim_remains_recoverable_beyond_twenty_released_claims(): void
    {
        $actor = $this->operator(true);
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $service = app(WorkflowLeases::class);
        $old = $service->acquire($actor, $miner, $this->slot($miner), '020000000001', (string) Str::ulid(), 1);
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            $other = app(MinerIdentity::class)->match($actor, $this->observation($actor, ['mac_address' => '020000000002', 'serial_number' => 'other-serial', 'controller_id' => 'other-controller']))['miner_id'];
            $slot = $this->slot($other);
            for ($index = 0; $index < 20; $index++) {
                $claim = $service->acquire($actor, $other, $slot, '020000000002', (string) Str::ulid(), 30);
                $service->release($claim['id'], $claim['mac_fence'], $claim['slot_fence']);
            }
            Livewire::actingAs($actor)->test(Bench::class)->assertViewHas('leases', fn ($leases) => $leases->contains('id', $old['id']))
                ->assertSeeHtml('value="'.$old['id'].'"')->set('leaseClaim', $old['id'])
                ->set('leaseReason', 'Worker disappeared while newer workflows completed.')->call('recoverLease')->assertHasNoErrors();
            $this->assertSame('recovered', DB::table('workflow_lease_claims')->where('id', $old['id'])->value('state'));
            $this->assertSame(0, DB::table('workflow_leases')->where('claim_id', $old['id'])->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_lease_acquisition_and_renewal_keep_the_requested_lifetime(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        Carbon::setTestNow('2026-10-11 10:00:00.250');
        try {
            $service = app(WorkflowLeases::class);
            $claim = $service->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 1);
            $this->assertSame('2026-10-11 10:00:00.250', $claim['acquired_at']);
            $this->assertSame($claim['acquired_at'], $claim['renewed_at']);
            $this->assertSame('2026-10-11 10:00:01.250', $claim['expires_at']);
            $this->assertSame([$claim['expires_at'], $claim['expires_at']], DB::table('workflow_leases')->where('claim_id', $claim['id'])->pluck('expires_at')->all());
            Carbon::setTestNow('2026-10-11 10:00:01.000');
            $this->assertSame('performed', $service->run($claim['id'], 1, 1, fn () => 'performed'));
            Carbon::setTestNow('2026-10-11 10:00:01.125');
            $service->renew($claim['id'], 1, 1, 1);
            $this->assertSame('2026-10-11 10:00:02.125', DB::table('workflow_lease_claims')->where('id', $claim['id'])->value('expires_at'));
            $this->assertSame('2026-10-11 10:00:01.125', DB::table('workflow_lease_claims')->where('id', $claim['id'])->value('renewed_at'));
            $this->assertSame(['2026-10-11 10:00:02.125', '2026-10-11 10:00:02.125'], DB::table('workflow_leases')->where('claim_id', $claim['id'])->pluck('expires_at')->all());
            Carbon::setTestNow('2026-10-11 10:00:02.000');
            $this->assertSame('performed', $service->run($claim['id'], 1, 1, fn () => 'performed'));
            Carbon::setTestNow('2026-10-11 10:00:02.125');
            $this->expectException(LeaseFailure::class);
            $service->run($claim['id'], 1, 1, fn () => $this->fail('Expired lease executed.'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_transferring_a_controller_fences_out_the_source_miner_worker(): void
    {
        $actor = $this->operator();
        $identity = app(MinerIdentity::class);
        $source = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($source);
        $leases = app(WorkflowLeases::class);
        $claim = $leases->acquire($actor, $source, $slot, '020000000001', (string) Str::ulid(), 30);
        $target = $identity->match($actor, $this->observation($actor, ['mac_address' => '020000000002', 'serial_number' => 'target-serial', 'controller_id' => 'target-controller']))['miner_id'];
        $decision = $identity->match($actor, $this->observation($actor, ['model' => 'S19']));
        $identity->resolve($actor, $decision['id'], $target, 'Physically confirmed transfer to the target chassis.', 'transfer');
        foreach ([fn () => $leases->run($claim['id'], $claim['mac_fence'], $claim['slot_fence'], fn () => $this->fail('Source worker executed after transfer.')), fn () => $leases->acquire($actor, $source, $slot, '020000000001', (string) Str::ulid(), 30)] as $attempt) {
            try {
                $attempt();
                $this->fail('Transferred controller remained authorized on the source miner.');
            } catch (LeaseFailure $failure) {
                $this->assertSame('identity_conflict', $failure->getMessage());
            }
        }
    }

    public function test_empty_bench_lease_section_refreshes_after_external_acquisition(): void
    {
        $actor = $this->operator();
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $slot = $this->slot($miner);
        $bench = Livewire::actingAs($actor)->test(Bench::class)->assertSee('No workflow leases recorded.');
        $claim = app(WorkflowLeases::class)->acquire($actor, $miner, $slot, '020000000001', (string) Str::ulid(), 30);
        $bench->call('$refresh')->assertDontSee('No workflow leases recorded.')->assertSee('Synthetic slot')
            ->assertViewHas('leases', fn ($leases) => $leases->contains('id', $claim['id']));
    }

    private function slot(string $miner): string
    {
        $site = (string) Str::ulid();
        $id = (string) Str::ulid();
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic lease site', 'timezone' => 'UTC']);
        DB::table('bench_slots')->insert(['id' => $id, 'site_id' => $site, 'name' => 'Synthetic slot', 'active_miner_id' => $miner]);

        return $id;
    }
}
