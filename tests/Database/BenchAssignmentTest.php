<?php

namespace Tests\Database;

use App\Application\Benches;
use App\Application\DuplicateDetection;
use App\Application\MinerIdentity;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use App\Domain\LeaseFailure;
use App\Domain\WorkflowFailure;
use App\Livewire\Administration;
use App\Livewire\Bench;
use App\Livewire\Inventory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class BenchAssignmentTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_administrator_can_create_a_site_and_named_empty_slots(): void
    {
        $actor = $this->operator(true);
        Livewire::actingAs($actor)->test(Administration::class)
            ->set('siteName', 'Replay garage')->set('timezone', 'America/Chicago')->call('createSite')->assertHasNoErrors()
            ->set('slotName', 'Position 1')->call('createSlot')->assertHasNoErrors();
        $this->assertSame('America/Chicago', DB::table('sites')->sole()->timezone);
        $slot = DB::table('bench_slots')->sole();
        $this->assertNull($slot->active_miner_id);
        Livewire::actingAs($actor)->test(Bench::class)->assertDontSee('No slots configured')->assertSee('Position 1')->assertSee('No miner assigned');
        Livewire::test(Administration::class)->set('slotName', 'Position 1')->set('siteId', $slot->site_id)->call('createSlot')->assertHasErrors('slotName');
        Livewire::test(Administration::class)->set('siteName', 'Invalid')->set('timezone', 'unknown')->call('createSite')->assertHasErrors('timezone');
    }

    public function test_setup_and_assignment_authorization_is_enforced_at_application_and_component_boundaries(): void
    {
        $actor = $this->operator();
        $this->actingAs($actor)->get('/administration')->assertForbidden();
        Livewire::actingAs($actor)->test(Administration::class)->assertForbidden();
        foreach ([fn () => app(Benches::class)->createSite($actor, 'Forbidden', 'UTC'), fn () => app(Benches::class)->createSlot($actor, 'missing', 'Forbidden')] as $attempt) {
            try {
                $attempt();
                $this->fail('Non-administrator changed setup.');
            } catch (AuthorizationException) {
                $this->assertSame(0, DB::table('sites')->count());
            }
        }
        $target = $this->workflowTarget();
        Gate::define('operator-facts', fn (User $user) => false);
        foreach ([fn () => app(Benches::class)->assign($actor, $target['decision']['id'], $target['slot'], null, 'Forbidden'), fn () => app(Benches::class)->unassign($actor, $target['slot'], $target['miner'], null, 'Forbidden')] as $attempt) {
            try {
                $attempt();
                $this->fail('Forbidden actor changed an association.');
            } catch (AuthorizationException) {
                $this->assertSame(0, DB::table('bench_assignment_events')->count());
            }
        }
        auth()->guard()->logout();
        $this->get('/bench')->assertRedirect('/login');
    }

    public function test_assign_unassign_and_reassign_preserve_attributed_immutable_history(): void
    {
        $target = $this->workflowTarget();
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        $service = app(Benches::class);
        $assigned = $service->assign($target['actor'], $target['decision']['id'], $target['slot'], null, 'Physically placed in position 1.');
        $this->assertSame($target['miner'], DB::table('bench_slots')->where('id', $target['slot'])->value('active_miner_id'));
        $released = $service->unassign($target['actor'], $target['slot'], $target['miner'], $assigned, 'Removed after inspection.');
        $service->assign($target['actor'], $target['decision']['id'], $target['slot'], $released, 'Returned to position 1.');
        $events = DB::table('bench_assignment_events')->orderBy('sequence')->get();
        $this->assertSame(['assigned', 'unassigned', 'assigned'], $events->pluck('action')->all());
        $this->assertSame([$target['actor']->id], $events->pluck('actor_id')->unique()->all());
        $this->assertSame('Physically placed in position 1.', $events->first()->reason);
        $this->assertSame($target['decision']['id'], $events->first()->decision_id);
        foreach (['update', 'delete'] as $operation) {
            try {
                $query = DB::table('bench_assignment_events')->where('id', $assigned);
                $operation === 'update' ? $query->update(['reason' => 'rewritten']) : $query->delete();
                $this->fail('Association history was rewritten.');
            } catch (QueryException $failure) {
                $this->assertSame('45000', $failure->errorInfo[0]);
            }
        }
        Livewire::actingAs($target['actor'])->test(Bench::class)->assertSee('Synthetic slot')->assertSee('S21')->assertDontSee('No slots configured');
    }

    public function test_occupied_other_slot_and_stale_association_forms_are_rejected(): void
    {
        $target = $this->workflowTarget();
        $service = app(Benches::class);
        $this->rejected(fn () => $service->assign($target['actor'], $target['decision']['id'], $target['slot'], null, 'Occupied.'));
        $other = $service->createSlot($target['actor'], $target['site'], 'Position 2');
        $this->rejected(fn () => $service->assign($target['actor'], $target['decision']['id'], $other, null, 'Already assigned elsewhere.'));
        $released = $service->unassign($target['actor'], $target['slot'], $target['miner'], null, 'Remove legacy assignment.');
        $assigned = $service->assign($target['actor'], $target['decision']['id'], $target['slot'], $released, 'Return.');
        $this->rejected(fn () => $service->unassign($target['actor'], $target['slot'], $target['miner'], null, 'Old browser form.'));
        $service->unassign($target['actor'], $target['slot'], $target['miner'], $assigned, 'Remove again.');
        $this->rejected(fn () => $service->assign($target['actor'], $target['decision']['id'], $target['slot'], $released, 'Old empty-slot form.'));
        $this->assertSame(3, DB::table('bench_assignment_events')->count());
    }

    public function test_stale_unreviewed_conflicting_and_invalid_mac_targets_cannot_be_assigned(): void
    {
        $target = $this->workflowTarget();
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        $identity = app(MinerIdentity::class);
        $new = $identity->match($target['actor'], $this->observation($target['actor'], [], '192.0.2.2'));
        $service = app(Benches::class);
        $this->rejected(fn () => $service->assign($target['actor'], $target['decision']['id'], $target['slot'], null, 'Stale review.'));
        $identity->match($target['actor'], $this->observation($target['actor'], ['model' => 'S19']));
        $this->rejected(fn () => $service->assign($target['actor'], $new['id'], $target['slot'], null, 'Conflicting identity.'));
        $invalid = $identity->match($target['actor'], $this->observation($target['actor'], ['mac_address' => 'synthetic-placeholder', 'serial_number' => 'different', 'controller_id' => 'different']));
        $this->rejected(fn () => $service->assign($target['actor'], $invalid['id'], $target['slot'], null, 'Invalid exact MAC.'));
        $this->assertNull(DB::table('bench_slots')->where('id', $target['slot'])->value('active_miner_id'));
        $this->assertSame(0, DB::table('bench_assignment_events')->count());
    }

    public function test_live_paired_leases_and_incomplete_workflows_block_unassignment_even_after_expiry(): void
    {
        $target = $this->workflowTarget();
        $service = app(Benches::class);
        $leases = app(WorkflowLeases::class);
        $claim = $leases->acquire($target['actor'], $target['miner'], $target['slot'], '020000000001', (string) Str::ulid(), 60);
        $this->rejected(fn () => $service->unassign($target['actor'], $target['slot'], $target['miner'], null, 'Live lease.'));
        $leases->release($claim['id'], $claim['mac_fence'], $claim['slot_fence']);
        app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $this->rejected(fn () => $service->unassign($target['actor'], $target['slot'], $target['miner'], null, 'Incomplete workflow.'));
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $this->rejected(fn () => $service->unassign($target['actor'], $target['slot'], $target['miner'], null, 'Expired workflow lease.'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_assignment_in_inventory_enables_new_attempt_without_rewriting_prior_results(): void
    {
        $target = $this->workflowTarget();
        $previous = $this->completedWorkflow($target);
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        Livewire::actingAs($target['actor'])->test(Inventory::class)
            ->set('candidate', $target['candidate'])->call('review')
            ->set('assignmentSlot', $target['slot'])->call('loadAssignment')->assertHasNoErrors()
            ->set('assignmentReason', 'Synthetic physical placement.')->call('assignMiner')->assertHasNoErrors()
            ->set('workflowSlot', $target['slot'])->set('workflowProfile', $target['profile'])->call('startAttempt')->assertHasNoErrors();
        $this->assertSame(2, DB::table('workflow_runs')->count());
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $previous)->value('outcome'));
    }

    public function test_browser_fixture_retains_completed_replay_history_with_the_sync_queue(): void
    {
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/browser-seed.php'), '--history-only']);
        $started = hrtime(true);
        try {
            $process->mustRun();
        } finally {
            fprintf(STDOUT, "Browser seed subprocess elapsed %.2f seconds\n", (hrtime(true) - $started) / 1e9);
        }
        $runs = DB::table('workflow_runs')->get();
        $this->assertCount(51, $runs, $process->getOutput());
        foreach ($runs as $run) {
            $this->assertSame('complete', $run->state);
            $this->assertSame('ABORTED', $run->outcome);
            $this->assertSame('verified_stopped', $run->safety_state);
            $this->assertNotNull($run->completed_at);
        }
        $this->assertSame(51, DB::table('report_heads')->whereNotNull('current_id')->count());
        $this->assertSame(1, DB::table('bench_assignment_events')->count());
        $this->assertSame(0, DB::table('discovery_runs')->whereIn('state', ['pending', 'running'])->count());
    }

    public function test_concurrent_assignments_to_one_slot_commit_one_owner_and_one_event(): void
    {
        $target = $this->workflowTarget();
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        $other = app(MinerIdentity::class)->match($target['actor'], $this->observation($target['actor'], ['mac_address' => '020000000002', 'serial_number' => 'other', 'controller_id' => 'other']));
        $processes = [];
        foreach ([$target['decision']['id'], $other['id']] as $decision) {
            $processes[] = new Process([PHP_BINARY, base_path('tests/Fixtures/assign-bench-miner.php'), (string) $target['actor']->id, $decision, $target['slot']]);
        }
        foreach ($processes as $process) {
            $process->start();
        }
        $codes = array_map(fn ($process) => $process->wait(), $processes);
        sort($codes);
        $this->assertSame([0, 3], $codes, implode('', array_map(fn ($process) => $process->getErrorOutput(), $processes)));
        $this->assertSame(1, DB::table('bench_assignment_events')->count());
        $this->assertContains(DB::table('bench_slots')->where('id', $target['slot'])->value('active_miner_id'), [$target['miner'], $other['miner_id']]);
    }

    public function test_opening_an_unreviewed_candidate_link_does_not_record_identity_or_allow_assignment(): void
    {
        $actor = $this->operator(true);
        $site = app(Benches::class)->createSite($actor, 'Synthetic', 'UTC');
        $slot = app(Benches::class)->createSlot($actor, $site, 'Position');
        $candidate = $this->observation($actor);
        $this->actingAs($actor)->get('/inventory?candidate='.$candidate)->assertOk();
        $this->assertSame(0, DB::table('identity_decisions')->count());
        Livewire::actingAs($actor)->test(Inventory::class)->set('candidate', $candidate)
            ->set('assignmentSlot', $slot)->call('loadAssignment')->set('assignmentReason', 'Unreviewed placement.')
            ->call('assignMiner')->assertHasErrors('candidate');
        $this->assertSame(0, DB::table('bench_assignment_events')->count());
    }

    public function test_assignment_migration_can_resume_without_rewriting_history(): void
    {
        $target = $this->workflowTarget();
        app(Benches::class)->unassign($target['actor'], $target['slot'], $target['miner'], null, 'Synthetic migration history.');
        $before = DB::table('bench_assignment_events')->get()->all();
        $migration = require database_path('migrations/2026_10_15_010000_create_bench_assignment_events.php');
        $migration->up();
        $migration->up();
        $this->assertEquals($before, DB::table('bench_assignment_events')->get()->all());
        $migration->down();
        $migration->up();
        $this->assertSame(0, DB::table('bench_assignment_events')->count());
        $this->assertSame(1, DB::table('miners')->count());
    }

    public function test_reusing_a_slot_does_not_attribute_the_previous_miners_stop_to_the_current_miner(): void
    {
        $source = $this->workflowTarget();
        $previous = $this->completedWorkflow($source);
        $benches = app(Benches::class);
        $released = $benches->unassign($source['actor'], $source['slot'], $source['miner'], null, 'Synthetic previous miner removal.');
        $decision = app(MinerIdentity::class)->match($source['actor'], $this->observation($source['actor'], ['mac_address' => '020000000002', 'serial_number' => 'other', 'controller_id' => 'other']));
        $benches->assign($source['actor'], $decision['id'], $source['slot'], $released, 'Synthetic new occupant.');
        Livewire::actingAs($source['actor'])->test(Bench::class)
            ->assertSee('Current assigned miner stopped state is unknown.')
            ->assertSee('Historical workflow for miner '.$source['miner'])
            ->assertViewHas('slotRuns', fn ($runs) => $runs->get($source['slot'])->id === $previous && ! $runs->get($source['slot'])->current_target);
    }

    public function test_a_new_assignment_of_the_same_miner_does_not_reuse_its_previous_stop_proof(): void
    {
        $source = $this->workflowTarget();
        $this->completedWorkflow($source);
        Livewire::actingAs($source['actor'])->test(Bench::class)->assertSee('Safety verified_stopped');
        $benches = app(Benches::class);
        $released = $benches->unassign($source['actor'], $source['slot'], $source['miner'], null, 'Synthetic removal.');
        $benches->assign($source['actor'], $source['decision']['id'], $source['slot'], $released, 'Synthetic placement again.');
        Livewire::test(Bench::class)->assertSee('Current assigned miner stopped state is unknown.')
            ->assertViewHas('slotRuns', fn ($runs) => ! $runs->get($source['slot'])->current_target);
    }

    public function test_an_independent_replacement_can_move_while_its_former_controller_runs_elsewhere(): void
    {
        $source = $this->workflowTarget();
        $previous = $this->completedWorkflow($source);
        $identity = app(MinerIdentity::class);
        $benches = app(Benches::class);
        $transfer = $identity->match($source['actor'], $this->observation($source['actor'], ['model' => 'S19']));
        $destination = $identity->resolve($source['actor'], $transfer['id'], null, 'Transferred controller to another chassis.', 'transfer');
        $slot = $benches->createSlot($source['actor'], $source['site'], 'Transferred controller');
        $benches->assign($source['actor'], $destination['id'], $slot, null, 'Placed the transferred controller in its new chassis.');
        $otherRun = app(Workflows::class)->create($source['actor'], $destination['miner_id'], $slot, $source['profile'], (string) Str::uuid());
        $this->rejected(fn () => $benches->unassign($source['actor'], $source['slot'], $source['miner'], null, 'No replacement controller has been reviewed.'));
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $this->rejected(fn () => $benches->unassign($source['actor'], $source['slot'], $source['miner'], null, 'Expired lease still has unfinished transferred work.'));
        } finally {
            Carbon::setTestNow();
        }
        $replacement = $identity->match($source['actor'], $this->observation($source['actor'], ['mac_address' => '020000000003', 'serial_number' => null, 'controller_id' => null]));
        $current = $identity->resolve($source['actor'], $replacement['id'], $source['miner'], 'Reviewed a replacement controller on the original chassis.', 'replacement');

        $event = $benches->unassign($source['actor'], $source['slot'], $source['miner'], null, 'Removed the independently reviewed replacement.');
        $benches->assign($source['actor'], $current['id'], $source['slot'], $event, 'Returned the independently reviewed replacement.');

        $this->assertSame($source['miner'], DB::table('bench_slots')->where('id', $source['slot'])->value('active_miner_id'));
        $this->assertSame(3, DB::table('bench_assignment_events')->count());
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $previous)->value('outcome'));
        $this->assertNull(DB::table('workflow_runs')->where('id', $otherRun)->value('completed_at'));
        $this->assertSame(2, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
    }

    public function test_a_controller_replacement_does_not_inherit_previous_controller_stop_proof(): void
    {
        $source = $this->workflowTarget();
        $this->completedWorkflow($source);
        $identity = app(MinerIdentity::class);
        $decision = $identity->match($source['actor'], $this->observation($source['actor'], ['serial_number' => 'replacement-serial', 'controller_id' => 'replacement-controller']));
        $identity->resolve($source['actor'], $decision['id'], $source['miner'], 'Synthetic controller replacement.', 'replacement');
        Livewire::actingAs($source['actor'])->test(Bench::class)->assertSee('Current assigned miner stopped state is unknown.')
            ->assertViewHas('slotRuns', fn ($runs) => ! $runs->get($source['slot'])->current_target);
    }

    public function test_returning_the_same_controller_does_not_restore_its_old_stop_proof(): void
    {
        $source = $this->workflowTarget();
        $this->completedWorkflow($source);
        $identity = app(MinerIdentity::class);
        $away = $identity->match($source['actor'], $this->observation($source['actor'], ['model' => 'S19']));
        $identity->resolve($source['actor'], $away['id'], null, 'Synthetic transfer away.', 'transfer');
        $back = $identity->match($source['actor'], $this->observation($source['actor']));
        $identity->resolve($source['actor'], $back['id'], $source['miner'], 'Synthetic transfer back.', 'transfer');
        Livewire::actingAs($source['actor'])->test(Bench::class)->assertSee('Current assigned miner stopped state is unknown.')
            ->assertViewHas('slotRuns', fn ($runs) => ! $runs->get($source['slot'])->current_target);
    }

    public function test_workflows_bind_the_assignment_and_can_reacquire_their_own_expired_lease(): void
    {
        $target = $this->workflowTarget();
        DB::table('bench_slots')->where('id', $target['slot'])->update(['active_miner_id' => null]);
        $event = app(Benches::class)->assign($target['actor'], $target['decision']['id'], $target['slot'], null, 'Synthetic placement.');
        $id = app(Workflows::class)->create($target['actor'], $target['miner'], $target['slot'], $target['profile'], (string) Str::uuid());
        $run = DB::table('workflow_runs')->where('id', $id)->first();
        $this->assertSame($event, json_decode($run->target_snapshot, true)['assignment_event_id']);
        Livewire::actingAs($target['actor'])->test(Bench::class)
            ->assertViewHas('slotRuns', fn ($runs) => $runs->get($target['slot'])->current_target);
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $claim = app(WorkflowLeases::class)->acquire($target['actor'], $target['miner'], $target['slot'], '020000000001', $id, 60);
            $this->assertNotSame($run->lease_claim_id, $claim['id']);
            $this->assertSame(1, DB::table('workflow_runs')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    #[DataProvider('expiredTransferOperations')]
    public function test_unfinished_ownership_survives_controller_transfer_and_lease_expiry(string $operation, string $resolution, string $mac): void
    {
        $source = $this->workflowTarget();
        $run = app(Workflows::class)->create($source['actor'], $source['miner'], $source['slot'], $source['profile'], (string) Str::uuid());
        $identity = app(MinerIdentity::class);
        $decision = $identity->match($source['actor'], $this->observation($source['actor'], ['model' => 'S19', 'mac_address' => $mac]));
        $resolved = $identity->resolve($source['actor'], $decision['id'], null, 'Synthetic transferred or separately identified controller.', $resolution);
        $slot = app(Benches::class)->createSlot($source['actor'], $source['site'], 'Transfer destination');
        if (in_array($operation, ['unassign', 'lease', 'workflow', 'retarget_run'], true)) {
            DB::table('bench_slots')->where('id', $slot)->update(['active_miner_id' => $resolved['miner_id']]);
        }
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            if ($operation === 'inspect') {
                $summary = app(DuplicateDetection::class)->inspect($resolved['id']);
                $this->assertTrue($summary['blocked']);
                $this->assertSame('duplicate_active', $summary['kind']);
                $this->assertSame(0, $summary['previous_count']);
            } else {
                try {
                    match ($operation) {
                        'assign' => app(Benches::class)->assign($source['actor'], $resolved['id'], $slot, null, 'Synthetic unsafe assignment.'),
                        'unassign' => app(Benches::class)->unassign($source['actor'], $slot, $resolved['miner_id'], null, 'Synthetic unsafe removal.'),
                        'workflow' => app(Workflows::class)->create($source['actor'], $resolved['miner_id'], $slot, $source['profile'], (string) Str::uuid()),
                        'lease', 'retarget_run' => app(WorkflowLeases::class)->acquire($source['actor'], $resolved['miner_id'], $slot, $mac, $operation === 'retarget_run' ? $run : (string) Str::ulid(), 60),
                    };
                    $this->fail('Unfinished ownership was bypassed after lease expiry.');
                } catch (WorkflowFailure|LeaseFailure) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->assertNull(DB::table('workflow_runs')->where('id', $run)->value('completed_at'));
            $this->assertSame(1, DB::table('workflow_runs')->count());
            $this->assertSame(1, DB::table('workflow_lease_claims')->count());
            $this->assertSame(0, DB::table('bench_assignment_events')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function expiredTransferOperations(): array
    {
        return [
            'intake tracks transferred controller' => ['inspect', 'transfer', '020000000001'],
            'assignment tracks controller despite changed MAC' => ['assign', 'transfer', '020000000003'],
            'unassignment tracks unfinished transferred controller' => ['unassign', 'transfer', '020000000001'],
            'lease tracks retained MAC with a different canonical controller' => ['lease', 'separate', '020000000001'],
            'direct workflow creation cannot bypass intake' => ['workflow', 'transfer', '020000000001'],
            'original run ID cannot retarget its own exception' => ['retarget_run', 'transfer', '020000000001'],
        ];
    }

    private function rejected(\Closure $attempt): void
    {
        try {
            $attempt();
            $this->fail('Unsafe or stale assignment was accepted.');
        } catch (WorkflowFailure) {
            $this->addToAssertionCount(1);
        }
    }
}
