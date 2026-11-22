<?php

namespace Tests\Database;

use App\Application\Benches;
use App\Application\DuplicateDetection;
use App\Application\MinerIdentity;
use App\Application\WorkflowLeases;
use App\Application\Workflows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class IndependentControllerOwnershipTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    public function test_transferred_controller_does_not_block_an_independent_replacement_on_its_former_chassis(): void
    {
        Queue::fake();
        $source = $this->workflowTarget();
        $previous = $this->completedWorkflow($source);
        $identity = app(MinerIdentity::class);
        $transfer = $identity->match($source['actor'], $this->observation($source['actor'], ['model' => 'S19']));
        $destination = $identity->resolve($source['actor'], $transfer['id'], null, 'Moved the retained controller to another physical chassis.', 'transfer');
        $slot = app(Benches::class)->createSlot($source['actor'], $source['site'], 'Transferred controller');
        app(Benches::class)->assign($source['actor'], $destination['id'], $slot, null, 'Placed the transferred controller in its new chassis.');

        $replacement = $identity->match($source['actor'], $this->observation($source['actor'], ['mac_address' => '020000000003', 'serial_number' => null, 'controller_id' => null]));
        $current = $identity->resolve($source['actor'], $replacement['id'], $source['miner'], 'Verified a new controller on the original chassis.', 'replacement');
        $links = $identity->currentLinks();
        $this->assertNotSame($links->firstWhere('miner_id', $source['miner'])->controller_id, $links->firstWhere('miner_id', $destination['miner_id'])->controller_id);

        $otherRun = app(Workflows::class)->create($source['actor'], $destination['miner_id'], $slot, $source['profile'], (string) Str::uuid());
        $summary = app(DuplicateDetection::class)->inspect($current['id']);
        $this->assertFalse($summary['blocked'], 'A historical controller association blocked the independently reviewed replacement.');
        $this->assertSame('same_device_retest', $summary['kind']);
        $this->assertSame(1, $summary['previous_count']);
        $this->assertFalse(app(WorkflowLeases::class)->incompleteRuns([$source['miner']], [$source['slot']])->exists());

        $newRun = app(DuplicateDetection::class)->start($source['actor'], $current['id'], $source['slot'], $source['profile'], (string) Str::uuid());
        $this->assertNotSame($otherRun, $newRun);
        $this->assertNotSame($previous, $newRun);
        $this->assertSame('ABORTED', DB::table('workflow_runs')->where('id', $previous)->value('outcome'));
        $this->assertSame(2, DB::table('workflow_runs')->whereNull('completed_at')->count());
        $this->assertSame(4, DB::table('workflow_leases')->whereNotNull('claim_id')->count());
        $this->assertSame(3, DB::table('miner_identity_links')->count());
    }
}
