<?php

namespace Tests\Database;

use App\Application\MinerIdentity;
use App\Application\Profiles;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Domain\WorkflowFailure;
use App\Domain\WorkflowState;
use App\Livewire\WorkflowIndex;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return array{User, string} */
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

    public function test_jobs_cannot_freeze_an_operator_aborted_outcome(): void
    {
        [$actor, $id] = $this->start();
        $service = app(Workflows::class);
        foreach (['timeout', 'internal_error', 'operator_abort'] as $reason) {
            try {
                $service->advance($id, 1, 'finalizing', $reason, (string) Str::uuid(), [], 'ABORTED', (string) Str::uuid());
                $this->fail('Job froze an operator-only outcome');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('invalid_transition', $failure->getMessage());
            }
        }
        $this->assertNull(DB::table('workflow_runs')->where('id', $id)->value('outcome'));
        $service->abort($actor, $id, 1, (string) Str::uuid());
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $id)->value('outcome'));
    }

    public function test_rejected_transition_key_cannot_be_reused_with_a_changed_request(): void
    {
        [, $id] = $this->start();
        $service = app(Workflows::class);
        $key = (string) Str::uuid();
        $job = (string) Str::uuid();
        foreach ([0, 0, 1] as $version) {
            try {
                $service->advance($id, $version, 'identity_review', 'stage_ready', $key, [], null, $job);
                $this->fail('Rejected request key was accepted');
            } catch (WorkflowFailure $failure) {
                $this->assertSame($version === 0 ? 'stale_version' : 'idempotency_conflict', $failure->getMessage());
            }
        }
        $this->assertSame(2, DB::table('workflow_events')->where('workflow_id', $id)->where('idempotency_key', $key)->count());
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $service->advance($id, 1, 'identity_review', 'stage_ready', (string) Str::uuid(), [], null, $job);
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

    public function test_a_complete_result_preserves_outcome_and_requires_separate_stop_evidence(): void
    {
        [, $id] = $this->start();
        $service = app(Workflows::class);
        $version = 1;
        $evidence = [['ref' => 'synthetic/workflow.json', 'sha256' => hash('sha256', 'synthetic workflow')]];
        foreach (['identity_review', 'ready', 'firmware_planning', 'configuring', 'resuming', 'stabilizing', 'testing', 'evaluation', 'finalizing', 'final_pause', 'verifying_stopped', 'complete'] as $state) {
            $service->advance($id, $version++, $state, $state === 'complete' ? 'stop_verified' : 'stage_verified', (string) Str::uuid(), $evidence, $state === 'finalizing' ? 'PASS' : null, (string) Str::uuid(), $state === 'complete' ? 'verified_stopped' : null);
        }
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $this->assertSame('PASS', $run->outcome);
        $this->assertSame('complete', $run->state);
        $this->assertSame('verified_stopped', $run->safety_state);
        $this->assertNotNull($run->completed_at);
        $this->assertSame(13, DB::table('workflow_events')->where('accepted', true)->count());
        $this->assertSame(0, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
        $this->expectException(QueryException::class);
        DB::table('workflow_runs')->where('id', $id)->update(['outcome' => 'FAIL']);
    }

    public function test_stale_leases_and_unknown_versions_block_and_audit_progress(): void
    {
        [, $id] = $this->start();
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        app(WorkflowLeases::class)->release($run->lease_claim_id, $run->mac_fence, $run->slot_fence);
        try {
            app(Workflows::class)->advance($id, 1, 'identity_review', 'stage_ready', (string) Str::uuid(), [], null, (string) Str::uuid());
            $this->fail('An expired worker advanced the workflow.');
        } catch (WorkflowFailure $failure) {
            $this->assertSame('stale_lease', $failure->getMessage());
        }
        $this->assertSame(WorkflowState::VERSION, $run->schema_version);
        $this->assertSame('draft', DB::table('workflow_runs')->where('id', $id)->value('state'));
        $this->assertSame(1, DB::table('workflow_events')->where('accepted', false)->count());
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

    public function test_incomplete_workflows_remain_selectable_after_fifty_newer_completed_runs(): void
    {
        [$actor, $id] = $this->start();
        $row = (array) DB::table('workflow_runs')->where('id', $id)->first();
        for ($index = 0; $index < 51; $index++) {
            DB::table('workflow_runs')->insert(array_replace($row, ['id' => (string) Str::ulid(), 'idempotency_key' => (string) Str::uuid(), 'created_at' => now()->addSeconds($index + 1), 'completed_at' => now(), 'state' => 'complete', 'outcome' => 'ABORTED', 'safety_state' => 'verified_stopped']));
        }
        Livewire::actingAs($actor)->test(WorkflowIndex::class)
            ->assertViewHas('runs', fn ($runs) => $runs->contains('id', $id))
            ->set('selectedRun', $id)->call('loadRun')->assertSet('runId', $id);
    }

    public function test_safety_attention_rejects_verified_stop_and_prioritizes_the_identified_target(): void
    {
        [$actor, $id] = $this->start();
        $service = app(Workflows::class);
        $service->abort($actor, $id, 1, (string) Str::uuid());
        $service->advance($id, 2, 'final_pause', 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        foreach (['verified_stopped', null] as $safety) {
            try {
                $service->advance($id, 3, 'safety_attention', 'stop_verified', (string) Str::uuid(), [['ref' => 'synthetic/stopped.json', 'sha256' => hash('sha256', 'synthetic')]], null, (string) Str::uuid(), $safety);
                $this->fail('Contradictory stop verification was accepted.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('invalid_transition', $failure->getMessage());
            }
        }
        $service->advance($id, 3, 'safety_attention', 'safety_unresolved', (string) Str::uuid(), [], null, (string) Str::uuid(), 'attention_required');
        $row = (array) DB::table('workflow_runs')->where('id', $id)->first();
        DB::table('workflow_runs')->insert(array_replace($row, ['id' => (string) Str::ulid(), 'idempotency_key' => (string) Str::uuid(), 'created_at' => now()->addSecond(), 'completed_at' => now(), 'state' => 'complete', 'outcome' => 'FAIL', 'safety_state' => 'verified_stopped']));
        Livewire::actingAs($actor)->test(WorkflowIndex::class)
            ->assertViewHas('runs', fn ($runs) => $runs->first()->id === $id)
            ->set('selectedRun', $id)->call('loadRun')
            ->assertSee('02:00:00:00:00:01')->assertSee('Synthetic slot')->assertSee('Synthetic site')
            ->assertSee('stopped state is unresolved');
        $this->assertSame(2, DB::table('workflow_events')->where('workflow_id', $id)->where('accepted', false)->count());
    }

    /** @return array<string, array{string}> */
    public static function lostStopGuards(): array
    {
        return ['expired lease' => ['expired'], 'changed slot' => ['slot'], 'identity conflict' => ['identity']];
    }

    #[DataProvider('lostStopGuards')]
    public function test_unverifiable_stop_persists_attention_without_authorizing_completion(string $guard): void
    {
        [$actor, $id] = $this->start();
        $service = app(Workflows::class);
        $service->abort($actor, $id, 1, (string) Str::uuid());
        $service->advance($id, 2, 'final_pause', 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        $service->advance($id, 3, 'verifying_stopped', 'stage_verified', (string) Str::uuid(), [], null, (string) Str::uuid());
        $before = DB::table('workflow_runs')->where('id', $id)->first();
        if ($guard === 'expired') {
            Carbon::setTestNow(now()->addSeconds(61));
        } elseif ($guard === 'slot') {
            DB::table('bench_slots')->where('id', $before->slot_id)->update(['active_miner_id' => null]);
        } else {
            app(MinerIdentity::class)->match($actor, $this->observation($actor, ['controller_id' => 'replacement']));
        }
        try {
            try {
                $service->advance($id, 4, 'complete', 'stop_verified', (string) Str::uuid(), [['ref' => 'synthetic/stop.json', 'sha256' => hash('sha256', 'synthetic')]], null, (string) Str::uuid(), 'verified_stopped');
                $this->fail('A lost target guard authorized completion.');
            } catch (WorkflowFailure $failure) {
                $this->assertSame('stale_lease', $failure->getMessage());
            }
            $key = (string) Str::uuid();
            $job = (string) Str::uuid();
            $service->advance($id, 4, 'safety_attention', 'safety_unresolved', $key, [], null, $job, 'attention_required');
            $service->advance($id, 4, 'safety_attention', 'safety_unresolved', $key, [], null, $job, 'attention_required');
            $after = DB::table('workflow_runs')->where('id', $id)->first();
            $this->assertSame('safety_attention', $after->state);
            $this->assertSame('attention_required', $after->safety_state);
            $this->assertSame(5, $after->version);
            $this->assertSame($before->outcome, $after->outcome);
            $this->assertSame($before->result_at, $after->result_at);
            $this->assertNull($after->completed_at);
            $this->assertSame(1, DB::table('workflow_events')->where('workflow_id', $id)->where('idempotency_key', $key)->count());
            Livewire::actingAs($actor)->test(WorkflowIndex::class)->set('selectedRun', $id)->call('loadRun')->assertSee('stopped state is unresolved');
        } finally {
            Carbon::setTestNow();
        }
    }
}
