<?php

namespace Tests\Database;

use App\Application\Profiles;
use App\Application\Workflows;
use App\Domain\WorkflowFailure;
use App\Livewire\WorkflowIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\InventoryFixtures;
use Tests\TestCase;

class WorkflowTest extends TestCase
{
    use InventoryFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
        Queue::fake();
    }

    /** @return array{\App\Models\User, string} */
    private function start(): array
    {
        $actor = $this->operator(true);
        $miner = $this->identifiedMiner($actor)['miner_id'];
        $site = (string) Str::ulid();
        $slot = (string) Str::ulid();
        $profile = app(Profiles::class)->create($actor, 'Synthetic workflow', config('profiles.defaults'));
        $version = DB::table('profile_versions')->where('profile_id', $profile)->value('id');
        DB::table('sites')->insert(['id' => $site, 'name' => 'Synthetic site']);
        DB::table('bench_slots')->insert(['id' => $slot, 'site_id' => $site, 'name' => 'Synthetic slot', 'active_miner_id' => $miner]);
        $id = app(Workflows::class)->create($actor, $miner, $slot, $version, (string) Str::uuid());

        return [$actor, $id];
    }

    public function test_creation_freezes_profile_identity_and_paired_leases_and_is_idempotent(): void
    {
        [$actor, $id] = $this->start();
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $this->assertSame('draft', $run->state);
        $this->assertSame(1, $run->version);
        $this->assertNull($run->outcome);
        $this->assertSame($id, app(Workflows::class)->create($actor, $run->miner_id, $run->slot_id, $run->profile_version_id, $run->idempotency_key));
        $this->assertSame(1, DB::table('workflow_runs')->count());
        $this->assertSame(1, DB::table('workflow_events')->count());
        $this->assertSame(2, DB::table('workflow_leases')->where('claim_id', $run->lease_claim_id)->count());
        $this->assertSame('02:00:00:00:00:01', json_decode($run->target_snapshot, true)['identity']['mac_address']);
        DB::table('jobs')->delete();
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $id)->value('state'));
    }

    public function test_transition_is_atomic_idempotent_and_rejects_stale_or_changed_delivery(): void
    {
        [, $id] = $this->start();
        $service = app(Workflows::class);
        $key = (string) Str::uuid();
        $job = (string) Str::uuid();
        $service->advance($id, 1, 'identity_review', 'stage_ready', $key, [], null, $job);
        $service->advance($id, 1, 'identity_review', 'stage_ready', $key, [], null, $job);
        $this->assertSame(2, DB::table('workflow_runs')->where('id', $id)->value('version'));
        foreach ([fn () => $service->advance($id, 1, 'ready', 'stage_ready', (string) Str::uuid(), [], null, $job), fn () => $service->advance($id, 1, 'ready', 'stage_ready', $key, [], null, $job)] as $attempt) {
            try {
                $attempt();
                $this->fail('A stale or changed transition succeeded.');
            } catch (WorkflowFailure) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(2, DB::table('workflow_events')->where('accepted', false)->count());
        $this->assertSame('identity_review', DB::table('workflow_runs')->where('id', $id)->value('state'));
    }

    public function test_abort_records_actor_and_remains_incomplete_until_verified_stopped(): void
    {
        [$actor, $id] = $this->start();
        app(Workflows::class)->abort($actor, $id, 1, (string) Str::uuid());
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $this->assertSame('ABORTED', $run->outcome);
        $this->assertSame('finalizing', $run->state);
        $this->assertSame('pending', $run->safety_state);
        $this->assertNull($run->completed_at);
        $this->assertSame($actor->getKey(), DB::table('workflow_events')->where('to_state', 'finalizing')->value('actor_id'));
        $this->actingAs($actor);
        Livewire::test(WorkflowIndex::class)->set('selectedRun', $id)->call('loadRun')->assertSee('ABORTED')->assertSee('finalizing')->assertSee('pending');
    }

    public function test_invalid_stage_and_unverified_completion_are_audited_without_advancing(): void
    {
        [, $id] = $this->start();
        try {
            app(Workflows::class)->advance($id, 1, 'complete', 'stage_ready', (string) Str::uuid(), [], null, (string) Str::uuid());
            $this->fail('Completion bypassed the state machine.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('invalid_transition', $failure->getMessage());
        }
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame('invalid_transition', DB::table('workflow_events')->where('accepted', false)->value('reason'));
    }

    public function test_historical_run_context_cannot_be_changed(): void
    {
        [, $id] = $this->start();
        $this->expectException(QueryException::class);
        DB::table('workflow_runs')->where('id', $id)->update(['target_snapshot' => '{}']);
    }

    public function test_events_cannot_be_deleted(): void
    {
        $this->start();
        $this->expectException(QueryException::class);
        DB::table('workflow_events')->delete();
    }
}
